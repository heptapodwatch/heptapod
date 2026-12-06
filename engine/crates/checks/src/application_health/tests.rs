use std::collections::HashMap;
use std::sync::{Arc, Mutex};

use chrono::{DateTime, Duration, Utc};
use heptapod_core::{
    CheckContext, CheckKey, FetchFailure, FetchFailureKind, FrozenClock, PolicyRefusals, RunResult,
    SuppressionComponent, SuppressionSubject,
};
use heptapod_db::{BoxFuture, DbError};
use heptapod_http::{FetchRequest, FetchResult, HttpConfigError, RedirectPolicy, TransferTiming};
use serde_json::{Value, json};
use uuid::Uuid;

use super::*;
use crate::sitemap::sha256_hex;

const EMPTY_FIXTURE: &str =
    include_str!("../../../../../addons/application_health/tests/Fixtures/empty.json");
const NUMERIC_KEYS_FIXTURE: &str =
    include_str!("../../../../../addons/application_health/tests/Fixtures/numeric-keys.json");
const SPATIE_ADVISORIES_FIXTURE: &str = include_str!(
    "../../../../../addons/application_health/tests/Fixtures/spatie-security-advisories.json"
);
const SPATIE_ADVISORIES_12_FIXTURE: &str = include_str!(
    "../../../../../addons/application_health/tests/Fixtures/spatie-security-advisories-1.2.json"
);

struct StubHttpFetcher {
    response: Mutex<FetchResult>,
    requests: Mutex<Vec<FetchRequest>>,
}

impl StubHttpFetcher {
    fn new(response: FetchResult) -> Self {
        Self {
            response: Mutex::new(response),
            requests: Mutex::new(Vec::new()),
        }
    }

    fn json_ok(payload: &Value) -> Self {
        Self::new(FetchResult {
            status: Some(200),
            body: serde_json::to_vec(payload).unwrap(),
            headers: vec![(
                "content-type".to_owned(),
                vec!["application/json".to_owned()],
            )],
            failure: None,
            transfers: vec![sample_timing(0.125)],
            effective_url: Some("https://fixtures.test/health".to_owned()),
            certificate: None,
            certificate_unavailable_reason: None,
        })
    }

    fn recorded_requests(&self) -> Vec<FetchRequest> {
        self.requests.lock().unwrap().clone()
    }
}

impl ApplicationHealthHttpFetcher for StubHttpFetcher {
    fn fetch<'a>(
        &'a self,
        request: &'a FetchRequest,
        _context: &'a CheckContext,
    ) -> BoxFuture<'a, Result<FetchResult, HttpConfigError>> {
        self.requests.lock().unwrap().push(request.clone());
        let resp = self.response.lock().unwrap().clone();
        Box::pin(async move { Ok(resp) })
    }
}

#[derive(Default)]
struct MemoryApplicationHealthStore {
    next_id: Mutex<i64>,
    baselines: Mutex<HashMap<String, ComponentBaseline>>,
    staged: Mutex<Vec<Vec<StagedComponentRow>>>,
}

impl MemoryApplicationHealthStore {
    fn new() -> Self {
        Self {
            next_id: Mutex::new(1),
            baselines: Mutex::new(HashMap::new()),
            staged: Mutex::new(Vec::new()),
        }
    }

    fn seed_baseline(&self, name: &str, baseline: ComponentBaseline) {
        let mut next = self.next_id.lock().unwrap();
        if baseline.id >= *next {
            *next = baseline.id + 1;
        }
        self.baselines
            .lock()
            .unwrap()
            .insert(sha256_hex(name.as_bytes()), baseline);
    }

    fn staged_batches(&self) -> Vec<Vec<StagedComponentRow>> {
        self.staged.lock().unwrap().clone()
    }
}

