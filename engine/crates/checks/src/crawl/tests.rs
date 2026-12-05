use std::collections::{HashMap, VecDeque};
use std::sync::{Arc, Mutex};

use chrono::{DateTime, Duration, Utc};
use heptapod_core::{
    AvailabilityFailure, CheckContext, CheckKey, Clock, FetchFailure, FetchFailureKind, HeaderPair,
    LaravelEncrypter, NoResultReason, PolicyRefusals, RunResult,
};
use heptapod_db::{BoxFuture, DbError, RunOutcome};
use heptapod_http::{FetchRequest, FetchResult, HttpConfigError};
use serde_json::{Value, json};
use uuid::Uuid;

use super::*;

struct MutableClock {
    now: Mutex<DateTime<Utc>>,
}

impl MutableClock {
    fn new(ts: DateTime<Utc>) -> Self {
        Self {
            now: Mutex::new(ts),
        }
    }

    fn advance(&self, delta: Duration) {
        let mut guard = self.now.lock().unwrap();
        *guard += delta;
    }
}

impl Clock for MutableClock {
    fn now(&self) -> DateTime<Utc> {
        *self.now.lock().unwrap()
    }
}

struct InstantSleeper {
    clock: Arc<MutableClock>,
    slept_ms: Mutex<Vec<u64>>,
}

impl InstantSleeper {
    fn new(clock: Arc<MutableClock>) -> Self {
        Self {
            clock,
            slept_ms: Mutex::new(Vec::new()),
        }
    }
}

impl CrawlSleeper for InstantSleeper {
    fn sleep_millis<'a>(&'a self, millis: u64) -> BoxFuture<'a, ()> {
        Box::pin(async move {
            self.slept_ms.lock().unwrap().push(millis);
            self.clock.advance(Duration::milliseconds(millis as i64));
        })
    }
}

#[derive(Debug, Clone)]
struct RecordedRequest {
    method: String,
    url: String,
    headers: Vec<(String, Vec<String>)>,
}

struct FakeHttp {
    responses: Mutex<HashMap<(String, String), VecDeque<FetchResult>>>,
    requests: Mutex<Vec<RecordedRequest>>,
}

impl FakeHttp {
    fn new() -> Self {
        Self {
            responses: Mutex::new(HashMap::new()),
            requests: Mutex::new(Vec::new()),
        }
    }

    fn respond(&self, method: &str, url: &str, result: FetchResult) -> &Self {
        self.responses
            .lock()
            .unwrap()
            .entry((method.to_ascii_uppercase(), url.to_owned()))
            .or_default()
            .push_back(result);
        self
    }

    fn get_html(&self, url: &str, status: u16, body: &str) -> &Self {
        self.respond(
            "GET",
            url,
            FetchResult {
                status: Some(status),
                body: body.as_bytes().to_vec(),
                headers: vec![("Content-Type".to_owned(), vec!["text/html".to_owned()])],
                failure: None,
                transfers: Vec::new(),
                effective_url: Some(url.to_owned()),
                certificate: None,
                certificate_unavailable_reason: None,
            },
        )
    }

    fn get_with_headers(
        &self,
        url: &str,
        status: u16,
        headers: Vec<(&str, &str)>,
        body: &str,
    ) -> &Self {
        self.respond(
            "GET",
            url,
            FetchResult {
                status: Some(status),
                body: body.as_bytes().to_vec(),
                headers: headers
                    .into_iter()
                    .map(|(k, v)| (k.to_owned(), vec![v.to_owned()]))
                    .collect(),
                failure: None,
                transfers: Vec::new(),
                effective_url: Some(url.to_owned()),
                certificate: None,
                certificate_unavailable_reason: None,
            },
        )
    }

    fn requests(&self) -> Vec<RecordedRequest> {
        self.requests.lock().unwrap().clone()
    }
}

impl CrawlHttpClient for FakeHttp {
    fn fetch<'a>(
        &'a self,
        request: &'a FetchRequest,
        _context: &'a CheckContext,
    ) -> BoxFuture<'a, Result<FetchResult, HttpConfigError>> {
        Box::pin(async move {
            let method = request.method.to_ascii_uppercase();
            self.requests.lock().unwrap().push(RecordedRequest {
                method: method.clone(),
                url: request.url.clone(),
                headers: request.headers.clone(),
            });

            let mut map = self.responses.lock().unwrap();
            let key = (method, request.url.clone());
            if let Some(queue) = map.get_mut(&key) {
                if queue.len() > 1 {
                    if let Some(res) = queue.pop_front() {
                        return Ok(res);
                    }
                } else if let Some(res) = queue.front().cloned() {
                    return Ok(res);
                }
            }
            // Default 404 for unconfigured /robots.txt
            if request.url.ends_with("/robots.txt") {
                return Ok(FetchResult {
                    status: Some(404),
                    body: Vec::new(),
                    headers: Vec::new(),
                    failure: None,
                    transfers: Vec::new(),
                    effective_url: Some(request.url.clone()),
                    certificate: None,
                    certificate_unavailable_reason: None,
                });
            }
            Ok(FetchResult {
                status: Some(404),
                body: b"not found".to_vec(),
                headers: vec![("Content-Type".to_owned(), vec!["text/html".to_owned()])],
                failure: None,
                transfers: Vec::new(),
                effective_url: Some(request.url.clone()),
                certificate: None,
                certificate_unavailable_reason: None,
            })
        })
    }
}

struct MemoryStorage {
    broken_links_settings: Mutex<Option<SiteBrokenLinksSettings>>,
    cached_collection: Mutex<Option<String>>,
    baseline: Mutex<Option<CrawlBaseline>>,
    staged: Mutex<Vec<StageSnapshotInput>>,
    upsert_count: Mutex<usize>,
}

impl MemoryStorage {
    fn new() -> Self {
        Self {
            broken_links_settings: Mutex::new(None),
            cached_collection: Mutex::new(None),
            baseline: Mutex::new(None),
            staged: Mutex::new(Vec::new()),
            upsert_count: Mutex::new(0),
        }
    }

    fn set_settings(&self, enabled: bool, config: Value) {
        *self.broken_links_settings.lock().unwrap() =
            Some(SiteBrokenLinksSettings { enabled, config });
    }

    fn set_baseline(&self, baseline: CrawlBaseline) {
        *self.baseline.lock().unwrap() = Some(baseline);
    }

    fn latest_staged(&self) -> Option<StageSnapshotInput> {
        self.staged.lock().unwrap().last().cloned()
    }
}

