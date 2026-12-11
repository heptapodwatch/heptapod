use std::time::{Duration as StdDuration, Instant};

use chrono::{DateTime, Datelike, Duration, NaiveDate, TimeZone, Timelike, Utc};
use redis::AsyncCommands;
use serde::Serialize;
use sqlx::{AssertSqlSafe, PgPool};

use crate::config::{EngineEnv, RedisConfig};
use crate::error::DbError;

const ADVISORY_LOCK_KEY: i64 = 73_410_201;
const RUNS_PER_ROLLUP_STATEMENT: i64 = 5_000;
pub const PARTITION_DAYS_AHEAD: i64 = 7;
const PARTITION_LOCK_TIMEOUT: &str = "3s";
const ATTEMPT_DELETE_BATCH: i64 = 1_000;
const RESPONSE_BUCKET_DELETE_BATCH: i64 = 10_000;
const ADDON_DELETE_BATCH: i64 = 100;
const HOURLY_WINDOW_SIZE: i64 = 10_000;
pub const PER_TABLE_CAP: usize = 200_000;
const OUTCOME_CACHE_KEY: &str = "heptapod:check-data-maintenance:outcome";

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct RetentionPolicy {
    pub raw_days: i64,
    pub attempt_days: i64,
    pub hourly_days: i64,
    pub daily_days: i64,
    pub history_days: i64,
    pub failed_job_days: i64,
    pub hourly_deletion_enabled: bool,
}

impl RetentionPolicy {
    pub fn from_env(env: &EngineEnv) -> Result<Self, DbError> {
        let policy = Self {
            raw_days: env.raw_retention_days,
            attempt_days: env.attempt_retention_days,
            hourly_days: env.hourly_rollup_retention_days,
            daily_days: env.daily_rollup_retention_days,
            history_days: env.history_retention_days,
            failed_job_days: env.failed_job_retention_days,
            hourly_deletion_enabled: env.hourly_rollup_deletion_enabled,
        };
        policy.validate()?;
        Ok(policy)
    }

    pub fn validate(&self) -> Result<(), DbError> {
        for (name, value) in [
            ("raw_days", self.raw_days),
            ("attempt_days", self.attempt_days),
            ("hourly_days", self.hourly_days),
            ("daily_days", self.daily_days),
            ("history_days", self.history_days),
            ("failed_job_days", self.failed_job_days),
        ] {
            if value < 1 {
                return Err(DbError::Config(format!(
                    "retention policy {name} must be positive"
                )));
            }
        }
        if self.raw_days > self.hourly_days
            || self.hourly_days > self.daily_days
            || self.raw_days > self.history_days
            || self.hourly_days < 92
            || self.history_days < 93
        {
            return Err(DbError::Config(
                "Retention requires raw <= hourly <= daily and raw <= history, with hourly >= 92 and history >= 93"
                    .to_owned(),
            ));
        }
        Ok(())
    }
}

#[derive(Debug, Clone, Serialize, PartialEq, Eq)]
pub struct SkippedPartition {
    pub partition: String,
    pub missing_buckets: i64,
    pub command: String,
}

#[derive(Debug, Clone, Serialize)]
pub struct HourlyRetentionSummary {
    pub deleted: usize,
    pub uncovered: usize,
}

#[derive(Debug, Clone, Serialize)]
pub struct MaintenanceReport {
    pub at: String,
    pub created_partitions: Vec<String>,
    pub dropped_partitions: Vec<String>,
    pub skipped: Vec<SkippedPartition>,
    pub hourly_retention: HourlyRetentionSummary,
    pub duration_seconds: f64,
}

#[derive(Debug, Clone)]
struct PartitionInfo {
    name: String,
    qualified_name: String,
    start: DateTime<Utc>,
    end: DateTime<Utc>,
}

struct AddonPruneSpec {
    table: &'static str,
    ended_column: &'static str,
    id_column: &'static str,
    baseline_per: Option<&'static str>,
    baseline_filters: &'static [&'static str],
}

const ADDON_PRUNE_SPECS: &[AddonPruneSpec] = &[
    AddonPruneSpec {
        table: "application_health_snapshots",
        ended_column: "run_ended_at",
        id_column: "id",
        baseline_per: Some("check_id"),
        baseline_filters: &[""],
    },
    AddonPruneSpec {
        table: "certificate_health_snapshots",
        ended_column: "run_ended_at",
        id_column: "id",
        baseline_per: Some("check_id"),
        baseline_filters: &["AND snapshot->'certificate_details'->>'fingerprint' IS NOT NULL"],
    },
    AddonPruneSpec {
        table: "crawl_snapshots",
        ended_column: "run_ended_at",
        id_column: "id",
        baseline_per: Some("check_id"),
        baseline_filters: &[""],
    },
    AddonPruneSpec {
        table: "crawl_collections",
        ended_column: "collected_at",
        id_column: "site_id",
        baseline_per: None,
        baseline_filters: &[],
    },
    AddonPruneSpec {
        table: "cron_run_tasks",
        ended_column: "run_ended_at",
        id_column: "run_id",
        baseline_per: Some("cron_check_id"),
        baseline_filters: &[""],
    },
    AddonPruneSpec {
        table: "cron_pings",
        ended_column: "received_at",
        id_column: "id",
        baseline_per: None,
        baseline_filters: &[],
    },
    AddonPruneSpec {
        table: "dns_observations",
        ended_column: "run_ended_at",
        id_column: "id",
        baseline_per: None,
        baseline_filters: &[],
    },
    AddonPruneSpec {
        table: "dns_history_items",
        ended_column: "run_ended_at",
        id_column: "id",
        baseline_per: None,
        baseline_filters: &[],
    },
    AddonPruneSpec {
        table: "domain_snapshots",
        ended_column: "run_ended_at",
        id_column: "id",
        baseline_per: Some("check_id"),
        baseline_filters: &[""],
    },
    AddonPruneSpec {
        table: "lighthouse_reports",
        ended_column: "run_ended_at",
        id_column: "id",
        baseline_per: None,
        baseline_filters: &[],
    },
    AddonPruneSpec {
        table: "sitemap_snapshots",
        ended_column: "run_ended_at",
        id_column: "id",
        baseline_per: Some("check_id"),
        baseline_filters: &[
            "",
            "AND comparison_issues IS NOT NULL AND NOT (COALESCE(snapshot->'issues', '[]'::jsonb) @> '[{\"type\":\"sitemap.issue.time_limit\"}]'::jsonb)",
        ],
    },
];

pub struct CheckDataMaintenance {
    pool: PgPool,
    redis: Option<RedisConfig>,
}

impl CheckDataMaintenance {
    pub fn new(pool: PgPool, redis: Option<RedisConfig>) -> Self {
        Self { pool, redis }
    }

