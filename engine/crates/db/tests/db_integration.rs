use std::collections::BTreeMap;
use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use chrono::{Duration, Utc};
use heptapod_core::{
    CheckKey, CheckOutcome, CheckResult, LaravelEncrypter, NoResultReason, RunReference, RunResult,
};
use heptapod_db::{
    AttemptControl, BoxFuture, DbClaimService, DbError, DbHistoryReader, DbResultRecorder,
    HistoryWindow, LiveSignalPublisher, NoopFinalizer, PersistenceFinalizer, RecordableRun,
    RunOutcome, wake_uptime_recoveries,
};
use serde_json::json;
use sqlx::{PgPool, Postgres, Transaction};
use uuid::Uuid;

mod common;
use common::test_pool;

/// The tests share one database, and `dispatch_due` claims every due check of a type, so a test running in parallel
/// can claim another test's check. Each test holds this lock for its whole run.
static SERIAL: std::sync::OnceLock<tokio::sync::Mutex<()>> = std::sync::OnceLock::new();

async fn serial() -> tokio::sync::MutexGuard<'static, ()> {
    SERIAL
        .get_or_init(|| tokio::sync::Mutex::new(()))
        .lock()
        .await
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
            INSERT INTO sites (client_id, url, url_key, friendly_name, group_name, badge_id, icon_backing, created_at, updated_at)
            VALUES ($1, $2::text, encode(sha256(convert_to($2::text, 'UTF8')), 'hex'), $3, '', $4, 'none', NOW(), NOW())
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
    let _serial = serial().await;
    let pool = test_pool().await;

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
async fn page_samples_take_the_first_run_of_each_slot_and_skip_runs_without_page_facts() {
    let _serial = serial().await;
    let pool = test_pool().await;
    let fixture = TestFixture::create(&pool).await;
    let until = DbClaimService::db_now(&pool).await.unwrap();
    let check_id = fixture
        .add_check(&pool, CheckKey::Uptime, 60, 2, until)
        .await;
    let page = json!({"page": {"url": "a"}});
    // One-hour slots: (minutes ago, size, evidence).
    for (minutes, size, evidence) in [
        (10, 1, &page),
        (50, 2, &page),
        (70, 3, &page),
        (110, 4, &json!({})),
        (170, 5, &json!({"page": null})),
        (230, 6, &page),
        (250, 7, &page),
    ] {
        sqlx::query(
            r#"
            INSERT INTO check_runs (check_id, check_type, result, started_at, ended_at, summary, metrics, evidence)
            VALUES ($1, 'uptime', 'succeeded', $2, $2, 'uptime.succeeded', $3, $4)
            "#,
        )
        .bind(check_id)
        .bind(until - Duration::minutes(minutes))
        .bind(json!({"body_size_in_bytes": size}))
        .bind(evidence)
        .execute(&pool)
        .await
        .unwrap();
    }

    let mut sizes: Vec<Option<u64>> =
        DbHistoryReader::uptime_page_samples(&pool, check_id, until, 4, 3600)
            .await
            .unwrap()
            .into_iter()
            .map(|sample| sample.body_size)
            .collect();
    sizes.sort_unstable();
    assert_eq!(sizes, vec![Some(2), Some(6)]);
    fixture.cleanup(&pool).await;
}