impl CrawlStorage for MemoryStorage {
    fn read_broken_links_settings<'a>(
        &'a self,
        _site_id: i64,
    ) -> BoxFuture<'a, Result<Option<SiteBrokenLinksSettings>, DbError>> {
        Box::pin(async move { Ok(self.broken_links_settings.lock().unwrap().clone()) })
    }

    fn read_cached_collection<'a>(
        &'a self,
        _site_id: i64,
    ) -> BoxFuture<'a, Result<Option<String>, DbError>> {
        Box::pin(async move { Ok(self.cached_collection.lock().unwrap().clone()) })
    }

    fn upsert_collection<'a>(
        &'a self,
        _check_id: i64,
        _site_id: i64,
        encoded_artifact: &'a str,
        _collected_at: DateTime<Utc>,
    ) -> BoxFuture<'a, Result<(), DbError>> {
        Box::pin(async move {
            *self.cached_collection.lock().unwrap() = Some(encoded_artifact.to_owned());
            *self.upsert_count.lock().unwrap() += 1;
            Ok(())
        })
    }

    fn baseline_for_evaluation<'a>(
        &'a self,
        _check_id: i64,
    ) -> BoxFuture<'a, Result<Option<CrawlBaseline>, DbError>> {
        Box::pin(async move { Ok(self.baseline.lock().unwrap().clone()) })
    }

    fn stage_snapshot<'a>(
        &'a self,
        input: &'a StageSnapshotInput,
    ) -> BoxFuture<'a, Result<(), StageError>> {
        Box::pin(async move {
            validate_stage_input(input)?;
            self.staged.lock().unwrap().push(input.clone());
            Ok(())
        })
    }
}

struct CountingLock {
    acquired: Mutex<usize>,
    released: Arc<Mutex<usize>>,
}

impl CountingLock {
    fn new() -> Self {
        Self {
            acquired: Mutex::new(0),
            released: Arc::new(Mutex::new(0)),
        }
    }
}

struct CountingGuard {
    released: Arc<Mutex<usize>>,
}

impl SiteLockGuard for CountingGuard {
    fn release<'a>(self: Box<Self>) -> BoxFuture<'a, ()> {
        Box::pin(async move {
            *self.released.lock().unwrap() += 1;
        })
    }
}

impl SiteLockProvider for CountingLock {
    fn acquire<'a>(
        &'a self,
        _site_id: i64,
        _ttl_seconds: u64,
        _wait_seconds: u64,
        _control: &'a dyn CrawlRunControl,
    ) -> BoxFuture<'a, Result<Box<dyn SiteLockGuard>, CollectorError>> {
        Box::pin(async move {
            *self.acquired.lock().unwrap() += 1;
            Ok(Box::new(CountingGuard {
                released: Arc::clone(&self.released),
            }) as Box<dyn SiteLockGuard>)
        })
    }
}

fn base_time() -> DateTime<Utc> {
    DateTime::parse_from_rfc3339("2026-12-05T12:00:00+00:00")
        .unwrap()
        .with_timezone(&Utc)
}

