//! The mail delivery check against the shared cases in addons/mail_delivery/tests/Fixtures/parity.json.

use std::sync::Arc;

use chrono::{DateTime, Duration, Utc};
use std::collections::BTreeMap;

use heptapod_checks::mail_delivery::{MailDeliveryError, execute_mail_delivery};
use heptapod_core::{
    CheckContext, CheckKey, CheckOutcome, LaravelEncrypter, PolicyRefusals, RunResult,
};
use heptapod_db::{
    CheckTypeAvailability, DbClaimService, DbConfig, DbResultRecorder, LiveSignalPublisher,
    NoopFinalizer, RecordableRun, RunOutcome,
};
use serde_json::{Value, json};
use sqlx::PgPool;
use uuid::Uuid;

/// `watching_since` and `evaluated_at` of an inbox.
type InboxClocks = (Option<DateTime<Utc>>, Option<DateTime<Utc>>);

const FIXTURE: &str = include_str!("../../../../addons/mail_delivery/tests/Fixtures/parity.json");

async fn test_pool() -> PgPool {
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
    cfg.connect_pool()
        .await
        .expect("postgres heptapod_test unreachable")
}

fn fixture_encrypter() -> LaravelEncrypter {
    let fixture: Value = serde_json::from_str(FIXTURE).unwrap();
    LaravelEncrypter::from_env_strings(fixture["app_key"].as_str().unwrap(), None).unwrap()
}

fn cases(group: &str) -> Vec<Value> {
    let fixture: Value = serde_json::from_str(FIXTURE).unwrap();
    fixture[group].as_array().unwrap().clone()
}

fn at(value: &Value) -> Option<DateTime<Utc>> {
    value
        .as_str()
        .map(|s| DateTime::parse_from_rfc3339(s).unwrap().with_timezone(&Utc))
}

/// A client, site and mail delivery check of its own; `delete_client` removes them and, by cascade, the inbox.
async fn create_check(pool: &PgPool, check_type: CheckKey) -> (i64, i64, i64) {
    let suffix = Uuid::new_v4().simple().to_string();
    let client_id: i64 = sqlx::query_scalar(
        "INSERT INTO clients (name, slug, locale, is_internal, created_at, updated_at)
         VALUES ($1, $2, 'en', false, NOW(), NOW()) RETURNING id",
    )
    .bind(format!("Mail Parity {suffix}"))
    .bind(format!("mail-parity-{suffix}"))
    .fetch_one(pool)
    .await
    .unwrap();
    let site_id: i64 = sqlx::query_scalar(
        "INSERT INTO sites (client_id, url, url_key, friendly_name, group_name, badge_id, icon_backing, created_at, updated_at)
         VALUES ($1, $2::text, encode(sha256(convert_to($2::text, 'UTF8')), 'hex'), $3, '', $4, 'none', NOW(), NOW()) RETURNING id",
    )
    .bind(client_id)
    .bind(format!("https://mail-parity-{suffix}.example.test"))
    .bind(format!("Mail Parity {suffix}"))
    .bind(Uuid::new_v4())
    .fetch_one(pool)
    .await
    .unwrap();
    let check_id: i64 = sqlx::query_scalar(
        "INSERT INTO checks (site_id, type, config, enabled, interval_seconds, failure_threshold, next_run_at,
             latest_run_result, summary_params, consecutive_failures, manual_run, lost_attempts, created_at, updated_at)
         VALUES ($1, $2, '{}'::jsonb, true, 300, 1, NOW(), 'pending', '{}'::jsonb, 0, false, 0, NOW(), NOW())
         RETURNING id",
    )
    .bind(site_id)
    .bind(check_type.as_str())
    .fetch_one(pool)
    .await
    .unwrap();
    (client_id, site_id, check_id)
}

async fn delete_client(pool: &PgPool, client_id: i64, site_id: i64) {
    for (sql, id) in [
        (
            "DELETE FROM check_run_attempts WHERE check_id IN (SELECT id FROM checks WHERE site_id = $1)",
            site_id,
        ),
        ("DELETE FROM checks WHERE site_id = $1", site_id),
        ("DELETE FROM sites WHERE id = $1", site_id),
        ("DELETE FROM clients WHERE id = $1", client_id),
    ] {
        sqlx::query(sql).bind(id).execute(pool).await.unwrap();
    }
}

