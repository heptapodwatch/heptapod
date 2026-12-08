use std::collections::HashSet;

use chrono::{DateTime, Duration, Utc};
use heptapod_core::{CheckContext, CheckResult, RunReference};
use heptapod_db::{BoxFuture, DbError, PersistenceFinalizer};
use serde_json::Value;
use sqlx::{PgPool, Postgres, Row, Transaction};
use uuid::Uuid;

use super::{CronError, CronTaskResult};

pub const CRON_TASK_CHUNK_SIZE: i64 = 1000;
pub const DEFAULT_GRACE_TIME_IN_MINUTES: i32 = 5;
pub const MAX_FAILURE_MESSAGE_CHARS: usize = 10_000;

#[derive(Debug, Clone, PartialEq)]
pub struct CronTaskRow {
    pub id: i64,
    pub check_id: i64,
    pub name: String,
    pub grace_time_in_minutes: Option<i32>,
    pub next_due_at: DateTime<Utc>,
    pub latest_result: CronTaskResult,
    pub aggregate_result: CheckResult,
    pub evaluated_result: Option<CheckResult>,
    pub evaluated_failure_at: Option<DateTime<Utc>>,
    pub ping_revision: i64,
    pub failure_revision: i64,
    pub evaluated_failure_revision: i64,
    pub late_by_seconds: i32,
    pub ping_meta: Option<Value>,
}

