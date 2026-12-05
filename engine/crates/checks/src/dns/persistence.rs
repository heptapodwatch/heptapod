use chrono::{DateTime, Utc};
use heptapod_core::{CheckContext, RunReference};
use heptapod_db::{BoxFuture, DbError, PersistenceFinalizer};
use serde_json::{Map, Value, json};
use sqlx::{PgPool, Postgres, Transaction};
use uuid::Uuid;

use crate::dns::model::{
    DnsSnapshot, DnsTypeChange, MAX_NAMESERVERS_PER_TARGET, MAX_TOTAL_RECORDS, comparison_identity,
    format_diff_summary,
};

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct DnsBaseline {
    pub run_id: i64,
    pub snapshot: DnsSnapshot,
    pub expected: Vec<String>,
}

#[derive(Debug, Default, Clone, PartialEq, Eq)]
pub struct DnsBaselineState {
    pub generation: i64,
    pub warning_episode_run_id: Option<i64>,
    pub baseline: Option<DnsBaseline>,
}

#[derive(Debug, Clone)]
pub struct StagedDnsObservation {
    pub snapshot: DnsSnapshot,
    pub expected: Vec<String>,
    pub baseline_generation: i64,
    pub auto_accept_changes: bool,
}

impl StagedDnsObservation {
    pub fn validate(&self) -> Result<(), DbError> {
        if self.snapshot.dns_records.len() > MAX_TOTAL_RECORDS {
            return Err(DbError::Invariant(format!(
                "DNS observation exceeds {MAX_TOTAL_RECORDS} records."
            )));
        }
        if self.snapshot.normalized_records.len() > 154 {
            return Err(DbError::Invariant(
                "DNS normalized_records exceeds 154 groups.".to_owned(),
            ));
        }
        if self.snapshot.issues.len() > 200 {
            return Err(DbError::Invariant(
                "DNS issues exceeds 200 entries.".to_owned(),
            ));
        }
        if self.snapshot.authoritative_nameservers.len() > MAX_NAMESERVERS_PER_TARGET * 22 {
            return Err(DbError::Invariant(
                "DNS authoritative_nameservers exceeds cap.".to_owned(),
            ));
        }
        if self.baseline_generation < 0 {
            return Err(DbError::Invariant(
                "DNS baseline_generation must be non-negative.".to_owned(),
            ));
        }
        if self.expected.len() > 154 {
            return Err(DbError::Invariant(
                "DNS expected exceeds 154 entries.".to_owned(),
            ));
        }
        for chunk in self.snapshot.dns_records.chunks(1_000) {
            DnsSnapshot::normalize(chunk).map_err(|err| {
                DbError::Invariant(format!("DNS observation failed record validation: {err}"))
            })?;
        }
        Ok(())
    }
}

pub trait DnsStore: Send + Sync {
    fn baseline_state(&self, check_id: i64) -> BoxFuture<'_, Result<DnsBaselineState, DbError>>;

    fn stage<'a>(
        &'a self,
        context: &'a CheckContext,
        observation: StagedDnsObservation,
        created_at: DateTime<Utc>,
    ) -> BoxFuture<'a, Result<(), DbError>>;
}

#[derive(Debug, Clone)]
pub struct PgDnsStore {
    pool: PgPool,
}

impl PgDnsStore {
    pub fn new(pool: PgPool) -> Self {
        Self { pool }
    }
}

