use std::collections::{HashMap, HashSet};

use chrono::{DateTime, Utc};
use heptapod_core::{CheckKey, RunResult};
use serde::{Deserialize, Serialize};
use serde_json::Value;
use sqlx::postgres::PgRow;
use sqlx::{FromRow, PgPool, Postgres, QueryBuilder, Row};

use crate::error::DbError;

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct HistoryWindow {
    pub from: DateTime<Utc>,
    pub until: DateTime<Utc>,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct HistoryRun {
    pub id: i64,
    pub result: RunResult,
    pub started_at: Option<DateTime<Utc>>,
    pub ended_at: DateTime<Utc>,
    pub metrics: Option<Value>,
    pub evidence: Value,
    pub summary: String,
    pub summary_params: Value,
}

/// The page facts of one past uptime run.
#[derive(Debug, Clone)]
pub struct PageSample {
    pub result: RunResult,
    pub body_size: Option<u64>,
    pub page: Option<Value>,
}

#[derive(Debug, Clone)]
pub struct DbHistoryReader;

impl DbHistoryReader {
    /// Reads accepted `check_runs` rows with non-null metrics across `[from, until)` plus up to 7
    /// extra windows, ordered ascending by `(ended_at, id)`.
    pub async fn read_runs(
        pool: &PgPool,
        site_id: i64,
        check_type: CheckKey,
        from: DateTime<Utc>,
        until: DateTime<Utc>,
        limit: i64,
        extra_windows: &[HistoryWindow],
    ) -> Result<Vec<HistoryRun>, DbError> {
        if !(1..=10_000).contains(&limit) || from > until || extra_windows.len() > 7 {
            return Err(DbError::InvalidArgument(
                "history requires ordered windows, at most seven additional windows and a limit between 1 and 10000".to_owned(),
            ));
        }
        for window in extra_windows {
            if window.from > window.until {
                return Err(DbError::InvalidArgument(
                    "history requires ordered additional windows".to_owned(),
                ));
            }
        }

        let mut windows = Vec::with_capacity(1 + extra_windows.len());
        windows.push(HistoryWindow { from, until });
        windows.extend_from_slice(extra_windows);

        let check_type_str = check_type.as_str();
        let mut qb: QueryBuilder<Postgres> = QueryBuilder::new(
            "SELECT id, result, started_at, ended_at, metrics, evidence, summary, summary_params, history_window FROM (",
        );

        for (index, window) in windows.iter().enumerate() {
            if index > 0 {
                qb.push(" UNION ALL ");
            }
            qb.push(
                "(SELECT check_runs.id, check_runs.result, check_runs.started_at, check_runs.ended_at, check_runs.metrics, check_runs.evidence, check_runs.summary, check_runs.summary_params, CAST(",
            );
            qb.push_bind(index as i32);
            qb.push(
                " AS integer) AS history_window FROM check_runs INNER JOIN checks ON checks.id = check_runs.check_id WHERE checks.site_id = ",
            );
            qb.push_bind(site_id);
            qb.push(" AND checks.type = ");
            qb.push_bind(check_type_str);
            qb.push(" AND check_runs.check_type = ");
            qb.push_bind(check_type_str);
            qb.push(" AND check_runs.metrics IS NOT NULL AND check_runs.ended_at >= ");
            qb.push_bind(window.from);
            qb.push(" AND check_runs.ended_at < ");
            qb.push_bind(window.until);
            qb.push(" ORDER BY check_runs.ended_at ASC, check_runs.id ASC LIMIT ");
            qb.push_bind(limit);
            qb.push(")");
        }

        qb.push(") AS history_observations ORDER BY ended_at ASC, id ASC");

        let rows: Vec<HistoryRow> = qb.build_query_as().fetch_all(pool).await?;

        let mut counts: HashMap<i32, i64> = HashMap::new();
        let mut seen: HashSet<(i64, DateTime<Utc>)> = HashSet::with_capacity(rows.len());
        let mut runs = Vec::with_capacity(rows.len());

        for row in rows {
            let count = counts.entry(row.history_window).or_insert(0);
            *count += 1;
            if *count == limit {
                return Err(DbError::HistoryOverflow {
                    window: row.history_window,
                    limit,
                });
            }
            if !seen.insert((row.id, row.ended_at)) {
                continue;
            }
            let result: RunResult = row.result.parse().map_err(|e| {
                DbError::Invariant(format!("invalid run result in check_runs: {e}"))
            })?;
            runs.push(HistoryRun {
                id: row.id,
                result,
                started_at: row.started_at,
                ended_at: row.ended_at,
                metrics: row.metrics,
                evidence: row.evidence,
                summary: row.summary,
                summary_params: row.summary_params,
            });
        }

        Ok(runs)
    }

    /// The first run in each of the last `slots` slots before `until`: one probe of the `(check_id, ended_at, id)` index
    /// per slot, however many runs the check has. The filter stays outside the probe, because history from before the
    /// page facts existed would otherwise be scanned in full.
    pub async fn uptime_page_samples(
        pool: &PgPool,
        check_id: i64,
        until: DateTime<Utc>,
        slots: i32,
        slot_seconds: i64,
    ) -> Result<Vec<PageSample>, DbError> {
        let rows: Vec<(String, Option<i64>, Option<Value>)> = sqlx::query_as(
            r#"
            SELECT run.result, (run.metrics ->> 'body_size_in_bytes')::bigint, run.evidence -> 'page'
            FROM generate_series(1, $3::int) AS slot
            CROSS JOIN LATERAL (
                SELECT result, metrics, evidence FROM check_runs
                WHERE check_id = $1
                  AND ended_at >= $2 - slot * make_interval(secs => $4)
                  AND ended_at < $2 - (slot - 1) * make_interval(secs => $4)
                ORDER BY ended_at, id
                LIMIT 1
            ) AS run
            WHERE jsonb_typeof(run.evidence -> 'page') = 'object'
            "#,
        )
        .bind(check_id)
        .bind(until)
        .bind(slots)
        .bind(slot_seconds as f64)
        .fetch_all(pool)
        .await?;

        rows.into_iter()
            .map(|(result, body_size, page)| {
                Ok(PageSample {
                    result: result.parse().map_err(|e| {
                        DbError::Invariant(format!("invalid run result in check_runs: {e}"))
                    })?,
                    body_size: body_size.and_then(|size| u64::try_from(size).ok()),
                    page,
                })
            })
            .collect()
    }

    /// Returns the uptime check's `interval_seconds` for `site_id`, or `None` if no uptime check exists.
    pub async fn uptime_interval_seconds(
        pool: &PgPool,
        site_id: i64,
    ) -> Result<Option<i32>, DbError> {
        let interval: Option<i32> = sqlx::query_scalar(
            "SELECT interval_seconds FROM checks WHERE site_id = $1 AND type = 'uptime' LIMIT 1",
        )
        .bind(site_id)
        .fetch_optional(pool)
        .await?;
        Ok(interval)
    }
}

#[derive(Debug)]
struct HistoryRow {
    id: i64,
    result: String,
    started_at: Option<DateTime<Utc>>,
    ended_at: DateTime<Utc>,
    metrics: Option<Value>,
    evidence: Value,
    summary: String,
    summary_params: Value,
    history_window: i32,
}

impl<'r> FromRow<'r, PgRow> for HistoryRow {
    fn from_row(row: &'r PgRow) -> Result<Self, sqlx::Error> {
        Ok(Self {
            id: row.try_get("id")?,
            result: row.try_get("result")?,
            started_at: row.try_get("started_at")?,
            ended_at: row.try_get("ended_at")?,
            metrics: row.try_get("metrics")?,
            evidence: row.try_get("evidence")?,
            summary: row.try_get("summary")?,
            summary_params: row.try_get("summary_params")?,
            history_window: row.try_get("history_window")?,
        })
    }
}
