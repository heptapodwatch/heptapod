use std::collections::HashSet;

use chrono::{DateTime, Utc};
use heptapod_core::{CheckContext, RunReference};
use heptapod_db::{BoxFuture, DbError, PersistenceFinalizer};
use serde::Serialize;
use serde_json::{Value, json};
use sqlx::{PgPool, Postgres, Transaction};
use uuid::Uuid;

use crate::sitemap::model::{
    COVERAGE_LIMIT_TYPES, SitemapFindingsCoverage, SitemapIssue, SitemapNotVerifiable,
    SitemapSnapshot,
};

const FINDINGS_BATCH_SIZE: usize = 1_000;

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct SitemapBaseline {
    pub run_id: i64,
    pub issues: Vec<SitemapIssue>,
}

#[derive(Debug, Clone, Serialize)]
pub struct FindingInsertRow {
    pub identity: Value,
    pub status: &'static str,
    pub carried_forward: bool,
}

#[derive(Debug, Clone)]
pub struct StagedSitemapRow {
    pub snapshot_json: Value,
    pub comparison_issues_json: Option<Value>,
    pub findings_coverage_json: Value,
    pub comparison_key: String,
    pub finding_rows: Vec<FindingInsertRow>,
}

impl StagedSitemapRow {
    pub fn build(
        snapshot: &SitemapSnapshot,
        comparison_issues: Option<&[SitemapIssue]>,
        unchecked: &[String],
        findings_coverage: &SitemapFindingsCoverage,
        comparison_key: String,
        rotation_next: Option<usize>,
    ) -> Self {
        let mut finding_rows = Vec::new();
        let mut seen = HashSet::new();
        let current_len = snapshot.issues.len();

        let all_issues = snapshot
            .issues
            .iter()
            .chain(comparison_issues.unwrap_or(&[]).iter());
        for (index, issue) in all_issues.enumerate() {
            let key = issue.identity_json();
            if !seen.insert(key) {
                continue;
            }
            let status = if COVERAGE_LIMIT_TYPES.contains(&issue.issue_type.as_str()) {
                "coverage_limit"
            } else {
                "broken"
            };
            finding_rows.push(FindingInsertRow {
                identity: issue.to_sorted_value(false),
                status,
                carried_forward: index >= current_len,
            });
        }

        for finding in &snapshot.not_verifiable {
            finding_rows.push(FindingInsertRow {
                identity: not_verifiable_identity(finding),
                status: "not_verifiable",
                carried_forward: false,
            });
        }

        for url in unchecked {
            finding_rows.push(FindingInsertRow {
                identity: json!({ "url": url, "reason": "not_checked" }),
                status: "unchecked",
                carried_forward: false,
            });
        }

        let comparison_issues_json = comparison_issues
            .map(|list| Value::Array(list.iter().map(|i| i.to_sorted_value(false)).collect()));
        let findings_coverage_json =
            serde_json::to_value(findings_coverage).unwrap_or_else(|_| json!({}));

        Self {
            snapshot_json: snapshot.to_staged_snapshot_value(rotation_next),
            comparison_issues_json,
            findings_coverage_json,
            comparison_key,
            finding_rows,
        }
    }
}

fn not_verifiable_identity(finding: &SitemapNotVerifiable) -> Value {
    json!({
        "url": finding.url,
        "reason": finding.reason.as_str(),
        "status": finding.status,
    })
}

pub trait SitemapStore: Send + Sync {
    fn baseline(&self, check_id: i64) -> BoxFuture<'_, Result<Option<SitemapBaseline>, DbError>>;

    fn rotation_start(&self, check_id: i64) -> BoxFuture<'_, Result<usize, DbError>>;

    fn stage<'a>(
        &'a self,
        context: &'a CheckContext,
        row: StagedSitemapRow,
        created_at: DateTime<Utc>,
    ) -> BoxFuture<'a, Result<(), DbError>>;
}

#[derive(Debug, Clone)]
pub struct PgSitemapStore {
    pool: PgPool,
}

impl PgSitemapStore {
    pub fn new(pool: PgPool) -> Self {
        Self { pool }
    }
}

