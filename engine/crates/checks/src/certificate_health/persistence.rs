use chrono::{DateTime, Utc};
use heptapod_core::{CheckContext, RunReference};
use heptapod_db::{BoxFuture, DbError, PersistenceFinalizer};
use serde_json::Value;
use sqlx::{PgPool, Postgres, Transaction};
use uuid::Uuid;

use crate::certificate_health::model::{
    CertificateBaseline, CertificateBaselineRecord, CertificateDetails, CertificateSnapshot,
};

pub trait CertificateStore: Send + Sync {
    fn latest_certificate(
        &self,
        check_id: i64,
    ) -> BoxFuture<'_, Result<Option<CertificateBaseline>, DbError>>;

    fn stage<'a>(
        &'a self,
        context: &'a CheckContext,
        snapshot: &'a CertificateSnapshot,
        created_at: DateTime<Utc>,
    ) -> BoxFuture<'a, Result<(), DbError>>;
}

#[derive(Debug, Clone)]
pub struct PgCertificateStore {
    pool: PgPool,
}

impl PgCertificateStore {
    pub fn new(pool: PgPool) -> Self {
        Self { pool }
    }
}

impl CertificateStore for PgCertificateStore {
    fn latest_certificate(
        &self,
        check_id: i64,
    ) -> BoxFuture<'_, Result<Option<CertificateBaseline>, DbError>> {
        Box::pin(async move {
            let row: Option<(i64, Value)> = sqlx::query_as(
                r#"
                SELECT run_id, snapshot
                FROM certificate_health_snapshots
                WHERE check_id = $1
                  AND run_ended_at IS NOT NULL
                  AND snapshot->'certificate_details'->>'fingerprint' IS NOT NULL
                ORDER BY run_ended_at DESC, run_id DESC
                LIMIT 1
                "#,
            )
            .bind(check_id)
            .fetch_optional(&self.pool)
            .await?;

            let Some((run_id, snapshot_val)) = row else {
                return Ok(None);
            };
            let details_val = snapshot_val
                .get("certificate_details")
                .ok_or_else(|| {
                    DbError::Invariant(
                        "certificate_health_snapshots row missing certificate_details".to_owned(),
                    )
                })?
                .clone();
            let details: CertificateDetails = serde_json::from_value(details_val).map_err(|e| {
                DbError::Invariant(format!(
                    "invalid certificate_details JSON in baseline snapshot: {e}"
                ))
            })?;

            Ok(Some(CertificateBaseline {
                run_id,
                certificate: CertificateBaselineRecord {
                    fingerprint: details.fingerprint,
                    issuer: details.issuer,
                    valid_to: details.valid_until,
                },
                issuer_organization: details.issuer_organization,
            }))
        })
    }

    fn stage<'a>(
        &'a self,
        context: &'a CheckContext,
        snapshot: &'a CertificateSnapshot,
        created_at: DateTime<Utc>,
    ) -> BoxFuture<'a, Result<(), DbError>> {
        Box::pin(async move {
            validate_staged_snapshot(snapshot)?;
            let snapshot_json = snapshot.to_staged_snapshot_value().map_err(|e| {
                DbError::Invariant(format!("failed to serialize certificate snapshot: {e}"))
            })?;

            let mut tx = self.pool.begin().await?;
            let existing: Option<(Option<DateTime<Utc>>,)> = sqlx::query_as(
                r#"
                SELECT run_ended_at
                FROM certificate_health_snapshots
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
                    "Cannot stage an accepted certificate_health_snapshots row.".to_owned(),
                ));
            }

            sqlx::query(
                r#"
                INSERT INTO certificate_health_snapshots (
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
            .bind(&snapshot_json)
            .bind(created_at)
            .execute(&mut *tx)
            .await?;

            tx.commit().await?;
            Ok(())
        })
    }
}

fn validate_staged_snapshot(snapshot: &CertificateSnapshot) -> Result<(), DbError> {
    if snapshot.certificate_checks.is_empty() || snapshot.certificate_checks.len() > 4 {
        return Err(DbError::Invariant(
            "certificate_checks must have 1 to 4 entries.".to_owned(),
        ));
    }
    if snapshot.certificate_chain_issuers.len() > 20 {
        return Err(DbError::Invariant(
            "certificate_chain_issuers must have at most 20 entries.".to_owned(),
        ));
    }
    if let Some(details) = &snapshot.certificate_details
        && details.fingerprint.len() != 64
    {
        return Err(DbError::Invariant(
            "certificate_details.fingerprint must be 64 characters.".to_owned(),
        ));
    }
    Ok(())
}

