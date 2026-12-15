//! The engine's half of notification delivery against the real schema (PHP's migrations, `heptapod_test`): an approval
//! is taken once, an expired approval stays PHP's, and an outcome lands only on the claim that was taken.

use chrono::{DateTime, Duration, SubsecRound, Utc};
use heptapod_db::DbConfig;
use heptapod_db::deliveries::{
    DELIVERY_LEASE_SECONDS, SendOutcome, TAKE_APPROVED_SENDS, record_send_outcome,
    take_approved_sends,
};
use sqlx::{AssertSqlSafe, PgPool};
use uuid::Uuid;

async fn test_pool() -> Option<PgPool> {
    let cfg = DbConfig {
        host: std::env::var("TEST_DB_HOST").unwrap_or_else(|_| "postgres".to_owned()),
        port: std::env::var("TEST_DB_PORT")
            .ok()
            .and_then(|v| v.parse().ok())
            .unwrap_or(5432),
        database: std::env::var("TEST_DB_DATABASE").unwrap_or_else(|_| "heptapod_test".to_owned()),
        username: std::env::var("TEST_DB_USERNAME").unwrap_or_else(|_| "heptapod".to_owned()),
        password: std::env::var("TEST_DB_PASSWORD").unwrap_or_else(|_| "secret".to_owned()),
        sslmode: "disable".to_owned(),
        statement_timeout: "30s".to_owned(),
        pool_max_connections: 4,
    };
    cfg.connect_pool().await.ok()
}

/// One approved delivery: a claim in Sending with its lease and an (opaque) encrypted payload.
struct Approval {
    event_id: i64,
    destination_id: i64,
    delivery_id: i64,
    claim_token: Uuid,
}

impl Approval {
    async fn create(pool: &PgPool, now: DateTime<Utc>, lease_until: DateTime<Utc>) -> Self {
        let event_id: i64 = sqlx::query_scalar(
            "INSERT INTO events (occurred_at, type, payload, suppressed, suppression_evaluated_at)
             VALUES ($1, 'notification.digest', '{}'::jsonb, false, $1) RETURNING id",
        )
        .bind(now)
        .fetch_one(pool)
        .await
        .unwrap();
        let destination_id: i64 = sqlx::query_scalar(
            "INSERT INTO notification_destinations (label, channel, config, recipient_kind, locale)
             VALUES ('Engine test', 'webhook', '{}'::jsonb, 'team', 'en') RETURNING id",
        )
        .fetch_one(pool)
        .await
        .unwrap();
        let claim_token = Uuid::new_v4();
        let delivery_id: i64 = sqlx::query_scalar(
            "INSERT INTO deliveries (event_id, destination_id, state, attempts, next_attempt_at, suppression_evaluated_at,
                 claim_token, lease_until, send_payload)
             VALUES ($1, $2, 'sending', 1, $3, $3, $4, $5, 'encrypted-payload') RETURNING id",
        )
        .bind(event_id)
        .bind(destination_id)
        .bind(now)
        .bind(claim_token)
        .bind(lease_until)
        .fetch_one(pool)
        .await
        .unwrap();
        Self {
            event_id,
            destination_id,
            delivery_id,
            claim_token,
        }
    }

    async fn row(
        &self,
        pool: &PgPool,
    ) -> (Option<String>, Option<serde_json::Value>, DateTime<Utc>) {
        sqlx::query_as(
            "SELECT send_payload, send_outcome, lease_until FROM deliveries WHERE id = $1",
        )
        .bind(self.delivery_id)
        .fetch_one(pool)
        .await
        .unwrap()
    }

    async fn cleanup(&self, pool: &PgPool) {
        sqlx::query("DELETE FROM deliveries WHERE id = $1")
            .bind(self.delivery_id)
            .execute(pool)
            .await
            .unwrap();
        sqlx::query("DELETE FROM events WHERE id = $1")
            .bind(self.event_id)
            .execute(pool)
            .await
            .unwrap();
        sqlx::query("DELETE FROM notification_destinations WHERE id = $1")
            .bind(self.destination_id)
            .execute(pool)
            .await
            .unwrap();
    }
}