    pub async fn maintain(
        &self,
        at: DateTime<Utc>,
        from: Option<DateTime<Utc>>,
        until: Option<DateTime<Utc>>,
        policy: RetentionPolicy,
    ) -> Result<MaintenanceReport, DbError> {
        policy.validate()?;
        if from.is_some() != until.is_some()
            || matches!((from, until), (Some(f), Some(u)) if f >= u)
        {
            return Err(DbError::Config(
                "Manual recomputation requires both bounds of a nonempty ordered window."
                    .to_owned(),
            ));
        }

        // Hold session advisory lock on a dedicated connection for the entire run.
        let mut lock_conn = self.pool.acquire().await?;
        sqlx::query("SELECT pg_advisory_lock($1)")
            .bind(ADVISORY_LOCK_KEY)
            .execute(&mut *lock_conn)
            .await?;

        let started = Instant::now();
        let outcome = self.maintain_locked(at, from, until, policy).await;
        let duration_seconds = started.elapsed().as_secs_f64();

        match &outcome {
            Ok(_) => {
                if let Some(redis_cfg) = &self.redis
                    && let Err(err) = record_outcome_success(redis_cfg, at, duration_seconds).await
                {
                    tracing::warn!(
                        error = %err,
                        "failed to record maintenance success outcome in redis"
                    );
                }
            }
            Err(err) => {
                if let Some(redis_cfg) = &self.redis {
                    match record_outcome_failure(redis_cfg, at).await {
                        Ok(failures) => {
                            tracing::error!(
                                consecutive_failures = failures,
                                error = %err,
                                "Check data maintenance failed."
                            );
                        }
                        Err(redis_err) => {
                            tracing::error!(
                                error = %err,
                                redis_error = %redis_err,
                                "Check data maintenance failed and outcome recording failed."
                            );
                        }
                    }
                }
            }
        }

        let unlock_res = sqlx::query("SELECT pg_advisory_unlock($1)")
            .bind(ADVISORY_LOCK_KEY)
            .execute(&mut *lock_conn)
            .await;
        if let Err(unlock_err) = unlock_res {
            tracing::warn!(error = %unlock_err, "failed to unlock maintenance advisory lock");
            let _ = lock_conn.close().await;
        } else {
            drop(lock_conn);
        }

        let mut report = outcome?;
        report.duration_seconds = duration_seconds;
        Ok(report)
    }

    async fn maintain_locked(
        &self,
        at: DateTime<Utc>,
        from: Option<DateTime<Utc>>,
        until: Option<DateTime<Utc>>,
        policy: RetentionPolicy,
    ) -> Result<MaintenanceReport, DbError> {
        let mut partitions = self.partitions().await?;
        let today = utc_start_of_day(at);
        let mut created = Vec::new();
        let mut partition_lock_missed = false;

        let mut day = today - Duration::days(1);
        let last_day = today + Duration::days(PARTITION_DAYS_AHEAD);
        while day <= last_day {
            let covered = partitions.iter().any(|p| p.start <= day && p.end > day);
            if !covered {
                let name = format!("check_runs_{}", day.format("%Y_%m_%d"));
                let next_day = day + Duration::days(1);
                let ddl = format!(
                    "CREATE TABLE IF NOT EXISTS {name} PARTITION OF check_runs FOR VALUES FROM ('{}') TO ('{}')",
                    format_iso8601_utc(day),
                    format_iso8601_utc(next_day),
                );
                match self.exec_with_partition_lock(&ddl).await? {
                    Some(()) => created.push(name),
                    None => {
                        partition_lock_missed = true;
                        break;
                    }
                }
            }
            day += Duration::days(1);
        }

        if !created.is_empty() {
            partitions = self.partitions().await?;
            let missing: Vec<&String> = created
                .iter()
                .filter(|name| !partitions.iter().any(|p| &p.name == *name))
                .collect();
            if !missing.is_empty() {
                let joined = missing
                    .iter()
                    .map(|s| s.as_str())
                    .collect::<Vec<_>>()
                    .join(", ");
                return Err(DbError::Invariant(format!(
                    "Required tables are not check_runs partitions: {joined}"
                )));
            }
        }

        self.prune_expired_attempts(at - Duration::days(policy.attempt_days))
            .await?;
        self.prune_list_response_buckets(at - Duration::days(2))
            .await?;

        let retention_days = policy.raw_days;
        let cutoff = at - Duration::days(retention_days);
        let mut closed = Vec::new();
        let mut expired = Vec::new();
        for partition in &partitions {
            if partition.end <= cutoff {
                expired.push(partition.clone());
            } else if partition.end + Duration::minutes(10) <= at {
                closed.push(partition.clone());
            }
        }

        let mut rollup_failure: Option<DbError> = None;
        if let Err(err) = self
            .run_rollups(at, from, until, retention_days, &expired, &closed)
            .await
        {
            tracing::error!(
                error = %err,
                "Check run rollup computation failed before retention."
            );
            rollup_failure = Some(err);
        }

        let mut skipped = Vec::new();
        let mut dropped = Vec::new();
        for partition in &expired {
            let missing = self
                .unfinalised_buckets(partition.start, partition.end)
                .await?;
            if missing > 0 {
                skipped.push(SkippedPartition {
                    partition: partition.name.clone(),
                    missing_buckets: missing,
                    command: format!(
                        "docker compose exec app php artisan heptapod:maintain-check-data --recompute-range={},{}",
                        format_iso8601_utc(partition.start),
                        format_iso8601_utc(partition.end),
                    ),
                });
                continue;
            }

            let affected_sql = format!(
                "SELECT DISTINCT check_id FROM {} ORDER BY check_id",
                partition.qualified_name
            );
            let affected_checks: Vec<i64> =
                sqlx::query_scalar(AssertSqlSafe(affected_sql.as_str()))
                    .fetch_all(&self.pool)
                    .await?;

            match self
                .drop_partition_and_repair(partition, &affected_checks)
                .await?
            {
                Some(()) => dropped.push(partition.name.clone()),
                None => partition_lock_missed = true,
            }
        }

        let retained_earliest = partitions
            .iter()
            .filter(|p| !dropped.contains(&p.name))
            .map(|p| p.start)
            .min();
        let addon_bound = match retained_earliest {
            Some(earliest) => utc_start_of_day(cutoff).min(earliest),
            None => utc_start_of_day(cutoff),
        };
        self.prune_addon_history(addon_bound).await?;

        let hourly_retention = self.prune_hourly_rollups(at, policy).await?;
        tracing::info!(
            deleted = hourly_retention.deleted,
            uncovered = hourly_retention.uncovered,
            "Hourly rollup retention completed."
        );

        if let Some(err) = rollup_failure {
            return Err(err);
        }
        if partition_lock_missed {
            return Err(DbError::Invariant(format!(
                "Partition maintenance waited longer than {PARTITION_LOCK_TIMEOUT} for its lock on check_runs (a long query or a backup holds it); the next run retries."
            )));
        }

        Ok(MaintenanceReport {
            at: format_iso8601_utc(at),
            created_partitions: created,
            dropped_partitions: dropped,
            skipped,
            hourly_retention,
            duration_seconds: 0.0,
        })
    }