impl ApplicationHealthStore for MemoryApplicationHealthStore {
    fn components<'a>(
        &'a self,
        _check_id: i64,
        names: &'a [String],
        _detected_at: DateTime<Utc>,
    ) -> BoxFuture<'a, Result<HashMap<String, ComponentBaseline>, DbError>> {
        let mut baselines = self.baselines.lock().unwrap();
        let mut next_id = self.next_id.lock().unwrap();
        let mut out = HashMap::new();
        for name in names {
            let key = sha256_hex(name.as_bytes());
            let entry = baselines.entry(key.clone()).or_insert_with(|| {
                let id = *next_id;
                *next_id += 1;
                ComponentBaseline {
                    id,
                    change_identity: None,
                    run_id: None,
                    snapshot: None,
                }
            });
            out.insert(key, entry.clone());
        }
        Box::pin(async move { Ok(out) })
    }

    fn stage<'a>(
        &'a self,
        _context: &'a CheckContext,
        components: &'a [StagedComponentRow],
        _created_at: DateTime<Utc>,
    ) -> BoxFuture<'a, Result<(), DbError>> {
        self.staged.lock().unwrap().push(components.to_vec());
        Box::pin(async { Ok(()) })
    }
}

fn sample_timing(total_time: f64) -> TransferTiming {
    TransferTiming {
        namelookup_time: 0.01,
        connect_time: 0.02,
        appconnect_time: 0.05,
        pretransfer_time: 0.05,
        starttransfer_time: 0.10,
        redirect_time: 0.0,
        total_time,
        header_size: 120,
        size_download: 512,
        speed_download: 4096.0,
    }
}

fn ts(rfc3339: &str) -> DateTime<Utc> {
    DateTime::parse_from_rfc3339(rfc3339)
        .unwrap()
        .with_timezone(&Utc)
}

fn base_config() -> Value {
    json!({
        "result_url": "https://fixtures.test/health",
        "secret": "fixture-secret",
        "headers": [],
    })
}

fn make_context(config: Value, started_at: DateTime<Utc>) -> CheckContext {
    CheckContext {
        site_id: 10,
        check_id: 42,
        check_type: CheckKey::ApplicationHealth,
        run_id: 101,
        claim_token: Uuid::new_v4(),
        url: "https://fixtures.test".to_owned(),
        started_at,
        deadline: started_at + Duration::seconds(30),
        next_run_at: started_at + Duration::seconds(60),
        interval_seconds: 60,
        config,
        secrets: Vec::new(),
        crawler_headers: Vec::new(),
        previous: None,
        manual_run: false,
        confirms_alert: false,
        acceptance_revision: None,
        policy_refusals: Arc::new(PolicyRefusals::new()),
    }
}

fn sample_payload(finished_at: i64, status: &str, message: &str) -> Value {
    json!({
        "finishedAt": finished_at,
        "checkResults": [{
            "name": "DiskSpace",
            "label": "Disk Space",
            "status": status,
            "notificationMessage": message,
            "shortSummary": "70%",
            "meta": {"disk_space_used_percentage": 70},
        }],
    })
}

#[test]
fn config_validates_url_secret_and_headers() {
    let valid = ApplicationHealthConfig::from_value(&json!({
        "result_url": "https://fixtures.test/health",
        "secret": "s3cr3t",
        "headers": [
            {"name": "X-Token", "value": "a"},
            {"name": "X-Token", "value": "b"}
        ]
    }))
    .unwrap();
    assert_eq!(valid.headers.len(), 2);

    for invalid in [
        json!({"result_url": "ftp://fixtures.test/health", "secret": "s"}),
        json!({"result_url": "https://fixtures.test/health", "secret": "s\r\nX: 1"}),
        json!({
            "result_url": "https://fixtures.test/health",
            "secret": "s",
            "headers": [{"name": "Oh-Dear-Health-Check-Secret", "value": "override"}]
        }),
        json!({
            "result_url": "https://fixtures.test/health",
            "secret": "s",
            "headers": [{"name": "X-Bad\r\n", "value": "ok"}]
        }),
        json!({
            "result_url": "https://fixtures.test/health",
            "secret": "s",
            "headers": [{"name": "X-Good", "value": "bad\nval"}]
        }),
    ] {
        assert!(matches!(
            ApplicationHealthConfig::from_value(&invalid),
            Err(ApplicationHealthError::InvalidConfig(_))
        ));
    }
}