fn make_context(
    check_type: CheckKey,
    url: &str,
    now: DateTime<Utc>,
    config: Value,
) -> CheckContext {
    CheckContext {
        site_id: 42,
        check_id: 100,
        check_type,
        run_id: 500,
        claim_token: Uuid::new_v4(),
        url: url.to_owned(),
        started_at: now,
        deadline: now + Duration::seconds(600),
        next_run_at: now + Duration::seconds(86_400),
        interval_seconds: 86_400,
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

fn make_engine(
    http: Arc<FakeHttp>,
    storage: Arc<MemoryStorage>,
    lock: Arc<CountingLock>,
    clock: Arc<MutableClock>,
) -> CrawlEngine {
    let sleeper = Arc::new(InstantSleeper::new(Arc::clone(&clock)));
    CrawlEngine {
        http,
        storage,
        lock,
        encrypter: LaravelEncrypter::from_raw_keys(vec![[0x55u8; 32]]).unwrap(),
        runtime: CrawlRuntimeConfig::default(),
        clock,
        sleeper,
    }
}

#[tokio::test]
async fn reuses_fresh_collection_under_lock_and_bypasses_on_manual_run() {
    let now = base_time();
    let clock = Arc::new(MutableClock::new(now));
    let http = Arc::new(FakeHttp::new());
    let storage = Arc::new(MemoryStorage::new());
    let lock = Arc::new(CountingLock::new());

    let root = "https://example.test/";
    http.get_html(root, 200, r#"<a href="/ok">OK</a>"#);
    http.get_html("https://example.test/ok", 200, "<html>OK</html>");

    let cfg = json!({ "respect_robots": false });
    storage.set_settings(true, cfg.clone());
    let engine = make_engine(
        Arc::clone(&http),
        Arc::clone(&storage),
        Arc::clone(&lock),
        Arc::clone(&clock),
    );

    // First run collects fresh artifact.
    let ctx1 = make_context(CheckKey::BrokenLinks, root, now, cfg.clone());
    let (out1, _) = execute_broken_links(&engine, &ctx1, &NoopCrawlRunControl)
        .await
        .unwrap();
    let RunOutcome::Completed(c1) = out1 else {
        panic!("expected completed");
    };
    assert_eq!(c1.result, RunResult::Succeeded);
    assert_eq!(*storage.upsert_count.lock().unwrap(), 1);
    assert_eq!(*lock.acquired.lock().unwrap(), 1);
    assert_eq!(*lock.released.lock().unwrap(), 1);

    // Second run (mixed_content) 1 hour later reuses the cached collection without HTTP requests.
    clock.advance(Duration::hours(1));
    let req_count_before = http.requests().len();
    let ctx2 = make_context(CheckKey::MixedContent, root, clock.now(), json!({}));
    let (out2, _) = execute_mixed_content(&engine, &ctx2, &NoopCrawlRunControl)
        .await
        .unwrap();
    let RunOutcome::Completed(c2) = out2 else {
        panic!("expected completed");
    };
    assert_eq!(c2.result, RunResult::Succeeded);
    assert_eq!(http.requests().len(), req_count_before);
    let ev2 = c2.evidence.unwrap();
    let notes = ev2["notes"].as_array().unwrap();
    assert!(
        notes
            .iter()
            .any(|n| n["key"].as_str() == Some("crawl.collection_reused"))
    );

    // Manual run bypasses reuse and re-crawls.
    let mut ctx3 = make_context(CheckKey::BrokenLinks, root, clock.now(), cfg);
    ctx3.manual_run = true;
    let _ = execute_broken_links(&engine, &ctx3, &NoopCrawlRunControl)
        .await
        .unwrap();
    assert_eq!(*storage.upsert_count.lock().unwrap(), 2);
}

#[tokio::test]
async fn start_page_redirect_guards_block_off_site_and_credential_origin_change() {
    let now = base_time();
    let clock = Arc::new(MutableClock::new(now));
    let http = Arc::new(FakeHttp::new());
    let storage = Arc::new(MemoryStorage::new());
    let lock = Arc::new(CountingLock::new());
    let root = "https://example.com/";

    // 1. Off-site redirect
    http.get_with_headers(root, 302, vec![("Location", "https://evil.com/phish")], "");
    storage.set_settings(true, json!({ "respect_robots": false }));
    let engine = make_engine(
        Arc::clone(&http),
        Arc::clone(&storage),
        Arc::clone(&lock),
        Arc::clone(&clock),
    );
    let ctx = make_context(
        CheckKey::BrokenLinks,
        root,
        now,
        json!({ "respect_robots": false }),
    );
    let (out, _) = execute_broken_links(&engine, &ctx, &NoopCrawlRunControl)
        .await
        .unwrap();
    let RunOutcome::Completed(c) = out else {
        panic!("expected completed");
    };
    assert_eq!(c.result, RunResult::Errored);
    assert_eq!(c.summary, "crawl.start_redirect_off_site");
    assert_eq!(
        c.summary_params.get("start_redirect_target_url"),
        Some(&Value::String("https://evil.com/phish".to_owned()))
    );
    // Must NEVER issue a request to evil.com.
    assert!(http.requests().iter().all(|r| !r.url.contains("evil.com")));

    // 2. Same-site origin change (apex -> www) WITH crawler_headers
    let http2 = Arc::new(FakeHttp::new());
    http2.get_with_headers(
        root,
        301,
        vec![("Location", "https://www.example.com/")],
        "",
    );
    let engine2 = make_engine(
        Arc::clone(&http2),
        Arc::clone(&storage),
        Arc::clone(&lock),
        Arc::clone(&clock),
    );
    let mut ctx2 = make_context(
        CheckKey::BrokenLinks,
        root,
        now,
        json!({ "respect_robots": false }),
    );
    ctx2.crawler_headers = vec![HeaderPair {
        name: "Authorization".to_owned(),
        value: "Bearer super-secret-token".to_owned(),
    }];
    let (out2, _) = execute_broken_links(&engine2, &ctx2, &NoopCrawlRunControl)
        .await
        .unwrap();
    let RunOutcome::Completed(c2) = out2 else {
        panic!("expected completed");
    };
    assert_eq!(c2.result, RunResult::Errored);
    assert_eq!(c2.summary, "crawl.start_redirect_credentials_origin");
    assert!(
        http2
            .requests()
            .iter()
            .all(|r| !r.url.contains("www.example.com"))
    );
}

#[tokio::test]
async fn start_page_401_distinguishes_credentials_rejected_vs_not_crawlable() {
    let now = base_time();
    let clock = Arc::new(MutableClock::new(now));
    let http = Arc::new(FakeHttp::new());
    let storage = Arc::new(MemoryStorage::new());
    let lock = Arc::new(CountingLock::new());
    let root = "https://auth.example.test/";
    http.get_html(root, 401, "Unauthorized");
    storage.set_settings(true, json!({ "respect_robots": false }));
    let engine = make_engine(
        Arc::clone(&http),
        Arc::clone(&storage),
        Arc::clone(&lock),
        Arc::clone(&clock),
    );

    // Without crawler headers -> Succeeded not_crawlable.authentication_required.not_checked
    let ctx1 = make_context(
        CheckKey::BrokenLinks,
        root,
        now,
        json!({ "respect_robots": false }),
    );
    let (out1, _) = execute_broken_links(&engine, &ctx1, &NoopCrawlRunControl)
        .await
        .unwrap();
    let RunOutcome::Completed(c1) = out1 else {
        panic!("expected completed");
    };
    assert_eq!(c1.result, RunResult::Succeeded);
    assert_eq!(
        c1.summary,
        "crawl.not_crawlable.authentication_required.not_checked"
    );
    assert!(c1.incomplete);
    assert!(c1.verified_nothing);

    // With crawler headers -> Errored crawl.credentials_rejected
    let mut ctx2 = make_context(
        CheckKey::BrokenLinks,
        root,
        now,
        json!({ "respect_robots": false }),
    );
    ctx2.crawler_headers = vec![HeaderPair {
        name: "X-Auth".to_owned(),
        value: "secret-12345".to_owned(),
    }];
    let (out2, _) = execute_broken_links(&engine, &ctx2, &NoopCrawlRunControl)
        .await
        .unwrap();
    let RunOutcome::Completed(c2) = out2 else {
        panic!("expected completed");
    };
    assert_eq!(c2.result, RunResult::Errored);
    assert_eq!(c2.summary, "crawl.credentials_rejected");
    assert_eq!(c2.summary_params.get("status"), Some(&json!(401)));
}

#[tokio::test]
async fn start_page_dns_failure_sets_availability_failure() {
    let now = base_time();
    let clock = Arc::new(MutableClock::new(now));
    let http = Arc::new(FakeHttp::new());
    let storage = Arc::new(MemoryStorage::new());
    let lock = Arc::new(CountingLock::new());
    let root = "https://down.example.test/";
    http.respond(
        "GET",
        root,
        FetchResult::from_failure(FetchFailure::new(FetchFailureKind::Dns), Vec::new()),
    );
    storage.set_settings(true, json!({ "respect_robots": false }));
    let engine = make_engine(http, storage, lock, clock);
    let ctx = make_context(
        CheckKey::BrokenLinks,
        root,
        now,
        json!({ "respect_robots": false }),
    );
    let (out, _) = execute_broken_links(&engine, &ctx, &NoopCrawlRunControl)
        .await
        .unwrap();
    let RunOutcome::Completed(c) = out else {
        panic!("expected completed");
    };
    assert_eq!(c.result, RunResult::Errored);
    assert_eq!(c.summary, "crawl.start_page_unreachable.dns");
    assert_eq!(c.availability_failure, Some(AvailabilityFailure::Dns));
}

#[tokio::test]
async fn honors_robots_txt_force_crawl_noindex_mixed_content_and_nofollow() {
    let now = base_time();
    let clock = Arc::new(MutableClock::new(now));
    let http = Arc::new(FakeHttp::new());
    let storage = Arc::new(MemoryStorage::new());
    let lock = Arc::new(CountingLock::new());

    let root = "https://site.example.test/";
    http.respond(
        "GET",
        "https://site.example.test/robots.txt",
        FetchResult {
            status: Some(200),
            body: b"User-agent: *\nDisallow: /blocked\nDisallow: /forced\n".to_vec(),
            headers: vec![("Content-Type".to_owned(), vec!["text/plain".to_owned()])],
            failure: None,
            transfers: Vec::new(),
            effective_url: Some("https://site.example.test/robots.txt".to_owned()),
            certificate: None,
            certificate_unavailable_reason: None,
        },
    );
    http.get_html(
        root,
        200,
        r#"<a href="/blocked">B</a><a href="/forced">F</a><a href="/noindex-page">NI</a>"#,
    );
    http.get_html("https://site.example.test/forced", 404, "missing");
    http.get_with_headers(
        "https://site.example.test/noindex-page",
        200,
        vec![("Content-Type", "text/html"), ("X-Robots-Tag", "noindex")],
        r#"<img src="http://cdn.example.test/insecure.png">"#,
    );

    let cfg = json!({
        "respect_robots": true,
        "force_crawl_urls": ["https://site.example.test/forced"],
        "types": ["link"],
    });
    storage.set_settings(true, cfg.clone());
    let engine = make_engine(
        Arc::clone(&http),
        Arc::clone(&storage),
        Arc::clone(&lock),
        Arc::clone(&clock),
    );

    // broken_links: /blocked never requested, /forced returns 404 (Failed), /noindex-page observed for mixed content.
    let ctx_bl = make_context(CheckKey::BrokenLinks, root, now, cfg);
    let (out_bl, _) = execute_broken_links(&engine, &ctx_bl, &NoopCrawlRunControl)
        .await
        .unwrap();
    let RunOutcome::Completed(c_bl) = out_bl else {
        panic!("expected completed");
    };
    assert_eq!(c_bl.result, RunResult::Failed);
    assert!(http.requests().iter().all(|r| !r.url.ends_with("/blocked")));

    // mixed_content reuses collection and finds the insecure image on the noindex page!
    let ctx_mc = make_context(CheckKey::MixedContent, root, now, json!({}));
    let (out_mc, _) = execute_mixed_content(&engine, &ctx_mc, &NoopCrawlRunControl)
        .await
        .unwrap();
    let RunOutcome::Completed(c_mc) = out_mc else {
        panic!("expected completed");
    };
    assert_eq!(c_mc.result, RunResult::Failed);
    assert_eq!(c_mc.metrics.unwrap()["mixed_content"], 1);
}

#[tokio::test]
async fn oversized_response_uses_head_fallback_to_distinguish_non_html_vs_html() {
    let now = base_time();
    let clock = Arc::new(MutableClock::new(now));
    let http = Arc::new(FakeHttp::new());
    let storage = Arc::new(MemoryStorage::new());
    let lock = Arc::new(CountingLock::new());

    let root = "https://big.example.test/";
    http.get_html(
        root,
        200,
        r#"<a href="/big.pdf">PDF</a><a href="/big-page">Page</a>"#,
    );

    let mut too_large = FetchFailure::new(FetchFailureKind::TooLarge);
    too_large.status = Some(200);
    http.respond(
        "GET",
        "https://big.example.test/big.pdf",
        FetchResult::from_failure(too_large.clone(), Vec::new()),
    );
    http.respond(
        "HEAD",
        "https://big.example.test/big.pdf",
        FetchResult {
            status: Some(200),
            body: Vec::new(),
            headers: vec![(
                "Content-Type".to_owned(),
                vec!["application/pdf".to_owned()],
            )],
            failure: None,
            transfers: Vec::new(),
            effective_url: Some("https://big.example.test/big.pdf".to_owned()),
            certificate: None,
            certificate_unavailable_reason: None,
        },
    );

    http.respond(
        "GET",
        "https://big.example.test/big-page",
        FetchResult::from_failure(too_large, Vec::new()),
    );
    http.respond(
        "HEAD",
        "https://big.example.test/big-page",
        FetchResult {
            status: Some(200),
            body: Vec::new(),
            headers: vec![("Content-Type".to_owned(), vec!["text/html".to_owned()])],
            failure: None,
            transfers: Vec::new(),
            effective_url: Some("https://big.example.test/big-page".to_owned()),
            certificate: None,
            certificate_unavailable_reason: None,
        },
    );

    let cfg = json!({ "respect_robots": false, "types": ["link"] });
    storage.set_settings(true, cfg.clone());
    let engine = make_engine(Arc::clone(&http), Arc::clone(&storage), lock, clock);

    let ctx = make_context(CheckKey::BrokenLinks, root, now, cfg);
    let (out, _) = execute_broken_links(&engine, &ctx, &NoopCrawlRunControl)
        .await
        .unwrap();
    let RunOutcome::Completed(c) = out else {
        panic!("expected completed");
    };
    assert_eq!(c.result, RunResult::Succeeded);
    assert!(
        http.requests()
            .iter()
            .any(|r| r.method == "HEAD" && r.url.ends_with("/big.pdf"))
    );
    assert!(
        http.requests()
            .iter()
            .any(|r| r.method == "HEAD" && r.url.ends_with("/big-page"))
    );
    let staged = storage.latest_staged().unwrap();
    let pdf = staged
        .artifact
        .urls
        .iter()
        .find(|u| u.crawled_url.ends_with("/big.pdf"))
        .unwrap();
    assert_eq!(pdf.error_message, None);
    assert!(!pdf.is_non_ok_finding()); // Omitted from crawl_findings (#205)!

    let page = staged
        .artifact
        .urls
        .iter()
        .find(|u| u.crawled_url.ends_with("/big-page"))
        .unwrap();
    assert_eq!(
        page.error_message.as_deref(),
        Some("page too large (links not extracted)")
    );
    assert!(page.is_non_ok_finding());
    assert!(!staged.artifact.discovery_complete);
    assert!(
        staged
            .artifact
            .notes
            .iter()
            .any(|n| n.key == "crawl.discovery.page_too_large")
    );
}

#[tokio::test]
async fn status_pool_never_sends_crawler_headers_off_origin_and_retries_transient_failures() {
    let now = base_time();
    let clock = Arc::new(MutableClock::new(now));
    let http = Arc::new(FakeHttp::new());
    let storage = Arc::new(MemoryStorage::new());
    let lock = Arc::new(CountingLock::new());

    let root = "https://origin.example.test/";
    http.get_html(
        root,
        200,
        r#"<img src="/asset.png"><a href="https://ext.example.test/flaky">Ext</a><a href="https://ext.example.test/long-rl">LongRL</a>"#,
    );
    http.get_with_headers(
        "https://origin.example.test/asset.png",
        200,
        vec![("Content-Type", "image/png")],
        "png",
    );
    // Flaky external link: first attempt 502, retry attempt 200 (conclusive retry!).
    http.respond(
        "GET",
        "https://ext.example.test/flaky",
        FetchResult {
            status: Some(502),
            body: b"bad gateway".to_vec(),
            headers: Vec::new(),
            failure: None,
            transfers: Vec::new(),
            effective_url: Some("https://ext.example.test/flaky".to_owned()),
            certificate: None,
            certificate_unavailable_reason: None,
        },
    );
    http.respond(
        "GET",
        "https://ext.example.test/flaky",
        FetchResult {
            status: Some(200),
            body: b"ok".to_vec(),
            headers: Vec::new(),
            failure: None,
            transfers: Vec::new(),
            effective_url: Some("https://ext.example.test/flaky".to_owned()),
            certificate: None,
            certificate_unavailable_reason: None,
        },
    );
    // 429 with Retry-After: 120 (> 60s cap) must NOT be retried!
    http.get_with_headers(
        "https://ext.example.test/long-rl",
        429,
        vec![("Retry-After", "120")],
        "slow down",
    );

    let cfg = json!({
        "respect_robots": false,
        "types": ["link", "image"],
        "check_include_external_links": true,
    });
    storage.set_settings(true, cfg.clone());
    let engine = make_engine(
        Arc::clone(&http),
        Arc::clone(&storage),
        Arc::clone(&lock),
        Arc::clone(&clock),
    );
    let mut ctx = make_context(CheckKey::BrokenLinks, root, now, cfg);
    ctx.crawler_headers = vec![HeaderPair {
        name: "X-Secret".to_owned(),
        value: "my-top-secret-header".to_owned(),
    }];

    let (out, _) = execute_broken_links(&engine, &ctx, &NoopCrawlRunControl)
        .await
        .unwrap();
    let RunOutcome::Completed(c) = out else {
        panic!("expected completed");
    };
    // /flaky recovered to 200; /long-rl stayed rate_limited (Warning, not broken).
    assert_eq!(c.result, RunResult::Warning);
    assert_eq!(c.summary, "broken_links.incomplete_rate_limited_urls");
    assert_eq!(c.metrics.unwrap()["broken_external"], 0);

    // Verify headers sent ONLY to origin.example.test, never to ext.example.test.
    for req in http.requests() {
        if req.url.contains("ext.example.test") {
            assert!(req.headers.is_empty(), "headers leaked to {}", req.url);
        } else if req.url.contains("origin.example.test") {
            assert!(!req.headers.is_empty());
        }
    }
    // Verify /long-rl was requested only once (not retried).
    let long_rl_reqs = http
        .requests()
        .iter()
        .filter(|r| r.url == "https://ext.example.test/long-rl")
        .count();
    assert_eq!(long_rl_reqs, 1);
}

#[tokio::test]
async fn tracks_3_day_external_dns_persistence_and_emits_new_broken_event() {
    let day0 = base_time();
    let day3 = day0 + Duration::hours(72);
    let clock = Arc::new(MutableClock::new(day3));
    let http = Arc::new(FakeHttp::new());
    let storage = Arc::new(MemoryStorage::new());
    let lock = Arc::new(CountingLock::new());

    let root = "https://persist.example.test/";
    let ext = "https://dead-host.example.test/page";
    http.get_html(root, 200, &format!(r#"<a href="{ext}">Dead</a>"#));
    http.respond(
        "GET",
        ext,
        FetchResult::from_failure(FetchFailure::new(FetchFailureKind::Dns), Vec::new()),
    );

    let mut failing = HashMap::new();
    failing.insert(
        ext.to_owned(),
        ("dns_unresolved".to_owned(), format_iso_utc(day0)),
    );
    storage.set_baseline(CrawlBaseline {
        run_id: 499,
        policy_version: Some(2),
        finding_ids: Vec::new(),
        reclassified_ids: Vec::new(),
        failing,
        urls: Vec::new(),
        mixed_content: Vec::new(),
    });

    let cfg = json!({
        "respect_robots": false,
        "types": ["link"],
        "check_include_external_links": true,
    });
    storage.set_settings(true, cfg.clone());
    let engine = make_engine(http, Arc::clone(&storage), lock, clock);

    let ctx = make_context(CheckKey::BrokenLinks, root, day3, cfg);
    let (out, _) = execute_broken_links(&engine, &ctx, &NoopCrawlRunControl)
        .await
        .unwrap();
    let RunOutcome::Completed(c) = out else {
        panic!("expected completed");
    };
    assert_eq!(c.result, RunResult::Warning);
    assert_eq!(c.metrics.unwrap()["broken_external"], 1);
    assert_eq!(c.events.len(), 1);
    let ev = &c.events[0];
    assert_eq!(ev.event_type, "broken_links.new_broken_found");
    let expected_id = sha256_hex(ext);
    assert_eq!(
        ev.dedupe_key,
        format!(
            "broken_links.new_broken_found:100:499:{}",
            sha256_hex(&expected_id)
        )
    );
    assert_eq!(ev.payload["count"], 1);
    assert_eq!(ev.payload["finding_ids"][0], expected_id);
    assert_eq!(ev.presentation_params, Some(json!({ "count": 1 })));

    let staged = storage.latest_staged().unwrap();
    let finding = staged
        .artifact
        .urls
        .iter()
        .find(|u| u.crawled_url == ext)
        .unwrap();
    assert_eq!(
        finding.error_message.as_deref(),
        Some("dns_unresolved_persistent")
    );
    assert_eq!(finding.failing_days, Some(3));
}

#[tokio::test]
async fn carries_forward_previously_broken_finding_when_current_crawl_unconfirmed() {
    let now = base_time();
    let clock = Arc::new(MutableClock::new(now));
    let http = Arc::new(FakeHttp::new());
    let storage = Arc::new(MemoryStorage::new());
    let lock = Arc::new(CountingLock::new());

    let root = "https://carry.example.test/";
    let ext = "https://flaky.example.test/broken";
    http.get_html(root, 200, &format!(r#"<a href="{ext}">Ext</a>"#));
    // Current crawl gets bot_protection (unconfirmed) on previously confirmed 404.
    http.get_with_headers(ext, 403, vec![("CF-Mitigated", "challenge")], "challenge");

    let prev_finding = CrawlFinding {
        crawled_url: ext.to_owned(),
        relative_crawled_url: "/broken".to_owned(),
        status_code: Some(404),
        found_on_url: Some(root.to_owned()),
        relative_found_on_url: Some("/".to_owned()),
        link_text: Some("Ext".to_owned()),
        resource_type: "link".to_owned(),
        error_message: Some("request_failed".to_owned()),
        internal: false,
        carried_forward: Some(false),
        current_error_message: None,
        failing_since: None,
        failing_days: None,
        current_failing_since: None,
    };
    storage.set_baseline(CrawlBaseline {
        run_id: 400,
        policy_version: Some(2),
        finding_ids: vec![prev_finding.identity()],
        reclassified_ids: Vec::new(),
        failing: HashMap::new(),
        urls: vec![prev_finding],
        mixed_content: Vec::new(),
    });

    let cfg = json!({
        "respect_robots": false,
        "types": ["link"],
        "check_include_external_links": true,
    });
    storage.set_settings(true, cfg.clone());
    let engine = make_engine(http, Arc::clone(&storage), lock, clock);

    let ctx = make_context(CheckKey::BrokenLinks, root, now, cfg);
    let (out, _) = execute_broken_links(&engine, &ctx, &NoopCrawlRunControl)
        .await
        .unwrap();
    let RunOutcome::Completed(c) = out else {
        panic!("expected completed");
    };
    // Confirmed 404 was carried forward (still Warning, no duplicate row, no new_broken_found event).
    assert_eq!(c.result, RunResult::Warning);
    assert!(c.events.is_empty());
    let staged = storage.latest_staged().unwrap();
    let matching: Vec<&CrawlFinding> = staged
        .artifact
        .urls
        .iter()
        .filter(|f| f.crawled_url == ext)
        .collect();
    assert_eq!(matching.len(), 1);
    assert_eq!(matching[0].carried_forward, Some(true));
    assert_eq!(matching[0].status_code, Some(404));
    assert_eq!(
        matching[0].current_error_message.as_deref(),
        Some("bot_protection")
    );
}

#[tokio::test]
async fn mixed_content_returns_not_https_on_http_site_and_emits_new_finding_event() {
    let now = base_time();
    let clock = Arc::new(MutableClock::new(now));
    let http = Arc::new(FakeHttp::new());
    let storage = Arc::new(MemoryStorage::new());
    let lock = Arc::new(CountingLock::new());

    // HTTP site -> mixed_content.not_https
    let http_root = "http://plain.example.test/";
    http.get_html(http_root, 200, "<html>Hello</html>");
    storage.set_settings(true, json!({ "respect_robots": false }));
    let engine = make_engine(
        Arc::clone(&http),
        Arc::clone(&storage),
        Arc::clone(&lock),
        Arc::clone(&clock),
    );
    let ctx_http = make_context(CheckKey::MixedContent, http_root, now, json!({}));
    let (out_http, _) = execute_mixed_content(&engine, &ctx_http, &NoopCrawlRunControl)
        .await
        .unwrap();
    let RunOutcome::Completed(c_http) = out_http else {
        panic!("expected completed");
    };
    assert_eq!(c_http.result, RunResult::Failed);
    assert_eq!(c_http.summary, "mixed_content.not_https");

    // HTTPS site with new mixed content finding vs empty baseline -> mixed_content.new_finding
    let https_root = "https://secure.example.test/";
    let storage2 = Arc::new(MemoryStorage::new());
    storage2.set_settings(true, json!({ "respect_robots": false }));
    storage2.set_baseline(CrawlBaseline {
        run_id: 450,
        policy_version: Some(2),
        finding_ids: Vec::new(),
        reclassified_ids: Vec::new(),
        failing: HashMap::new(),
        urls: Vec::new(),
        mixed_content: Vec::new(),
    });
    http.get_html(
        https_root,
        200,
        r#"<script src="http://cdn.example.test/app.js"></script>"#,
    );
    let engine2 = make_engine(http, storage2, lock, clock);
    let ctx_https = make_context(CheckKey::MixedContent, https_root, now, json!({}));
    let (out_https, _) = execute_mixed_content(&engine2, &ctx_https, &NoopCrawlRunControl)
        .await
        .unwrap();
    let RunOutcome::Completed(c_https) = out_https else {
        panic!("expected completed");
    };
    assert_eq!(c_https.result, RunResult::Failed);
    assert_eq!(c_https.events.len(), 1);
    assert_eq!(c_https.events[0].event_type, "mixed_content.new_finding");
    assert_eq!(c_https.events[0].presentation_params, None);
    assert_eq!(c_https.events[0].payload["count"], 1);
}

#[tokio::test]
async fn oversized_start_page_without_final_url_returns_no_result_for_mixed_content() {
    let now = base_time();
    let clock = Arc::new(MutableClock::new(now));
    let http = Arc::new(FakeHttp::new());
    let storage = Arc::new(MemoryStorage::new());
    let lock = Arc::new(CountingLock::new());

    let root = "https://huge.example.test/";
    let mut too_large = FetchFailure::new(FetchFailureKind::TooLarge);
    too_large.status = Some(200);
    http.respond(
        "GET",
        root,
        FetchResult::from_failure(too_large, Vec::new()),
    );
    http.respond(
        "HEAD",
        root,
        FetchResult::from_failure(FetchFailure::new(FetchFailureKind::Timeout), Vec::new()),
    );
    storage.set_settings(true, json!({ "respect_robots": false }));
    let engine = make_engine(http, storage, lock, clock);
    let ctx = make_context(CheckKey::MixedContent, root, now, json!({}));
    let (out, _) = execute_mixed_content(&engine, &ctx, &NoopCrawlRunControl)
        .await
        .unwrap();
    assert!(matches!(
        out,
        RunOutcome::NoResult(NoResultReason::MixedContentStartPageNotScanned)
    ));
}

#[tokio::test]
async fn nofollow_root_is_not_crawlable_for_broken_links_but_scanned_for_mixed_content() {
    let now = base_time();
    let clock = Arc::new(MutableClock::new(now));
    let http = Arc::new(FakeHttp::new());
    let storage = Arc::new(MemoryStorage::new());
    let lock = Arc::new(CountingLock::new());

    let root = "https://nf.example.test/";
    http.get_html(
        root,
        200,
        r#"<head><meta name="robots" content="nofollow"></head><body><a href="/child">Child</a><img src="http://cdn.example.test/a.png"></body>"#,
    );
    storage.set_settings(true, json!({ "respect_robots": true }));
    let engine = make_engine(
        Arc::clone(&http),
        Arc::clone(&storage),
        Arc::clone(&lock),
        Arc::clone(&clock),
    );

    let ctx_bl = make_context(
        CheckKey::BrokenLinks,
        root,
        now,
        json!({ "respect_robots": true }),
    );
    let (out_bl, _) = execute_broken_links(&engine, &ctx_bl, &NoopCrawlRunControl)
        .await
        .unwrap();
    let RunOutcome::Completed(c_bl) = out_bl else {
        panic!("expected completed");
    };
    assert_eq!(c_bl.summary, "crawl.not_crawlable.nofollow.not_checked");
    assert!(c_bl.verified_nothing);
    // Child link must NOT have been fetched.
    assert!(http.requests().iter().all(|r| !r.url.ends_with("/child")));

    let ctx_mc = make_context(CheckKey::MixedContent, root, now, json!({}));
    let (out_mc, _) = execute_mixed_content(&engine, &ctx_mc, &NoopCrawlRunControl)
        .await
        .unwrap();
    let RunOutcome::Completed(c_mc) = out_mc else {
        panic!("expected completed");
    };
    assert_eq!(c_mc.result, RunResult::Failed);
    assert_eq!(c_mc.summary, "mixed_content.nofollow.failed");
    assert_eq!(c_mc.metrics.unwrap()["mixed_content"], 1);
}

#[tokio::test]
async fn redacts_secrets_and_skips_external_links_at_max_depth() {
    let now = base_time();
    let clock = Arc::new(MutableClock::new(now));
    let http = Arc::new(FakeHttp::new());
    let storage = Arc::new(MemoryStorage::new());
    let lock = Arc::new(CountingLock::new());

    let root = "https://depth.example.test/";
    http.get_html(
        root,
        200,
        r#"<a href="/missing/top-secret-token?api_key=abc123">Leak top-secret-token</a><a href="https://ext.example.test/ignored-at-depth-0">Ext</a>"#,
    );
    http.get_html(
        "https://depth.example.test/missing/top-secret-token?api_key=abc123",
        404,
        "not found",
    );

    // max_depth = 0: internal links are NOT crawled, external links are NOT extracted.
    let cfg = json!({
        "respect_robots": false,
        "max_depth": 0,
        "check_include_external_links": true,
    });
    storage.set_settings(true, cfg.clone());
    let engine = make_engine(
        Arc::clone(&http),
        Arc::clone(&storage),
        Arc::clone(&lock),
        Arc::clone(&clock),
    );
    let mut ctx = make_context(CheckKey::BrokenLinks, root, now, cfg);
    ctx.crawler_headers = vec![HeaderPair {
        name: "X-Token".to_owned(),
        value: "top-secret-token".to_owned(),
    }];

    let (out, _) = execute_broken_links(&engine, &ctx, &NoopCrawlRunControl)
        .await
        .unwrap();
    let RunOutcome::Completed(c) = out else {
        panic!("expected completed");
    };
    assert_eq!(c.result, RunResult::Succeeded);
    // At depth == max_depth (0), external link was NOT fetched.
    assert!(
        http.requests()
            .iter()
            .all(|r| !r.url.contains("ext.example.test"))
    );
    // Check secret redaction in stored artifact.
    let cached = storage.cached_collection.lock().unwrap().clone().unwrap();
    assert!(!cached.contains("top-secret-token"));
    assert!(!cached.contains("abc123"));
}

#[test]
fn php_json_encode_escapes_forward_slashes() {
    let val = json!({ "urls": ["https://example.com/a/b"] });
    let encoded = php_json_encode(&val).unwrap();
    assert_eq!(encoded, r#"{"urls":["https:\/\/example.com\/a\/b"]}"#);
}

#[tokio::test]
async fn caps_invalid_urls_at_100_per_page_and_suppresses_links_on_http_error_pages() {
    let now = base_time();
    let clock = Arc::new(MutableClock::new(now));
    let http = Arc::new(FakeHttp::new());
    let storage = Arc::new(MemoryStorage::new());
    let lock = Arc::new(CountingLock::new());

    let root = "https://hygiene.example.test/";
    let mut html = String::from(
        r#"<a href="/error-page">Err</a><a href="/cdn-cgi/l/email-protection#abc">Mail</a>"#,
    );
    for i in 0..105 {
        html.push_str(&format!(
            r#"<a href="http://BAD HOST {i}: invalid">Bad</a>"#
        ));
    }
    http.get_html(root, 200, &html);
    http.get_html(
        "https://hygiene.example.test/error-page",
        500,
        r#"<a href="/must-not-follow">Hidden</a>"#,
    );

    let cfg = json!({ "respect_robots": false, "types": ["link"] });
    storage.set_settings(true, cfg.clone());
    let engine = make_engine(Arc::clone(&http), Arc::clone(&storage), lock, clock);
    let ctx = make_context(CheckKey::BrokenLinks, root, now, cfg);
    let (out, _) = execute_broken_links(&engine, &ctx, &NoopCrawlRunControl)
        .await
        .unwrap();
    let RunOutcome::Completed(c) = out else {
        panic!("expected completed");
    };
    assert_eq!(c.result, RunResult::Failed);
    // Links on 500 error page and email-protection links are never crawled.
    assert!(
        http.requests()
            .iter()
            .all(|r| !r.url.ends_with("/must-not-follow") && !r.url.contains("email-protection"))
    );
    let staged = storage.latest_staged().unwrap();
    let invalid_count = staged
        .artifact
        .urls
        .iter()
        .filter(|u| u.error_message.as_deref() == Some("invalid URL"))
        .count();
    assert_eq!(invalid_count, 100);
    assert!(
        staged
            .artifact
            .notes
            .iter()
            .any(|n| n.key == "crawl.discovery.invalid_url_limit")
    );
    assert!(
        staged
            .artifact
            .notes
            .iter()
            .any(|n| n.key == "crawl.discovery.http_error_pages")
    );
}

#[tokio::test]
async fn recovered_page_on_retry_marks_crawl_incomplete_and_404_clears_http_error_reason() {
    let now = base_time();
    let clock = Arc::new(MutableClock::new(now));
    let http = Arc::new(FakeHttp::new());
    let storage = Arc::new(MemoryStorage::new());
    let lock = Arc::new(CountingLock::new());

    let root = "https://retry-page.example.test/";
    http.get_html(
        root,
        200,
        r#"<a href="/recovered">Rec</a><a href="/missing-later">Miss</a>"#,
    );
    // /recovered: 502 on main pass, 200 on retry -> links were never extracted -> RequestFailed incomplete!
    http.get_html("https://retry-page.example.test/recovered", 502, "bad gw");
    http.get_html("https://retry-page.example.test/recovered", 200, "ok");
    // /missing-later: 502 on main pass, 404 on retry -> finding, not lost coverage!
    http.get_html(
        "https://retry-page.example.test/missing-later",
        502,
        "bad gw",
    );
    http.get_html(
        "https://retry-page.example.test/missing-later",
        404,
        "not found",
    );

    let cfg = json!({ "respect_robots": false, "types": ["link"] });
    storage.set_settings(true, cfg.clone());
    let engine = make_engine(http, Arc::clone(&storage), lock, clock);
    let ctx = make_context(CheckKey::BrokenLinks, root, now, cfg);
    let (out, _) = execute_broken_links(&engine, &ctx, &NoopCrawlRunControl)
        .await
        .unwrap();
    let RunOutcome::Completed(c) = out else {
        panic!("expected completed");
    };
    assert_eq!(c.result, RunResult::Failed);
    assert!(c.incomplete);
    let staged = storage.latest_staged().unwrap();
    let rec = staged
        .artifact
        .urls
        .iter()
        .find(|u| u.crawled_url.ends_with("/recovered"))
        .unwrap();
    assert_eq!(rec.status_code, Some(200));
    assert_eq!(rec.error_message, None);
    let miss = staged
        .artifact
        .urls
        .iter()
        .find(|u| u.crawled_url.ends_with("/missing-later"))
        .unwrap();
    assert_eq!(miss.status_code, Some(404));
    assert!(
        staged
            .artifact
            .notes
            .iter()
            .any(|n| n.key == "crawl.discovery.request_failed")
    );
}

#[tokio::test]
async fn cancellation_returns_cancelled_and_releases_site_lock() {
    struct CancelledControl;
    impl CrawlRunControl for CancelledControl {
        fn assert_active<'a>(&'a self) -> BoxFuture<'a, Result<(), DbError>> {
            Box::pin(async { Err(DbError::Cancelled) })
        }
        fn report_progress<'a>(
            &'a self,
            _done: i32,
            _total: i32,
            _phase_label: &'a str,
        ) -> BoxFuture<'a, Result<(), DbError>> {
            Box::pin(async { Err(DbError::Cancelled) })
        }
    }

    let now = base_time();
    let clock = Arc::new(MutableClock::new(now));
    let http = Arc::new(FakeHttp::new());
    let storage = Arc::new(MemoryStorage::new());
    let lock = Arc::new(CountingLock::new());
    storage.set_settings(true, json!({ "respect_robots": false }));
    let engine = make_engine(http, storage, Arc::clone(&lock), clock);
    let ctx = make_context(
        CheckKey::BrokenLinks,
        "https://cancel.example.test/",
        now,
        json!({ "respect_robots": false }),
    );
    let res = execute_broken_links(&engine, &ctx, &CancelledControl).await;
    assert!(matches!(res, Err(CrawlError::Cancelled)));
    assert_eq!(*lock.acquired.lock().unwrap(), 1);
    assert_eq!(*lock.released.lock().unwrap(), 1);
}

#[tokio::test]
async fn start_page_policy_refusal_reports_specific_policy_summary() {
    let now = base_time();
    let clock = Arc::new(MutableClock::new(now));
    let http = Arc::new(FakeHttp::new());
    let storage = Arc::new(MemoryStorage::new());
    let lock = Arc::new(CountingLock::new());
    let root = "https://private.example.test/";
    let mut refused = FetchFailure::new(FetchFailureKind::PrivateTarget);
    refused.target_class = Some("loopback".to_owned());
    http.respond("GET", root, FetchResult::from_failure(refused, Vec::new()));
    storage.set_settings(true, json!({ "respect_robots": false }));
    let engine = make_engine(http, storage, lock, clock);
    let ctx = make_context(
        CheckKey::BrokenLinks,
        root,
        now,
        json!({ "respect_robots": false }),
    );
    let (out, _) = execute_broken_links(&engine, &ctx, &NoopCrawlRunControl)
        .await
        .unwrap();
    let RunOutcome::Completed(c) = out else {
        panic!("expected completed");
    };
    assert_eq!(c.result, RunResult::Errored);
    assert_eq!(c.summary, "checks.policy.loopback");
}

#[tokio::test]
async fn artifact_too_large_during_staging_returns_incomplete_resources_errored() {
    struct OversizeStorage;
    impl CrawlStorage for OversizeStorage {
        fn read_broken_links_settings<'a>(
            &'a self,
            _site_id: i64,
        ) -> BoxFuture<'a, Result<Option<SiteBrokenLinksSettings>, DbError>> {
            Box::pin(async {
                Ok(Some(SiteBrokenLinksSettings {
                    enabled: true,
                    config: json!({ "respect_robots": false, "max_pages": 500 }),
                }))
            })
        }
        fn read_cached_collection<'a>(
            &'a self,
            _site_id: i64,
        ) -> BoxFuture<'a, Result<Option<String>, DbError>> {
            Box::pin(async { Ok(None) })
        }
        fn upsert_collection<'a>(
            &'a self,
            _check_id: i64,
            _site_id: i64,
            _encoded_artifact: &'a str,
            _collected_at: DateTime<Utc>,
        ) -> BoxFuture<'a, Result<(), DbError>> {
            Box::pin(async { Ok(()) })
        }
        fn baseline_for_evaluation<'a>(
            &'a self,
            _check_id: i64,
        ) -> BoxFuture<'a, Result<Option<CrawlBaseline>, DbError>> {
            Box::pin(async { Ok(None) })
        }
        fn stage_snapshot<'a>(
            &'a self,
            _input: &'a StageSnapshotInput,
        ) -> BoxFuture<'a, Result<(), StageError>> {
            Box::pin(async {
                Err(StageError::ArtifactTooLarge {
                    bytes: MAX_ARTIFACT_BYTES + 1,
                    page_cap: 500,
                })
            })
        }
    }

    let now = base_time();
    let clock = Arc::new(MutableClock::new(now));
    let http = Arc::new(FakeHttp::new());
    let root = "https://huge-artifact.example.test/";
    http.get_html(root, 200, "<html>OK</html>");

    let engine = CrawlEngine {
        http,
        storage: Arc::new(OversizeStorage),
        lock: Arc::new(NoopSiteLock),
        encrypter: LaravelEncrypter::from_raw_keys(vec![[0x55u8; 32]]).unwrap(),
        runtime: CrawlRuntimeConfig::default(),
        clock: Arc::clone(&clock) as Arc<dyn Clock>,
        sleeper: Arc::new(InstantSleeper::new(clock)),
    };
    let ctx = make_context(
        CheckKey::BrokenLinks,
        root,
        now,
        json!({ "respect_robots": false, "max_pages": 500 }),
    );
    let (out, _) = execute_broken_links(&engine, &ctx, &NoopCrawlRunControl)
        .await
        .unwrap();
    let RunOutcome::Completed(c) = out else {
        panic!("expected completed");
    };
    assert_eq!(c.result, RunResult::Errored);
    assert_eq!(c.summary, "broken_links.incomplete_resources");
    assert!(c.incomplete);
    assert!(c.verified_nothing);
    assert_eq!(
        c.evidence.unwrap()["notes"][0]["key"],
        "crawl.coverage.storage_limit"
    );
}
