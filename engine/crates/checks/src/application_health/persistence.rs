use std::collections::{HashMap, HashSet};

use chrono::{DateTime, Utc};
use heptapod_core::{CheckContext, RunReference};
use heptapod_db::{BoxFuture, DbError, PersistenceFinalizer};
use serde_json::Value;
use sqlx::{PgPool, Postgres, Transaction};
use uuid::Uuid;

use crate::application_health::advisories::{SECURITY_ADVISORIES_COMPONENT, SecurityAdvisoryData};
use crate::application_health::model::{
    ComponentBaseline, ComponentBaselineSnapshot, StagedComponentRow,
};
use crate::sitemap::sha256_hex;

const ADVISORIES_BATCH_SIZE: usize = 500;

type ComponentBaselineRow = (i64, String, Option<String>, Option<i64>, Option<Value>);

pub trait ApplicationHealthStore: Send + Sync {
    /// Immediately upserts component identities (`ON CONFLICT DO NOTHING`) and returns each
    /// component's accepted baseline keyed by `sha256(name)`.
    fn components<'a>(
        &'a self,
        check_id: i64,
        names: &'a [String],
        detected_at: DateTime<Utc>,
    ) -> BoxFuture<'a, Result<HashMap<String, ComponentBaseline>, DbError>>;

    fn stage<'a>(
        &'a self,
        context: &'a CheckContext,
        components: &'a [StagedComponentRow],
        created_at: DateTime<Utc>,
    ) -> BoxFuture<'a, Result<(), DbError>>;
}

#[derive(Debug, Clone)]
pub struct PgApplicationHealthStore {
    pool: PgPool,
}

impl PgApplicationHealthStore {
    pub fn new(pool: PgPool) -> Self {
        Self { pool }
    }
}

impl ApplicationHealthStore for PgApplicationHealthStore {
    fn components<'a>(
        &'a self,
        check_id: i64,
        names: &'a [String],
        detected_at: DateTime<Utc>,
    ) -> BoxFuture<'a, Result<HashMap<String, ComponentBaseline>, DbError>> {
        Box::pin(async move {
            if names.is_empty() {
                return Ok(HashMap::new());
            }

            let source_keys: Vec<String> = names
                .iter()
                .map(|name| sha256_hex(name.as_bytes()))
                .collect();

            sqlx::query(
                r#"
                INSERT INTO application_health_components (check_id, source_key, detected_at)
                SELECT $1, key, $3
                FROM UNNEST($2::text[]) AS key
                ON CONFLICT (check_id, source_key) DO NOTHING
                "#,
            )
            .bind(check_id)
            .bind(&source_keys)
            .bind(detected_at)
            .execute(&self.pool)
            .await?;

            let rows: Vec<ComponentBaselineRow> = sqlx::query_as(
                r#"
                    SELECT id, source_key, change_identity, run_id, snapshot
                    FROM application_health_components
                    WHERE check_id = $1
                      AND source_key = ANY($2::text[])
                    "#,
            )
            .bind(check_id)
            .bind(&source_keys)
            .fetch_all(&self.pool)
            .await?;

            let mut map = HashMap::with_capacity(rows.len());
            for (id, source_key, change_identity, run_id, snapshot_val) in rows {
                let snapshot = match snapshot_val {
                    None => None,
                    Some(v) => Some(
                        serde_json::from_value::<ComponentBaselineSnapshot>(v).map_err(|e| {
                            DbError::Invariant(format!(
                                "invalid application_health_components snapshot JSON: {e}"
                            ))
                        })?,
                    ),
                };
                map.insert(
                    source_key,
                    ComponentBaseline {
                        id,
                        change_identity,
                        run_id,
                        snapshot,
                    },
                );
            }

            Ok(map)
        })
    }

    fn stage<'a>(
        &'a self,
        context: &'a CheckContext,
        components: &'a [StagedComponentRow],
        created_at: DateTime<Utc>,
    ) -> BoxFuture<'a, Result<(), DbError>> {
        Box::pin(async move {
            validate_staged_components(components)?;

            let ids: Vec<i64> = components.iter().map(|c| c.snapshot.id).collect();
            if !ids.is_empty() {
                let owned: i64 = sqlx::query_scalar(
                    r#"
                    SELECT COUNT(*)
                    FROM application_health_components
                    WHERE check_id = $1
                      AND id = ANY($2::bigint[])
                    "#,
                )
                .bind(context.check_id)
                .bind(&ids)
                .fetch_one(&self.pool)
                .await?;
                if owned as usize != ids.len() {
                    return Err(DbError::Invariant(
                        "Application health component belongs to another check.".to_owned(),
                    ));
                }
            }

            let components_json = serde_json::to_value(components).map_err(|e| {
                DbError::Invariant(format!("failed to serialize application health rows: {e}"))
            })?;

            let mut tx = self.pool.begin().await?;
            let existing: Option<(Option<DateTime<Utc>>,)> = sqlx::query_as(
                r#"
                SELECT run_ended_at
                FROM application_health_snapshots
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
                    "Cannot stage an accepted application_health_snapshots row.".to_owned(),
                ));
            }

            sqlx::query(
                r#"
                INSERT INTO application_health_snapshots (
                    check_id, run_id, claim_token, run_ended_at, components, created_at
                )
                VALUES ($1, $2, $3, NULL, $4, $5)
                ON CONFLICT (run_id, claim_token) DO UPDATE
                SET check_id = EXCLUDED.check_id,
                    components = EXCLUDED.components,
                    created_at = EXCLUDED.created_at
                "#,
            )
            .bind(context.check_id)
            .bind(context.run_id)
            .bind(context.claim_token)
            .bind(&components_json)
            .bind(created_at)
            .execute(&mut *tx)
            .await?;

            tx.commit().await?;
            Ok(())
        })
    }
}