#[tokio::test]
async fn evaluates_the_shared_parity_cases() {
    let pool = test_pool().await;
    for case in cases("evaluations") {
        let name = case["name"].as_str().unwrap();
        let (client_id, site_id, check_id) = create_check(&pool, CheckKey::MailDelivery).await;
        if let Some(inbox) = case["inbox"].as_object() {
            sqlx::query(
                "INSERT INTO mail_delivery_inboxes (check_id, last_mail, last_mail_at, watching_since, evaluated_at)
                 VALUES ($1, $2, $3, $4, $5)",
            )
            .bind(check_id)
            .bind(Some(&inbox["last_mail"]).filter(|mail| !mail.is_null()))
            .bind(at(&inbox["last_mail_at"]))
            .bind(at(&inbox["watching_since"]))
            .bind(at(&inbox["evaluated_at"]))
            .execute(&pool)
            .await
            .unwrap();
        }
        let started_at = at(&case["started_at"]).unwrap();
        let context = CheckContext {
            site_id,
            check_id,
            check_type: CheckKey::MailDelivery,
            run_id: 101,
            claim_token: Uuid::new_v4(),
            url: "https://example.com".to_owned(),
            started_at,
            deadline: started_at + Duration::seconds(10),
            next_run_at: started_at + Duration::seconds(300),
            interval_seconds: 300,
            config: case["config"].clone(),
            secrets: Vec::new(),
            crawler_headers: Vec::new(),
            previous: None,
            manual_run: false,
            confirms_alert: false,
            acceptance_revision: None,
            policy_refusals: Arc::new(PolicyRefusals::new()),
        };

        let actual = match execute_mail_delivery(&pool, &context).await {
            Ok(RunOutcome::NoResult(reason)) => json!({ "no_result": reason.as_str() }),
            Ok(RunOutcome::Completed(outcome)) => json!({
                "result": outcome.result.as_str(),
                "summary": outcome.summary,
                "summary_params": outcome.summary_params,
                "metrics": outcome.metrics,
            }),
            Err(MailDeliveryError::InvalidConfig(_)) => json!({ "config_invalid": true }),
            Err(err) => panic!("{name}: {err}"),
        };
        let clocks: Option<InboxClocks> = sqlx::query_as(
            "SELECT watching_since, evaluated_at FROM mail_delivery_inboxes WHERE check_id = $1",
        )
        .bind(check_id)
        .fetch_optional(&pool)
        .await
        .unwrap();
        let (watching_since, evaluated_at) = clocks.unwrap_or_default();
        delete_client(&pool, client_id, site_id).await;

        assert_eq!(actual, case["expected"], "{name}");
        assert_eq!(
            watching_since.map(|w| w.format("%Y-%m-%dT%H:%M:%S%.6f+00:00").to_string()),
            case["watching_since"].as_str().map(ToOwned::to_owned),
            "{name}: watching_since"
        );
        assert_eq!(
            evaluated_at.map(|w| w.format("%Y-%m-%dT%H:%M:%S%.6f+00:00").to_string()),
            case["evaluated_at"].as_str().map(ToOwned::to_owned),
            "{name}: evaluated_at"
        );
    }
}

#[tokio::test]
async fn reports_the_shared_availability_cases() {
    let pool = test_pool().await;
    for case in cases("availability") {
        let name = case["name"].as_str().unwrap();
        // Every case rolls back, so the shared settings rows stay as they were.
        let mut tx = pool.begin().await.unwrap();
        sqlx::query(
            r#"DELETE FROM settings WHERE ("group", name) IN (('instance', 'canary_mail_address'), ('canary_mail_relay', 'secret'))"#,
        )
        .execute(&mut *tx)
        .await
        .unwrap();
        let rows = [
            (
                "instance",
                "canary_mail_address",
                case["canary_mail_address"].clone(),
            ),
            ("canary_mail_relay", "secret", case["relay_secret"].clone()),
        ];
        for (group, key, payload) in rows {
            sqlx::query(
                r#"INSERT INTO settings ("group", name, locked, payload, created_at, updated_at) VALUES ($1, $2, false, $3::json, NOW(), NOW())"#,
            )
            .bind(group)
            .bind(key)
            .bind(payload.to_string())
            .execute(&mut *tx)
            .await
            .unwrap();
        }

        let available = CheckTypeAvailability::new(true, &fixture_encrypter())
            .is_available(&mut tx, CheckKey::MailDelivery)
            .await
            .unwrap();
        tx.rollback().await.unwrap();

        assert_eq!(available, case["available"].as_bool().unwrap(), "{name}");
    }
}

/// Without a canary address and relay secret (a freshly migrated instance), as PHP's Check::isActive(): a due check stays
/// unclaimed, a queued attempt (a "Run now" from before the relay was cleared) ends `skipped/check_unavailable` at its
/// start, and a run that was already executing is not recorded, so no failure either.
#[tokio::test]
async fn never_claims_starts_or_records_an_unavailable_type() {
    let pool = test_pool().await;
    let encrypter = fixture_encrypter();
    let availability = CheckTypeAvailability::new(true, &encrypter);
    let mut conn = pool.acquire().await.unwrap();
    assert!(
        !availability
            .is_available(&mut conn, CheckKey::MailDelivery)
            .await
            .unwrap(),
        "the test database must have no mail canary set up"
    );
    drop(conn);
    assert_never_claims_starts_or_records(&pool, CheckKey::MailDelivery, availability).await;
}