impl CronTaskRow {
    pub fn grace_minutes(&self) -> Result<i32, CronError> {
        let minutes = self
            .grace_time_in_minutes
            .unwrap_or(DEFAULT_GRACE_TIME_IN_MINUTES);
        if minutes < 0 {
            return Err(CronError::InvalidTask(
                "Cron grace must be nonnegative.".to_owned(),
            ));
        }
        Ok(minutes)
    }
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct StagedCronRunTask {
    pub cron_check_id: i64,
    pub result: CheckResult,
    pub ping_revision: i64,
    pub failure_revision: i64,
    pub failure_message: Option<String>,
    pub late_by_seconds: i32,
    pub failure_started_at: Option<DateTime<Utc>>,
}

/// Reads the current cron definition revision for `check_id` (0 if no row exists yet).
pub async fn cron_current_revision(pool: &PgPool, check_id: i64) -> Result<i64, DbError> {
    let revision: i64 = sqlx::query_scalar(
        "SELECT COALESCE((SELECT revision FROM cron_definition_revisions WHERE check_id = $1), 0)",
    )
    .bind(check_id)
    .fetch_one(pool)
    .await?;
    Ok(revision)
}

/// Reads the current cron definition revision inside an active transaction.
pub async fn cron_current_revision_tx(
    tx: &mut Transaction<'_, Postgres>,
    check_id: i64,
) -> Result<i64, DbError> {
    let revision: i64 = sqlx::query_scalar(
        "SELECT COALESCE((SELECT revision FROM cron_definition_revisions WHERE check_id = $1), 0)",
    )
    .bind(check_id)
    .fetch_one(&mut **tx)
    .await?;
    Ok(revision)
}

/// Returns whether the next cron execution for `check_id` must be serialized against definition edits.
pub async fn cron_requires_serialization(pool: &PgPool, check_id: i64) -> Result<bool, DbError> {
    let required: bool = sqlx::query_scalar(
        "SELECT EXISTS(SELECT 1 FROM cron_definition_revisions WHERE check_id = $1 AND serialized_retry = true)",
    )
    .bind(check_id)
    .fetch_one(pool)
    .await?;
    Ok(required)
}

/// Locks the parent check row and sets `cron_definition_revisions.serialized_retry`.
pub async fn cron_serialize_next(
    tx: &mut Transaction<'_, Postgres>,
    check_id: i64,
    required: bool,
) -> Result<(), DbError> {
    lock_check_for_revision(tx, check_id).await?;
    sqlx::query(
        r#"
        INSERT INTO cron_definition_revisions (check_id, revision, serialized_retry)
        VALUES ($1, 0, $2)
        ON CONFLICT (check_id) DO UPDATE
        SET serialized_retry = EXCLUDED.serialized_retry
        "#,
    )
    .bind(check_id)
    .bind(required)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

/// Locks the parent check row and increments `cron_definition_revisions.revision`.
pub async fn cron_advance_revision(
    tx: &mut Transaction<'_, Postgres>,
    check_id: i64,
) -> Result<(), DbError> {
    lock_check_for_revision(tx, check_id).await?;
    sqlx::query(
        r#"
        INSERT INTO cron_definition_revisions (check_id, revision)
        VALUES ($1, 1)
        ON CONFLICT (check_id) DO UPDATE
        SET revision = cron_definition_revisions.revision + 1
        "#,
    )
    .bind(check_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub(super) async fn lock_check_for_revision(
    tx: &mut Transaction<'_, Postgres>,
    check_id: i64,
) -> Result<(), DbError> {
    let exists: Option<i64> = sqlx::query_scalar("SELECT id FROM checks WHERE id = $1 FOR UPDATE")
        .bind(check_id)
        .fetch_optional(&mut **tx)
        .await?;
    if exists.is_none() {
        return Err(DbError::Invariant(format!(
            "check {check_id} not found while locking cron definition revision"
        )));
    }
    Ok(())
}

pub trait CronStore: Send + Sync {
    fn current_revision<'a>(&'a self, check_id: i64) -> BoxFuture<'a, Result<i64, CronError>>;

    fn fetch_tasks_chunk<'a>(
        &'a self,
        check_id: i64,
        after_id: i64,
        limit: i64,
    ) -> BoxFuture<'a, Result<Vec<CronTaskRow>, CronError>>;

    fn stage_task_results<'a>(
        &'a self,
        context: &'a CheckContext,
        acceptance_revision: i64,
        rows: &'a [StagedCronRunTask],
    ) -> BoxFuture<'a, Result<(), CronError>>;
}

#[derive(Debug, Clone)]
pub struct PgCronStore {
    pool: PgPool,
}

impl PgCronStore {
    pub fn new(pool: PgPool) -> Self {
        Self { pool }
    }
}

impl CronStore for PgCronStore {
    fn current_revision<'a>(&'a self, check_id: i64) -> BoxFuture<'a, Result<i64, CronError>> {
        Box::pin(async move { Ok(cron_current_revision(&self.pool, check_id).await?) })
    }

    fn fetch_tasks_chunk<'a>(
        &'a self,
        check_id: i64,
        after_id: i64,
        limit: i64,
    ) -> BoxFuture<'a, Result<Vec<CronTaskRow>, CronError>> {
        Box::pin(async move {
            let db_rows = sqlx::query(
                r#"
                SELECT id, check_id, name, grace_time_in_minutes, next_due_at,
                       latest_result, aggregate_result, evaluated_result,
                       evaluated_failure_at, ping_revision, failure_revision,
                       evaluated_failure_revision, late_by_seconds, ping_meta
                FROM cron_checks
                WHERE check_id = $1 AND id > $2
                ORDER BY id ASC
                LIMIT $3
                "#,
            )
            .bind(check_id)
            .bind(after_id)
            .bind(limit)
            .fetch_all(&self.pool)
            .await
            .map_err(DbError::from)?;

            let mut out = Vec::with_capacity(db_rows.len());
            for row in db_rows {
                let latest_str: String = row.try_get("latest_result").map_err(DbError::from)?;
                let latest_result: CronTaskResult = latest_str.parse().map_err(|_| {
                    CronError::Invariant(format!("unknown cron latest_result: {latest_str}"))
                })?;

                let aggregate_str: String =
                    row.try_get("aggregate_result").map_err(DbError::from)?;
                let aggregate_result: CheckResult = aggregate_str.parse().map_err(|_| {
                    CronError::Invariant(format!("unknown cron aggregate_result: {aggregate_str}"))
                })?;

                let evaluated_raw: Option<String> =
                    row.try_get("evaluated_result").map_err(DbError::from)?;
                let evaluated_result = match evaluated_raw {
                    None => None,
                    Some(s) => Some(s.parse::<CheckResult>().map_err(|_| {
                        CronError::Invariant(format!("unknown cron evaluated_result: {s}"))
                    })?),
                };

                out.push(CronTaskRow {
                    id: row.try_get("id").map_err(DbError::from)?,
                    check_id: row.try_get("check_id").map_err(DbError::from)?,
                    name: row.try_get("name").map_err(DbError::from)?,
                    grace_time_in_minutes: row
                        .try_get("grace_time_in_minutes")
                        .map_err(DbError::from)?,
                    next_due_at: row.try_get("next_due_at").map_err(DbError::from)?,
                    latest_result,
                    aggregate_result,
                    evaluated_result,
                    evaluated_failure_at: row
                        .try_get("evaluated_failure_at")
                        .map_err(DbError::from)?,
                    ping_revision: row.try_get("ping_revision").map_err(DbError::from)?,
                    failure_revision: row.try_get("failure_revision").map_err(DbError::from)?,
                    evaluated_failure_revision: row
                        .try_get("evaluated_failure_revision")
                        .map_err(DbError::from)?,
                    late_by_seconds: row.try_get("late_by_seconds").map_err(DbError::from)?,
                    ping_meta: row.try_get("ping_meta").map_err(DbError::from)?,
                });
            }
            Ok(out)
        })
    }

    fn stage_task_results<'a>(
        &'a self,
        context: &'a CheckContext,
        acceptance_revision: i64,
        rows: &'a [StagedCronRunTask],
    ) -> BoxFuture<'a, Result<(), CronError>> {
        Box::pin(async move {
            validate_staged_batch(rows)?;

            let mut tx = self.pool.begin().await.map_err(DbError::from)?;
            lock_check_for_revision(&mut tx, context.check_id).await?;

            let current_rev = cron_current_revision_tx(&mut tx, context.check_id).await?;
            if current_rev != acceptance_revision {
                tx.rollback().await.map_err(DbError::from)?;
                return Err(CronError::StaleEvaluation);
            }

            let ids: Vec<i64> = rows.iter().map(|r| r.cron_check_id).collect();
            let owned_count: i64 = sqlx::query_scalar(
                "SELECT COUNT(*) FROM cron_checks WHERE check_id = $1 AND id = ANY($2)",
            )
            .bind(context.check_id)
            .bind(&ids)
            .fetch_one(&mut *tx)
            .await
            .map_err(DbError::from)?;

            if owned_count != rows.len() as i64 {
                tx.rollback().await.map_err(DbError::from)?;
                return Err(CronError::Invariant(
                    "Cron dataset includes a task outside this check.".to_owned(),
                ));
            }

            let results: Vec<&str> = rows.iter().map(|r| r.result.as_str()).collect();
            let ping_revisions: Vec<i64> = rows.iter().map(|r| r.ping_revision).collect();
            let failure_revisions: Vec<i64> = rows.iter().map(|r| r.failure_revision).collect();
            let failure_messages: Vec<Option<&str>> =
                rows.iter().map(|r| r.failure_message.as_deref()).collect();
            let late_by_seconds: Vec<i32> = rows.iter().map(|r| r.late_by_seconds).collect();
            let failure_started_ats: Vec<Option<DateTime<Utc>>> =
                rows.iter().map(|r| r.failure_started_at).collect();

            sqlx::query(
                r#"
                INSERT INTO cron_run_tasks (
                    run_id, claim_token, check_id, cron_check_id, result,
                    ping_revision, failure_revision, failure_message,
                    late_by_seconds, failure_started_at
                )
                SELECT $1, $2, $3, u.cron_check_id, u.result,
                       u.ping_revision, u.failure_revision, u.failure_message,
                       u.late_by_seconds, u.failure_started_at
                FROM UNNEST(
                    $4::bigint[],
                    $5::text[],
                    $6::bigint[],
                    $7::bigint[],
                    $8::text[],
                    $9::int[],
                    $10::timestamptz[]
                ) AS u(
                    cron_check_id, result, ping_revision, failure_revision,
                    failure_message, late_by_seconds, failure_started_at
                )
                "#,
            )
            .bind(context.run_id)
            .bind(context.claim_token)
            .bind(context.check_id)
            .bind(&ids)
            .bind(&results)
            .bind(&ping_revisions)
            .bind(&failure_revisions)
            .bind(&failure_messages)
            .bind(&late_by_seconds)
            .bind(&failure_started_ats)
            .execute(&mut *tx)
            .await
            .map_err(DbError::from)?;

            tx.commit().await.map_err(DbError::from)?;
            Ok(())
        })
    }
}