fn validate_staged_components(components: &[StagedComponentRow]) -> Result<(), DbError> {
    if components.len() > 1000 {
        return Err(DbError::Invariant(
            "Application health snapshot exceeds 1000 components.".to_owned(),
        ));
    }
    let mut seen_ids = HashSet::with_capacity(components.len());
    for row in components {
        if row.change_identity.len() != 64 {
            return Err(DbError::Invariant(
                "Component change_identity must be 64 characters.".to_owned(),
            ));
        }
        let s = &row.snapshot;
        if s.id < 1 || !seen_ids.insert(s.id) {
            return Err(DbError::Invariant(
                "Component snapshot IDs must be distinct positive integers.".to_owned(),
            ));
        }
        if !matches!(
            s.latest_result.as_str(),
            "succeeded" | "warning" | "failed" | "pending"
        ) {
            return Err(DbError::Invariant(format!(
                "Invalid component latest_result: {}",
                s.latest_result
            )));
        }
        if let Some(ref unresolved) = s.unresolved_result
            && !matches!(unresolved.as_str(), "warning" | "failed")
        {
            return Err(DbError::Invariant(format!(
                "Invalid component unresolved_result: {unresolved}"
            )));
        }
    }
    Ok(())
}

/// Finalizes or discards staged `application_health_snapshots` rows inside `DbResultRecorder`'s
/// transaction, publishing `application_health_components` and `application_health_advisories`.
#[derive(Debug, Default, Clone, Copy)]
pub struct ApplicationHealthPersistenceFinalizer;