impl DnsStore for PgDnsStore {
    fn baseline_state(&self, check_id: i64) -> BoxFuture<'_, Result<DnsBaselineState, DbError>> {
        Box::pin(async move {
            let mut tx = self.pool.begin().await?;
            let state = load_baseline_state_tx(&mut tx, check_id).await?;
            tx.commit().await?;
            Ok(state)
        })
    }

    fn stage<'a>(
        &'a self,
        context: &'a CheckContext,
        observation: StagedDnsObservation,
        created_at: DateTime<Utc>,
    ) -> BoxFuture<'a, Result<(), DbError>> {
        Box::pin(async move {
            observation.validate()?;
            let snapshot_json = observation.snapshot.to_persisted_snapshot_value();
            let expected_json = Value::Array(
                observation
                    .expected
                    .iter()
                    .cloned()
                    .map(Value::String)
                    .collect(),
            );

            let mut tx = self.pool.begin().await?;

            let existing: Option<(Option<DateTime<Utc>>,)> = sqlx::query_as(
                r#"
                SELECT run_ended_at
                FROM dns_observations
                WHERE run_id = $1 AND claim_token = $2
                FOR UPDATE
                "#,
            )
            .bind(context.run_id)
            .bind(context.claim_token)
            .fetch_optional(&mut *tx)
            .await?;

            if let Some((Some(_),)) = existing {
                return Err(DbError::Invariant(
                    "Cannot stage an accepted DNS observation.".to_owned(),
                ));
            }

            sqlx::query(
                r#"
                INSERT INTO dns_observations (
                    site_id, check_id, run_id, claim_token, run_ended_at,
                    snapshot, expected, baseline_generation, auto_accept_changes, created_at
                )
                VALUES ($1, $2, $3, $4, NULL, $5, $6, $7, $8, $9)
                ON CONFLICT (run_id, claim_token) DO UPDATE
                SET site_id = EXCLUDED.site_id,
                    check_id = EXCLUDED.check_id,
                    snapshot = EXCLUDED.snapshot,
                    expected = EXCLUDED.expected,
                    baseline_generation = EXCLUDED.baseline_generation,
                    auto_accept_changes = EXCLUDED.auto_accept_changes,
                    created_at = EXCLUDED.created_at
                "#,
            )
            .bind(context.site_id)
            .bind(context.check_id)
            .bind(context.run_id)
            .bind(context.claim_token)
            .bind(&snapshot_json)
            .bind(&expected_json)
            .bind(observation.baseline_generation)
            .bind(observation.auto_accept_changes)
            .bind(created_at)
            .execute(&mut *tx)
            .await?;

            tx.commit().await?;
            Ok(())
        })
    }
}

async fn load_baseline_state_tx(
    tx: &mut Transaction<'_, Postgres>,
    check_id: i64,
) -> Result<DnsBaselineState, DbError> {
    sqlx::query(
        r#"
        INSERT INTO dns_baseline_generations (check_id, generation)
        VALUES ($1, 0)
        ON CONFLICT (check_id) DO NOTHING
        "#,
    )
    .bind(check_id)
    .execute(&mut **tx)
    .await?;

    let generation: i64 = sqlx::query_scalar(
        r#"
        SELECT generation
        FROM dns_baseline_generations
        WHERE check_id = $1
        FOR UPDATE
        "#,
    )
    .bind(check_id)
    .fetch_one(&mut **tx)
    .await?;

    let row: Option<(i64, Value, Value, Option<i64>)> = sqlx::query_as(
        r#"
        SELECT run_id, snapshot, expected, warning_episode_run_id
        FROM dns_baselines
        WHERE check_id = $1
        "#,
    )
    .bind(check_id)
    .fetch_optional(&mut **tx)
    .await?;

    let Some((run_id, snapshot_val, expected_val, warning_episode_run_id)) = row else {
        return Ok(DnsBaselineState {
            generation,
            warning_episode_run_id: None,
            baseline: None,
        });
    };

    let snapshot = DnsSnapshot::from_persisted_value(&snapshot_val)
        .map_err(|err| DbError::Invariant(format!("invalid dns_baselines snapshot JSON: {err}")))?;
    let expected: Vec<String> = serde_json::from_value(expected_val)
        .map_err(|err| DbError::Invariant(format!("invalid dns_baselines expected JSON: {err}")))?;

    Ok(DnsBaselineState {
        generation,
        warning_episode_run_id,
        baseline: Some(DnsBaseline {
            run_id,
            snapshot,
            expected,
        }),
    })
}

type StagedObservationRow = (i64, i64, Value, Value, i64, bool, Option<DateTime<Utc>>);

/// Finalizes or discards staged `dns_observations` rows inside `DbResultRecorder`'s transaction.
#[derive(Debug, Default, Clone, Copy)]
pub struct DnsPersistenceFinalizer;