/// CronStore backed by an already-locked PostgreSQL transaction so serialized retries
/// hold `checks.id FOR UPDATE` across evaluation, staging, and recording in one transaction.
pub struct TxCronStore<'t> {
    tx: tokio::sync::Mutex<Transaction<'t, Postgres>>,
}

impl<'t> TxCronStore<'t> {
    pub fn new(tx: Transaction<'t, Postgres>) -> Self {
        Self {
            tx: tokio::sync::Mutex::new(tx),
        }
    }

    pub fn into_inner(self) -> Transaction<'t, Postgres> {
        self.tx.into_inner()
    }
}

impl CronStore for TxCronStore<'_> {
    fn current_revision<'a>(&'a self, check_id: i64) -> BoxFuture<'a, Result<i64, CronError>> {
        Box::pin(async move {
            let mut tx = self.tx.lock().await;
            Ok(cron_current_revision_tx(&mut tx, check_id).await?)
        })
    }

    fn fetch_tasks_chunk<'a>(
        &'a self,
        check_id: i64,
        after_id: i64,
        limit: i64,
    ) -> BoxFuture<'a, Result<Vec<CronTaskRow>, CronError>> {
        Box::pin(async move {
            let mut tx = self.tx.lock().await;
            let db_rows = sqlx::query(
                r#"
                SELECT id, check_id, name, grace_time_in_minutes, next_due_at,
                       latest_result, aggregate_result, evaluated_result,
                       evaluated_failure_at, ping_revision, failure_revision,
                       evaluated_failure_revision, late_by_seconds, ping_meta
                FROM cron_checks
                WHERE check_id = $1 AND id > $2
                ORDER BY id ASC
                LIMIT $3
                "#,
            )
            .bind(check_id)
            .bind(after_id)
            .bind(limit)
            .fetch_all(&mut **tx)
            .await
            .map_err(DbError::from)?;

            let mut out = Vec::with_capacity(db_rows.len());
            for row in db_rows {
                let latest_str: String = row.try_get("latest_result").map_err(DbError::from)?;
                let latest_result: CronTaskResult = latest_str.parse().map_err(|_| {
                    CronError::Invariant(format!("unknown cron latest_result: {latest_str}"))
                })?;

                let aggregate_str: String =
                    row.try_get("aggregate_result").map_err(DbError::from)?;
                let aggregate_result: CheckResult = aggregate_str.parse().map_err(|_| {
                    CronError::Invariant(format!("unknown cron aggregate_result: {aggregate_str}"))
                })?;

                let evaluated_raw: Option<String> =
                    row.try_get("evaluated_result").map_err(DbError::from)?;
                let evaluated_result = match evaluated_raw {
                    None => None,
                    Some(s) => Some(s.parse::<CheckResult>().map_err(|_| {
                        CronError::Invariant(format!("unknown cron evaluated_result: {s}"))
                    })?),
                };

                out.push(CronTaskRow {
                    id: row.try_get("id").map_err(DbError::from)?,
                    check_id: row.try_get("check_id").map_err(DbError::from)?,
                    name: row.try_get("name").map_err(DbError::from)?,
                    grace_time_in_minutes: row
                        .try_get("grace_time_in_minutes")
                        .map_err(DbError::from)?,
                    next_due_at: row.try_get("next_due_at").map_err(DbError::from)?,
                    latest_result,
                    aggregate_result,
                    evaluated_result,
                    evaluated_failure_at: row
                        .try_get("evaluated_failure_at")
                        .map_err(DbError::from)?,
                    ping_revision: row.try_get("ping_revision").map_err(DbError::from)?,
                    failure_revision: row.try_get("failure_revision").map_err(DbError::from)?,
                    evaluated_failure_revision: row
                        .try_get("evaluated_failure_revision")
                        .map_err(DbError::from)?,
                    late_by_seconds: row.try_get("late_by_seconds").map_err(DbError::from)?,
                    ping_meta: row.try_get("ping_meta").map_err(DbError::from)?,
                });
            }
            Ok(out)
        })
    }

    fn stage_task_results<'a>(
        &'a self,
        context: &'a CheckContext,
        acceptance_revision: i64,
        rows: &'a [StagedCronRunTask],
    ) -> BoxFuture<'a, Result<(), CronError>> {
        Box::pin(async move {
            validate_staged_batch(rows)?;
            let mut tx = self.tx.lock().await;
            let current_rev = cron_current_revision_tx(&mut tx, context.check_id).await?;
            if current_rev != acceptance_revision {
                return Err(CronError::StaleEvaluation);
            }

            let ids: Vec<i64> = rows.iter().map(|r| r.cron_check_id).collect();
            let owned_count: i64 = sqlx::query_scalar(
                "SELECT COUNT(*) FROM cron_checks WHERE check_id = $1 AND id = ANY($2)",
            )
            .bind(context.check_id)
            .bind(&ids)
            .fetch_one(&mut **tx)
            .await
            .map_err(DbError::from)?;

            if owned_count != rows.len() as i64 {
                return Err(CronError::Invariant(
                    "Cron dataset includes a task outside this check.".to_owned(),
                ));
            }

            let results: Vec<&str> = rows.iter().map(|r| r.result.as_str()).collect();
            let ping_revisions: Vec<i64> = rows.iter().map(|r| r.ping_revision).collect();
            let failure_revisions: Vec<i64> = rows.iter().map(|r| r.failure_revision).collect();
            let failure_messages: Vec<Option<&str>> =
                rows.iter().map(|r| r.failure_message.as_deref()).collect();
            let late_by_seconds: Vec<i32> = rows.iter().map(|r| r.late_by_seconds).collect();
            let failure_started_ats: Vec<Option<DateTime<Utc>>> =
                rows.iter().map(|r| r.failure_started_at).collect();

            sqlx::query(
                r#"
                INSERT INTO cron_run_tasks (
                    run_id, claim_token, check_id, cron_check_id, result,
                    ping_revision, failure_revision, failure_message,
                    late_by_seconds, failure_started_at
                )
                SELECT $1, $2, $3, u.cron_check_id, u.result,
                       u.ping_revision, u.failure_revision, u.failure_message,
                       u.late_by_seconds, u.failure_started_at
                FROM UNNEST(
                    $4::bigint[],
                    $5::text[],
                    $6::bigint[],
                    $7::bigint[],
                    $8::text[],
                    $9::int[],
                    $10::timestamptz[]
                ) AS u(
                    cron_check_id, result, ping_revision, failure_revision,
                    failure_message, late_by_seconds, failure_started_at
                )
                "#,
            )
            .bind(context.run_id)
            .bind(context.claim_token)
            .bind(context.check_id)
            .bind(&ids)
            .bind(&results)
            .bind(&ping_revisions)
            .bind(&failure_revisions)
            .bind(&failure_messages)
            .bind(&late_by_seconds)
            .bind(&failure_started_ats)
            .execute(&mut **tx)
            .await
            .map_err(DbError::from)?;

            Ok(())
        })
    }
}