#[test]
fn build_health_request_groups_headers_and_adds_default_accept_only_when_absent() {
    let cfg = ApplicationHealthConfig::from_value(&json!({
        "result_url": "https://fixtures.test/health",
        "secret": "fixture-secret",
        "headers": [
            {"name": "X-Token", "value": "private-token"},
            {"name": "X-Token", "value": "second-token"},
        ]
    }))
    .unwrap();
    let req = build_health_request(&cfg, DEFAULT_MAX_RESPONSE_BYTES);
    assert_eq!(req.method, "GET");
    assert_eq!(req.redirects, RedirectPolicy::Off);
    assert_eq!(req.timeout_seconds, Some(30.0));
    assert_eq!(req.max_wire_bytes, DEFAULT_MAX_RESPONSE_BYTES);
    assert_eq!(req.max_decoded_bytes, DEFAULT_MAX_RESPONSE_BYTES);
    assert_eq!(req.accepted_statuses, Some((200..=399).collect()));
    assert_eq!(
        req.headers,
        vec![
            (
                "oh-dear-health-check-secret".to_owned(),
                vec!["fixture-secret".to_owned()]
            ),
            (
                "x-token".to_owned(),
                vec!["private-token".to_owned(), "second-token".to_owned()]
            ),
            ("accept".to_owned(), vec!["application/json".to_owned()]),
        ]
    );

    let cfg_custom_accept = ApplicationHealthConfig::from_value(&json!({
        "result_url": "https://fixtures.test/health",
        "secret": "fixture-secret",
        "headers": [{"name": "Accept", "value": "application/vnd.health+json"}]
    }))
    .unwrap();
    let req2 = build_health_request(&cfg_custom_accept, DEFAULT_MAX_RESPONSE_BYTES);
    assert_eq!(
        req2.headers,
        vec![
            (
                "oh-dear-health-check-secret".to_owned(),
                vec!["fixture-secret".to_owned()]
            ),
            (
                "accept".to_owned(),
                vec!["application/vnd.health+json".to_owned()]
            ),
        ]
    );
}

#[tokio::test]
async fn healthy_payload_records_metrics_stages_full_meta_and_strips_ordinary_evidence_meta() {
    let now = ts("2026-10-05T12:00:00Z");
    let clock = FrozenClock::new(now);
    let payload = sample_payload(now.timestamp(), "ok", "Disk usage at 70%");
    let http = StubHttpFetcher::json_ok(&payload);
    let store = MemoryApplicationHealthStore::new();
    let ctx = make_context(base_config(), now);

    let outcome = ApplicationHealthCheck::default()
        .execute_with(&http, &store, &ctx, &clock)
        .await
        .unwrap();

    assert_eq!(http.recorded_requests().len(), 1);
    assert_eq!(outcome.result, RunResult::Succeeded);
    assert_eq!(outcome.summary, "application_health.summary");
    assert_eq!(outcome.summary_params.get("succeeded"), Some(&json!(1)));
    assert_eq!(outcome.summary_params.get("warning"), Some(&json!(0)));
    assert_eq!(outcome.summary_params.get("failed"), Some(&json!(0)));
    assert!(!outcome.incomplete);
    assert!(!outcome.verified_nothing);
    assert!(outcome.events.is_empty());

    let metrics = outcome.metrics.unwrap();
    assert_eq!(metrics["succeeded"], json!(1));
    assert_eq!(metrics["finished_at"], json!(now.timestamp()));
    assert_eq!(metrics["response_time_in_seconds"], json!(0.125));

    let evidence = outcome.evidence.unwrap();
    assert_eq!(evidence["reason"], Value::Null);
    assert_eq!(evidence["http_status"], json!(200));
    assert_eq!(evidence["components"][0]["meta"], json!([]));

    let staged = store.staged_batches();
    assert_eq!(staged.len(), 1);
    assert_eq!(
        staged[0][0].snapshot.meta,
        json!({"disk_space_used_percentage": 70})
    );
    assert_eq!(staged[0][0].snapshot.unresolved_result, None);
}

