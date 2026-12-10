use chrono::{DateTime, Utc};
use heptapod_core::{CheckContext, RunReference};
use heptapod_db::{BoxFuture, DbError, PersistenceFinalizer};
use serde_json::{Value, json};
use sqlx::{PgPool, Postgres, Transaction};
use uuid::Uuid;

use crate::domain::model::{DomainSnapshot, MAX_DOMAIN_SNAPSHOT_BYTES};

#[derive(Debug, Clone, PartialEq)]
pub struct DomainBaseline {
    pub run_id: i64,
    pub snapshot: Value,
}

/// The persisted row of a private-suffix host: no registry was asked, so it carries no source, server or dates.
pub fn private_suffix_snapshot(domain: &str, created_at: &str) -> Value {
    json!({
        "domain": domain,
        "registrar": null,
        "expires_at": null,
        "registered_at": null,
        "last_changed_at": null,
        "last_updated_in_rdap_db_at": null,
        "created_at": created_at,
        "nameservers": [],
        "domain_statuses": {},
        "rdap_domain_response": null,
        "date_precision": null,
        "source": null,
        "server": null,
        "not_supported_reason": "private_suffix",
    })
}

pub fn validate_domain_snapshot(snapshot: &DomainSnapshot) -> Result<Value, DbError> {
    if snapshot.domain.is_empty() || snapshot.domain.chars().count() > 253 {
        return Err(DbError::Invariant(
            "Domain snapshot requires a valid domain name.".to_owned(),
        ));
    }
    if let Some(ref reg) = snapshot.registrar
        && reg.chars().count() > 1000
    {
        return Err(DbError::Invariant(
            "Domain snapshot registrar exceeds 1000 characters.".to_owned(),
        ));
    }
    if snapshot.nameservers.len() > 100
        || snapshot
            .nameservers
            .iter()
            .any(|ns| ns.chars().count() > 253)
    {
        return Err(DbError::Invariant(
            "Domain snapshot nameservers exceed storage bounds.".to_owned(),
        ));
    }
    if snapshot.domain_statuses.len() > 100 {
        return Err(DbError::Invariant(
            "Domain snapshot domain_statuses exceed 100 entries.".to_owned(),
        ));
    }
    if !matches!(snapshot.date_precision.as_str(), "exact" | "day") {
        return Err(DbError::Invariant(
            "Domain snapshot date_precision must be exact or day.".to_owned(),
        ));
    }
    if !matches!(snapshot.source.as_str(), "rdap" | "whois") {
        return Err(DbError::Invariant(
            "Domain snapshot source must be rdap or whois.".to_owned(),
        ));
    }
    if snapshot.server.is_empty() || snapshot.server.chars().count() > 2000 {
        return Err(DbError::Invariant(
            "Domain snapshot server must be 1..=2000 characters.".to_owned(),
        ));
    }
    if let Some(ref reason) = snapshot.not_supported_reason
        && !matches!(
            reason.as_str(),
            "registry_does_not_publish" | "lookup_unavailable"
        )
    {
        return Err(DbError::Invariant(
            "Domain snapshot not_supported_reason is invalid.".to_owned(),
        ));
    }

    let persisted = snapshot.to_persisted_snapshot_value();
    let encoded = serde_json::to_string(&persisted)
        .map_err(|err| DbError::Invariant(format!("failed to encode domain snapshot: {err}")))?;
    if encoded.len() > MAX_DOMAIN_SNAPSHOT_BYTES {
        return Err(DbError::Invariant(
            "Domain snapshot exceeds its storage bound.".to_owned(),
        ));
    }

    Ok(persisted)
}

pub trait DomainStore: Send + Sync {
    fn latest(&self, check_id: i64) -> BoxFuture<'_, Result<Option<DomainBaseline>, DbError>>;

    /// Stages a persisted row from `validate_domain_snapshot` or `private_suffix_snapshot`.
    fn stage<'a>(
        &'a self,
        context: &'a CheckContext,
        snapshot_json: &'a Value,
        created_at: DateTime<Utc>,
    ) -> BoxFuture<'a, Result<(), DbError>>;
}

#[derive(Debug, Clone)]
pub struct PgDomainStore {
    pool: PgPool,
}

impl PgDomainStore {
    pub fn new(pool: PgPool) -> Self {
        Self { pool }
    }
}

impl DomainStore for PgDomainStore {
    fn latest(&self, check_id: i64) -> BoxFuture<'_, Result<Option<DomainBaseline>, DbError>> {
        Box::pin(async move {
            let row: Option<(i64, Value)> = sqlx::query_as(
                r#"
                SELECT run_id, snapshot
                FROM domain_snapshots
                WHERE check_id = $1
                  AND run_ended_at IS NOT NULL
                ORDER BY run_ended_at DESC, run_id DESC
                LIMIT 1
                "#,
            )
            .bind(check_id)
            .fetch_optional(&self.pool)
            .await?;

            Ok(row.map(|(run_id, snapshot)| DomainBaseline { run_id, snapshot }))
        })
    }

    fn stage<'a>(
        &'a self,
        context: &'a CheckContext,
        snapshot_json: &'a Value,
        created_at: DateTime<Utc>,
    ) -> BoxFuture<'a, Result<(), DbError>> {
        Box::pin(async move {
            let mut tx = self.pool.begin().await?;

            let existing: Option<(Option<DateTime<Utc>>,)> = sqlx::query_as(
                r#"
                SELECT run_ended_at
                FROM domain_snapshots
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
                    "Cannot stage an accepted domain_snapshots row.".to_owned(),
                ));
            }

            sqlx::query(
                r#"
                INSERT INTO domain_snapshots (
                    site_id, check_id, run_id, claim_token, run_ended_at, snapshot, created_at
                )
                VALUES ($1, $2, $3, $4, NULL, $5, $6)
                ON CONFLICT (run_id, claim_token) DO UPDATE
                SET site_id = EXCLUDED.site_id,
                    check_id = EXCLUDED.check_id,
                    snapshot = EXCLUDED.snapshot,
                    created_at = EXCLUDED.created_at
                "#,
            )
            .bind(context.site_id)
            .bind(context.check_id)
            .bind(context.run_id)
            .bind(context.claim_token)
            .bind(snapshot_json)
            .bind(created_at)
            .execute(&mut *tx)
            .await?;

            tx.commit().await?;
            Ok(())
        })
    }
}

/// Finalizes or discards staged `domain_snapshots` rows inside `DbResultRecorder`'s transaction.
#[derive(Debug, Default, Clone, Copy)]
pub struct DomainPersistenceFinalizer;

impl PersistenceFinalizer for DomainPersistenceFinalizer {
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
                FROM domain_snapshots
                WHERE run_id = $1 AND claim_token = $2
                FOR UPDATE
                "#,
            )
            .bind(run.id)
            .bind(claim_token)
            .fetch_optional(&mut **tx)
            .await?;

            // Lookup errors have no staged observation and must not replace the baseline.
            let Some((existing_ended_at,)) = row else {
                return Ok(());
            };
            if let Some(ended) = existing_ended_at {
                if ended != run.ended_at {
                    return Err(DbError::Invariant(
                        "The domain_snapshots attempt was finalized for a different run timestamp."
                            .to_owned(),
                    ));
                }
                return Ok(());
            }

            sqlx::query(
                r#"
                UPDATE domain_snapshots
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
                DELETE FROM domain_snapshots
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