pub fn validate_staged_batch(rows: &[StagedCronRunTask]) -> Result<(), CronError> {
    if rows.is_empty() || rows.len() > CRON_TASK_CHUNK_SIZE as usize {
        return Err(CronError::Invariant(
            "Cron persistence requires task_results batches of 1..1000 rows.".to_owned(),
        ));
    }
    let mut seen_ids = HashSet::with_capacity(rows.len());
    for row in rows {
        if row.cron_check_id < 1 || !seen_ids.insert(row.cron_check_id) {
            return Err(CronError::Invariant(
                "Cron dataset requires distinct positive cron_check_id values.".to_owned(),
            ));
        }
        if !matches!(
            row.result,
            CheckResult::Succeeded | CheckResult::Warning | CheckResult::Failed
        ) {
            return Err(CronError::Invariant(
                "Cron staged task result must be succeeded, warning, or failed.".to_owned(),
            ));
        }
        if row.ping_revision < 0 || row.failure_revision < 0 || row.late_by_seconds < 0 {
            return Err(CronError::Invariant(
                "Cron staged task revisions and lateness must be nonnegative.".to_owned(),
            ));
        }
        if let Some(ref msg) = row.failure_message
            && msg.chars().count() > MAX_FAILURE_MESSAGE_CHARS
        {
            return Err(CronError::Invariant(
                "Cron failure_message exceeds 10000 characters.".to_owned(),
            ));
        }
    }
    Ok(())
}