#[tokio::test]
async fn accepts_empty_and_numeric_keyed_fixtures_preserving_order() {
    let now = ts("2026-10-05T12:00:00Z");
    let clock = FrozenClock::new(now);
    let ctx = make_context(base_config(), now);

    let mut empty_val: Value = serde_json::from_str(EMPTY_FIXTURE).unwrap();
    empty_val["finishedAt"] = json!(now.timestamp());
    let http_empty = StubHttpFetcher::json_ok(&empty_val);
    let store_empty = MemoryApplicationHealthStore::new();
    let out_empty = ApplicationHealthCheck::default()
        .execute_with(&http_empty, &store_empty, &ctx, &clock)
        .await
        .unwrap();
    assert_eq!(out_empty.result, RunResult::Succeeded);
    assert_eq!(out_empty.summary, "application_health.no_checks");
    assert!(out_empty.summary_params.is_empty());

    let mut keyed_val: Value = serde_json::from_str(NUMERIC_KEYS_FIXTURE).unwrap();
    keyed_val["finishedAt"] = json!(now.timestamp());
    let http_keyed = StubHttpFetcher::json_ok(&keyed_val);
    let store_keyed = MemoryApplicationHealthStore::new();
    let out_keyed = ApplicationHealthCheck::default()
        .execute_with(&http_keyed, &store_keyed, &ctx, &clock)
        .await
        .unwrap();
    assert_eq!(out_keyed.result, RunResult::Succeeded);
    assert_eq!(out_keyed.summary, "application_health.summary");
    let evidence = out_keyed.evidence.unwrap();
    let names: Vec<&str> = evidence["components"]
        .as_array()
        .unwrap()
        .iter()
        .map(|c| c["name"].as_str().unwrap())
        .collect();
    assert_eq!(
        names,
        vec![
            "Component0",
            "Component4",
            "Component5",
            "Component1",
            "Component2",
            "Component3",
        ]
    );
}

#[tokio::test]
async fn timestamp_freshness_boundaries_are_inclusive() {
    let now = ts("2026-10-05T12:00:00Z");
    let clock = FrozenClock::new(now);
    let ctx = make_context(base_config(), now);

    let cases = [
        (-300, RunResult::Succeeded, "application_health.summary"),
        (-301, RunResult::Errored, "application_health.stale"),
        (60, RunResult::Succeeded, "application_health.summary"),
        (
            61,
            RunResult::Errored,
            "application_health.future_finished_at",
        ),
    ];

    for (offset, expected_result, expected_summary) in cases {
        let payload = sample_payload(now.timestamp() + offset, "ok", "");
        let http = StubHttpFetcher::json_ok(&payload);
        let store = MemoryApplicationHealthStore::new();
        let outcome = ApplicationHealthCheck::default()
            .execute_with(&http, &store, &ctx, &clock)
            .await
            .unwrap();
        assert_eq!(outcome.result, expected_result, "offset {offset}");
        assert_eq!(outcome.summary, expected_summary, "offset {offset}");
    }
}