impl PersistenceFinalizer for ApplicationHealthPersistenceFinalizer {
    fn finalize<'a>(
        &'a self,
        tx: &'a mut Transaction<'_, Postgres>,
        run: RunReference,
        claim_token: Uuid,
    ) -> BoxFuture<'a, Result<(), DbError>> {
        Box::pin(async move {
            let row: Option<(i64, Option<DateTime<Utc>>, Value)> = sqlx::query_as(
                r#"
                SELECT check_id, run_ended_at, components
                FROM application_health_snapshots
                WHERE run_id = $1 AND claim_token = $2
                FOR UPDATE
                "#,
            )
            .bind(run.id)
            .bind(claim_token)
            .fetch_optional(&mut **tx)
            .await?;

            let Some((check_id, existing_ended_at, components_val)) = row else {
                // Endpoint failures have no component observation to publish.
                return Ok(());
            };

            if let Some(ended) = existing_ended_at {
                if ended != run.ended_at {
                    return Err(DbError::Invariant(
                        "The application_health_snapshots attempt was finalized for a different run timestamp."
                            .to_owned(),
                    ));
                }
                return Ok(());
            }

            sqlx::query(
                r#"
                UPDATE application_health_snapshots
                SET run_ended_at = $3
                WHERE run_id = $1 AND claim_token = $2
                "#,
            )
            .bind(run.id)
            .bind(claim_token)
            .bind(run.ended_at)
            .execute(&mut **tx)
            .await?;

            let components: Vec<StagedComponentRow> = serde_json::from_value(components_val)
                .map_err(|e| {
                    DbError::Invariant(format!(
                        "invalid components JSON during application health finalize: {e}"
                    ))
                })?;

            sqlx::query(
                r#"
                UPDATE application_health_components
                SET active = false
                WHERE check_id = $1
                "#,
            )
            .bind(check_id)
            .execute(&mut **tx)
            .await?;

            for component in &components {
                let snapshot_json = serde_json::to_value(&component.snapshot).map_err(|e| {
                    DbError::Invariant(format!("failed to serialize component snapshot: {e}"))
                })?;
                sqlx::query(
                    r#"
                    UPDATE application_health_components
                    SET snapshot = $3,
                        change_identity = $4,
                        active = true,
                        run_id = $5,
                        run_ended_at = $6,
                        updated_at = $6
                    WHERE check_id = $1 AND id = $2
                    "#,
                )
                .bind(check_id)
                .bind(component.snapshot.id)
                .bind(&snapshot_json)
                .bind(&component.change_identity)
                .bind(run.id)
                .bind(run.ended_at)
                .execute(&mut **tx)
                .await?;
            }

            replace_advisories(tx, check_id, &components).await?;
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
                DELETE FROM application_health_snapshots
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

/// Replaces `application_health_advisories` for `check_id` from the latest accepted
/// `SecurityAdvisories` component. A skipped (`pending`) advisories component verified nothing,
/// so previously stored advisories stay open.
async fn replace_advisories(
    tx: &mut Transaction<'_, Postgres>,
    check_id: i64,
    components: &[StagedComponentRow],
) -> Result<(), DbError> {
    let advisory_component = components
        .iter()
        .find(|row| row.snapshot.name == SECURITY_ADVISORIES_COMPONENT);

    if let Some(comp) = advisory_component
        && comp.snapshot.latest_result == "pending"
    {
        return Ok(());
    }

    sqlx::query("DELETE FROM application_health_advisories WHERE check_id = $1")
        .bind(check_id)
        .execute(&mut **tx)
        .await?;

    let advisories = match advisory_component {
        None => Vec::new(),
        Some(comp) => SecurityAdvisoryData::parse_spatie_meta(&comp.snapshot.meta),
    };

    for chunk in advisories.chunks(ADVISORIES_BATCH_SIZE) {
        let packages: Vec<&str> = chunk.iter().map(|a| a.package.as_str()).collect();
        let advisory_ids: Vec<&str> = chunk.iter().map(|a| a.advisory_id.as_str()).collect();
        let titles: Vec<&str> = chunk.iter().map(|a| a.title.as_str()).collect();
        let links: Vec<&str> = chunk.iter().map(|a| a.link.as_str()).collect();
        let cves: Vec<Option<&str>> = chunk.iter().map(|a| a.cve.as_deref()).collect();
        let severities: Vec<Option<&str>> = chunk.iter().map(|a| a.severity.as_deref()).collect();
        let affected: Vec<&str> = chunk.iter().map(|a| a.affected_versions.as_str()).collect();
        let reported: Vec<DateTime<Utc>> = chunk.iter().map(|a| a.reported_at_utc).collect();

        sqlx::query(
            r#"
            INSERT INTO application_health_advisories (
                check_id, package, advisory_id, title, link, cve, severity,
                affected_versions, reported_at
            )
            SELECT $1, package, advisory_id, title, link, cve, severity,
                   affected_versions, reported_at
            FROM UNNEST(
                $2::text[],
                $3::text[],
                $4::text[],
                $5::text[],
                $6::text[],
                $7::text[],
                $8::text[],
                $9::timestamptz[]
            ) AS t(
                package, advisory_id, title, link, cve, severity,
                affected_versions, reported_at
            )
            "#,
        )
        .bind(check_id)
        .bind(&packages)
        .bind(&advisory_ids)
        .bind(&titles)
        .bind(&links)
        .bind(&cves)
        .bind(&severities)
        .bind(&affected)
        .bind(&reported)
        .execute(&mut **tx)
        .await?;
    }

    Ok(())
}