    async fn run_rollups(
        &self,
        at: DateTime<Utc>,
        from: Option<DateTime<Utc>>,
        until: Option<DateTime<Utc>>,
        retention_days: i64,
        expired: &[PartitionInfo],
        closed: &[PartitionInfo],
    ) -> Result<(), DbError> {
        let hour_mod = at.timestamp().div_euclid(3600).rem_euclid(retention_days);
        let rotation: Vec<&PartitionInfo> = closed
            .iter()
            .filter(|p| {
                p.end
                    .timestamp()
                    .div_euclid(86400)
                    .rem_euclid(retention_days)
                    == hour_mod
            })
            .collect();

        for partition in expired.iter().chain(rotation) {
            if self
                .unfinalised_buckets(partition.start, partition.end)
                .await?
                > 0
            {
                self.rollup(RollupPeriod::Hourly, at, partition.start, partition.end)
                    .await?;
                self.rollup(RollupPeriod::Daily, at, partition.start, partition.end)
                    .await?;
            }
        }

        for period in [RollupPeriod::Hourly, RollupPeriod::Daily] {
            let window_start = from.unwrap_or_else(|| match period {
                RollupPeriod::Hourly => at - Duration::hours(3),
                RollupPeriod::Daily => at - Duration::days(1),
            });
            let window_end = until.unwrap_or_else(|| at + Duration::microseconds(1));
            let start = period.floor(window_start);
            let mut end = period.floor(window_end);
            if end < window_end {
                end = period.add_one(end);
            }
            self.rollup(period, at, start, end).await?;
        }
        Ok(())
    }

    async fn partitions(&self) -> Result<Vec<PartitionInfo>, DbError> {
        let rows: Vec<(String, String, String)> = sqlx::query_as(
            r#"
            SELECT child.relname AS name,
                   pg_get_expr(child.relpartbound, child.oid) AS bounds,
                   quote_ident(namespace.nspname) || '.' || quote_ident(child.relname) AS qualified_name
            FROM pg_inherits
            JOIN pg_class child ON child.oid = inhrelid
            JOIN pg_namespace namespace ON namespace.oid = child.relnamespace
            WHERE inhparent = 'check_runs'::regclass
            "#,
        )
        .fetch_all(&self.pool)
        .await?;

        let mut result = Vec::with_capacity(rows.len());
        for (name, bounds, qualified_name) in rows {
            let (start, end) = parse_partition_bounds(&name, &bounds)?;
            let expected_name =
                if utc_start_of_day(start) == start && start + Duration::days(1) == end {
                    Some(format!("check_runs_{}", start.format("%Y_%m_%d")))
                } else if is_utc_month_bounds(start, end) {
                    Some(format!("check_runs_{}", start.format("%Y_%m")))
                } else {
                    None
                };
            if expected_name.as_deref() != Some(name.as_str()) {
                return Err(DbError::Invariant(format!(
                    "Unexpected check_runs partition: {name}"
                )));
            }
            result.push(PartitionInfo {
                name,
                qualified_name,
                start,
                end,
            });
        }
        result.sort_by_key(|p| p.start);
        Ok(result)
    }

    async fn exec_with_partition_lock(&self, ddl: &str) -> Result<Option<()>, DbError> {
        let mut tx = self.pool.begin().await?;
        sqlx::query(AssertSqlSafe(format!(
            "SET LOCAL lock_timeout = '{PARTITION_LOCK_TIMEOUT}'"
        )))
        .execute(&mut *tx)
        .await?;
        match sqlx::query(AssertSqlSafe(ddl)).execute(&mut *tx).await {
            Ok(_) => {
                tx.commit().await?;
                Ok(Some(()))
            }
            Err(err) if is_lock_timeout_error(&err) => {
                let _ = tx.rollback().await;
                Ok(None)
            }
            Err(err) => Err(err.into()),
        }
    }

    async fn drop_partition_and_repair(
        &self,
        partition: &PartitionInfo,
        affected_checks: &[i64],
    ) -> Result<Option<()>, DbError> {
        let mut tx = self.pool.begin().await?;
        sqlx::query(AssertSqlSafe(format!(
            "SET LOCAL lock_timeout = '{PARTITION_LOCK_TIMEOUT}'"
        )))
        .execute(&mut *tx)
        .await?;

        let lock_res = sqlx::query("LOCK TABLE check_runs IN ACCESS EXCLUSIVE MODE")
            .execute(&mut *tx)
            .await;
        match lock_res {
            Ok(_) => {}
            Err(err) if is_lock_timeout_error(&err) => {
                let _ = tx.rollback().await;
                return Ok(None);
            }
            Err(err) => return Err(err.into()),
        }

        let drop_sql = format!("DROP TABLE {}", partition.qualified_name);
        sqlx::query(AssertSqlSafe(drop_sql.as_str()))
            .execute(&mut *tx)
            .await?;

        sqlx::query(
            r#"
            UPDATE check_run_attempts
            SET history_result_repeated = NULL
            WHERE check_id = ANY($1::bigint[])
              AND finished_at >= $2
              AND finished_at < $3
              AND history_result_repeated IS NOT NULL
            "#,
        )
        .bind(affected_checks)
        .bind(partition.start)
        .bind(partition.end)
        .execute(&mut *tx)
        .await?;

        sqlx::query(
            r#"
            WITH successors AS MATERIALIZED (
                SELECT observed.check_id, observed.id, observed.ended_at
                FROM unnest($1::bigint[]) AS affected(check_id)
                CROSS JOIN LATERAL (
                    SELECT check_id, id, ended_at FROM check_runs
                    WHERE check_id = affected.check_id AND ended_at >= $2
                    ORDER BY ended_at, id LIMIT 1
                ) observed
            )
            UPDATE check_run_attempts attempts
            SET history_result_repeated = attempt_history_result_repeated(
                attempts.check_id, attempts.check_run_id, attempts.finished_at, attempts.phase
            )
            FROM successors
            WHERE attempts.check_id = successors.check_id
              AND attempts.check_run_id = successors.id
              AND attempts.finished_at = successors.ended_at
              AND attempts.phase IN ('done', 'failed')
            "#,
        )
        .bind(affected_checks)
        .bind(partition.end)
        .execute(&mut *tx)
        .await?;

        tx.commit().await?;
        Ok(Some(()))
    }