#[tokio::test]
async fn maps_endpoint_transport_redirect_json_payload_and_unknown_status_errors() {
    let now = ts("2026-10-05T12:00:00Z");
    let clock = FrozenClock::new(now);
    let cfg = json!({
        "result_url": "https://fixtures.test/health",
        "secret": "fixture-secret",
        "headers": [{"name": "Authorization", "value": "private-token"}]
    });
    let ctx = make_context(cfg, now);

    // 1. Transport failure -> ReclassifiedCheckError + failure_kind
    let mut connect_fail = FetchFailure::new(FetchFailureKind::Connect);
    connect_fail.status = Some(503);
    let http_conn = StubHttpFetcher::new(FetchResult::from_failure(connect_fail, Vec::new()));
    let store = MemoryApplicationHealthStore::new();
    let out_conn = ApplicationHealthCheck::default()
        .execute_with(&http_conn, &store, &ctx, &clock)
        .await
        .unwrap();
    assert_eq!(out_conn.result, RunResult::Errored);
    assert_eq!(out_conn.summary, "application_health.unreachable");
    assert_eq!(
        out_conn.error.as_ref().unwrap().exception_class,
        RECLASSIFIED_CHECK_ERROR_CLASS
    );
    assert_eq!(
        out_conn.evidence.unwrap(),
        json!({
            "reason": "unreachable",
            "http_status": 503,
            "redirect_host": null,
            "components": [],
            "failure_kind": "connect",
        })
    );
    assert!(store.staged_batches().is_empty());

    // 2. TooLarge -> response_too_large
    let mut big_fail = FetchFailure::new(FetchFailureKind::TooLarge);
    big_fail.status = Some(200);
    let http_big = StubHttpFetcher::new(FetchResult::from_failure(big_fail, Vec::new()));
    let out_big = ApplicationHealthCheck::default()
        .execute_with(&http_big, &store, &ctx, &clock)
        .await
        .unwrap();
    assert_eq!(out_big.summary, "application_health.response_too_large");

    // 3. HttpStatus -> http_status
    let mut status_fail = FetchFailure::new(FetchFailureKind::HttpStatus);
    status_fail.status = Some(500);
    let http_500 = StubHttpFetcher::new(FetchResult::from_failure(status_fail, Vec::new()));
    let out_500 = ApplicationHealthCheck::default()
        .execute_with(&http_500, &store, &ctx, &clock)
        .await
        .unwrap();
    assert_eq!(out_500.summary, "application_health.http_status");

    // 4. Redirect with secret in host & relative Location
    let http_redir_secret = StubHttpFetcher::new(FetchResult {
        status: Some(308),
        body: Vec::new(),
        headers: vec![(
            "Location".to_owned(),
            vec!["http://PRIVATE-TOKEN.test/private?token=fixture-secret".to_owned()],
        )],
        failure: None,
        transfers: Vec::new(),
        effective_url: None,
        certificate: None,
        certificate_unavailable_reason: None,
    });
    let out_redir = ApplicationHealthCheck::default()
        .execute_with(&http_redir_secret, &store, &ctx, &clock)
        .await
        .unwrap();
    assert_eq!(out_redir.summary, "application_health.redirect");
    assert_eq!(
        out_redir.evidence.unwrap()["redirect_host"],
        json!("[redacted].test")
    );

    let http_redir_rel = StubHttpFetcher::new(FetchResult {
        status: Some(304),
        body: Vec::new(),
        headers: vec![("Location".to_owned(), vec!["/private?token=x".to_owned()])],
        failure: None,
        transfers: Vec::new(),
        effective_url: None,
        certificate: None,
        certificate_unavailable_reason: None,
    });
    let out_redir_rel = ApplicationHealthCheck::default()
        .execute_with(&http_redir_rel, &store, &ctx, &clock)
        .await
        .unwrap();
    assert_eq!(
        out_redir_rel.evidence.unwrap()["redirect_host"],
        json!("fixtures.test")
    );

    // 5. Invalid JSON & JSON depth > 64
    let deep_json = format!("{}1{}", "[".repeat(65), "]".repeat(65));
    for bad_body in ["{invalid", deep_json.as_str()] {
        let http_bad = StubHttpFetcher::new(FetchResult {
            status: Some(200),
            body: bad_body.as_bytes().to_vec(),
            headers: Vec::new(),
            failure: None,
            transfers: Vec::new(),
            effective_url: None,
            certificate: None,
            certificate_unavailable_reason: None,
        });
        let out_bad = ApplicationHealthCheck::default()
            .execute_with(&http_bad, &store, &ctx, &clock)
            .await
            .unwrap();
        assert_eq!(out_bad.summary, "application_health.invalid_json");
    }

    // 6. Invalid payloads (root list, string finishedAt, duplicate names, extra keys)
    for bad_payload in [
        json!([]),
        json!({"finishedAt": now.timestamp().to_string(), "checkResults": []}),
        json!({"finishedAt": now.timestamp(), "checkResults": [
            {"name": "Dup", "status": "ok"},
            {"name": "Dup", "status": "ok"}
        ]}),
        json!({"finishedAt": now.timestamp(), "checkResults": [
            {"name": "Extra", "status": "ok", "unexpected": 1}
        ]}),
    ] {
        let http_p = StubHttpFetcher::json_ok(&bad_payload);
        let out_p = ApplicationHealthCheck::default()
            .execute_with(&http_p, &store, &ctx, &clock)
            .await
            .unwrap();
        assert_eq!(out_p.summary, "application_health.invalid_payload");
    }

    // 7. Unknown status -> UnexpectedValueException
    let unknown_payload = sample_payload(now.timestamp(), "custom-status", "msg");
    let http_unk = StubHttpFetcher::json_ok(&unknown_payload);
    let out_unk = ApplicationHealthCheck::default()
        .execute_with(&http_unk, &store, &ctx, &clock)
        .await
        .unwrap();
    assert_eq!(out_unk.result, RunResult::Errored);
    assert_eq!(out_unk.summary, "application_health.unknown_status");
    assert_eq!(
        out_unk.summary_params.get("status"),
        Some(&json!("custom-status"))
    );
    assert_eq!(
        out_unk.summary_params.get("component"),
        Some(&json!("Disk Space"))
    );
    assert_eq!(
        out_unk.error.as_ref().unwrap().exception_class,
        UNEXPECTED_VALUE_EXCEPTION_CLASS
    );
    assert_eq!(
        out_unk.metrics.unwrap()["finished_at"],
        json!(now.timestamp())
    );
}