impl PersistenceFinalizer for DnsPersistenceFinalizer {
    fn finalize<'a>(
        &'a self,
        tx: &'a mut Transaction<'_, Postgres>,
        run: RunReference,
        claim_token: Uuid,
    ) -> BoxFuture<'a, Result<(), DbError>> {
        Box::pin(async move {
            let row: Option<StagedObservationRow> = sqlx::query_as(
                r#"
                    SELECT check_id, site_id, snapshot, expected, baseline_generation,
                           auto_accept_changes, run_ended_at
                    FROM dns_observations
                    WHERE run_id = $1 AND claim_token = $2
                    FOR UPDATE
                    "#,
            )
            .bind(run.id)
            .bind(claim_token)
            .fetch_optional(&mut **tx)
            .await?;

            // Resolver failures have no staged DNS observation; acceptance must preserve the baseline.
            let Some((
                check_id,
                site_id,
                snapshot_val,
                expected_val,
                row_generation,
                auto_accept_changes,
                existing_ended_at,
            )) = row
            else {
                return Ok(());
            };

            if let Some(ended) = existing_ended_at {
                if ended != run.ended_at {
                    return Err(DbError::Invariant(
                        "DNS attempt already accepted for a different timestamp.".to_owned(),
                    ));
                }
                return Ok(());
            }

            let state = load_baseline_state_tx(tx, check_id).await?;

            sqlx::query(
                r#"
                UPDATE dns_observations
                SET run_ended_at = $3
                WHERE run_id = $1 AND claim_token = $2
                "#,
            )
            .bind(run.id)
            .bind(claim_token)
            .bind(run.ended_at)
            .execute(&mut **tx)
            .await?;

            // Reset invalidates pre-reset comparison state, not the recorder's evaluation-time outcome.
            if row_generation != state.generation {
                return Ok(());
            }

            let snapshot = DnsSnapshot::from_persisted_value(&snapshot_val).map_err(|err| {
                DbError::Invariant(format!("invalid staged DNS snapshot JSON: {err}"))
            })?;

            let previous_row: Option<(Value,)> = if state.baseline.is_some() {
                sqlx::query_as(
                    r#"
                    SELECT snapshot
                    FROM dns_observations
                    WHERE check_id = $1
                      AND run_id <> $2
                      AND run_ended_at IS NOT NULL
                    ORDER BY run_ended_at DESC, run_id DESC
                    LIMIT 1
                    "#,
                )
                .bind(check_id)
                .bind(run.id)
                .fetch_optional(&mut **tx)
                .await?
            } else {
                None
            };

            let has_previous_observation = previous_row.is_some();
            let previous_snapshot = match previous_row {
                Some((prev_val,)) => {
                    Some(DnsSnapshot::from_persisted_value(&prev_val).map_err(|err| {
                        DbError::Invariant(format!("invalid previous DNS snapshot JSON: {err}"))
                    })?)
                }
                None => state.baseline.as_ref().map(|b| b.snapshot.clone()),
            };

            // History records the actual address deltas, even when proxy rotation is equivalent for alerts.
            let diff: std::collections::BTreeMap<String, DnsTypeChange> = match &previous_snapshot {
                None => std::collections::BTreeMap::new(),
                Some(prev) => snapshot.changes(&prev.normalized_records, false),
            };

            let changed = match &previous_snapshot {
                None => true,
                Some(prev) => {
                    let cur_norm = serde_json::to_value(&snapshot.normalized_records)
                        .unwrap_or_else(|_| json!({}));
                    let prev_norm = serde_json::to_value(&prev.normalized_records)
                        .unwrap_or_else(|_| json!({}));
                    let cur_issues =
                        serde_json::to_value(&snapshot.issues).unwrap_or_else(|_| json!([]));
                    let prev_issues =
                        serde_json::to_value(&prev.issues).unwrap_or_else(|_| json!([]));
                    comparison_identity(&cur_norm) != comparison_identity(&prev_norm)
                        || comparison_identity(&cur_issues) != comparison_identity(&prev_issues)
                        || snapshot.authoritative_nameservers != prev.authoritative_nameservers
                }
            };

            if state.baseline.is_none() || auto_accept_changes {
                sqlx::query(
                    r#"
                    INSERT INTO dns_baselines (
                        check_id, run_id, snapshot, expected,
                        accepted_by, accepted_by_name, accepted_at,
                        accepted_pending_recheck, warning_episode_run_id
                    )
                    VALUES ($1, $2, $3, $4, NULL, NULL, NULL, FALSE, NULL)
                    ON CONFLICT (check_id) DO UPDATE
                    SET run_id = EXCLUDED.run_id,
                        snapshot = EXCLUDED.snapshot,
                        expected = EXCLUDED.expected,
                        accepted_by = NULL,
                        accepted_by_name = NULL,
                        accepted_at = NULL,
                        accepted_pending_recheck = FALSE,
                        warning_episode_run_id = NULL
                    "#,
                )
                .bind(check_id)
                .bind(run.id)
                .bind(&snapshot_val)
                .bind(&expected_val)
                .execute(&mut **tx)
                .await?;
            } else if let Some(ref base) = state.baseline {
                let accepted_changes = snapshot.changes(&base.snapshot.normalized_records, true);
                let marker = state.warning_episode_run_id;
                let next_marker = if !accepted_changes.is_empty() {
                    marker.or(Some(run.id))
                } else if snapshot.issues.is_empty() {
                    None
                } else {
                    marker
                };

                sqlx::query(
                    r#"
                    UPDATE dns_baselines
                    SET accepted_pending_recheck = FALSE,
                        warning_episode_run_id = $2
                    WHERE check_id = $1
                    "#,
                )
                .bind(check_id)
                .bind(next_marker)
                .execute(&mut **tx)
                .await?;
            }

            if changed {
                let initial = state.baseline.is_none() && !has_previous_observation;
                let diff_summary = format_diff_summary(&diff);
                let diff_json = serde_json::to_value(&diff).map_err(|err| {
                    DbError::Invariant(format!("failed to serialize DNS diff: {err}"))
                })?;

                let mut raw_obj = Map::new();
                for (ty, lines) in &snapshot.raw_dns_records {
                    raw_obj.insert(
                        ty.clone(),
                        Value::Array(lines.iter().cloned().map(Value::String).collect()),
                    );
                }
                let raw_json = Value::Object(raw_obj);
                let records_json = Value::Array(
                    snapshot
                        .dns_records
                        .iter()
                        .cloned()
                        .map(Value::Object)
                        .collect(),
                );
                let norm_json = serde_json::to_value(&snapshot.normalized_records)
                    .unwrap_or_else(|_| json!({}));
                let issues_json =
                    serde_json::to_value(&snapshot.issues).unwrap_or_else(|_| json!([]));
                let auth_json = Value::Array(
                    snapshot
                        .authoritative_nameservers
                        .iter()
                        .cloned()
                        .map(Value::String)
                        .collect(),
                );

                sqlx::query(
                    r#"
                    INSERT INTO dns_history_items (
                        check_id, site_id, run_id, run_ended_at, initial,
                        authoritative_nameservers, raw_dns_records, dns_records,
                        normalized_records, issues, diff, diff_summary, created_at
                    )
                    VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, $10, $11, $12, $13)
                    "#,
                )
                .bind(check_id)
                .bind(site_id)
                .bind(run.id)
                .bind(run.ended_at)
                .bind(initial)
                .bind(&auth_json)
                .bind(&raw_json)
                .bind(&records_json)
                .bind(&norm_json)
                .bind(&issues_json)
                .bind(&diff_json)
                .bind(&diff_summary)
                .bind(run.ended_at)
                .execute(&mut **tx)
                .await?;
            }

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
                r#"
                DELETE FROM dns_observations
                WHERE run_id = $1 AND claim_token = $2 AND run_ended_at IS NULL
                "#,
            )
            .bind(run_id)
            .bind(claim_token)
            .execute(&mut **tx)
            .await?;
            Ok(())
        })
    }
}