    async fn prune_expired_attempts(&self, cutoff: DateTime<Utc>) -> Result<(), DbError> {
        loop {
            let mut deleted = 0u64;
            for attempt in 0..3 {
                let res: Result<u64, sqlx::Error> = async {
                    let mut tx = self.pool.begin().await?;
                    let ids: Vec<i64> = sqlx::query_scalar(
                        r#"
                        SELECT id FROM check_run_attempts
                        WHERE requested_at < $1
                        ORDER BY id
                        LIMIT $2
                        FOR UPDATE
                        "#,
                    )
                    .bind(cutoff)
                    .bind(ATTEMPT_DELETE_BATCH)
                    .fetch_all(&mut *tx)
                    .await?;

                    let count = if ids.is_empty() {
                        0
                    } else {
                        sqlx::query("DELETE FROM check_run_attempts WHERE id = ANY($1::bigint[])")
                            .bind(&ids)
                            .execute(&mut *tx)
                            .await?
                            .rows_affected()
                    };
                    tx.commit().await?;
                    Ok(count)
                }
                .await;

                match res {
                    Ok(n) => {
                        deleted = n;
                        break;
                    }
                    Err(err) if attempt < 2 && is_retryable_tx_error(&err) => continue,
                    Err(err) => return Err(err.into()),
                }
            }
            if deleted < ATTEMPT_DELETE_BATCH as u64 {
                break;
            }
        }
        Ok(())
    }

    async fn prune_list_response_buckets(&self, cutoff: DateTime<Utc>) -> Result<(), DbError> {
        loop {
            let deleted = sqlx::query(
                r#"
                DELETE FROM list_response_buckets
                WHERE (check_id, bucket_start) IN (
                    SELECT check_id, bucket_start FROM list_response_buckets
                    WHERE bucket_start < $1
                    ORDER BY bucket_start
                    LIMIT $2
                )
                "#,
            )
            .bind(cutoff)
            .bind(RESPONSE_BUCKET_DELETE_BATCH)
            .execute(&self.pool)
            .await?
            .rows_affected();

            if deleted < RESPONSE_BUCKET_DELETE_BATCH as u64 {
                break;
            }
        }
        Ok(())
    }

    async fn unfinalised_buckets(
        &self,
        start: DateTime<Utc>,
        end: DateTime<Utc>,
    ) -> Result<i64, DbError> {
        let missing: i64 = sqlx::query_scalar(
            r#"
            WITH observations AS MATERIALIZED (
                SELECT check_id, ended_at FROM check_runs
                WHERE ended_at >= $1::timestamptz AND ended_at < $2::timestamptz
            ),
            hours AS (SELECT DISTINCT check_id, date_trunc('hour', ended_at, 'UTC') AS bucket FROM observations),
            days AS (SELECT DISTINCT check_id, date_trunc('day', ended_at, 'UTC') AS bucket FROM observations)
            SELECT (
                SELECT count(*) FROM hours LEFT JOIN check_run_rollups_hourly rollup
                    ON rollup.check_id = hours.check_id AND rollup.bucket_start = bucket
                WHERE computed_at IS NULL
                   OR computed_at < bucket + interval '1 hour 10 minutes'
                   OR computed_at < $2::timestamptz + interval '10 minutes'
            ) + (
                SELECT count(*) FROM days LEFT JOIN check_run_rollups_daily rollup
                    ON rollup.check_id = days.check_id AND rollup.bucket_start = bucket
                WHERE computed_at IS NULL
                   OR computed_at < bucket + interval '1 day 10 minutes'
                   OR computed_at < $2::timestamptz + interval '10 minutes'
            ) AS missing_buckets
            "#,
        )
        .bind(start)
        .bind(end)
        .fetch_one(&self.pool)
        .await?;
        Ok(missing)
    }

    async fn rollup(
        &self,
        period: RollupPeriod,
        at: DateTime<Utc>,
        from: DateTime<Utc>,
        until: DateTime<Utc>,
    ) -> Result<(), DbError> {
        let mut bucket = period.floor(from);
        while bucket < until {
            let slice_start = bucket.max(from);
            let slice_end = period.add_one(bucket).min(until);

            let checks: Vec<(i64, i64)> = sqlx::query_as(
                r#"
                SELECT check_id, count(*) AS runs
                FROM check_runs
                WHERE ended_at >= $1::timestamptz AND ended_at < $2::timestamptz
                GROUP BY check_id
                ORDER BY check_id
                "#,
            )
            .bind(slice_start)
            .bind(slice_end)
            .fetch_all(&self.pool)
            .await?;

            let mut chunk: Vec<i64> = Vec::new();
            let mut chunk_runs: i64 = 0;
            for (check_id, runs) in checks {
                if !chunk.is_empty() && chunk_runs + runs > RUNS_PER_ROLLUP_STATEMENT {
                    self.rollup_checks(period, at, slice_start, slice_end, &chunk)
                        .await?;
                    chunk.clear();
                    chunk_runs = 0;
                }
                chunk.push(check_id);
                chunk_runs += runs;
            }
            if !chunk.is_empty() {
                self.rollup_checks(period, at, slice_start, slice_end, &chunk)
                    .await?;
            }

            bucket = period.add_one(bucket);
        }
        Ok(())
    }

    async fn rollup_checks(
        &self,
        period: RollupPeriod,
        at: DateTime<Utc>,
        from: DateTime<Utc>,
        until: DateTime<Utc>,
        check_ids: &[i64],
    ) -> Result<(), DbError> {
        let mut tx = self.pool.begin().await?;
        sqlx::query("SET LOCAL jit = off").execute(&mut *tx).await?;

        let unit = period.unit();
        let table = period.table();
        let sql = format!(
            r#"
            WITH RECURSIVE samples AS MATERIALIZED (
                SELECT id, ended_at, check_id, result, metrics, date_trunc('{unit}', ended_at, 'UTC') AS bucket
                FROM check_runs
                WHERE check_id = ANY($1::bigint[]) AND ended_at >= $2::timestamptz AND ended_at < $3::timestamptz
            ), counts AS (
                SELECT check_id, bucket,
                       count(*) FILTER (WHERE result = 'succeeded') AS succeeded_count,
                       count(*) FILTER (WHERE result = 'warning') AS warning_count,
                       count(*) FILTER (WHERE result = 'failed') AS failed_count,
                       count(*) FILTER (WHERE result = 'errored-or-timed-out') AS errored_count
                FROM samples GROUP BY check_id, bucket
            ), leaves AS (
                SELECT check_id, bucket, ARRAY[]::text[] AS path, metrics AS value FROM samples WHERE metrics IS NOT NULL
                UNION ALL
                SELECT leaves.check_id, leaves.bucket, leaves.path || item.key, item.value
                FROM leaves CROSS JOIN LATERAL jsonb_each(
                    CASE WHEN jsonb_typeof(leaves.value) = 'object' THEN leaves.value ELSE '{{}}'::jsonb END
                ) AS item
            ), metrics AS (
                SELECT check_id, bucket, array_to_string(path, '.') AS name,
                       sum(value::text::double precision) AS sum, count(*) AS count,
                       percentile_cont(0.95) WITHIN GROUP (ORDER BY value::text::double precision) AS p95
                FROM leaves WHERE jsonb_typeof(value) = 'number' GROUP BY check_id, bucket, path
            ), metric_objects AS (
                SELECT check_id, bucket, jsonb_object_agg(name, sum) AS sums,
                       jsonb_object_agg(name, count) AS counts, jsonb_object_agg(name, p95) AS p95
                FROM metrics GROUP BY check_id, bucket
            )
            INSERT INTO {table}
                (check_id, bucket_start, succeeded_count, warning_count, failed_count, errored_count,
                 metric_sums, metric_counts, metric_p95, computed_at)
            SELECT counts.check_id, bucket, succeeded_count, warning_count, failed_count, errored_count,
                   coalesce(sums, '{{}}'::jsonb), coalesce(metric_objects.counts, '{{}}'::jsonb), coalesce(p95, '{{}}'::jsonb), $4::timestamptz
            FROM counts LEFT JOIN metric_objects USING (check_id, bucket)
            ON CONFLICT (check_id, bucket_start) DO UPDATE SET
                succeeded_count = EXCLUDED.succeeded_count, warning_count = EXCLUDED.warning_count,
                failed_count = EXCLUDED.failed_count, errored_count = EXCLUDED.errored_count,
                metric_sums = EXCLUDED.metric_sums, metric_counts = EXCLUDED.metric_counts,
                metric_p95 = EXCLUDED.metric_p95, computed_at = EXCLUDED.computed_at
            "#
        );

        sqlx::query(AssertSqlSafe(sql.as_str()))
            .bind(check_ids)
            .bind(from)
            .bind(until)
            .bind(at)
            .execute(&mut *tx)
            .await?;

        tx.commit().await?;
        Ok(())
    }

