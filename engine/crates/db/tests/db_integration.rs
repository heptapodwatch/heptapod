use std::collections::BTreeMap;
use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use chrono::{Duration, Utc};
use heptapod_core::{
    CheckKey, CheckOutcome, CheckResult, LaravelEncrypter, NoResultReason, RunReference, RunResult,
};
use heptapod_db::{
    AttemptControl, BoxFuture, DbClaimService, DbConfig, DbError, DbHistoryReader,
    DbResultRecorder, HistoryWindow, LiveSignalPublisher, NoopFinalizer, PersistenceFinalizer,
    RecordableRun, RunOutcome,
};
use serde_json::json;
use sqlx::{PgPool, Postgres, Transaction};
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
    };
    cfg.connect_pool(4).await.ok()
}

fn test_encrypter() -> LaravelEncrypter {
    LaravelEncrypter::from_raw_keys(vec![[7u8; 32]]).unwrap()
}

struct TestFixture {
    client_id: i64,
    site_id: i64,
}

impl TestFixture {
    async fn create(pool: &PgPool) -> Self {
        let suffix = Uuid::new_v4().simple().to_string();
        let client_id: i64 = sqlx::query_scalar(
            r#"
            INSERT INTO clients (name, slug, locale, is_internal, created_at, updated_at)
            VALUES ($1, $2, 'en', false, NOW(), NOW())
            RETURNING id
            "#,
        )
        .bind(format!("Rust Test Client {suffix}"))
        .bind(format!("rust-test-{suffix}"))
        .fetch_one(pool)
        .await
        .unwrap();

        let site_id: i64 = sqlx::query_scalar(
            r#"
            INSERT INTO sites (client_id, url, friendly_name, group_name, badge_id, icon_backing, created_at, updated_at)
            VALUES ($1, $2, $3, '', $4, 'none', NOW(), NOW())
            RETURNING id
            "#,
        )
        .bind(client_id)
        .bind(format!("https://rust-test-{suffix}.example.test/?api_key=secret1234"))
        .bind(format!("Rust Site {suffix}"))
        .bind(Uuid::new_v4())
        .fetch_one(pool)
        .await
        .unwrap();

        Self { client_id, site_id }
    }

    async fn add_check(
        &self,
        pool: &PgPool,
        check_type: CheckKey,
        interval_seconds: i32,
        failure_threshold: i32,
        next_run_at: chrono::DateTime<Utc>,
    ) -> i64 {
        sqlx::query_scalar(
            r#"
            INSERT INTO checks (
                site_id, type, config, enabled, interval_seconds, failure_threshold,
                next_run_at, latest_run_result, summary_params, consecutive_failures,
                manual_run, lost_attempts, created_at, updated_at
            )
            VALUES ($1, $2, '{}'::jsonb, true, $3, $4, $5, 'pending', '{}'::jsonb, 0, false, 0, NOW(), NOW())
            RETURNING id
            "#,
        )
        .bind(self.site_id)
        .bind(check_type.as_str())
        .bind(interval_seconds)
        .bind(failure_threshold)
        .bind(next_run_at)
        .fetch_one(pool)
        .await
        .unwrap()
    }

    async fn cleanup(&self, pool: &PgPool) {
        let _ = sqlx::query("DELETE FROM events WHERE site_id = $1")
            .bind(self.site_id)
            .execute(pool)
            .await;
        let _ = sqlx::query(
            "DELETE FROM maintenance_periods WHERE target_type = 'site' AND target_id = $1",
        )
        .bind(self.site_id)
        .execute(pool)
        .await;
        let _ = sqlx::query("DELETE FROM sites WHERE id = $1")
            .bind(self.site_id)
            .execute(pool)
            .await;
        let _ = sqlx::query("DELETE FROM clients WHERE id = $1")
            .bind(self.client_id)
            .execute(pool)
            .await;
    }
}

struct CountingFinalizer {
    finalized: Arc<AtomicUsize>,
    discarded: Arc<AtomicUsize>,
}

impl CountingFinalizer {
    fn new() -> Self {
        Self {
            finalized: Arc::new(AtomicUsize::new(0)),
            discarded: Arc::new(AtomicUsize::new(0)),
        }
    }
}