/// LighthouseCheck::availability(): the same with HEPTAPOD_BROWSER_ENABLED off.
#[tokio::test]
async fn never_claims_starts_or_records_a_lighthouse_check_while_the_browser_is_off() {
    let pool = test_pool().await;
    let encrypter = fixture_encrypter();
    let availability = CheckTypeAvailability::new(false, &encrypter);
    assert_never_claims_starts_or_records(&pool, CheckKey::Lighthouse, availability).await;
}

async fn assert_never_claims_starts_or_records(
    pool: &PgPool,
    check_type: CheckKey,
    availability: CheckTypeAvailability,
) {
    let pool = pool.clone();
    let encrypter = fixture_encrypter();
    let (client_id, site_id, check_id) = create_check(&pool, check_type).await;
    let claims = DbClaimService::new(
        pool.clone(),
        LiveSignalPublisher::noop(),
        availability.clone(),
    );

    let claimed = claims
        .dispatch_due(&[check_type], 10, None, &NoopFinalizer)
        .await
        .unwrap();

    let queued = Uuid::new_v4();
    claim(&pool, check_id, check_type, queued, "queued").await;
    let started = claims
        .start_attempt(&encrypter, check_id, queued, Utc::now())
        .await
        .unwrap();
    let after_start = attempt_state(&pool, check_id, queued).await;

    let running = Uuid::new_v4();
    claim(&pool, check_id, check_type, running, "running").await;
    let recorded = DbResultRecorder::new(
        pool.clone(),
        encrypter,
        30,
        LiveSignalPublisher::noop(),
        availability,
    )
    .record(
        &RecordableRun {
            check_id,
            claim_token: running,
            started_at: Utc::now() - Duration::seconds(1),
            ended_at: Utc::now(),
            outcome: Some(RunOutcome::Completed(Box::new(CheckOutcome::new(
                RunResult::Succeeded,
                "mail_delivery.received",
                BTreeMap::new(),
                Some(json!({ "seconds_since_last_mail": 60 })),
            )))),
            acceptance_revision: None,
        },
        &NoopFinalizer,
    )
    .await
    .unwrap();
    let after_record = attempt_state(&pool, check_id, running).await;
    let runs: i64 = sqlx::query_scalar("SELECT count(*) FROM check_runs WHERE check_id = $1")
        .bind(check_id)
        .fetch_one(&pool)
        .await
        .unwrap();
    delete_client(&pool, client_id, site_id).await;

    assert!(
        claimed.iter().all(|c| c.check_id != check_id),
        "a due {check_type} check of an unavailable type was claimed"
    );
    assert!(started.is_none());
    assert_eq!(
        after_start,
        (
            "skipped".to_owned(),
            Some("check_unavailable".to_owned()),
            false
        )
    );
    assert!(!recorded.accepted);
    assert_eq!(
        after_record,
        (
            "skipped".to_owned(),
            Some("check_unavailable".to_owned()),
            false
        )
    );
    assert_eq!(runs, 0);
}

/// Claims the check with a `queued` attempt, as PHP's ClaimService does, and for `running` also starts it.
async fn claim(pool: &PgPool, check_id: i64, check_type: CheckKey, token: Uuid, phase: &str) {
    let started = (phase == "running").then(Utc::now);
    sqlx::query(
        "UPDATE checks SET claim_token = $2, dispatched_at = NOW(), lease_expires_at = NOW() + interval '60 seconds',
             run_started_at = $3, active_run_id = CASE WHEN $3::timestamptz IS NULL THEN NULL ELSE nextval('check_runs_id_seq') END
         WHERE id = $1",
    )
    .bind(check_id)
    .bind(token)
    .bind(started)
    .execute(pool)
    .await
    .unwrap();
    sqlx::query(
        "INSERT INTO check_run_attempts (check_id, claim_token, phase, queue, origin, requested_at, due_at, started_at)
         VALUES ($1, $2, $3, $5, 'system', NOW(), NOW(), $4)",
    )
    .bind(check_id)
    .bind(token.to_string())
    .bind(phase)
    .bind(started)
    .bind(check_type.queue())
    .execute(pool)
    .await
    .unwrap();
}

/// The attempt's phase and note, and whether the check still holds a claim.
async fn attempt_state(
    pool: &PgPool,
    check_id: i64,
    token: Uuid,
) -> (String, Option<String>, bool) {
    sqlx::query_as(
        "SELECT a.phase, a.note, c.claim_token IS NOT NULL
         FROM check_run_attempts a JOIN checks c ON c.id = a.check_id
         WHERE a.check_id = $1 AND a.claim_token = $2",
    )
    .bind(check_id)
    .bind(token.to_string())
    .fetch_one(pool)
    .await
    .unwrap()
}