    async fn prune_addon_history(&self, before: DateTime<Utc>) -> Result<(), DbError> {
        for spec in ADDON_PRUNE_SPECS {
            let exists_sql = format!(
                "SELECT EXISTS(SELECT 1 FROM {} WHERE {} < $1)",
                spec.table, spec.ended_column
            );
            let has_old: bool = sqlx::query_scalar(AssertSqlSafe(exists_sql.as_str()))
                .bind(before)
                .fetch_one(&self.pool)
                .await?;
            if !has_old {
                continue;
            }

            let mut baselines: Vec<i64> = Vec::new();
            if let Some(baseline_per) = spec.baseline_per {
                for filter in spec.baseline_filters {
                    let sql = format!(
                        "SELECT DISTINCT ON ({baseline_per}) {id_col} FROM {table} WHERE run_ended_at IS NOT NULL {filter} ORDER BY {baseline_per}, run_ended_at DESC, run_id DESC",
                        id_col = spec.id_column,
                        table = spec.table,
                    );
                    let ids: Vec<i64> = sqlx::query_scalar(AssertSqlSafe(sql.as_str()))
                        .fetch_all(&self.pool)
                        .await?;
                    baselines.extend(ids);
                }
            }

            let exists_eligible_sql = format!(
                "SELECT EXISTS(SELECT 1 FROM {table} WHERE {ended} < $1 AND {id_col} <> ALL($2::bigint[]))",
                table = spec.table,
                ended = spec.ended_column,
                id_col = spec.id_column,
            );
            let delete_batch_sql = format!(
                "DELETE FROM {table} WHERE {ended} < $1 AND {id_col} <> ALL($2::bigint[]) AND {id_col} IN (SELECT {id_col} FROM {table} WHERE {ended} < $1 AND {id_col} <> ALL($2::bigint[]) ORDER BY {ended} LIMIT $3)",
                table = spec.table,
                ended = spec.ended_column,
                id_col = spec.id_column,
            );

            loop {
                let remaining: bool =
                    sqlx::query_scalar(AssertSqlSafe(exists_eligible_sql.as_str()))
                        .bind(before)
                        .bind(&baselines)
                        .fetch_one(&self.pool)
                        .await?;
                if !remaining {
                    break;
                }
                sqlx::query(AssertSqlSafe(delete_batch_sql.as_str()))
                    .bind(before)
                    .bind(&baselines)
                    .bind(ADDON_DELETE_BATCH)
                    .execute(&self.pool)
                    .await?;
            }
        }
        Ok(())
    }

    async fn prune_hourly_rollups(
        &self,
        at: DateTime<Utc>,
        policy: RetentionPolicy,
    ) -> Result<HourlyRetentionSummary, DbError> {
        let cutoff = at - Duration::days(policy.hourly_days);
        if !policy.hourly_deletion_enabled {
            let summary = self.summarize_expired_hourly(cutoff, None, None).await?;
            return Ok(HourlyRetentionSummary {
                deleted: 0,
                uncovered: summary.uncovered,
            });
        }

        let mut deleted: usize = 0;
        let mut uncovered: usize = 0;
        let mut after_bucket_start: Option<DateTime<Utc>> = None;
        let mut after_id: Option<i64> = None;
        let mut has_more = false;

        while deleted < PER_TABLE_CAP {
            let rows = self
                .read_hourly_window(cutoff, after_bucket_start, after_id)
                .await?;
            if rows.is_empty() {
                has_more = false;
                break;
            }

            let mut covered_ids = Vec::new();
            for &(id, _, covered) in &rows {
                if covered {
                    covered_ids.push(id);
                } else {
                    uncovered += 1;
                }
            }

            if let Some(&(last_id, last_bucket, _)) = rows.last() {
                after_bucket_start = Some(last_bucket);
                after_id = Some(last_id);
            }
            has_more = rows.len() == HOURLY_WINDOW_SIZE as usize;

            if !covered_ids.is_empty() {
                let limit = PER_TABLE_CAP.saturating_sub(deleted);
                let to_delete = &covered_ids[..covered_ids.len().min(limit)];
                let mut tx = self.pool.begin().await?;
                let n = sqlx::query(
                    "DELETE FROM check_run_rollups_hourly WHERE id = ANY($1::bigint[])",
                )
                .bind(to_delete)
                .execute(&mut *tx)
                .await?
                .rows_affected();
                tx.commit().await?;
                deleted += n as usize;
            }

            if !has_more {
                break;
            }
        }

        if has_more {
            let tail = self
                .summarize_expired_hourly(cutoff, after_bucket_start, after_id)
                .await?;
            uncovered += tail.uncovered;
        }

        Ok(HourlyRetentionSummary { deleted, uncovered })
    }