impl PersistenceFinalizer for CountingFinalizer {
    fn finalize<'a>(
        &'a self,
        _tx: &'a mut Transaction<'_, Postgres>,
        _run: RunReference,
        _claim_token: Uuid,
    ) -> BoxFuture<'a, Result<(), DbError>> {
        self.finalized.fetch_add(1, Ordering::SeqCst);
        Box::pin(async { Ok(()) })
    }

    fn discard<'a>(
        &'a self,
        _tx: &'a mut Transaction<'_, Postgres>,
        _run_id: i64,
        _claim_token: Uuid,
    ) -> BoxFuture<'a, Result<(), DbError>> {
        self.discarded.fetch_add(1, Ordering::SeqCst);
        Box::pin(async { Ok(()) })
    }
}

#[tokio::test]
async fn heartbeat_claim_start_record_incident_history_lifecycle() {
    let Some(pool) = test_pool().await else {
        eprintln!("skipping db_integration: postgres heptapod_test unreachable");
        return;
    };

    let hb_id = format!("rust-test-hb-{}", Uuid::new_v4().simple());
    let hb_now = DbClaimService::record_heartbeat(&pool, &hb_id)
        .await
        .unwrap();
    let db_now = DbClaimService::db_now(&pool).await.unwrap();
    assert!(db_now >= hb_now);

    let fixture = TestFixture::create(&pool).await;
    let due_at = db_now - Duration::seconds(10);
    let check_id = fixture
        .add_check(&pool, CheckKey::Uptime, 60, 2, due_at)
        .await;

    let claims = DbClaimService::with_defaults(pool.clone());
    let recorder = DbResultRecorder::with_defaults(pool.clone(), test_encrypter());
    let enc = test_encrypter();
    let finalizer = CountingFinalizer::new();

    // 1. Dispatch due check.
    let claimed = claims
        .dispatch_due(&[CheckKey::Uptime], 100, Some(db_now), &NoopFinalizer)
        .await
        .unwrap();
    let mine = claimed
        .iter()
        .find(|c| c.check_id == check_id)
        .expect("our due uptime check must be claimed");

    // 2. fetch_queued_for_rust sees it before start_attempt.
    let queued = claims
        .fetch_queued_for_rust(&[CheckKey::Uptime], 100)
        .await
        .unwrap();
    assert!(
        queued
            .iter()
            .any(|c| c.check_id == check_id && c.claim_token == mine.claim_token)
    );

    // 3. Start attempt & verify AttemptControl liveness + progress.
    let t0 = db_now;
    let ctx = claims
        .start_attempt(&enc, check_id, mine.claim_token, t0)
        .await
        .unwrap()
        .expect("start_attempt should yield CheckContext");
    assert_eq!(ctx.check_id, check_id);
    assert!(ctx.previous.is_none());

    let control = AttemptControl::new(
        pool.clone(),
        check_id,
        mine.claim_token,
        LiveSignalPublisher::noop(),
    );
    control.assert_active().await.unwrap();
    control.report_progress(1, 2, "probing").await.unwrap();

    // 4. Record first failure (threshold=2 -> no incident yet).
    let mut outcome1 = CheckOutcome::new(
        RunResult::Failed,
        "causes.http",
        BTreeMap::from([("status".to_owned(), json!(503))]),
        Some(json!({"http_status": 503, "total_time_ms": 120})),
    );
    outcome1.evidence = Some(json!({"final_url": "https://example.test/?token=supersecret99"}));
    let rec1 = recorder
        .record(
            &RecordableRun {
                check_id,
                claim_token: mine.claim_token,
                started_at: t0,
                ended_at: t0 + Duration::milliseconds(200),
                outcome: Some(RunOutcome::Completed(Box::new(outcome1))),
                acceptance_revision: None,
            },
            &finalizer,
        )
        .await
        .unwrap();
    assert!(rec1.accepted);
    assert_eq!(rec1.run_id, Some(ctx.run_id));
    assert_eq!(finalizer.finalized.load(Ordering::SeqCst), 1);

    // Check attempt was updated AFTER check_runs insert.
    let (phase, attempt_run_id): (String, Option<i64>) =
        sqlx::query_as("SELECT phase, check_run_id FROM check_run_attempts WHERE claim_token = $1")
            .bind(mine.claim_token.to_string())
            .fetch_one(&pool)
            .await
            .unwrap();
    assert_eq!(phase, "failed");
    assert_eq!(attempt_run_id, Some(ctx.run_id));

    // Verify redaction on stored check_run evidence (URL query in evidence is redacted).
    let stored_evidence: serde_json::Value =
        sqlx::query_scalar("SELECT evidence FROM check_runs WHERE id = $1 AND ended_at = $2")
            .bind(ctx.run_id)
            .bind(t0 + Duration::milliseconds(200))
            .fetch_one(&pool)
            .await
            .unwrap();
    assert_eq!(
        stored_evidence["final_url"],
        "https://example.test/?[redacted]"
    );

    // No incident opened yet on failure #1.
    let open_count: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM incidents WHERE check_id = $1 AND resolved_at IS NULL",
    )
    .bind(check_id)
    .fetch_one(&pool)
    .await
    .unwrap();
    assert_eq!(open_count, 0);

    // Stale retry with same claim_token is rejected cleanly.
    let stale = recorder
        .record(
            &RecordableRun {
                check_id,
                claim_token: mine.claim_token,
                started_at: t0,
                ended_at: t0 + Duration::milliseconds(250),
                outcome: Some(RunOutcome::NoResult(NoResultReason::PerformanceNoSamples)),
                acceptance_revision: None,
            },
            &NoopFinalizer,
        )
        .await
        .unwrap();
    assert!(!stale.accepted);

    // 5. Make check due again, claim & record failure #2 -> opens incident with UptimeAlertEpisode!
    let t1 = t0 + Duration::seconds(60);
    sqlx::query("UPDATE checks SET next_run_at = $2 WHERE id = $1")
        .bind(check_id)
        .bind(t1 - Duration::seconds(1))
        .execute(&pool)
        .await
        .unwrap();
    let claimed2 = claims
        .dispatch_due(&[CheckKey::Uptime], 100, Some(t1), &NoopFinalizer)
        .await
        .unwrap();
    let mine2 = claimed2.iter().find(|c| c.check_id == check_id).unwrap();
    let ctx2 = claims
        .start_attempt(&enc, check_id, mine2.claim_token, t1)
        .await
        .unwrap()
        .unwrap();
    assert_eq!(
        ctx2.previous.as_ref().map(|p| p.result),
        Some(CheckResult::Failed)
    );

    let outcome2 = CheckOutcome::new(
        RunResult::Failed,
        "causes.http",
        BTreeMap::from([("status".to_owned(), json!(503))]),
        Some(json!({"http_status": 503, "total_time_ms": 140})),
    );
    let rec2 = recorder
        .record(
            &RecordableRun {
                check_id,
                claim_token: mine2.claim_token,
                started_at: t1,
                ended_at: t1 + Duration::milliseconds(200),
                outcome: Some(RunOutcome::Completed(Box::new(outcome2))),
                acceptance_revision: None,
            },
            &finalizer,
        )
        .await
        .unwrap();
    assert!(rec2.accepted);

    let (inc_id, ep_started, ep_min, ep_checks): (
        i64,
        Option<chrono::DateTime<Utc>>,
        Option<i16>,
        Option<i16>,
    ) = sqlx::query_as(
        "SELECT id, alert_episode_started_at, alert_after_minutes, alert_recovery_checks FROM incidents WHERE check_id = $1 AND resolved_at IS NULL",
    )
    .bind(check_id)
    .fetch_one(&pool)
    .await
    .unwrap();
    assert!(ep_started.is_some());
    assert!(ep_min.is_some());
    assert!(ep_checks.is_some());

    // Verify incident.opened event has redacted site_url & snapshot fields.
    let (ev_site_url, ev_client_id, ev_check_type): (Option<String>, Option<i64>, Option<String>) =
        sqlx::query_as(
            "SELECT site_url, client_id, check_type FROM events WHERE incident_id = $1 AND type = 'incident.opened'",
        )
        .bind(inc_id)
        .fetch_one(&pool)
        .await
        .unwrap();
    let site_url = ev_site_url.unwrap();
    assert!(!site_url.contains("secret1234"));
    assert!(site_url.contains("[redacted]"));
    assert_eq!(ev_client_id, Some(fixture.client_id));
    assert_eq!(ev_check_type.as_deref(), Some("uptime"));

    // 6. Record recovery (Succeeded) -> resolves incident & updates history.
    let t2 = t1 + Duration::seconds(60);
    sqlx::query("UPDATE checks SET next_run_at = $2 WHERE id = $1")
        .bind(check_id)
        .bind(t2 - Duration::seconds(1))
        .execute(&pool)
        .await
        .unwrap();
    let claimed3 = claims
        .dispatch_due(&[CheckKey::Uptime], 100, Some(t2), &NoopFinalizer)
        .await
        .unwrap();
    let mine3 = claimed3.iter().find(|c| c.check_id == check_id).unwrap();
    let _ctx3 = claims
        .start_attempt(&enc, check_id, mine3.claim_token, t2)
        .await
        .unwrap()
        .unwrap();

    let outcome3 = CheckOutcome::new(
        RunResult::Succeeded,
        "causes.ok",
        BTreeMap::new(),
        Some(json!({"http_status": 200, "total_time_ms": 80})),
    );
    let rec3 = recorder
        .record(
            &RecordableRun {
                check_id,
                claim_token: mine3.claim_token,
                started_at: t2,
                ended_at: t2 + Duration::milliseconds(100),
                outcome: Some(RunOutcome::Completed(Box::new(outcome3))),
                acceptance_revision: None,
            },
            &finalizer,
        )
        .await
        .unwrap();
    assert!(rec3.accepted);

    let resolved: Option<chrono::DateTime<Utc>> =
        sqlx::query_scalar("SELECT resolved_at FROM incidents WHERE id = $1")
            .bind(inc_id)
            .fetch_one(&pool)
            .await
            .unwrap();
    assert!(resolved.is_some());

    // 7. Verify DbHistoryReader returns all 3 runs ascending and deduplicates overlapping windows.
    let interval = DbHistoryReader::uptime_interval_seconds(&pool, fixture.site_id)
        .await
        .unwrap();
    assert_eq!(interval, Some(60));

    let extra = [HistoryWindow {
        from: t0,
        until: t2 + Duration::seconds(5),
    }];
    let history = DbHistoryReader::read_runs(
        &pool,
        fixture.site_id,
        CheckKey::Uptime,
        t0,
        t2 + Duration::seconds(5),
        100,
        &extra,
    )
    .await
    .unwrap();
    assert_eq!(history.len(), 3);
    assert_eq!(history[0].result, RunResult::Failed);
    assert_eq!(history[1].result, RunResult::Failed);
    assert_eq!(history[2].result, RunResult::Succeeded);

    // Overflow check when limit == count (3).
    let overflow = DbHistoryReader::read_runs(
        &pool,
        fixture.site_id,
        CheckKey::Uptime,
        t0,
        t2 + Duration::seconds(5),
        3,
        &[],
    )
    .await;
    assert!(matches!(
        overflow,
        Err(DbError::HistoryOverflow {
            window: 0,
            limit: 3
        })
    ));

    // Clean up test rows.
    let _ = sqlx::query("DELETE FROM dispatcher_heartbeats WHERE id = $1")
        .bind(&hb_id)
        .execute(&pool)
        .await;
    fixture.cleanup(&pool).await;
}

