use std::collections::BTreeMap;

use chrono::{DateTime, Utc};
use heptapod_core::{CheckContext, RunReference};
use heptapod_db::{BoxFuture, DbError, PersistenceFinalizer};
use serde_json::{Map, Value};
use sqlx::{PgPool, Postgres, Row, Transaction};
use uuid::Uuid;

const BASELINE_CATEGORIES: [&str; 4] = ["performance", "accessibility", "best_practices", "seo"];

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct LighthouseBaseline {
    pub run_id: i64,
    pub scores: BTreeMap<String, i64>,
}

#[derive(Debug, Clone, PartialEq)]
pub struct StagedLighthouseRow {
    pub metrics: Value,
    pub evidence: Value,
}

pub trait LighthouseStore: Send + Sync {
    fn baseline<'a>(
        &'a self,
        check_id: i64,
    ) -> BoxFuture<'a, Result<Option<LighthouseBaseline>, DbError>>;

    fn stage<'a>(
        &'a self,
        context: &'a CheckContext,
        row: StagedLighthouseRow,
        created_at: DateTime<Utc>,
    ) -> BoxFuture<'a, Result<(), DbError>>;
}

#[derive(Debug, Clone)]
pub struct PgLighthouseStore {
    pool: PgPool,
}

impl PgLighthouseStore {
    pub fn new(pool: PgPool) -> Self {
        Self { pool }
    }
}

impl LighthouseStore for PgLighthouseStore {
    fn baseline<'a>(
        &'a self,
        check_id: i64,
    ) -> BoxFuture<'a, Result<Option<LighthouseBaseline>, DbError>> {
        Box::pin(async move {
            let row =
                sqlx::query("SELECT run_id, scores FROM lighthouse_baselines WHERE check_id = $1")
                    .bind(check_id)
                    .fetch_optional(&self.pool)
                    .await?;

            let Some(row) = row else {
                return Ok(None);
            };

            let run_id: i64 = row.try_get("run_id")?;
            let raw_scores: Value = row.try_get("scores")?;
            let scores = parse_baseline_scores(&raw_scores)?;
            Ok(Some(LighthouseBaseline { run_id, scores }))
        })
    }

    fn stage<'a>(
        &'a self,
        context: &'a CheckContext,
        row: StagedLighthouseRow,
        created_at: DateTime<Utc>,
    ) -> BoxFuture<'a, Result<(), DbError>> {
        Box::pin(async move {
            let mut tx = self.pool.begin().await?;
            let existing = sqlx::query(
                "SELECT run_ended_at FROM lighthouse_reports WHERE run_id = $1 AND claim_token = $2 FOR UPDATE",
            )
            .bind(context.run_id)
            .bind(context.claim_token)
            .fetch_optional(&mut *tx)
            .await?;

            if let Some(existing_row) = existing {
                let ended_at: Option<DateTime<Utc>> = existing_row.try_get("run_ended_at")?;
                if ended_at.is_some() {
                    return Err(DbError::Invariant(
                        "Cannot stage an accepted lighthouse_reports row.".to_owned(),
                    ));
                }
            }

            sqlx::query(
                r#"
                INSERT INTO lighthouse_reports (
                    site_id, check_id, run_id, claim_token, metrics, evidence, created_at
                )
                VALUES ($1, $2, $3, $4, $5, $6, $7)
                ON CONFLICT (run_id, claim_token) DO UPDATE
                SET site_id = EXCLUDED.site_id,
                    check_id = EXCLUDED.check_id,
                    metrics = EXCLUDED.metrics,
                    evidence = EXCLUDED.evidence,
                    created_at = EXCLUDED.created_at
                "#,
            )
            .bind(context.site_id)
            .bind(context.check_id)
            .bind(context.run_id)
            .bind(context.claim_token)
            .bind(&row.metrics)
            .bind(&row.evidence)
            .bind(created_at)
            .execute(&mut *tx)
            .await?;

            tx.commit().await?;
            Ok(())
        })
    }
}

#[derive(Debug, Default, Clone, Copy)]
pub struct LighthousePersistenceFinalizer;