#[tokio::test]
async fn enforces_meta_depth_entries_and_byte_bounds() {
    let now = ts("2026-10-05T12:00:00Z");
    let clock = FrozenClock::new(now);
    let ctx = make_context(base_config(), now);
    let store = MemoryApplicationHealthStore::new();

    // Depth 9 -> invalid_payload
    let mut deep = json!({"leaf": "ok"});
    for _ in 0..8 {
        deep = json!({"nested": deep});
    }
    let mut payload = sample_payload(now.timestamp(), "ok", "");
    payload["checkResults"][0]["meta"] = deep;
    let out_deep = ApplicationHealthCheck::default()
        .execute_with(&StubHttpFetcher::json_ok(&payload), &store, &ctx, &clock)
        .await
        .unwrap();
    assert_eq!(out_deep.summary, "application_health.invalid_payload");

    // Oversized meta bytes -> response_too_large
    let mut large = sample_payload(now.timestamp(), "ok", "");
    large["checkResults"][0]["meta"] = json!({"blob": "a".repeat(150_000)});
    let out_large = ApplicationHealthCheck::default()
        .execute_with(&StubHttpFetcher::json_ok(&large), &store, &ctx, &clock)
        .await
        .unwrap();
    assert_eq!(out_large.summary, "application_health.response_too_large");

    // > 4000 meta entries -> response_too_large
    let mut many_entries = sample_payload(now.timestamp(), "ok", "");
    many_entries["checkResults"][0]["meta"] = json!((0..4001).collect::<Vec<usize>>());
    let out_entries = ApplicationHealthCheck::default()
        .execute_with(
            &StubHttpFetcher::json_ok(&many_entries),
            &store,
            &ctx,
            &clock,
        )
        .await
        .unwrap();
    assert_eq!(out_entries.summary, "application_health.response_too_large");
}

#[tokio::test]
async fn redacts_secrets_in_components_and_omits_secret_text_from_component_changed_event() {
    let now = ts("2026-10-05T12:00:00Z");
    let clock = FrozenClock::new(now);
    let cfg = json!({
        "result_url": "https://fixtures.test/health",
        "secret": "123456",
        "headers": [
            {"name": "Authorization", "value": "private-token"},
            {"name": "X-Other", "value": "fixture-secret"},
        ]
    });
    let ctx = make_context(cfg, now);
    let store = MemoryApplicationHealthStore::new();
    store.seed_baseline(
        "DiskSpace",
        ComponentBaseline {
            id: 7,
            change_identity: Some(component_change_identity(
                "warning",
                "Disk usage at 90%",
                "70%",
            )),
            run_id: Some(50),
            snapshot: Some(ComponentBaselineSnapshot {
                status: Some("warning".to_owned()),
                latest_result: Some("warning".to_owned()),
                unresolved_result: Some("warning".to_owned()),
            }),
        },
    );

    // Clean change -> includes notificationMessage & shortSummary
    let clean = sample_payload(now.timestamp(), "warning", "Disk usage at 91%");
    let out_clean = ApplicationHealthCheck::default()
        .execute_with(&StubHttpFetcher::json_ok(&clean), &store, &ctx, &clock)
        .await
        .unwrap();
    assert_eq!(out_clean.events.len(), 1);
    let ev = &out_clean.events[0];
    assert_eq!(ev.event_type, "application_health.component_changed");
    assert_eq!(
        ev.subject,
        Some(SuppressionSubject::component(
            42,
            SuppressionComponent::ApplicationHealth,
            7
        ))
    );
    assert_eq!(
        ev.payload["notificationMessage"],
        json!("Disk usage at 91%")
    );
    assert_eq!(ev.payload["shortSummary"], json!("70%"));
    assert_eq!(ev.payload["old_status"], json!("warning"));
    assert_eq!(ev.payload["from_result"], json!("warning"));
    assert_eq!(ev.payload["result"], json!("warning"));

    // Secret-bearing change -> redacted in snapshot & omitted from event payload
    let mut leaky = sample_payload(now.timestamp(), "warning", "PRIVATE-TOKEN leaked");
    leaky["checkResults"][0]["shortSummary"] = json!("Fixture-Secret");
    leaky["checkResults"][0]["meta"] = json!({
        "private-token": {"nested": "fixture-secret"},
        "numeric_secret": 123456,
    });
    let out_leaky = ApplicationHealthCheck::default()
        .execute_with(&StubHttpFetcher::json_ok(&leaky), &store, &ctx, &clock)
        .await
        .unwrap();
    assert_eq!(out_leaky.events.len(), 1);
    let leaky_payload = out_leaky.events[0].payload.as_object().unwrap();
    assert!(!leaky_payload.contains_key("notificationMessage"));
    assert!(!leaky_payload.contains_key("shortSummary"));

    let last_staged = store.staged_batches().pop().unwrap();
    assert_eq!(
        last_staged[0].snapshot.notification_message,
        "[redacted] leaked"
    );
    assert_eq!(last_staged[0].snapshot.short_summary, "[redacted]");
    assert_eq!(
        last_staged[0].snapshot.meta,
        json!({
            "[redacted]": {"nested": "[redacted]"},
            "numeric_secret": "[redacted]",
        })
    );
}