#[tokio::test]
async fn cancellation_and_maintenance_suppression_work_against_postgres() {
    let Some(pool) = test_pool().await else {
        eprintln!("skipping db_integration: postgres heptapod_test unreachable");
        return;
    };

    let db_now = DbClaimService::db_now(&pool).await.unwrap();
    let fixture = TestFixture::create(&pool).await;
    let check_id = fixture
        .add_check(
            &pool,
            CheckKey::BrokenLinks,
            3600,
            1,
            db_now - Duration::seconds(5),
        )
        .await;

    let claims = DbClaimService::with_defaults(pool.clone());
    let recorder = DbResultRecorder::with_defaults(pool.clone(), test_encrypter());
    let enc = test_encrypter();
    let finalizer = CountingFinalizer::new();

    // 1. Test cancellation fence + discard hook.
    let claimed = claims
        .dispatch_due(&[CheckKey::BrokenLinks], 100, Some(db_now), &NoopFinalizer)
        .await
        .unwrap();
    let mine = claimed.iter().find(|c| c.check_id == check_id).unwrap();
    let _ctx = claims
        .start_attempt(&enc, check_id, mine.claim_token, db_now)
        .await
        .unwrap()
        .unwrap();

    sqlx::query("UPDATE check_run_attempts SET cancel_requested_at = $2 WHERE claim_token = $1")
        .bind(mine.claim_token.to_string())
        .bind(db_now)
        .execute(&pool)
        .await
        .unwrap();

    let control = AttemptControl::new(
        pool.clone(),
        check_id,
        mine.claim_token,
        LiveSignalPublisher::noop(),
    );
    assert!(matches!(
        control.assert_active().await,
        Err(DbError::Cancelled)
    ));

    let cancelled_rec = recorder
        .record(
            &RecordableRun {
                check_id,
                claim_token: mine.claim_token,
                started_at: db_now,
                ended_at: db_now + Duration::seconds(1),
                outcome: None,
                acceptance_revision: None,
            },
            &finalizer,
        )
        .await
        .unwrap();
    assert!(cancelled_rec.accepted);
    assert_eq!(cancelled_rec.run_id, None);
    assert_eq!(finalizer.discarded.load(Ordering::SeqCst), 1);

    // 2. Test maintenance window suppression & opened_during_maintenance_window_id.
    let maint_id: i64 = sqlx::query_scalar(
        r#"
        INSERT INTO maintenance_periods (
            target_type, target_id, name, starts_at, ends_at,
            mute_alerts, catch_up_at_end, created_at, updated_at
        )
        VALUES ('site', $1, 'Deploy window', $2, $3, true, true, NOW(), NOW())
        RETURNING id
        "#,
    )
    .bind(fixture.site_id)
    .bind(db_now - Duration::minutes(5))
    .bind(db_now + Duration::minutes(30))
    .fetch_one(&pool)
    .await
    .unwrap();

    let t1 = db_now + Duration::seconds(10);
    sqlx::query("UPDATE checks SET next_run_at = $2 WHERE id = $1")
        .bind(check_id)
        .bind(t1 - Duration::seconds(1))
        .execute(&pool)
        .await
        .unwrap();
    let claimed2 = claims
        .dispatch_due(&[CheckKey::BrokenLinks], 100, Some(t1), &NoopFinalizer)
        .await
        .unwrap();
    let mine2 = claimed2.iter().find(|c| c.check_id == check_id).unwrap();
    let _ctx2 = claims
        .start_attempt(&enc, check_id, mine2.claim_token, t1)
        .await
        .unwrap()
        .unwrap();

    let outcome = CheckOutcome::new(
        RunResult::Failed,
        "broken_links.found",
        BTreeMap::new(),
        Some(json!({"broken_count": 3})),
    );
    let rec2 = recorder
        .record(
            &RecordableRun {
                check_id,
                claim_token: mine2.claim_token,
                started_at: t1,
                ended_at: t1 + Duration::seconds(1),
                outcome: Some(RunOutcome::Completed(Box::new(outcome))),
                acceptance_revision: None,
            },
            &NoopFinalizer,
        )
        .await
        .unwrap();
    assert!(rec2.accepted);

    let (opened_maint_id,): (Option<i64>,) = sqlx::query_as(
        "SELECT opened_during_maintenance_window_id FROM incidents WHERE check_id = $1 AND resolved_at IS NULL",
    )
    .bind(check_id)
    .fetch_one(&pool)
    .await
    .unwrap();
    assert_eq!(opened_maint_id, Some(maint_id));

    let (suppressed, reason): (bool, Option<String>) = sqlx::query_as(
        "SELECT suppressed, suppression_reason FROM events WHERE check_id = $1 AND type = 'incident.opened' LIMIT 1",
    )
    .bind(check_id)
    .fetch_one(&pool)
    .await
    .unwrap();
    assert!(suppressed);
    assert_eq!(reason.as_deref(), Some("maintenance"));

    fixture.cleanup(&pool).await;
}