impl SitemapStore for PgSitemapStore {
    fn baseline(&self, check_id: i64) -> BoxFuture<'_, Result<Option<SitemapBaseline>, DbError>> {
        Box::pin(async move {
            let row: Option<(i64, Value)> = sqlx::query_as(
                r#"
                SELECT run_id, comparison_issues
                FROM sitemap_snapshots
                WHERE check_id = $1
                  AND run_ended_at IS NOT NULL
                  AND comparison_issues IS NOT NULL
                  AND NOT (COALESCE(snapshot->'issues', '[]'::jsonb) @> '[{"type":"sitemap.issue.time_limit"}]'::jsonb)
                ORDER BY run_ended_at DESC, run_id DESC
                LIMIT 1
                "#,
            )
            .bind(check_id)
            .fetch_optional(&self.pool)
            .await?;

            let Some((run_id, comparison_value)) = row else {
                return Ok(None);
            };
            let issues: Vec<SitemapIssue> =
                serde_json::from_value(comparison_value).map_err(|err| {
                    DbError::Invariant(format!("invalid comparison_issues JSON: {err}"))
                })?;
            Ok(Some(SitemapBaseline { run_id, issues }))
        })
    }

    fn rotation_start(&self, check_id: i64) -> BoxFuture<'_, Result<usize, DbError>> {
        Box::pin(async move {
            let row: Option<(Option<i32>,)> = sqlx::query_as(
                r#"
                SELECT (snapshot->>'rotation_next')::integer AS rotation_next
                FROM sitemap_snapshots
                WHERE check_id = $1
                  AND run_ended_at IS NOT NULL
                ORDER BY run_ended_at DESC, run_id DESC
                LIMIT 1
                "#,
            )
            .bind(check_id)
            .fetch_optional(&self.pool)
            .await?;

            let value = row.and_then(|(v,)| v).unwrap_or(0).max(0);
            Ok(value as usize)
        })
    }

    fn stage<'a>(
        &'a self,
        context: &'a CheckContext,
        row: StagedSitemapRow,
        created_at: DateTime<Utc>,
    ) -> BoxFuture<'a, Result<(), DbError>> {
        Box::pin(async move {
            let mut tx = self.pool.begin().await?;

            let existing: Option<(Option<DateTime<Utc>>,)> = sqlx::query_as(
                r#"
                SELECT run_ended_at
                FROM sitemap_snapshots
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
                    "Cannot stage an accepted sitemap_snapshots row.".to_owned(),
                ));
            }

            let snapshot_id: i64 = sqlx::query_scalar(
                r#"
                INSERT INTO sitemap_snapshots (
                    site_id, check_id, run_id, claim_token, run_ended_at,
                    snapshot, comparison_issues, created_at, findings_coverage, comparison_key
                )
                VALUES ($1, $2, $3, $4, NULL, $5, $6, $7, $8, $9)
                ON CONFLICT (run_id, claim_token) DO UPDATE
                SET site_id = EXCLUDED.site_id,
                    check_id = EXCLUDED.check_id,
                    snapshot = EXCLUDED.snapshot,
                    comparison_issues = EXCLUDED.comparison_issues,
                    created_at = EXCLUDED.created_at,
                    findings_coverage = EXCLUDED.findings_coverage,
                    comparison_key = EXCLUDED.comparison_key
                RETURNING id
                "#,
            )
            .bind(context.site_id)
            .bind(context.check_id)
            .bind(context.run_id)
            .bind(context.claim_token)
            .bind(&row.snapshot_json)
            .bind(&row.comparison_issues_json)
            .bind(created_at)
            .bind(&row.findings_coverage_json)
            .bind(&row.comparison_key)
            .fetch_one(&mut *tx)
            .await?;

            sqlx::query("DELETE FROM sitemap_findings WHERE snapshot_id = $1")
                .bind(snapshot_id)
                .execute(&mut *tx)
                .await?;

            for (batch_idx, chunk) in row.finding_rows.chunks(FINDINGS_BATCH_SIZE).enumerate() {
                let offset = (batch_idx * FINDINGS_BATCH_SIZE) as i32;
                let batch_json = serde_json::to_value(chunk).map_err(|err| {
                    DbError::Invariant(format!("failed to serialize sitemap_findings batch: {err}"))
                })?;

                sqlx::query(
                    r#"
                    INSERT INTO sitemap_findings (
                        snapshot_id, position, identity, identity_hash, status,
                        issue_code, http_status, kind, url, reason, carried_forward
                    )
                    SELECT
                        $1,
                        $2 + finding.position::integer,
                        finding.row->'identity',
                        encode(sha256(convert_to((finding.row->'identity')::text, 'UTF8')), 'hex'),
                        finding.row->>'status',
                        finding.row->'identity'->>'type',
                        (finding.row->'identity'->>'status')::smallint,
                        finding.row->'identity'->>'kind',
                        finding.row->'identity'->>'url',
                        finding.row->'identity'->>'reason',
                        (finding.row->>'carried_forward')::boolean
                    FROM jsonb_array_elements($3::jsonb) WITH ORDINALITY finding(row, position)
                    "#,
                )
                .bind(snapshot_id)
                .bind(offset)
                .bind(&batch_json)
                .execute(&mut *tx)
                .await?;
            }

            tx.commit().await?;
            Ok(())
        })
    }
}

/// Finalizes or discards staged `sitemap_snapshots` rows inside `DbResultRecorder`'s transaction.
#[derive(Debug, Default, Clone, Copy)]
pub struct SitemapPersistenceFinalizer;

impl PersistenceFinalizer for SitemapPersistenceFinalizer {
    fn finalize<'a>(
        &'a self,
        tx: &'a mut Transaction<'_, Postgres>,
        run: RunReference,
        claim_token: Uuid,
    ) -> BoxFuture<'a, Result<(), DbError>> {
        Box::pin(async move {
            let row: Option<(Option<DateTime<Utc>>,)> = sqlx::query_as(
                r#"
                SELECT run_ended_at
                FROM sitemap_snapshots
                WHERE run_id = $1 AND claim_token = $2
                FOR UPDATE
                "#,
            )
            .bind(run.id)
            .bind(claim_token)
            .fetch_optional(&mut **tx)
            .await?;

            let Some((existing_ended_at,)) = row else {
                return Ok(());
            };
            if let Some(ended) = existing_ended_at {
                if ended != run.ended_at {
                    return Err(DbError::Invariant(
                        "The sitemap_snapshots attempt was finalized for a different run timestamp."
                            .to_owned(),
                    ));
                }
                return Ok(());
            }

            sqlx::query(
                r#"
                UPDATE sitemap_snapshots
                SET run_ended_at = $3
                WHERE run_id = $1 AND claim_token = $2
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
                r#"
                DELETE FROM sitemap_snapshots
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