#[tokio::test]
async fn skipped_retention_sets_incomplete_verified_nothing_and_confirmed_incomplete_failure() {
    let now = ts("2026-10-05T12:00:00Z");
    let clock = FrozenClock::new(now);
    let ctx = make_context(base_config(), now);

    // Case 1: Only skipped component -> incomplete=true, verified_nothing=true
    let store1 = MemoryApplicationHealthStore::new();
    let p1 = sample_payload(now.timestamp(), "skipped", "");
    let out1 = ApplicationHealthCheck::default()
        .execute_with(&StubHttpFetcher::json_ok(&p1), &store1, &ctx, &clock)
        .await
        .unwrap();
    assert_eq!(out1.result, RunResult::Succeeded);
    assert_eq!(out1.summary, "application_health.summary_skipped");
    assert_eq!(out1.summary_params.get("skipped"), Some(&json!(1)));
    assert!(out1.incomplete);
    assert!(out1.verified_nothing);
    assert!(!out1.confirmed_incomplete_failure);

    // Case 2: Prior failed turns skipped while another component is warning -> confirmedIncompleteFailure
    let store2 = MemoryApplicationHealthStore::new();
    store2.seed_baseline(
        "Db",
        ComponentBaseline {
            id: 1,
            change_identity: Some(component_change_identity("failed", "down", "down")),
            run_id: Some(10),
            snapshot: Some(ComponentBaselineSnapshot {
                status: Some("failed".to_owned()),
                latest_result: Some("failed".to_owned()),
                unresolved_result: Some("failed".to_owned()),
            }),
        },
    );
    let p2 = json!({
        "finishedAt": now.timestamp(),
        "checkResults": [
            {"name": "Db", "status": "skipped"},
            {"name": "Cache", "status": "warning"},
        ]
    });
    let out2 = ApplicationHealthCheck::default()
        .execute_with(&StubHttpFetcher::json_ok(&p2), &store2, &ctx, &clock)
        .await
        .unwrap();
    assert_eq!(out2.result, RunResult::Warning);
    assert!(out2.incomplete);
    assert!(!out2.verified_nothing);
    assert!(out2.confirmed_incomplete_failure);
    // Turning skipped emits no component_changed event.
    assert!(out2.events.is_empty());
    let staged2 = store2.staged_batches().pop().unwrap();
    assert_eq!(
        staged2[0].snapshot.unresolved_result.as_deref(),
        Some("failed")
    );

    // Case 3: Prior failed turns skipped while another component is ok -> verified_nothing=true
    let p3 = json!({
        "finishedAt": now.timestamp(),
        "checkResults": [
            {"name": "Db", "status": "skipped"},
            {"name": "Cache", "status": "ok"},
        ]
    });
    let out3 = ApplicationHealthCheck::default()
        .execute_with(&StubHttpFetcher::json_ok(&p3), &store2, &ctx, &clock)
        .await
        .unwrap();
    assert_eq!(out3.result, RunResult::Succeeded);
    assert!(out3.incomplete);
    assert!(out3.verified_nothing);
    assert!(!out3.confirmed_incomplete_failure);
}