    async fn read_hourly_window(
        &self,
        cutoff: DateTime<Utc>,
        after_bucket_start: Option<DateTime<Utc>>,
        after_id: Option<i64>,
    ) -> Result<Vec<(i64, DateTime<Utc>, bool)>, DbError> {
        let rows = if let (Some(after_bucket), Some(after_id)) = (after_bucket_start, after_id) {
            sqlx::query_as(
                r#"
                WITH window_rows AS MATERIALIZED (
                    SELECT id, check_id, bucket_start, date_trunc('day', bucket_start, 'UTC') AS day_start
                    FROM check_run_rollups_hourly
                    WHERE bucket_start >= $1::timestamptz AND bucket_start < $2::timestamptz
                      AND (bucket_start > $1::timestamptz OR id > $3)
                    ORDER BY bucket_start, id
                    LIMIT $4
                ),
                days AS MATERIALIZED (
                    SELECT DISTINCT check_id, day_start FROM window_rows
                ),
                covered_days AS MATERIALIZED (
                    SELECT d.check_id, d.day_start
                    FROM days d
                    JOIN LATERAL (
                        SELECT 1 FROM check_run_rollups_daily daily
                        WHERE daily.check_id = d.check_id
                          AND daily.bucket_start = d.day_start
                          AND daily.computed_at >= daily.bucket_start + interval '1 day 10 minutes'
                        LIMIT 1
                    ) cov ON true
                )
                SELECT w.id, w.bucket_start, (c.check_id IS NOT NULL) AS covered
                FROM window_rows w
                LEFT JOIN covered_days c ON c.check_id = w.check_id AND c.day_start = w.day_start
                ORDER BY w.bucket_start, w.id
                "#,
            )
            .bind(after_bucket)
            .bind(cutoff)
            .bind(after_id)
            .bind(HOURLY_WINDOW_SIZE)
            .fetch_all(&self.pool)
            .await?
        } else {
            sqlx::query_as(
                r#"
                WITH window_rows AS MATERIALIZED (
                    SELECT id, check_id, bucket_start, date_trunc('day', bucket_start, 'UTC') AS day_start
                    FROM check_run_rollups_hourly
                    WHERE bucket_start < $1::timestamptz
                    ORDER BY bucket_start, id
                    LIMIT $2
                ),
                days AS MATERIALIZED (
                    SELECT DISTINCT check_id, day_start FROM window_rows
                ),
                covered_days AS MATERIALIZED (
                    SELECT d.check_id, d.day_start
                    FROM days d
                    JOIN LATERAL (
                        SELECT 1 FROM check_run_rollups_daily daily
                        WHERE daily.check_id = d.check_id
                          AND daily.bucket_start = d.day_start
                          AND daily.computed_at >= daily.bucket_start + interval '1 day 10 minutes'
                        LIMIT 1
                    ) cov ON true
                )
                SELECT w.id, w.bucket_start, (c.check_id IS NOT NULL) AS covered
                FROM window_rows w
                LEFT JOIN covered_days c ON c.check_id = w.check_id AND c.day_start = w.day_start
                ORDER BY w.bucket_start, w.id
                "#,
            )
            .bind(cutoff)
            .bind(HOURLY_WINDOW_SIZE)
            .fetch_all(&self.pool)
            .await?
        };
        Ok(rows)
    }

    async fn summarize_expired_hourly(
        &self,
        cutoff: DateTime<Utc>,
        mut after_bucket_start: Option<DateTime<Utc>>,
        mut after_id: Option<i64>,
    ) -> Result<ExpiredHourlySummary, DbError> {
        let mut eligible = 0usize;
        let mut uncovered = 0usize;
        loop {
            let (scanned, win_eligible, win_uncovered, last_bucket, last_id): (
                i32,
                i32,
                i32,
                Option<DateTime<Utc>>,
                Option<i64>,
            ) = if let (Some(after_bucket), Some(after_id_val)) = (after_bucket_start, after_id) {
                sqlx::query_as(
                    r#"
                    WITH window_rows AS MATERIALIZED (
                        SELECT id, check_id, bucket_start, date_trunc('day', bucket_start, 'UTC') AS day_start
                        FROM check_run_rollups_hourly
                        WHERE bucket_start >= $1::timestamptz AND bucket_start < $2::timestamptz
                          AND (bucket_start > $1::timestamptz OR id > $3)
                        ORDER BY bucket_start, id
                        LIMIT $4
                    ),
                    days AS MATERIALIZED (
                        SELECT DISTINCT check_id, day_start FROM window_rows
                    ),
                    covered_days AS MATERIALIZED (
                        SELECT d.check_id, d.day_start
                        FROM days d
                        JOIN LATERAL (
                            SELECT 1 FROM check_run_rollups_daily daily
                            WHERE daily.check_id = d.check_id
                              AND daily.bucket_start = d.day_start
                              AND daily.computed_at >= daily.bucket_start + interval '1 day 10 minutes'
                            LIMIT 1
                        ) cov ON true
                    ),
                    last_row AS MATERIALIZED (
                        SELECT bucket_start, id FROM window_rows ORDER BY bucket_start DESC, id DESC LIMIT 1
                    )
                    SELECT
                        count(*)::int AS scanned,
                        count(*) FILTER (WHERE c.check_id IS NOT NULL)::int AS eligible,
                        count(*) FILTER (WHERE c.check_id IS NULL)::int AS uncovered,
                        (SELECT bucket_start FROM last_row) AS last_bucket_start,
                        (SELECT id FROM last_row) AS last_id
                    FROM window_rows w
                    LEFT JOIN covered_days c ON c.check_id = w.check_id AND c.day_start = w.day_start
                    "#,
                )
                .bind(after_bucket)
                .bind(cutoff)
                .bind(after_id_val)
                .bind(HOURLY_WINDOW_SIZE)
                .fetch_one(&self.pool)
                .await?
            } else {
                sqlx::query_as(
                    r#"
                    WITH window_rows AS MATERIALIZED (
                        SELECT id, check_id, bucket_start, date_trunc('day', bucket_start, 'UTC') AS day_start
                        FROM check_run_rollups_hourly
                        WHERE bucket_start < $1::timestamptz
                        ORDER BY bucket_start, id
                        LIMIT $2
                    ),
                    days AS MATERIALIZED (
                        SELECT DISTINCT check_id, day_start FROM window_rows
                    ),
                    covered_days AS MATERIALIZED (
                        SELECT d.check_id, d.day_start
                        FROM days d
                        JOIN LATERAL (
                            SELECT 1 FROM check_run_rollups_daily daily
                            WHERE daily.check_id = d.check_id
                              AND daily.bucket_start = d.day_start
                              AND daily.computed_at >= daily.bucket_start + interval '1 day 10 minutes'
                            LIMIT 1
                        ) cov ON true
                    ),
                    last_row AS MATERIALIZED (
                        SELECT bucket_start, id FROM window_rows ORDER BY bucket_start DESC, id DESC LIMIT 1
                    )
                    SELECT
                        count(*)::int AS scanned,
                        count(*) FILTER (WHERE c.check_id IS NOT NULL)::int AS eligible,
                        count(*) FILTER (WHERE c.check_id IS NULL)::int AS uncovered,
                        (SELECT bucket_start FROM last_row) AS last_bucket_start,
                        (SELECT id FROM last_row) AS last_id
                    FROM window_rows w
                    LEFT JOIN covered_days c ON c.check_id = w.check_id AND c.day_start = w.day_start
                    "#,
                )
                .bind(cutoff)
                .bind(HOURLY_WINDOW_SIZE)
                .fetch_one(&self.pool)
                .await?
            };

            eligible += usize::try_from(win_eligible.max(0)).unwrap_or(0);
            uncovered += usize::try_from(win_uncovered.max(0)).unwrap_or(0);
            after_bucket_start = last_bucket;
            after_id = last_id;
            if i64::from(scanned) < HOURLY_WINDOW_SIZE {
                break;
            }
        }
        Ok(ExpiredHourlySummary {
            _eligible: eligible,
            uncovered,
        })
    }
}

