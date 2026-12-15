//! The engine's half of notification delivery (PHP `ApproveNotificationDelivery` and `CompleteEngineOutcomes` hold the
//! other): take the content PHP approved on a claimed delivery, and record the transport outcome on the same claim.
//!
//! - Taking clears `send_payload` in the statement that reads it, under `FOR UPDATE SKIP LOCKED`, so a claim is sent at
//!   most once. It renews the claim's lease (PHP `ClaimNotificationDelivery::LeaseSeconds`) from the take.
//! - An approval whose lease ran out belongs to PHP again: its claim gives the attempt back and approves anew.
//! - The outcome is fenced by the claim token; a lost claim records nothing.

use chrono::{DateTime, Duration, SecondsFormat, Utc};
use serde_json::json;
use sqlx::PgPool;
use uuid::Uuid;

use crate::error::DbError;

/// PHP `ClaimNotificationDelivery::LeaseSeconds`.
pub const DELIVERY_LEASE_SECONDS: i64 = 90;

/// One approved send, its payload still encrypted with APP_KEY.
pub struct TakenSend {
    pub delivery_id: i64,
    pub claim_token: Uuid,
    pub payload: String,
}

/// PHP `DeliveryResult`: `sent`, `logged` or `failed`; a failure has a reason key.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct SendOutcome {
    pub status: &'static str,
    pub reason: Option<String>,
    pub diagnosis: Option<String>,
    pub provider_message_id: Option<String>,
    /// When the transport answered: PHP completes, and schedules a retry, from this time.
    pub at: DateTime<Utc>,
}

/// Takes up to `limit` approved sends, oldest first. Bounded by the partial index `deliveries_send_payload_pickup`.
pub async fn take_approved_sends(
    pool: &PgPool,
    now: DateTime<Utc>,
    limit: i64,
) -> Result<Vec<TakenSend>, DbError> {
    let rows: Vec<(i64, Uuid, String)> = sqlx::query_as(TAKE_APPROVED_SENDS)
        .bind(now)
        .bind(limit)
        .bind(now + Duration::seconds(DELIVERY_LEASE_SECONDS))
        .fetch_all(pool)
        .await?;
    Ok(rows
        .into_iter()
        .map(|(delivery_id, claim_token, payload)| TakenSend {
            delivery_id,
            claim_token,
            payload,
        })
        .collect())
}

pub const TAKE_APPROVED_SENDS: &str = "
    WITH taken AS (
        SELECT id, claim_token, send_payload
        FROM deliveries
        WHERE send_payload IS NOT NULL AND state = 'sending' AND claim_token IS NOT NULL AND lease_until > $1
        ORDER BY id
        LIMIT $2
        FOR UPDATE SKIP LOCKED
    )
    UPDATE deliveries
    SET send_payload = NULL, lease_until = $3
    FROM taken
    WHERE deliveries.id = taken.id
    RETURNING deliveries.id, taken.claim_token, taken.send_payload";

/// Records the outcome on the claim that was taken; false when the claim was released meanwhile. Renews the lease, so
/// the row stays out of every reclaim until PHP completes it.
pub async fn record_send_outcome(
    pool: &PgPool,
    delivery_id: i64,
    claim_token: Uuid,
    outcome: &SendOutcome,
) -> Result<bool, DbError> {
    let stored = json!({
        "status": outcome.status, "reason": outcome.reason, "diagnosis": outcome.diagnosis,
        "provider_message_id": outcome.provider_message_id,
        "at": outcome.at.to_rfc3339_opts(SecondsFormat::Micros, true),
    });
    let updated = sqlx::query(
        "UPDATE deliveries SET send_outcome = $3, lease_until = $4
         WHERE id = $1 AND claim_token = $2 AND state = 'sending' AND send_outcome IS NULL",
    )
    .bind(delivery_id)
    .bind(claim_token)
    .bind(stored)
    .bind(outcome.at + Duration::seconds(DELIVERY_LEASE_SECONDS))
    .execute(pool)
    .await?;
    Ok(updated.rows_affected() == 1)
}