fn sent_at(at: DateTime<Utc>) -> SendOutcome {
    SendOutcome {
        status: "sent",
        reason: None,
        diagnosis: None,
        provider_message_id: Some("queued-1".to_owned()),
        at,
    }
}

#[tokio::test]
async fn takes_an_approval_once_and_records_its_outcome_only_on_the_taken_claim() {
    let pool = test_pool()
        .await
        .expect("postgres heptapod_test unreachable");
    // Far in the future, so the other approvals of a shared test database never come first.
    let now = (Utc::now() + Duration::days(36500)).trunc_subsecs(6);
    let approval = Approval::create(&pool, now, now + Duration::seconds(60)).await;

    let taken: Vec<_> = take_approved_sends(&pool, now, 1000)
        .await
        .unwrap()
        .into_iter()
        .filter(|send| send.delivery_id == approval.delivery_id)
        .collect();
    assert_eq!(taken.len(), 1);
    assert_eq!(taken[0].claim_token, approval.claim_token);
    assert_eq!(taken[0].payload, "encrypted-payload");
    let (payload, outcome, lease) = approval.row(&pool).await;
    assert_eq!(payload, None);
    assert_eq!(outcome, None);
    assert_eq!(lease, now + Duration::seconds(DELIVERY_LEASE_SECONDS));
    // Taken once: a second pass finds nothing to send.
    assert!(
        take_approved_sends(&pool, now, 1000)
            .await
            .unwrap()
            .iter()
            .all(|send| send.delivery_id != approval.delivery_id)
    );

    let at = now + Duration::seconds(2);
    assert!(
        !record_send_outcome(&pool, approval.delivery_id, Uuid::new_v4(), &sent_at(at))
            .await
            .unwrap(),
        "a released claim records nothing"
    );
    assert!(
        record_send_outcome(
            &pool,
            approval.delivery_id,
            approval.claim_token,
            &sent_at(at)
        )
        .await
        .unwrap()
    );
    let (_, outcome, lease) = approval.row(&pool).await;
    let outcome = outcome.unwrap();
    assert_eq!(outcome["status"], "sent");
    assert_eq!(outcome["provider_message_id"], "queued-1");
    assert_eq!(
        DateTime::parse_from_rfc3339(outcome["at"].as_str().unwrap()).unwrap(),
        at
    );
    assert_eq!(lease, at + Duration::seconds(DELIVERY_LEASE_SECONDS));
    assert!(
        !record_send_outcome(
            &pool,
            approval.delivery_id,
            approval.claim_token,
            &sent_at(at)
        )
        .await
        .unwrap(),
        "an outcome waiting for completion is never replaced"
    );
    approval.cleanup(&pool).await;
}

#[tokio::test]
async fn leaves_an_approval_whose_lease_ran_out_to_php() {
    let pool = test_pool()
        .await
        .expect("postgres heptapod_test unreachable");
    let now = (Utc::now() + Duration::days(36501)).trunc_subsecs(6);
    let approval = Approval::create(&pool, now, now).await;

    let taken = take_approved_sends(&pool, now, 1000).await.unwrap();

    assert!(
        taken
            .iter()
            .all(|send| send.delivery_id != approval.delivery_id)
    );
    assert_eq!(
        approval.row(&pool).await.0.as_deref(),
        Some("encrypted-payload")
    );
    approval.cleanup(&pool).await;
}

#[tokio::test]
async fn reads_the_pickup_through_its_partial_index() {
    let pool = test_pool()
        .await
        .expect("postgres heptapod_test unreachable");
    let mut tx = pool.begin().await.unwrap();
    // The planner picks the index only when it is cheaper; on a small table force the choice it makes at volume.
    sqlx::query("SET LOCAL enable_seqscan = off")
        .execute(&mut *tx)
        .await
        .unwrap();
    let explain = format!("EXPLAIN {TAKE_APPROVED_SENDS}");
    let plan: Vec<String> = sqlx::query_scalar(AssertSqlSafe(explain.as_str()))
        .bind(Utc::now())
        .bind(20_i64)
        .bind(Utc::now())
        .fetch_all(&mut *tx)
        .await
        .unwrap();
    tx.rollback().await.unwrap();
    assert!(
        plan.iter()
            .any(|line| line.contains("deliveries_send_payload_pickup")),
        "{plan:#?}"
    );
}