struct ExpiredHourlySummary {
    _eligible: usize,
    uncovered: usize,
}

#[derive(Debug, Clone, Copy)]
enum RollupPeriod {
    Hourly,
    Daily,
}

impl RollupPeriod {
    fn unit(self) -> &'static str {
        match self {
            Self::Hourly => "hour",
            Self::Daily => "day",
        }
    }

    fn table(self) -> &'static str {
        match self {
            Self::Hourly => "check_run_rollups_hourly",
            Self::Daily => "check_run_rollups_daily",
        }
    }

    fn floor(self, dt: DateTime<Utc>) -> DateTime<Utc> {
        match self {
            Self::Hourly => utc_start_of_hour(dt),
            Self::Daily => utc_start_of_day(dt),
        }
    }

    fn add_one(self, dt: DateTime<Utc>) -> DateTime<Utc> {
        match self {
            Self::Hourly => dt + Duration::hours(1),
            Self::Daily => dt + Duration::days(1),
        }
    }
}

fn utc_start_of_day(dt: DateTime<Utc>) -> DateTime<Utc> {
    let date = dt.date_naive();
    Utc.from_utc_datetime(&date.and_hms_opt(0, 0, 0).unwrap_or_default())
}

fn utc_start_of_hour(dt: DateTime<Utc>) -> DateTime<Utc> {
    let date = dt.date_naive();
    let time = chrono::NaiveTime::from_hms_opt(dt.hour(), 0, 0).unwrap_or_default();
    Utc.from_utc_datetime(&date.and_time(time))
}

fn is_utc_month_bounds(start: DateTime<Utc>, end: DateTime<Utc>) -> bool {
    if start.day() != 1
        || start.hour() != 0
        || start.minute() != 0
        || start.second() != 0
        || start.nanosecond() != 0
    {
        return false;
    }
    let (next_year, next_month) = if start.month() == 12 {
        (start.year() + 1, 1)
    } else {
        (start.year(), start.month() + 1)
    };
    let Some(next_date) = NaiveDate::from_ymd_opt(next_year, next_month, 1) else {
        return false;
    };
    let Some(next_dt) = next_date.and_hms_opt(0, 0, 0) else {
        return false;
    };
    Utc.from_utc_datetime(&next_dt) == end
}

fn format_iso8601_utc(dt: DateTime<Utc>) -> String {
    dt.format("%Y-%m-%dT%H:%M:%S+00:00").to_string()
}

fn parse_partition_bounds(
    name: &str,
    bounds: &str,
) -> Result<(DateTime<Utc>, DateTime<Utc>), DbError> {
    let rest = bounds
        .strip_prefix("FOR VALUES FROM ('")
        .and_then(|s| s.strip_suffix("')"))
        .ok_or_else(|| DbError::Invariant(format!("Unexpected check_runs partition: {name}")))?;
    let (start_str, end_str) = rest
        .split_once("') TO ('")
        .ok_or_else(|| DbError::Invariant(format!("Unexpected check_runs partition: {name}")))?;
    let start = parse_pg_timestamptz(start_str)
        .ok_or_else(|| DbError::Invariant(format!("Unexpected check_runs partition: {name}")))?;
    let end = parse_pg_timestamptz(end_str)
        .ok_or_else(|| DbError::Invariant(format!("Unexpected check_runs partition: {name}")))?;
    Ok((start, end))
}

fn parse_pg_timestamptz(raw: &str) -> Option<DateTime<Utc>> {
    if let Ok(dt) = DateTime::parse_from_rfc3339(raw) {
        return Some(dt.with_timezone(&Utc));
    }
    let mut normalized = raw.trim().replace(' ', "T");
    let bytes = normalized.as_bytes();
    if bytes.len() >= 3 {
        let sign = bytes[bytes.len() - 3];
        if (sign == b'+' || sign == b'-')
            && bytes[bytes.len() - 2].is_ascii_digit()
            && bytes[bytes.len() - 1].is_ascii_digit()
        {
            normalized.push_str(":00");
        }
    }
    DateTime::parse_from_rfc3339(&normalized)
        .ok()
        .map(|dt| dt.with_timezone(&Utc))
}

fn is_lock_timeout_error(err: &sqlx::Error) -> bool {
    matches!(err, sqlx::Error::Database(db_err) if db_err.code().as_deref() == Some("55P03"))
}

fn is_retryable_tx_error(err: &sqlx::Error) -> bool {
    matches!(
        err,
        sqlx::Error::Database(db_err)
            if matches!(db_err.code().as_deref(), Some("40P01" | "40001"))
    )
}

#[derive(Debug, Default, PartialEq)]
struct StoredMaintenanceOutcome {
    last_success_at: Option<String>,
    last_success_seconds: Option<f64>,
    last_failure_at: Option<String>,
    consecutive_failures: i64,
}

async fn open_redis_cache(
    redis_cfg: &RedisConfig,
) -> Result<redis::aio::MultiplexedConnection, redis::RedisError> {
    let client = redis::Client::open(redis_cfg.cache_connection_info())?;
    tokio::time::timeout(
        StdDuration::from_secs(2),
        client.get_multiplexed_async_connection(),
    )
    .await
    .map_err(|_| redis::RedisError::from((redis::ErrorKind::Io, "redis connect timeout")))?
}

async fn read_outcome(
    conn: &mut redis::aio::MultiplexedConnection,
    key: &str,
) -> Result<StoredMaintenanceOutcome, redis::RedisError> {
    let raw: Option<String> = tokio::time::timeout(StdDuration::from_secs(2), conn.get(key))
        .await
        .map_err(|_| redis::RedisError::from((redis::ErrorKind::Io, "redis get timeout")))??;
    Ok(raw
        .as_deref()
        .and_then(parse_php_outcome)
        .unwrap_or_default())
}

async fn record_outcome_success(
    redis_cfg: &RedisConfig,
    started_at: DateTime<Utc>,
    duration_seconds: f64,
) -> Result<(), redis::RedisError> {
    let mut conn = open_redis_cache(redis_cfg).await?;
    let key = redis_cfg.cache_key(OUTCOME_CACHE_KEY);
    let mut stored = read_outcome(&mut conn, &key).await?;
    stored.last_success_at = Some(format_iso8601_utc(started_at));
    stored.last_success_seconds = Some((duration_seconds * 10.0).round() / 10.0);
    stored.consecutive_failures = 0;
    let payload = serialize_php_outcome(&stored);
    tokio::time::timeout(
        StdDuration::from_secs(2),
        conn.set::<_, _, ()>(&key, payload),
    )
    .await
    .map_err(|_| redis::RedisError::from((redis::ErrorKind::Io, "redis set timeout")))??;
    Ok(())
}