#[tokio::test]
async fn cancellation_and_maintenance_suppression_work_against_postgres() {
    let _serial = serial().await;
    let pool = test_pool().await;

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

/// An open (or resolved) Check error incident of `check_id`, reported by a maintenance catch-up emitted at
/// `catch_up_at`, and optionally one earlier run of the check (`run`: started, ended).
async fn catch_up_fixture(
    pool: &PgPool,
    fixture: &TestFixture,
    check_id: i64,
    catch_up_at: chrono::DateTime<Utc>,
    resolved: bool,
    run: Option<(chrono::DateTime<Utc>, chrono::DateTime<Utc>)>,
) {
    let opened_at = catch_up_at - Duration::minutes(30);
    let incident_id: i64 = sqlx::query_scalar(
        r#"
        INSERT INTO incidents (check_id, site_id, cause, opened_at, first_failure_at, evidence, resolved_at, created_at, updated_at)
        VALUES ($1, $2, 'errored', $3, $3, '{}'::jsonb, $4, NOW(), NOW())
        RETURNING id
        "#,
    )
    .bind(check_id)
    .bind(fixture.site_id)
    .bind(opened_at)
    .bind(resolved.then_some(catch_up_at - Duration::minutes(1)))
    .fetch_one(pool)
    .await
    .unwrap();
    let event_id: i64 = sqlx::query_scalar(
        r#"
        INSERT INTO events (occurred_at, type, site_id, check_id, incident_id, cause, payload, suppressed, suppression_evaluated_at,
            notification_routed_at, site_name, site_url, client_name, client_id)
        VALUES ($1, 'maintenance.catch_up', $2, $3, $4, 'errored', '{}'::jsonb, false, $1, $1, 'Rust site', 'https://rust.example.test', 'Rust client', $5)
        RETURNING id
        "#,
    )
    .bind(catch_up_at)
    .bind(fixture.site_id)
    .bind(check_id)
    .bind(incident_id)
    .bind(fixture.client_id)
    .fetch_one(pool)
    .await
    .unwrap();
    sqlx::query(
        "INSERT INTO maintenance_catch_up_incidents (event_id, incident_id) VALUES ($1, $2)",
    )
    .bind(event_id)
    .bind(incident_id)
    .execute(pool)
    .await
    .unwrap();
    if let Some((started_at, ended_at)) = run {
        sqlx::query(
            r#"
            INSERT INTO check_runs (check_id, check_type, result, started_at, ended_at, summary)
            VALUES ($1, 'uptime', 'failed', $2, $3, 'uptime.status')
            "#,
        )
        .bind(check_id)
        .bind(started_at)
        .bind(ended_at)
        .execute(pool)
        .await
        .unwrap();
    }
}

struct CatchUpCase(&'static str, bool, bool, Option<(i64, i64)>, bool);

/// The same cases as MaintenanceNotificationsTest "awaits a confirming run for a pending catch-up
/// exactly when the engine does": an uptime check, so only the catch-up can require the run.
#[tokio::test]
async fn awaits_a_confirming_run_for_a_pending_maintenance_catch_up() {
    let _serial = serial().await;
    let pool = test_pool().await;
    let db_now = DbClaimService::db_now(&pool).await.unwrap();
    let catch_up_at = db_now - Duration::minutes(5);
    let seconds = |s: i64| catch_up_at + Duration::seconds(s);
    // (case, catch-up, incident resolved, run (started, ended) in seconds from the catch-up, awaits)
    let cases = [
        CatchUpCase("no catch-up", false, false, None, false),
        CatchUpCase("pending catch-up", true, false, None, true),
        CatchUpCase(
            "run started in the window",
            true,
            false,
            Some((-60, 60)),
            true,
        ),
        CatchUpCase(
            "run started after the window",
            true,
            false,
            Some((10, 20)),
            false,
        ),
        CatchUpCase("incident resolved", true, true, None, false),
    ];
    let claims = DbClaimService::with_defaults(pool.clone());
    let enc = test_encrypter();
    for CatchUpCase(name, catch_up, resolved, run, expected) in cases {
        let fixture = TestFixture::create(&pool).await;
        let check_id = fixture
            .add_check(
                &pool,
                CheckKey::Uptime,
                60,
                1,
                db_now - Duration::seconds(1),
            )
            .await;
        if catch_up {
            let run = run.map(|(started, ended)| (seconds(started), seconds(ended)));
            catch_up_fixture(&pool, &fixture, check_id, catch_up_at, resolved, run).await;
        }
        let claimed = claims
            .dispatch_due(&[CheckKey::Uptime], 1000, Some(db_now), &NoopFinalizer)
            .await
            .unwrap();
        let mine = claimed
            .iter()
            .find(|c| c.check_id == check_id)
            .expect("our due check must be claimed");
        let ctx = claims
            .start_attempt(&enc, check_id, mine.claim_token, db_now)
            .await
            .unwrap()
            .expect("start_attempt should yield CheckContext");
        assert_eq!(ctx.confirms_alert, expected, "{name}");
        fixture.cleanup(&pool).await;
    }
}

/// A run that started before a pending catch-up cannot confirm it; its recording brings the
/// confirming rerun forward like an opening's.
#[tokio::test]
async fn reruns_soon_after_a_run_that_cannot_confirm_a_catch_up() {
    let _serial = serial().await;
    let pool = test_pool().await;
    let db_now = DbClaimService::db_now(&pool).await.unwrap();
    let fixture = TestFixture::create(&pool).await;
    let check_id = fixture
        .add_check(
            &pool,
            CheckKey::Dns,
            86_400,
            1,
            db_now - Duration::seconds(1),
        )
        .await;
    let catch_up_at = db_now - Duration::seconds(30);
    catch_up_fixture(&pool, &fixture, check_id, catch_up_at, false, None).await;
    let claims = DbClaimService::with_defaults(pool.clone());
    let recorder = DbResultRecorder::with_defaults(pool.clone(), test_encrypter());
    let claimed = claims
        .dispatch_due(&[CheckKey::Dns], 1000, Some(db_now), &NoopFinalizer)
        .await
        .unwrap();
    let mine = claimed
        .iter()
        .find(|c| c.check_id == check_id)
        .expect("our due check must be claimed");
    let started_at = catch_up_at - Duration::seconds(60);
    claims
        .start_attempt(&test_encrypter(), check_id, mine.claim_token, started_at)
        .await
        .unwrap()
        .expect("start_attempt should yield CheckContext");
    let mut outcome = CheckOutcome::new(
        RunResult::Errored,
        "checks.engine.errored",
        BTreeMap::new(),
        None,
    );
    outcome.error = Some(heptapod_core::CheckError::new(
        heptapod_core::RunErrorCode::RuntimeError,
        "Resolver timed out",
    ));
    let recorded = recorder
        .record(
            &RecordableRun {
                check_id,
                claim_token: mine.claim_token,
                started_at,
                ended_at: db_now,
                outcome: Some(RunOutcome::Completed(Box::new(outcome))),
                acceptance_revision: None,
            },
            &NoopFinalizer,
        )
        .await
        .unwrap();
    assert!(recorded.accepted);
    let next_run_at: chrono::DateTime<Utc> =
        sqlx::query_scalar("SELECT next_run_at FROM checks WHERE id = $1")
            .bind(check_id)
            .fetch_one(&pool)
            .await
            .unwrap();
    let slot = heptapod_core::CheckSchedule::next_slot(check_id, 86_400, db_now);
    assert_eq!(next_run_at, slot.min(db_now + Duration::seconds(600)));
    fixture.cleanup(&pool).await;
}

/// Claims the due check at `at` and records `outcome` as its run (started `at`, ended a second later).
async fn record_run_at(
    pool: &PgPool,
    check_id: i64,
    check_type: CheckKey,
    at: chrono::DateTime<Utc>,
    outcome: CheckOutcome,
) {
    let recorder = DbResultRecorder::with_defaults(pool.clone(), test_encrypter());
    record_run_with(&recorder, pool, check_id, check_type, at, outcome).await;
}

/// [`record_run_at`] through the given recorder.
async fn record_run_with(
    recorder: &DbResultRecorder,
    pool: &PgPool,
    check_id: i64,
    check_type: CheckKey,
    at: chrono::DateTime<Utc>,
    outcome: CheckOutcome,
) {
    sqlx::query("UPDATE checks SET next_run_at = $2 WHERE id = $1")
        .bind(check_id)
        .bind(at - Duration::seconds(1))
        .execute(pool)
        .await
        .unwrap();
    let claims = DbClaimService::with_defaults(pool.clone());
    let claimed = claims
        .dispatch_due(&[check_type], 1000, Some(at), &NoopFinalizer)
        .await
        .unwrap();
    let mine = claimed
        .iter()
        .find(|c| c.check_id == check_id)
        .expect("our due check must be claimed");
    claims
        .start_attempt(&test_encrypter(), check_id, mine.claim_token, at)
        .await
        .unwrap()
        .expect("start_attempt should yield CheckContext");
    let recorded = recorder
        .record(
            &RecordableRun {
                check_id,
                claim_token: mine.claim_token,
                started_at: at,
                ended_at: at + Duration::seconds(1),
                outcome: Some(RunOutcome::Completed(Box::new(outcome))),
                acceptance_revision: None,
            },
            &NoopFinalizer,
        )
        .await
        .unwrap();
    assert!(recorded.accepted);
}

/// The Lighthouse check's outcome for an audit that ended with `code`.
fn lighthouse_audit_failure(code: &str) -> CheckOutcome {
    let mut outcome = CheckOutcome::new(
        RunResult::Errored,
        format!("lighthouse.cause.{code}"),
        BTreeMap::new(),
        None,
    );
    outcome.error = Some(heptapod_core::CheckError::new(
        heptapod_core::RunErrorCode::LighthouseAuditFailed,
        "Lighthouse audit did not complete.",
    ));
    outcome.monitor_outage = code == "audit_budget_exceeded";
    outcome
}

/// The same scenario as LighthouseFailureCauseTest "records an audit over its budget as a Check error without an
/// incident, while a page that fails to load still opens one".
#[tokio::test]
async fn records_a_lighthouse_overrun_as_a_check_error_without_an_incident() {
    let _serial = serial().await;
    let pool = test_pool().await;
    let db_now = DbClaimService::db_now(&pool).await.unwrap();
    let fixture = TestFixture::create(&pool).await;
    let check_id = fixture
        .add_check(&pool, CheckKey::Lighthouse, 86_400, 1, db_now)
        .await;
    let day = |n: i64| db_now + Duration::days(n);

    for n in [0, 1] {
        record_run_at(
            &pool,
            check_id,
            CheckKey::Lighthouse,
            day(n),
            lighthouse_audit_failure("audit_budget_exceeded"),
        )
        .await;
    }
    let (latest, summary): (String, String) =
        sqlx::query_as("SELECT latest_run_result, summary FROM checks WHERE id = $1")
            .bind(check_id)
            .fetch_one(&pool)
            .await
            .unwrap();
    assert_eq!(latest, CheckResult::Errored.as_str());
    assert_eq!(summary, "lighthouse.cause.audit_budget_exceeded");
    let incidents: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM incidents WHERE check_id = $1")
        .bind(check_id)
        .fetch_one(&pool)
        .await
        .unwrap();
    assert_eq!(incidents, 0);
    let incident_events: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM events WHERE check_id = $1 AND type LIKE 'incident.%'",
    )
    .bind(check_id)
    .fetch_one(&pool)
    .await
    .unwrap();
    assert_eq!(incident_events, 0);

    record_run_at(
        &pool,
        check_id,
        CheckKey::Lighthouse,
        day(2),
        lighthouse_audit_failure("page_load_failed"),
    )
    .await;
    let incident_id: i64 =
        sqlx::query_scalar("SELECT id FROM incidents WHERE check_id = $1 AND resolved_at IS NULL")
            .bind(check_id)
            .fetch_one(&pool)
            .await
            .unwrap();
    let opened_suppressed: bool = sqlx::query_scalar(
        "SELECT suppressed FROM events WHERE incident_id = $1 AND type = 'incident.opened'",
    )
    .bind(incident_id)
    .fetch_one(&pool)
    .await
    .unwrap();
    assert!(!opened_suppressed);

    // A later overrun says nothing about the page: the real failure's incident stays open.
    record_run_at(
        &pool,
        check_id,
        CheckKey::Lighthouse,
        day(3),
        lighthouse_audit_failure("audit_budget_exceeded"),
    )
    .await;
    let resolved_at: Option<chrono::DateTime<Utc>> =
        sqlx::query_scalar("SELECT resolved_at FROM incidents WHERE id = $1")
            .bind(incident_id)
            .fetch_one(&pool)
            .await
            .unwrap();
    assert!(resolved_at.is_none());

    fixture.cleanup(&pool).await;
}

/// The same scenario as LighthouseFailureCauseTest "quietly ends an incident an audit over its budget opened before
/// overruns stopped opening incidents".
#[tokio::test]
async fn quietly_ends_an_incident_a_lighthouse_overrun_opened_before() {
    let _serial = serial().await;
    let pool = test_pool().await;
    let db_now = DbClaimService::db_now(&pool).await.unwrap();
    let fixture = TestFixture::create(&pool).await;
    let check_id = fixture
        .add_check(&pool, CheckKey::Lighthouse, 86_400, 1, db_now)
        .await;
    record_run_at(
        &pool,
        check_id,
        CheckKey::Lighthouse,
        db_now,
        lighthouse_audit_failure("page_hung"),
    )
    .await;
    // The opening snapshot as the recorder stored it when an overrun still opened an incident (reef incident 422).
    let incident_id: i64 = sqlx::query_scalar(
        r#"
        UPDATE incidents
        SET evidence = evidence || '{"summary": "lighthouse.cause.audit_budget_exceeded", "summary_params": {"seconds": 150}}'::jsonb
        WHERE check_id = $1 AND resolved_at IS NULL
        RETURNING id
        "#,
    )
    .bind(check_id)
    .fetch_one(&pool)
    .await
    .unwrap();

    record_run_at(
        &pool,
        check_id,
        CheckKey::Lighthouse,
        db_now + Duration::days(1),
        lighthouse_audit_failure("audit_budget_exceeded"),
    )
    .await;

    let resolved_at: Option<chrono::DateTime<Utc>> =
        sqlx::query_scalar("SELECT resolved_at FROM incidents WHERE id = $1")
            .bind(incident_id)
            .fetch_one(&pool)
            .await
            .unwrap();
    assert!(resolved_at.is_some());
    let (suppressed, reason): (bool, Option<String>) = sqlx::query_as(
        "SELECT suppressed, suppression_reason FROM events WHERE incident_id = $1 AND type = 'incident.resolved'",
    )
    .bind(incident_id)
    .fetch_one(&pool)
    .await
    .unwrap();
    assert!(suppressed);
    assert_eq!(reason.as_deref(), Some("monitor_side"));
    let latest: String = sqlx::query_scalar("SELECT latest_run_result FROM checks WHERE id = $1")
        .bind(check_id)
        .fetch_one(&pool)
        .await
        .unwrap();
    assert_eq!(latest, CheckResult::Errored.as_str());

    fixture.cleanup(&pool).await;
}

fn uptime_outcome(result: RunResult) -> CheckOutcome {
    let failed = result == RunResult::Failed;
    CheckOutcome::new(
        result,
        if failed {
            "uptime.status"
        } else {
            "uptime.succeeded"
        },
        BTreeMap::new(),
        Some(json!({"status_code": if failed { 503 } else { 200 }, "total_time_in_seconds": 0.1})),
    )
}

async fn set_deploys_toggle(pool: &PgPool, on: bool) {
    sqlx::query(
        r#"INSERT INTO settings ("group", name, locked, payload, created_at, updated_at)
           VALUES ('features', 'deploys', false, $1, NOW(), NOW())
           ON CONFLICT ("group", name) DO UPDATE SET payload = EXCLUDED.payload"#,
    )
    .bind(json!(on))
    .execute(pool)
    .await
    .unwrap();
}

type DeployEnd = (
    Option<chrono::DateTime<Utc>>,
    Option<String>,
    chrono::DateTime<Utc>,
);

async fn deploy_end(pool: &PgPool, id: i64) -> DeployEnd {
    sqlx::query_as("SELECT finished_at, end_source, grace_until FROM deploys WHERE id = $1")
        .bind(id)
        .fetch_one(pool)
        .await
        .unwrap()
}

/// `heptapod_end_start_only_deploys` (DeploysTest "ends a start-only deploy at the first passing uptime run after a failed
/// one"): only a recorder with deploys enabled, and only while the Owner toggle is on, ends a start-only deploy whose
/// site failed since it started; a deploy that expects a finish keeps waiting for it.
#[tokio::test]
async fn a_passing_uptime_run_ends_the_start_only_deploys_that_failed_meanwhile() {
    let _serial = serial().await;
    let pool = test_pool().await;
    let db_now = DbClaimService::db_now(&pool).await.unwrap();
    let fixture = TestFixture::create(&pool).await;
    let check_id = fixture
        .add_check(&pool, CheckKey::Uptime, 60, 1, db_now)
        .await;
    let toggle: Option<serde_json::Value> = sqlx::query_scalar(
        r#"SELECT payload::jsonb FROM settings WHERE "group" = 'features' AND name = 'deploys'"#,
    )
    .fetch_optional(&pool)
    .await
    .unwrap();
    let mut deploys = Vec::new();
    for expects_finish in [false, true] {
        deploys.push(
            sqlx::query_scalar::<_, i64>(
                "INSERT INTO deploys (site_id, started_at, grace_until, expects_finish) \
                 VALUES ($1, $2, $2 + interval '30 minutes', $3) RETURNING id",
            )
            .bind(fixture.site_id)
            .bind(db_now)
            .bind(expects_finish)
            .fetch_one(&pool)
            .await
            .unwrap(),
        );
    }
    let (start_only, expects_finish) = (deploys[0], deploys[1]);
    let minute = |n: i64| db_now + Duration::minutes(n);
    let enabled =
        DbResultRecorder::with_defaults(pool.clone(), test_encrypter()).with_deploys_enabled(true);
    let disabled = DbResultRecorder::with_defaults(pool.clone(), test_encrypter());
    let runs = |from: i64, results: Vec<RunResult>| {
        results
            .into_iter()
            .enumerate()
            .map(move |(i, result)| (minute(from + i as i64), result))
    };

    // Deploys off in the environment: a failure and a pass end nothing.
    set_deploys_toggle(&pool, true).await;
    for (at, result) in runs(1, vec![RunResult::Failed, RunResult::Succeeded]) {
        record_run_with(
            &disabled,
            &pool,
            check_id,
            CheckKey::Uptime,
            at,
            uptime_outcome(result),
        )
        .await;
    }
    assert_eq!(deploy_end(&pool, start_only).await.0, None);
    // The Owner toggle off: the same.
    set_deploys_toggle(&pool, false).await;
    for (at, result) in runs(3, vec![RunResult::Failed, RunResult::Succeeded]) {
        record_run_with(
            &enabled,
            &pool,
            check_id,
            CheckKey::Uptime,
            at,
            uptime_outcome(result),
        )
        .await;
    }
    assert_eq!(deploy_end(&pool, start_only).await.0, None);
    // Both on: the first pass after a failure ends it, and its hold a minute later.
    set_deploys_toggle(&pool, true).await;
    for (at, result) in runs(
        5,
        vec![
            RunResult::Failed,
            RunResult::Succeeded,
            RunResult::Succeeded,
        ],
    ) {
        record_run_with(
            &enabled,
            &pool,
            check_id,
            CheckKey::Uptime,
            at,
            uptime_outcome(result),
        )
        .await;
    }
    let passed_at = minute(6) + Duration::seconds(1);
    assert_eq!(
        deploy_end(&pool, start_only).await,
        (
            Some(passed_at),
            Some("heuristic".to_owned()),
            passed_at + Duration::minutes(1)
        )
    );
    assert_eq!(deploy_end(&pool, expects_finish).await.0, None);

    match toggle {
        Some(payload) => set_deploys_toggle(&pool, payload == json!(true)).await,
        None => {
            sqlx::query(r#"DELETE FROM settings WHERE "group" = 'features' AND name = 'deploys'"#)
                .execute(&pool)
                .await
                .unwrap();
        }
    }
    sqlx::query("DELETE FROM deploys WHERE site_id = $1")
        .bind(fixture.site_id)
        .execute(&pool)
        .await
        .unwrap();
    fixture.cleanup(&pool).await;
}

/// After an uptime recording, the recoveries waiting on the check's uptime become ready (UptimeAlertEpisodeTest's
/// waiting reason): an earlier due time stays, a later one becomes now; a suppressed delivery and one of another event
/// type keep waiting.
#[tokio::test]
async fn an_uptime_recording_wakes_the_recoveries_waiting_on_its_check() {
    let _serial = serial().await;
    let pool = test_pool().await;
    let now = Utc::now();
    let fixture = TestFixture::create(&pool).await;
    let check_id = fixture.add_check(&pool, CheckKey::Uptime, 60, 1, now).await;
    let destination_id: i64 = sqlx::query_scalar(
        "INSERT INTO notification_destinations (label, channel, config, recipient_kind, locale)
         VALUES ('Engine test', 'webhook', '{}'::jsonb, 'team', 'en') RETURNING id",
    )
    .fetch_one(&pool)
    .await
    .unwrap();
    let waiting = |event_type: &'static str, due: chrono::DateTime<Utc>, suppressed: bool| {
        let pool = pool.clone();
        let (site_id, client_id) = (fixture.site_id, fixture.client_id);
        async move {
            let event_id: i64 = sqlx::query_scalar(
                "INSERT INTO events (occurred_at, type, site_id, check_id, payload, suppressed, suppression_evaluated_at,
                     site_name, site_url, client_name, client_id)
                 VALUES ($1, $2, $3, $4, '{}'::jsonb, false, $1, 'Rust site', 'https://rust.example.test', 'Rust client', $5)
                 RETURNING id",
            )
            .bind(now)
            .bind(event_type)
            .bind(site_id)
            .bind(check_id)
            .bind(client_id)
            .fetch_one(&pool)
            .await
            .unwrap();
            sqlx::query_scalar::<_, i64>(
                "INSERT INTO deliveries (event_id, destination_id, state, next_attempt_at, suppression_evaluated_at, suppressed,
                     suppression_reason, last_reason)
                 VALUES ($1, $2, 'pending', $3, $3, $4, CASE WHEN $4 THEN 'maintenance' END, 'recovery_checks_pending')
                 RETURNING id",
            )
            .bind(event_id)
            .bind(destination_id)
            .bind(due)
            .bind(suppressed)
            .fetch_one(&pool)
            .await
            .unwrap()
        }
    };
    let early = waiting("incident.resolved", now - Duration::minutes(5), false).await;
    let late = waiting("incident.opened", now + Duration::minutes(5), false).await;
    let suppressed = waiting("incident.resolved", now + Duration::minutes(5), true).await;
    let other_type = waiting("check.result_changed", now + Duration::minutes(5), false).await;

    let woken = wake_uptime_recoveries(&pool, check_id, &LiveSignalPublisher::noop())
        .await
        .unwrap();

    assert_eq!(woken, 2);
    let row = |id: i64| {
        let pool = pool.clone();
        async move {
            sqlx::query_as::<_, (Option<String>, chrono::DateTime<Utc>)>(
                "SELECT last_reason, next_attempt_at FROM deliveries WHERE id = $1",
            )
            .bind(id)
            .fetch_one(&pool)
            .await
            .unwrap()
        }
    };
    let (reason, due) = row(early).await;
    assert_eq!(reason.as_deref(), Some("recovery_checks_ready"));
    assert!(
        (due - (now - Duration::minutes(5)))
            .num_milliseconds()
            .abs()
            < 1
    );
    let (reason, due) = row(late).await;
    assert_eq!(reason.as_deref(), Some("recovery_checks_ready"));
    assert!(due <= Utc::now() && due >= now - Duration::seconds(1));
    for id in [suppressed, other_type] {
        assert_eq!(row(id).await.0.as_deref(), Some("recovery_checks_pending"));
    }

    sqlx::query("DELETE FROM deliveries WHERE destination_id = $1")
        .bind(destination_id)
        .execute(&pool)
        .await
        .unwrap();
    sqlx::query("DELETE FROM notification_destinations WHERE id = $1")
        .bind(destination_id)
        .execute(&pool)
        .await
        .unwrap();
    fixture.cleanup(&pool).await;
}