#[derive(Debug, Default, Clone, Copy)]
pub struct CronPersistenceFinalizer;

impl PersistenceFinalizer for CronPersistenceFinalizer {
    fn finalize<'a>(
        &'a self,
        tx: &'a mut Transaction<'_, Postgres>,
        run: RunReference,
        claim_token: Uuid,
    ) -> BoxFuture<'a, Result<(), DbError>> {
        Box::pin(async move {
            let staged_rows = sqlx::query(
                r#"
                SELECT cron_check_id, result, ping_revision, failure_revision, failure_started_at
                FROM cron_run_tasks
                WHERE run_id = $1 AND claim_token = $2 AND run_ended_at IS NULL
                ORDER BY cron_check_id ASC
                FOR UPDATE
                "#,
            )
            .bind(run.id)
            .bind(claim_token)
            .fetch_all(&mut **tx)
            .await?;

            for row in staged_rows {
                let cron_check_id: i64 = row.try_get("cron_check_id")?;
                let result: String = row.try_get("result")?;
                let ping_revision: i64 = row.try_get("ping_revision")?;
                let failure_revision: i64 = row.try_get("failure_revision")?;
                let failure_started_at: Option<DateTime<Utc>> =
                    row.try_get("failure_started_at")?;

                // Acceptance advances the evaluation cursor even if a starting ping changed ping_revision.
                sqlx::query(
                    r#"
                    UPDATE cron_checks
                    SET evaluated_result = $2,
                        evaluated_failure_at = $3,
                        evaluated_revision = $4,
                        evaluated_failure_revision = $5,
                        updated_at = $6
                    WHERE id = $1
                    "#,
                )
                .bind(cron_check_id)
                .bind(&result)
                .bind(failure_started_at)
                .bind(ping_revision)
                .bind(failure_revision)
                .bind(run.ended_at)
                .execute(&mut **tx)
                .await?;

                let mut mark_missed = false;
                if result == "failed" {
                    let task_row = sqlx::query(
                        "SELECT latest_result, next_due_at, grace_time_in_minutes FROM cron_checks WHERE id = $1",
                    )
                    .bind(cron_check_id)
                    .fetch_optional(&mut **tx)
                    .await?
                    .ok_or_else(|| {
                        DbError::Invariant(format!(
                            "cron_checks row {cron_check_id} missing during finalize"
                        ))
                    })?;

                    let latest_result: String = task_row.try_get("latest_result")?;
                    let next_due_at: DateTime<Utc> = task_row.try_get("next_due_at")?;
                    let grace_minutes: i32 = task_row
                        .try_get::<Option<i32>, _>("grace_time_in_minutes")?
                        .unwrap_or(DEFAULT_GRACE_TIME_IN_MINUTES);
                    if grace_minutes < 0 {
                        return Err(DbError::Invariant(
                            "Cron grace must be nonnegative.".to_owned(),
                        ));
                    }

                    if latest_result != CronTaskResult::Failed.as_str() {
                        // A reported failure that a later success superseded is consumed without
                        // hiding that success; only a passed deadline is a miss.
                        let deadline = next_due_at + Duration::minutes(i64::from(grace_minutes));
                        let db_now: DateTime<Utc> = sqlx::query_scalar("SELECT clock_timestamp()")
                            .fetch_one(&mut **tx)
                            .await?;
                        if db_now < deadline {
                            continue;
                        }
                        mark_missed = true;
                    }
                }

                // Do not overwrite a newer ping's mutable observation.
                if mark_missed {
                    sqlx::query(
                        r#"
                        UPDATE cron_checks
                        SET aggregate_result = $2,
                            latest_result = $3,
                            updated_at = $5
                        WHERE id = $1 AND ping_revision = $4
                        "#,
                    )
                    .bind(cron_check_id)
                    .bind(&result)
                    .bind(CronTaskResult::Missed.as_str())
                    .bind(ping_revision)
                    .bind(run.ended_at)
                    .execute(&mut **tx)
                    .await?;
                } else {
                    sqlx::query(
                        r#"
                        UPDATE cron_checks
                        SET aggregate_result = $2,
                            updated_at = $4
                        WHERE id = $1 AND ping_revision = $3
                        "#,
                    )
                    .bind(cron_check_id)
                    .bind(&result)
                    .bind(ping_revision)
                    .bind(run.ended_at)
                    .execute(&mut **tx)
                    .await?;
                }
            }

            sqlx::query(
                r#"
                UPDATE cron_run_tasks
                SET run_ended_at = $3
                WHERE run_id = $1 AND claim_token = $2 AND run_ended_at IS NULL
                "#,
            )
            .bind(run.id)
            .bind(claim_token)
            .bind(run.ended_at)
            .execute(&mut **tx)
            .await?;

            Ok(())
        })
    }

    fn discard<'a>(
        &'a self,
        tx: &'a mut Transaction<'_, Postgres>,
        run_id: i64,
        claim_token: Uuid,
    ) -> BoxFuture<'a, Result<(), DbError>> {
        Box::pin(async move {
            sqlx::query(
                "DELETE FROM cron_run_tasks WHERE run_id = $1 AND claim_token = $2 AND run_ended_at IS NULL",
            )
            .bind(run_id)
            .bind(claim_token)
            .execute(&mut **tx)
            .await?;
            Ok(())
        })
    }
}