async fn record_outcome_failure(
    redis_cfg: &RedisConfig,
    started_at: DateTime<Utc>,
) -> Result<i64, redis::RedisError> {
    let mut conn = open_redis_cache(redis_cfg).await?;
    let key = redis_cfg.cache_key(OUTCOME_CACHE_KEY);
    let mut stored = read_outcome(&mut conn, &key).await?;
    stored.last_failure_at = Some(format_iso8601_utc(started_at));
    stored.consecutive_failures += 1;
    let failures = stored.consecutive_failures;
    let payload = serialize_php_outcome(&stored);
    tokio::time::timeout(
        StdDuration::from_secs(2),
        conn.set::<_, _, ()>(&key, payload),
    )
    .await
    .map_err(|_| redis::RedisError::from((redis::ErrorKind::Io, "redis set timeout")))??;
    Ok(failures)
}

fn serialize_php_string(s: &str) -> String {
    format!("s:{}:\"{}\";", s.len(), s)
}

fn serialize_php_opt_string(v: &Option<String>) -> String {
    match v {
        Some(s) => serialize_php_string(s),
        None => "N;".to_owned(),
    }
}

fn serialize_php_opt_float(v: Option<f64>) -> String {
    match v {
        Some(f) if f.is_finite() => format!("d:{f};"),
        _ => "N;".to_owned(),
    }
}

/// Serializes the maintenance outcome in Laravel RedisStore's PHP `serialize()` array format
/// so `CheckDataMaintenanceRecord::read()` consumes it directly.
fn serialize_php_outcome(outcome: &StoredMaintenanceOutcome) -> String {
    format!(
        "a:4:{{{k1}{v1}{k2}{v2}{k3}{v3}{k4}i:{v4};}}",
        k1 = serialize_php_string("last_success_at"),
        v1 = serialize_php_opt_string(&outcome.last_success_at),
        k2 = serialize_php_string("last_success_seconds"),
        v2 = serialize_php_opt_float(outcome.last_success_seconds),
        k3 = serialize_php_string("last_failure_at"),
        v3 = serialize_php_opt_string(&outcome.last_failure_at),
        k4 = serialize_php_string("consecutive_failures"),
        v4 = outcome.consecutive_failures,
    )
}

fn parse_php_outcome(raw: &str) -> Option<StoredMaintenanceOutcome> {
    let inner = raw.strip_prefix("a:4:{")?.strip_suffix('}')?;
    let mut cursor = inner;
    let mut out = StoredMaintenanceOutcome::default();
    for _ in 0..4 {
        let (key, rest) = take_php_string(cursor)?;
        cursor = rest;
        match key {
            "last_success_at" => {
                let (val, rest) = take_php_opt_string(cursor)?;
                out.last_success_at = val;
                cursor = rest;
            }
            "last_success_seconds" => {
                let (val, rest) = take_php_opt_float(cursor)?;
                out.last_success_seconds = val;
                cursor = rest;
            }
            "last_failure_at" => {
                let (val, rest) = take_php_opt_string(cursor)?;
                out.last_failure_at = val;
                cursor = rest;
            }
            "consecutive_failures" => {
                let (val, rest) = take_php_int(cursor)?;
                out.consecutive_failures = val;
                cursor = rest;
            }
            _ => return None,
        }
    }
    if cursor.is_empty() { Some(out) } else { None }
}

fn take_php_string(s: &str) -> Option<(&str, &str)> {
    let rest = s.strip_prefix("s:")?;
    let (len_str, rest) = rest.split_once(":\"")?;
    let len: usize = len_str.parse().ok()?;
    let val = rest.get(..len)?;
    let tail = rest.get(len..)?.strip_prefix("\";")?;
    Some((val, tail))
}

fn take_php_opt_string(s: &str) -> Option<(Option<String>, &str)> {
    if let Some(tail) = s.strip_prefix("N;") {
        return Some((None, tail));
    }
    let (val, tail) = take_php_string(s)?;
    Some((Some(val.to_owned()), tail))
}

fn take_php_opt_float(s: &str) -> Option<(Option<f64>, &str)> {
    if let Some(tail) = s.strip_prefix("N;") {
        return Some((None, tail));
    }
    if let Some(rest) = s.strip_prefix("d:") {
        let (num, tail) = rest.split_once(';')?;
        let val: f64 = num.parse().ok()?;
        return Some((Some(val), tail));
    }
    if let Some(rest) = s.strip_prefix("i:") {
        let (num, tail) = rest.split_once(';')?;
        let val: i64 = num.parse().ok()?;
        return Some((Some(val as f64), tail));
    }
    None
}

fn take_php_int(s: &str) -> Option<(i64, &str)> {
    let rest = s.strip_prefix("i:")?;
    let (num, tail) = rest.split_once(';')?;
    let val: i64 = num.parse().ok()?;
    Some((val, tail))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn parses_pg_partition_bounds_daily_and_monthly() {
        let (s, e) = parse_partition_bounds(
            "check_runs_2026_12_05",
            "FOR VALUES FROM ('2026-12-05 00:00:00+00') TO ('2026-12-06 00:00:00+00')",
        )
        .unwrap();
        assert_eq!(format_iso8601_utc(s), "2026-12-05T00:00:00+00:00");
        assert_eq!(format_iso8601_utc(e), "2026-12-06T00:00:00+00:00");
        assert_eq!(s + Duration::days(1), e);

        let (ms, me) = parse_partition_bounds(
            "check_runs_2026_11",
            "FOR VALUES FROM ('2026-11-01 00:00:00+00') TO ('2026-12-01 00:00:00+00')",
        )
        .unwrap();
        assert!(is_utc_month_bounds(ms, me));
        assert!(!is_utc_month_bounds(s, e));
    }

    #[test]
    fn php_outcome_roundtrips_exactly() {
        let outcome = StoredMaintenanceOutcome {
            last_success_at: Some("2026-12-05T13:00:00+00:00".to_owned()),
            last_success_seconds: Some(1.4),
            last_failure_at: None,
            consecutive_failures: 0,
        };
        let encoded = serialize_php_outcome(&outcome);
        assert_eq!(
            encoded,
            r#"a:4:{s:15:"last_success_at";s:25:"2026-12-05T13:00:00+00:00";s:20:"last_success_seconds";d:1.4;s:15:"last_failure_at";N;s:20:"consecutive_failures";i:0;}"#
        );
        assert_eq!(parse_php_outcome(&encoded), Some(outcome));
    }

    #[test]
    fn validates_retention_policy_bounds() {
        let valid = RetentionPolicy {
            raw_days: 30,
            attempt_days: 7,
            hourly_days: 92,
            daily_days: 730,
            history_days: 365,
            failed_job_days: 7,
            hourly_deletion_enabled: false,
        };
        assert!(valid.validate().is_ok());

        let mut bad = valid;
        bad.hourly_days = 90;
        assert!(bad.validate().is_err());
    }
}