/// Finalizes or discards staged `certificate_health_snapshots` rows inside `DbResultRecorder`'s
/// transaction, publishing `detected_certificates` on acceptance.
#[derive(Debug, Default, Clone, Copy)]
pub struct CertificatePersistenceFinalizer;

impl PersistenceFinalizer for CertificatePersistenceFinalizer {
    fn finalize<'a>(
        &'a self,
        tx: &'a mut Transaction<'_, Postgres>,
        run: RunReference,
        claim_token: Uuid,
    ) -> BoxFuture<'a, Result<(), DbError>> {
        Box::pin(async move {
            let row: Option<(i64, Option<DateTime<Utc>>, Value)> = sqlx::query_as(
                r#"
                SELECT site_id, run_ended_at, snapshot
                FROM certificate_health_snapshots
                WHERE run_id = $1 AND claim_token = $2
                FOR UPDATE
                "#,
            )
            .bind(run.id)
            .bind(claim_token)
            .fetch_optional(&mut **tx)
            .await?;

            let Some((site_id, existing_ended_at, snapshot_val)) = row else {
                // Transport failures can be accepted errored runs without any staged observation.
                return Ok(());
            };

            if let Some(ended) = existing_ended_at {
                if ended != run.ended_at {
                    return Err(DbError::Invariant(
                        "The certificate_health_snapshots attempt was finalized for a different run timestamp."
                            .to_owned(),
                    ));
                }
                return Ok(());
            }

            sqlx::query(
                r#"
                UPDATE certificate_health_snapshots
                SET run_ended_at = $3
                WHERE run_id = $1 AND claim_token = $2
                "#,
            )
            .bind(run.id)
            .bind(claim_token)
            .bind(run.ended_at)
            .execute(&mut **tx)
            .await?;

            let snapshot: CertificateSnapshot =
                serde_json::from_value(snapshot_val).map_err(|e| {
                    DbError::Invariant(format!(
                        "invalid snapshot JSON during certificate finalize: {e}"
                    ))
                })?;

            if let Some(details) = snapshot.certificate_details {
                let valid_from = parse_rfc3339_utc(&details.valid_from)?;
                let valid_until = parse_rfc3339_utc(&details.valid_until)?;
                let additional_domains = serde_json::to_value(&details.additional_domains)
                    .map_err(|e| {
                        DbError::Invariant(format!("failed to serialize additional_domains: {e}"))
                    })?;

                sqlx::query(
                    r#"
                    INSERT INTO detected_certificates (
                        site_id, fingerprint, issuer, domain, additional_domains,
                        valid_from, valid_until, signature_algorithm, is_valid,
                        created_at, updated_at
                    )
                    VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, $10, $10)
                    ON CONFLICT (site_id, fingerprint) DO UPDATE
                    SET issuer = EXCLUDED.issuer,
                        domain = EXCLUDED.domain,
                        additional_domains = EXCLUDED.additional_domains,
                        valid_from = EXCLUDED.valid_from,
                        valid_until = EXCLUDED.valid_until,
                        signature_algorithm = EXCLUDED.signature_algorithm,
                        is_valid = EXCLUDED.is_valid,
                        updated_at = EXCLUDED.updated_at
                    "#,
                )
                .bind(site_id)
                .bind(&details.fingerprint)
                .bind(&details.issuer)
                .bind(&details.domain)
                .bind(&additional_domains)
                .bind(valid_from)
                .bind(valid_until)
                .bind(&details.signature_algorithm)
                .bind(details.is_valid)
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
                DELETE FROM certificate_health_snapshots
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

fn parse_rfc3339_utc(raw: &str) -> Result<DateTime<Utc>, DbError> {
    DateTime::parse_from_rfc3339(raw)
        .map(|dt| dt.with_timezone(&Utc))
        .map_err(|e| DbError::Invariant(format!("invalid certificate timestamp '{raw}': {e}")))
}