#[tokio::test]
async fn parses_spatie_security_advisories_fixtures_and_retains_failed_advisories_meta_in_evidence()
{
    let v14: Value = serde_json::from_str(SPATIE_ADVISORIES_FIXTURE).unwrap();
    let advisories_14 = SecurityAdvisoryData::parse_spatie_meta(&v14["checkResults"][0]["meta"]);
    assert_eq!(advisories_14.len(), 15);
    assert_eq!(advisories_14[0].package, "dompdf/dompdf");
    assert_eq!(advisories_14[0].advisory_id, "CVE-2026-59943");
    assert_eq!(advisories_14[0].reported_at, "2026-07-22T22:52:44+00:00");
    // Advisory without CVE falls back to link
    let no_cve = advisories_14
        .iter()
        .find(|a| a.package == "phenx/php-svg-lib" && a.cve.is_none())
        .unwrap();
    assert_eq!(
        no_cve.advisory_id,
        "https://github.com/advisories/GHSA-97m3-52wr-xvv2"
    );

    let v12: Value = serde_json::from_str(SPATIE_ADVISORIES_12_FIXTURE).unwrap();
    let advisories_12 = SecurityAdvisoryData::parse_spatie_meta(&v12["checkResults"][0]["meta"]);
    assert_eq!(advisories_12.len(), 2);
    assert_eq!(advisories_12[0].cve.as_deref(), Some("CVE-2026-128083"));
    assert_eq!(advisories_12[1].cve, None);
    assert_eq!(advisories_12[1].severity, None);
    assert_eq!(
        advisories_12[1].advisory_id,
        "https://github.com/advisories/GHSA-97m3-52wr-xvv2"
    );

    // Failed SecurityAdvisories retains meta in check_runs.evidence
    let now = ts("2026-10-05T12:00:00Z");
    let clock = FrozenClock::new(now);
    let mut payload = v12;
    payload["finishedAt"] = json!(now.timestamp());
    let ctx = make_context(base_config(), now);
    let store = MemoryApplicationHealthStore::new();
    let out = ApplicationHealthCheck::default()
        .execute_with(&StubHttpFetcher::json_ok(&payload), &store, &ctx, &clock)
        .await
        .unwrap();
    assert_eq!(out.result, RunResult::Failed);
    let ev = out.evidence.unwrap();
    assert!(ev["components"][0]["meta"].is_object());
}

#[test]
fn security_advisory_parser_rejects_malformed_packages_dates_urls_and_excess_entries() {
    let invalid_pkg = json!({"UPPER/pkg": []});
    assert!(SecurityAdvisoryData::parse_spatie_meta(&invalid_pkg).is_empty());

    let invalid_date = json!({
        "vendor/pkg": [{
            "title": "Bug",
            "link": "https://example.test/adv",
            "affectedVersions": "<1.0",
            "reportedAt": "2026-02-30 10:00:00"
        }]
    });
    assert!(SecurityAdvisoryData::parse_spatie_meta(&invalid_date).is_empty());

    let invalid_url = json!({
        "vendor/pkg": [{
            "title": "Bug",
            "link": "javascript:alert(1)",
            "affectedVersions": "<1.0",
            "reportedAt": "2026-02-20 10:00:00"
        }]
    });
    assert!(SecurityAdvisoryData::parse_spatie_meta(&invalid_url).is_empty());

    let probe = ApplicationHealthCheck::default();
    let now = ts("2026-10-05T12:00:00Z");
    let good = serde_json::to_vec(&sample_payload(now.timestamp(), "ok", "")).unwrap();
    assert_eq!(probe.probe_component_count(&good, now), Some(1));
    let stale = serde_json::to_vec(&sample_payload(now.timestamp() - 301, "ok", "")).unwrap();
    assert_eq!(probe.probe_component_count(&stale, now), None);
}
