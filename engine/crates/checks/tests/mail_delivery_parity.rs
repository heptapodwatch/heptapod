//! The Rust port against the cases addons/mail_delivery/tests/Feature/MailDeliveryParityTest.php runs against PHP.

use std::sync::Arc;

use chrono::{DateTime, Duration, Utc};
use heptapod_checks::mail_delivery::{
    MailDeliveryError, execute_mail_delivery, mail_delivery_available,
};
use heptapod_core::{CheckContext, CheckKey, PolicyRefusals};
use heptapod_db::{DbConfig, RunOutcome};
use serde_json::{Value, json};
use sqlx::PgPool;
use uuid::Uuid;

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
async fn create_check(pool: &PgPool) -> (i64, i64, i64) {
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
        "INSERT INTO sites (client_id, url, friendly_name, group_name, badge_id, icon_backing, created_at, updated_at)
         VALUES ($1, $2, $3, '', $4, 'none', NOW(), NOW()) RETURNING id",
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
         VALUES ($1, 'mail_delivery', '{}'::jsonb, true, 300, 1, NOW(), 'pending', '{}'::jsonb, 0, false, 0, NOW(), NOW())
         RETURNING id",
    )
    .bind(site_id)
    .fetch_one(pool)
    .await
    .unwrap();
    (client_id, site_id, check_id)
}

async fn delete_client(pool: &PgPool, client_id: i64, site_id: i64) {
    for (sql, id) in [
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
        let (client_id, site_id, check_id) = create_check(&pool).await;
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
        let watching_since: Option<DateTime<Utc>> = sqlx::query_scalar(
            "SELECT watching_since FROM mail_delivery_inboxes WHERE check_id = $1",
        )
        .bind(check_id)
        .fetch_optional(&pool)
        .await
        .unwrap()
        .flatten();
        delete_client(&pool, client_id, site_id).await;

        assert_eq!(actual, case["expected"], "{name}");
        assert_eq!(
            watching_since.map(|w| w.format("%Y-%m-%dT%H:%M:%S%.6f+00:00").to_string()),
            case["watching_since"].as_str().map(ToOwned::to_owned),
            "{name}: watching_since"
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
            r#"DELETE FROM settings WHERE ("group", name) IN (('features', 'mail_delivery'), ('instance', 'canary_mail_address'), ('canary_mail_relay', 'secret'))"#,
        )
        .execute(&mut *tx)
        .await
        .unwrap();
        let secret = if case["relay_secret"].as_bool().unwrap() {
            json!("eyJpdiI6ImVuY3J5cHRlZCJ9")
        } else {
            Value::Null
        };
        let mut rows = vec![
            (
                "instance",
                "canary_mail_address",
                case["canary_mail_address"].clone(),
            ),
            ("canary_mail_relay", "secret", secret),
        ];
        if !case["owner_toggle"].is_null() {
            rows.push(("features", "mail_delivery", case["owner_toggle"].clone()));
        }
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

        let available = mail_delivery_available(&mut *tx, case["environment"].as_bool().unwrap())
            .await
            .unwrap();
        tx.rollback().await.unwrap();

        assert_eq!(available, case["available"].as_bool().unwrap(), "{name}");
    }
}