impl PersistenceFinalizer for LighthousePersistenceFinalizer {
    fn finalize<'a>(
        &'a self,
        tx: &'a mut Transaction<'_, Postgres>,
        run: RunReference,
        claim_token: Uuid,
    ) -> BoxFuture<'a, Result<(), DbError>> {
        Box::pin(async move {
            let row = sqlx::query(
                r#"
                SELECT check_id, metrics, run_ended_at
                FROM lighthouse_reports
                WHERE run_id = $1 AND claim_token = $2
                FOR UPDATE
                "#,
            )
            .bind(run.id)
            .bind(claim_token)
            .fetch_optional(&mut **tx)
            .await?;

            // Browser failures produce accepted errored runs without a staged report.
            let Some(row) = row else {
                return Ok(());
            };

            let existing_ended_at: Option<DateTime<Utc>> = row.try_get("run_ended_at")?;
            if let Some(ended_at) = existing_ended_at {
                if ended_at != run.ended_at {
                    return Err(DbError::Invariant(
                        "The lighthouse_reports attempt was finalized for a different run timestamp."
                            .to_owned(),
                    ));
                }
                return Ok(());
            }

            let check_id: i64 = row.try_get("check_id")?;
            let metrics: Value = row.try_get("metrics")?;

            sqlx::query(
                "UPDATE lighthouse_reports SET run_ended_at = $3 WHERE run_id = $1 AND claim_token = $2",
            )
            .bind(run.id)
            .bind(claim_token)
            .bind(run.ended_at)
            .execute(&mut **tx)
            .await?;

            let scores = extract_baseline_scores_from_metrics(&metrics)?;

            sqlx::query(
                r#"
                INSERT INTO lighthouse_baselines (check_id, run_id, run_ended_at, scores)
                VALUES ($1, $2, $3, $4)
                ON CONFLICT (check_id) DO UPDATE
                SET run_id = EXCLUDED.run_id,
                    run_ended_at = EXCLUDED.run_ended_at,
                    scores = EXCLUDED.scores
                "#,
            )
            .bind(check_id)
            .bind(run.id)
            .bind(run.ended_at)
            .bind(&scores)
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
                "DELETE FROM lighthouse_reports WHERE run_id = $1 AND claim_token = $2 AND run_ended_at IS NULL",
            )
            .bind(run_id)
            .bind(claim_token)
            .execute(&mut **tx)
            .await?;
            Ok(())
        })
    }
}

fn parse_baseline_scores(value: &Value) -> Result<BTreeMap<String, i64>, DbError> {
    let Some(obj) = value.as_object() else {
        return Err(DbError::Invariant(
            "lighthouse_baselines.scores must be a JSON object".to_owned(),
        ));
    };
    let mut scores = BTreeMap::new();
    for category in BASELINE_CATEGORIES {
        let score = obj.get(category).and_then(Value::as_i64).ok_or_else(|| {
            DbError::Invariant(format!(
                "lighthouse_baselines.scores missing integer score for {category}"
            ))
        })?;
        scores.insert(category.to_owned(), score);
    }
    Ok(scores)
}

fn extract_baseline_scores_from_metrics(metrics: &Value) -> Result<Value, DbError> {
    let Some(obj) = metrics.as_object() else {
        return Err(DbError::Invariant(
            "lighthouse_reports.metrics must be a JSON object".to_owned(),
        ));
    };
    let mut scores = Map::with_capacity(BASELINE_CATEGORIES.len());
    for category in BASELINE_CATEGORIES {
        let key = format!("{category}_score");
        let score = obj.get(&key).and_then(Value::as_i64).ok_or_else(|| {
            DbError::Invariant(format!(
                "lighthouse_reports.metrics missing integer score for {key}"
            ))
        })?;
        scores.insert(category.to_owned(), Value::from(score));
    }
    Ok(Value::Object(scores))
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    #[test]
    fn extracts_baseline_scores_from_metrics() {
        let metrics = json!({
            "performance_score": 95,
            "accessibility_score": 96,
            "best_practices_score": 100,
            "seo_score": 80,
            "progressive_web_app_score": null
        });
        let extracted = extract_baseline_scores_from_metrics(&metrics).unwrap();
        assert_eq!(
            extracted,
            json!({
                "performance": 95,
                "accessibility": 96,
                "best_practices": 100,
                "seo": 80
            })
        );
    }

    #[test]
    fn parses_baseline_scores_from_json() {
        let raw = json!({
            "performance": 88,
            "accessibility": 91,
            "best_practices": 100,
            "seo": 75
        });
        let parsed = parse_baseline_scores(&raw).unwrap();
        assert_eq!(parsed.get("performance"), Some(&88));
        assert_eq!(parsed.get("seo"), Some(&75));
    }
}
