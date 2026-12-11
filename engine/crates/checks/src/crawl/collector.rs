use std::collections::{HashMap, HashSet, VecDeque};
use std::time::Duration as StdDuration;

use chrono::{DateTime, Duration, NaiveDateTime, Utc};
use futures_util::StreamExt;
use futures_util::stream::FuturesOrdered;
use heptapod_core::{
    CheckContext, Clock, FetchFailure, FetchFailureKind, HeaderPair, LaravelEncrypter,
};
use heptapod_db::{AttemptControl, BoxFuture, DbError, RedisConfig};
use heptapod_http::{
    FetchRequest, FetchResult, GuardedHttpClient, HttpConfigError, RedirectPolicy, TargetHost,
};
use redis::AsyncCommands;
use serde_json::{Map, Value};
use spatie_robots_txt::RobotsTxt;
use url::Url;
use uuid::Uuid;

use crate::automated_block::{AutomatedCheckBlock, AutomatedCheckBlockReason, BODY_PREFIX_BYTES};
use crate::crawl::config::{
    CrawlRuntimeConfig, CrawlSettings, compute_config_fingerprint, compute_target_fingerprint,
};
use crate::crawl::html::{
    PageRobots, extract_links, has_non_http_scheme, sanitize_invalid_url, scan_mixed_content,
};
use crate::crawl::persistence::{CrawlStorage, format_iso_utc};
use crate::crawl::policy::{HtmlPage, LinkClassificationPolicy};
use crate::crawl::types::{
    COMPARISON_LIMIT, CrawlArtifact, CrawlDiscoveryReason, CrawlFinding, MAX_ARTIFACT_BYTES,
    MAX_URL_BYTES, MixedContentFinding, NotCrawlableReason, PresentationPart, ResourceKind,
};
use crate::crawl::url_hygiene::{BrowserUrl, CrawlWhitelist};

const INVALID_URLS_PER_PAGE: usize = 100;
const MAX_START_REDIRECTS: usize = 5;
const RETRY_DELAYS_SECONDS: [i64; 2] = [2, 10];
const RETRIES_PER_HOST: usize = 10;
const RETRY_TIMEOUT_FACTOR: i64 = 3;

const LOCK_RELEASE_LUA: &str = r#"
if redis.call("get", KEYS[1]) == ARGV[1] then
    return redis.call("del", KEYS[1])
else
    return 0
end
"#;

#[derive(Debug, thiserror::Error)]
pub enum CollectorError {
    #[error("Crawl artifact exceeds the maximum byte limit ({bytes} > {MAX_ARTIFACT_BYTES}).")]
    ArtifactTooLarge { bytes: usize, page_cap: usize },

    #[error("Crawl start URL redirects off-site.")]
    StartRedirectOffSite { target_url: String },

    #[error("Crawl start redirect changes the crawler credentials origin.")]
    StartRedirectOriginChanged { target_url: String },

    #[error("Crawl start page unavailable. {}", failure.detail())]
    TargetUnavailable { failure: Box<FetchFailure> },

    #[error("check run cancelled or lease lost")]
    Cancelled,

    #[error("invalid crawl configuration: {0}")]
    InvalidConfig(String),

    #[error("HTTP configuration error: {0}")]
    HttpConfig(#[from] HttpConfigError),

    #[error("database error: {0}")]
    Db(#[from] DbError),

    #[error("crawl site lock error: {0}")]
    Lock(String),

    #[error("{0}")]
    Runtime(String),
}

pub trait CrawlHttpClient: Send + Sync {
    fn fetch<'a>(
        &'a self,
        request: &'a FetchRequest,
        context: &'a CheckContext,
    ) -> BoxFuture<'a, Result<FetchResult, HttpConfigError>>;
}

impl CrawlHttpClient for GuardedHttpClient {
    fn fetch<'a>(
        &'a self,
        request: &'a FetchRequest,
        context: &'a CheckContext,
    ) -> BoxFuture<'a, Result<FetchResult, HttpConfigError>> {
        Box::pin(GuardedHttpClient::fetch(self, request, context))
    }
}

pub trait CrawlRunControl: Send + Sync {
    fn assert_active<'a>(&'a self) -> BoxFuture<'a, Result<(), DbError>>;

    fn report_progress<'a>(
        &'a self,
        done: i32,
        total: i32,
        phase_label: &'a str,
    ) -> BoxFuture<'a, Result<(), DbError>>;
}

impl CrawlRunControl for AttemptControl {
    fn assert_active<'a>(&'a self) -> BoxFuture<'a, Result<(), DbError>> {
        Box::pin(AttemptControl::assert_active(self))
    }

    fn report_progress<'a>(
        &'a self,
        done: i32,
        total: i32,
        phase_label: &'a str,
    ) -> BoxFuture<'a, Result<(), DbError>> {
        Box::pin(AttemptControl::report_progress(
            self,
            done,
            total,
            phase_label,
        ))
    }
}

#[derive(Debug, Default, Clone, Copy)]
pub struct NoopCrawlRunControl;

impl CrawlRunControl for NoopCrawlRunControl {
    fn assert_active<'a>(&'a self) -> BoxFuture<'a, Result<(), DbError>> {
        Box::pin(async { Ok(()) })
    }

    fn report_progress<'a>(
        &'a self,
        _done: i32,
        _total: i32,
        _phase_label: &'a str,
    ) -> BoxFuture<'a, Result<(), DbError>> {
        Box::pin(async { Ok(()) })
    }
}

pub trait CrawlSleeper: Send + Sync {
    fn sleep_millis<'a>(&'a self, millis: u64) -> BoxFuture<'a, ()>;
}

#[derive(Debug, Default, Clone, Copy)]
pub struct TokioCrawlSleeper;

impl CrawlSleeper for TokioCrawlSleeper {
    fn sleep_millis<'a>(&'a self, millis: u64) -> BoxFuture<'a, ()> {
        Box::pin(tokio::time::sleep(StdDuration::from_millis(millis)))
    }
}

pub trait SiteLockGuard: Send + Sync {
    fn release<'a>(self: Box<Self>) -> BoxFuture<'a, ()>;
}

pub trait SiteLockProvider: Send + Sync {
    fn acquire<'a>(
        &'a self,
        site_id: i64,
        ttl_seconds: u64,
        wait_seconds: u64,
        control: &'a dyn CrawlRunControl,
    ) -> BoxFuture<'a, Result<Box<dyn SiteLockGuard>, CollectorError>>;
}

#[derive(Debug, Clone)]
pub struct RedisSiteLock {
    config: RedisConfig,
}

impl RedisSiteLock {
    pub fn new(config: RedisConfig) -> Self {
        Self { config }
    }
}

struct RedisSiteLockGuard {
    conn: redis::aio::MultiplexedConnection,
    key: String,
    token: String,
}

impl SiteLockGuard for RedisSiteLockGuard {
    fn release<'a>(mut self: Box<Self>) -> BoxFuture<'a, ()> {
        Box::pin(async move {
            let script = redis::Script::new(LOCK_RELEASE_LUA);
            let res: Result<i32, redis::RedisError> = script
                .key(&self.key)
                .arg(&self.token)
                .invoke_async(&mut self.conn)
                .await;
            if let Err(err) = res {
                tracing::warn!(
                    lock_key = %self.key,
                    error = %err,
                    "failed to release crawl site Redis lock"
                );
            }
        })
    }
}

impl SiteLockProvider for RedisSiteLock {
    fn acquire<'a>(
        &'a self,
        site_id: i64,
        ttl_seconds: u64,
        wait_seconds: u64,
        control: &'a dyn CrawlRunControl,
    ) -> BoxFuture<'a, Result<Box<dyn SiteLockGuard>, CollectorError>> {
        Box::pin(async move {
            let client = redis::Client::open(self.config.cache_connection_info())
                .map_err(|e| CollectorError::Lock(format!("invalid redis config: {e}")))?;
            let mut conn = client
                .get_multiplexed_async_connection()
                .await
                .map_err(|e| CollectorError::Lock(format!("redis connection failed: {e}")))?;

            let key = self.config.cache_key(&format!("crawl:site:{site_id}"));
            let token = Uuid::new_v4().to_string();
            let started = std::time::Instant::now();
            let max_wait = StdDuration::from_secs(wait_seconds);
            let opts = redis::SetOptions::default()
                .conditional_set(redis::ExistenceCheck::NX)
                .with_expiration(redis::SetExpiry::EX(ttl_seconds.max(1)));

            loop {
                check_active(control).await?;
                let acquired: Option<String> =
                    conn.set_options(&key, &token, opts.clone())
                        .await
                        .map_err(|e| CollectorError::Lock(format!("redis lock SET failed: {e}")))?;
                if acquired.is_some() {
                    return Ok(
                        Box::new(RedisSiteLockGuard { conn, key, token }) as Box<dyn SiteLockGuard>
                    );
                }
                if started.elapsed() >= max_wait {
                    return Err(CollectorError::Lock(format!(
                        "timed out waiting {wait_seconds}s for crawl site lock {key}"
                    )));
                }
                tokio::time::sleep(StdDuration::from_millis(250)).await;
            }
        })
    }
}

#[derive(Debug, Default, Clone, Copy)]
pub struct NoopSiteLock;

struct NoopSiteLockGuard;

impl SiteLockGuard for NoopSiteLockGuard {
    fn release<'a>(self: Box<Self>) -> BoxFuture<'a, ()> {
        Box::pin(async {})
    }
}

impl SiteLockProvider for NoopSiteLock {
    fn acquire<'a>(
        &'a self,
        _site_id: i64,
        _ttl_seconds: u64,
        _wait_seconds: u64,
        control: &'a dyn CrawlRunControl,
    ) -> BoxFuture<'a, Result<Box<dyn SiteLockGuard>, CollectorError>> {
        Box::pin(async move {
            check_active(control).await?;
            Ok(Box::new(NoopSiteLockGuard) as Box<dyn SiteLockGuard>)
        })
    }
}

#[derive(Debug, Clone)]
struct QueuedPage {
    url: String,
    depth: usize,
    found_on_url: Option<String>,
    link_text: Option<String>,
    resource_type: ResourceKind,
}

#[derive(Debug, Clone)]
struct StatusCandidate {
    url: String,
    found_on_url: String,
    link_text: Option<String>,
    resource_type: ResourceKind,
}

struct ObserverState {
    site_url: String,
    page_cap: usize,
    root_failure: Option<FetchFailure>,
    start_page_final_url: Option<String>,
    start_page_too_large: bool,
    not_crawlable_reason: Option<NotCrawlableReason>,
    invalid_truncated: bool,
    mixed_cap_reached: bool,
    unreadable_pages: HashMap<String, CrawlDiscoveryReason>,
    invalid_on_page: HashMap<String, HashSet<String>>,
    urls: Vec<CrawlFinding>,
    mixed: Vec<MixedContentFinding>,
    observed_pages: Vec<String>,
    observed_pages_set: HashSet<String>,
    crawled_pages: HashSet<String>,
    nofollow_pages: Vec<String>,
    nofollow_pages_set: HashSet<String>,
}

impl ObserverState {
    fn new(site_url: String, page_cap: usize) -> Self {
        Self {
            site_url,
            page_cap,
            root_failure: None,
            start_page_final_url: None,
            start_page_too_large: false,
            not_crawlable_reason: None,
            invalid_truncated: false,
            mixed_cap_reached: false,
            unreadable_pages: HashMap::new(),
            invalid_on_page: HashMap::new(),
            urls: Vec::new(),
            mixed: Vec::new(),
            observed_pages: Vec::new(),
            observed_pages_set: HashSet::new(),
            crawled_pages: HashSet::new(),
            nofollow_pages: Vec::new(),
            nofollow_pages_set: HashSet::new(),
        }
    }

    #[expect(
        clippy::too_many_arguments,
        reason = "records a crawl observation with all finding columns"
    )]
    fn record(
        &mut self,
        url: &str,
        status: Option<u16>,
        found_on: Option<&str>,
        link_text: Option<&str>,
        resource_type: ResourceKind,
        mut error: Option<String>,
        page: bool,
    ) {
        let bounded = BrowserUrl::bounded_url(&BrowserUrl::safe_url(url));
        if page {
            self.crawled_pages.insert(bounded.clone());
        }
        let found_on_bounded = found_on.map(|f| BrowserUrl::bounded_url(&BrowserUrl::safe_url(f)));
        let internal = BrowserUrl::is_same_site(&bounded, &self.site_url);
        if !internal
            && error.is_none()
            && let Some(st) = status
            && st >= 400
        {
            error = LinkClassificationPolicy::response_label(false, st, &[], &[]);
        }
        let rel_crawled = BrowserUrl::bounded_url(&BrowserUrl::relative(&bounded));
        let rel_found = found_on_bounded
            .as_deref()
            .map(|f| BrowserUrl::bounded_url(&BrowserUrl::relative(f)));

        self.urls.push(CrawlFinding {
            crawled_url: bounded,
            relative_crawled_url: rel_crawled,
            status_code: status,
            found_on_url: found_on_bounded,
            relative_found_on_url: rel_found,
            link_text: BrowserUrl::bound_link_text(link_text),
            resource_type: resource_type.as_str().to_owned(),
            error_message: error,
            internal,
            carried_forward: None,
            current_error_message: None,
            failing_since: None,
            failing_days: None,
            current_failing_since: None,
        });
    }

    fn record_external(
        &mut self,
        url: &str,
        result: &FetchResult,
        found_on: &str,
        link_text: Option<&str>,
        resource_type: ResourceKind,
        response_label: Option<String>,
    ) {
        let error = match &result.failure {
            Some(failure) if failure.kind != FetchFailureKind::HttpStatus => {
                Some(LinkClassificationPolicy::failure_label(failure))
            }
            _ => response_label,
        };
        self.record(
            url,
            result.status,
            Some(found_on),
            link_text,
            resource_type,
            error,
            false,
        );
    }

    fn inspect_page(
        &mut self,
        url: &str,
        final_url: &str,
        status: u16,
        content_type: &str,
        body: &str,
    ) -> bool {
        let mime = extract_mime(content_type);
        if !BrowserUrl::is_same_site(final_url, &self.site_url)
            || !(200..300).contains(&status)
            || !matches!(mime.as_str(), "text/html" | "application/xhtml+xml")
        {
            return false;
        }
        if !scan_mixed_content(url, final_url, body, &mut self.mixed) {
            self.mixed_cap_reached = true;
            return false;
        }
        for page_u in [
            BrowserUrl::bounded_url(&BrowserUrl::safe_url(url)),
            BrowserUrl::bounded_url(&BrowserUrl::safe_url(final_url)),
        ] {
            if self.observed_pages_set.insert(page_u.clone()) {
                self.observed_pages.push(page_u);
            }
        }
        true
    }

    fn exclude_page_from_link_coverage(&mut self, url: &str, final_url: &str) {
        for page_u in [
            BrowserUrl::bounded_url(&BrowserUrl::safe_url(url)),
            BrowserUrl::bounded_url(&BrowserUrl::safe_url(final_url)),
        ] {
            if self.nofollow_pages_set.insert(page_u.clone()) {
                self.nofollow_pages.push(page_u);
            }
        }
    }

    fn authentication_required(&mut self, status: u16, has_crawler_headers: bool) {
        if has_crawler_headers {
            let mut failure = FetchFailure::new(FetchFailureKind::HttpStatus);
            failure.status = Some(status);
            self.root_failure = Some(failure);
        } else {
            self.not_crawlable_reason = Some(NotCrawlableReason::AuthenticationRequired);
        }
    }

    fn record_invalid(
        &mut self,
        raw_url: &str,
        found_on: &str,
        link_text: Option<&str>,
        resource_type: ResourceKind,
    ) {
        let label = sanitize_invalid_url(raw_url);
        let source = BrowserUrl::safe_url(found_on);
        let page_set = self.invalid_on_page.entry(source.clone()).or_default();
        if page_set.contains(&label) {
            return;
        }
        if page_set.len() >= INVALID_URLS_PER_PAGE || self.urls.len() >= COMPARISON_LIMIT {
            self.invalid_truncated = true;
            return;
        }
        page_set.insert(label.clone());
        let rel_source = BrowserUrl::relative(&source);
        self.urls.push(CrawlFinding {
            crawled_url: label.clone(),
            relative_crawled_url: label,
            status_code: None,
            found_on_url: Some(source),
            relative_found_on_url: Some(rel_source),
            link_text: BrowserUrl::bound_link_text(link_text),
            resource_type: resource_type.as_str().to_owned(),
            error_message: Some("invalid URL".to_owned()),
            internal: false,
            carried_forward: None,
            current_error_message: None,
            failing_since: None,
            failing_days: None,
            current_failing_since: None,
        });
    }
}

struct ParserState {
    origin: String,
    allowed_types: HashSet<ResourceKind>,
    max_depth: usize,
    external_limit: usize,
    resource_limit: usize,
    resources_order: Vec<StatusCandidate>,
    resources_seen: HashSet<String>,
    external_order: Vec<StatusCandidate>,
    external_seen: HashSet<String>,
    truncated: bool,
    resource_cap_reached: bool,
    discovery_reasons_order: Vec<CrawlDiscoveryReason>,
    discovery_reasons_set: HashSet<CrawlDiscoveryReason>,
    depth_excluded: HashSet<String>,
    http_error_pages: HashMap<String, u16>,
    request_failed_pages: HashSet<String>,
    discovered_order: Vec<String>,
    discovered_set: HashSet<String>,
}

impl ParserState {
    fn new(
        origin: String,
        allowed_types: HashSet<ResourceKind>,
        max_depth: usize,
        external_limit: usize,
        resource_limit: usize,
    ) -> Self {
        let mut discovered_order = Vec::new();
        let mut discovered_set = HashSet::new();
        discovered_set.insert(origin.clone());
        discovered_order.push(origin.clone());
        Self {
            origin,
            allowed_types,
            max_depth,
            external_limit,
            resource_limit,
            resources_order: Vec::new(),
            resources_seen: HashSet::new(),
            external_order: Vec::new(),
            external_seen: HashSet::new(),
            truncated: false,
            resource_cap_reached: false,
            discovery_reasons_order: Vec::new(),
            discovery_reasons_set: HashSet::new(),
            depth_excluded: HashSet::new(),
            http_error_pages: HashMap::new(),
            request_failed_pages: HashSet::new(),
            discovered_order,
            discovered_set,
        }
    }

    fn incomplete(&mut self, reason: CrawlDiscoveryReason) {
        if self.discovery_reasons_set.insert(reason) {
            self.discovery_reasons_order.push(reason);
        }
    }

    fn http_error_page(&mut self, url: &str, status: u16) {
        self.http_error_pages.insert(url.to_owned(), status);
        self.incomplete(CrawlDiscoveryReason::HttpErrorPages);
    }

    fn request_failed(&mut self, url: &str) {
        self.request_failed_pages.insert(url.to_owned());
        self.incomplete(CrawlDiscoveryReason::RequestFailed);
    }

    fn page_missing(&mut self, url: &str) {
        self.http_error_pages.remove(url);
        self.request_failed_pages.remove(url);
        if self.http_error_pages.is_empty() {
            self.discovery_reasons_set
                .remove(&CrawlDiscoveryReason::HttpErrorPages);
            self.discovery_reasons_order
                .retain(|r| *r != CrawlDiscoveryReason::HttpErrorPages);
        }
        if self.request_failed_pages.is_empty() {
            self.discovery_reasons_set
                .remove(&CrawlDiscoveryReason::RequestFailed);
            self.discovery_reasons_order
                .retain(|r| *r != CrawlDiscoveryReason::RequestFailed);
        }
    }

    fn extract_urls(
        &mut self,
        html: &str,
        base_url: &str,
        depth: usize,
        observer: &mut ObserverState,
    ) -> Vec<(String, Option<String>)> {
        if !BrowserUrl::is_same_site(base_url, &self.origin) {
            return Vec::new();
        }
        let (effective_base, extracted) = extract_links(html, base_url, &self.allowed_types);
        let mut internal_links = Vec::new();

        for item in extracted {
            let bounded_text = BrowserUrl::bound_link_text(item.link_text.as_deref());
            if has_non_http_scheme(&item.raw_url) {
                continue;
            }
            let resolved = BrowserUrl::normalize(&item.raw_url, Some(&effective_base))
                .filter(|u| BrowserUrl::has_host_name(u));
            let Some(normalized_url) = resolved.as_ref().filter(|u| u.len() <= MAX_URL_BYTES)
            else {
                let invalid_label = resolved.as_deref().unwrap_or(&item.raw_url);
                observer.record_invalid(
                    invalid_label,
                    base_url,
                    bounded_text.as_deref(),
                    item.resource_type,
                );
                continue;
            };
            let normalized_url = normalized_url.clone();
            if BrowserUrl::is_email_protection(&normalized_url, &self.origin) {
                continue;
            }
            let safe_discovered = BrowserUrl::safe_url(&normalized_url);
            if self.discovered_set.len() <= COMPARISON_LIMIT
                && self.discovered_set.insert(safe_discovered.clone())
            {
                self.discovered_order.push(safe_discovered);
            }

            let same_site = BrowserUrl::is_same_site(&normalized_url, &self.origin);
            if same_site && item.resource_type != ResourceKind::Link {
                if let Some(existing) = self
                    .resources_order
                    .iter_mut()
                    .find(|c| c.url == normalized_url)
                {
                    existing.found_on_url = base_url.to_owned();
                    existing.link_text = bounded_text;
                    existing.resource_type = item.resource_type;
                } else {
                    if self.resources_seen.len() >= self.resource_limit {
                        self.truncated = true;
                        self.resource_cap_reached = true;
                        continue;
                    }
                    self.resources_seen.insert(normalized_url.clone());
                    self.resources_order.push(StatusCandidate {
                        url: normalized_url,
                        found_on_url: base_url.to_owned(),
                        link_text: bounded_text,
                        resource_type: item.resource_type,
                    });
                }
            } else if same_site {
                if depth >= self.max_depth && self.depth_excluded.len() <= COMPARISON_LIMIT {
                    self.depth_excluded.insert(normalized_url.clone());
                }
                internal_links.push((normalized_url, bounded_text));
            } else if self.external_limit > 0 && depth < self.max_depth {
                if self.external_seen.contains(&normalized_url) {
                    continue;
                }
                if self.external_seen.len() >= self.external_limit {
                    self.truncated = true;
                    self.resource_cap_reached = true;
                    continue;
                }
                self.external_seen.insert(normalized_url.clone());
                self.external_order.push(StatusCandidate {
                    url: normalized_url,
                    found_on_url: base_url.to_owned(),
                    link_text: bounded_text,
                    resource_type: item.resource_type,
                });
            }
        }

        internal_links
    }
}

pub struct CrawlCollector<'a> {
    http: &'a dyn CrawlHttpClient,
    storage: &'a dyn CrawlStorage,
    lock: &'a dyn SiteLockProvider,
    encrypter: &'a LaravelEncrypter,
    runtime: &'a CrawlRuntimeConfig,
    clock: &'a dyn Clock,
    sleeper: &'a dyn CrawlSleeper,
}

impl<'a> CrawlCollector<'a> {
    pub fn new(
        http: &'a dyn CrawlHttpClient,
        storage: &'a dyn CrawlStorage,
        lock: &'a dyn SiteLockProvider,
        encrypter: &'a LaravelEncrypter,
        runtime: &'a CrawlRuntimeConfig,
        clock: &'a dyn Clock,
        sleeper: &'a dyn CrawlSleeper,
    ) -> Self {
        Self {
            http,
            storage,
            lock,
            encrypter,
            runtime,
            clock,
            sleeper,
        }
    }

    pub async fn ensure_fresh(
        &self,
        context: &CheckContext,
        control: &dyn CrawlRunControl,
    ) -> Result<CrawlArtifact, CollectorError> {
        let site_settings = self
            .storage
            .read_broken_links_settings(context.site_id)
            .await?;
        let raw_config = match site_settings {
            Some(ref s) if s.enabled => s.config.clone(),
            _ => Value::Object(Map::new()),
        };
        let config =
            CrawlSettings::from_config_value(&raw_config).map_err(CollectorError::InvalidConfig)?;

        let primary_key = self.encrypter.primary_key();
        let fingerprint = compute_config_fingerprint(
            primary_key,
            &config,
            &context.crawler_headers,
            self.runtime,
        )
        .map_err(CollectorError::Runtime)?;
        let target_fp = compute_target_fingerprint(primary_key, &context.url)
            .map_err(CollectorError::InvalidConfig)?;

        let ttl = (self.runtime.timeout_seconds + 30).max(1) as u64;
        let wait = self.runtime.lock_wait_seconds.max(1) as u64;
        let guard = self
            .lock
            .acquire(context.site_id, ttl, wait, control)
            .await?;

        let result = self
            .collect_under_lock(context, control, &config, &fingerprint, &target_fp)
            .await;

        guard.release().await;
        result
    }

    async fn collect_under_lock(
        &self,
        context: &CheckContext,
        control: &dyn CrawlRunControl,
        config: &CrawlSettings,
        fingerprint: &str,
        target_fp: &str,
    ) -> Result<CrawlArtifact, CollectorError> {
        // 1. Reuse cached collection if fresh and eligible.
        if !context.manual_run
            && !context.confirms_alert
            && let Some(cached_json) = self.storage.read_cached_collection(context.site_id).await?
            && let Ok(mut artifact) = serde_json::from_str::<CrawlArtifact>(&cached_json)
            && self.is_fresh(&artifact, context, fingerprint, target_fp)
        {
            let mut params = Map::new();
            params.insert(
                "date".to_owned(),
                Value::String(artifact.collected_at.clone()),
            );
            artifact.notes.push(PresentationPart::with_params(
                "crawl.collection_reused",
                params,
            ));
            return Ok(artifact);
        }

        let target_url = BrowserUrl::strip_fragment(&context.url)
            .ok_or_else(|| CollectorError::InvalidConfig("invalid site URL".to_owned()))?;
        let site_host = TargetHost::from_url(&context.url)
            .map_err(|e| CollectorError::InvalidConfig(e.to_string()))?;

        let excluded = CrawlWhitelist::new(&config.combined_excluded());
        let forced = CrawlWhitelist::new(&config.force_crawl_urls);

        // 2. Fetch robots.txt if respect_robots is enabled.
        let robots_txt = if config.respect_robots {
            self.fetch_robots_txt(&target_url, &site_host, context)
                .await?
        } else {
            RobotsTxt::new("")
        };

        let mut observer = ObserverState::new(target_url.clone(), config.max_pages);
        let mut parser = ParserState::new(
            target_url.clone(),
            config.resource_kinds(),
            config.max_depth,
            if config.check_include_external_links {
                self.runtime.max_status_urls
            } else {
                0
            },
            self.runtime.max_status_urls,
        );

        let _ = control
            .report_progress(0, config.max_pages as i32, "crawl")
            .await;

        let mut page_cap_reached = false;
        let mut time_limit_reached = false;
        let mut retry_after: HashMap<String, String> = HashMap::new();

        // 3. Check robots & exclusion on start URL (robots reported first, matching PHP rootOutcome).
        let start_forced = forced.matches(&target_url);
        let start_robots_disallowed = config.respect_robots
            && !start_forced
            && !robots_txt.allows_for(&target_url, &self.runtime.user_agent);
        let start_excluded = !start_forced && excluded.matches(&target_url);

        if start_robots_disallowed {
            observer.not_crawlable_reason = Some(NotCrawlableReason::RobotsDisallowed);
        } else if start_excluded {
            observer.not_crawlable_reason = Some(NotCrawlableReason::StartUrlExcluded);
        } else {
            // 4. Crawl depth 0 (start page) with hop-by-hop redirect guards.
            let mut queue: VecDeque<QueuedPage> = VecDeque::new();
            let mut visited: HashSet<String> = HashSet::new();
            visited.insert(target_url.clone());

            check_active(control).await?;
            if self.clock.now() >= context.deadline {
                time_limit_reached = true;
            } else {
                let start_outcome = self
                    .fetch_start_page_guarded(&target_url, &site_host, context)
                    .await?;
                let mut crawled_count = 1usize;

                let child_links = self
                    .process_page_outcome(
                        &QueuedPage {
                            url: target_url.clone(),
                            depth: 0,
                            found_on_url: None,
                            link_text: None,
                            resource_type: ResourceKind::Link,
                        },
                        start_outcome.result,
                        start_outcome.final_url,
                        &target_url,
                        &site_host,
                        config,
                        context,
                        control,
                        &mut observer,
                        &mut parser,
                        &mut retry_after,
                    )
                    .await?;

                if observer.root_failure.is_none() && observer.not_crawlable_reason.is_none() {
                    enqueue_internal_links(
                        child_links,
                        1,
                        &target_url,
                        &target_url,
                        config,
                        &forced,
                        &excluded,
                        &robots_txt,
                        &self.runtime.user_agent,
                        &mut visited,
                        &mut queue,
                    );

                    // 5. BFS crawl of discovered internal pages with bounded concurrency.
                    while !queue.is_empty() {
                        check_active(control).await?;
                        if self.clock.now() >= context.deadline {
                            time_limit_reached = true;
                            break;
                        }
                        if crawled_count >= config.max_pages {
                            page_cap_reached = true;
                            break;
                        }

                        let batch_size = self
                            .runtime
                            .concurrency
                            .max(1)
                            .min(config.max_pages - crawled_count)
                            .min(queue.len());
                        let mut batch = Vec::with_capacity(batch_size);
                        for _ in 0..batch_size {
                            if let Some(item) = queue.pop_front() {
                                batch.push(item);
                            }
                        }

                        let mut futures = FuturesOrdered::new();
                        for page in &batch {
                            let req = self.build_get_request(
                                &page.url,
                                &target_url,
                                &site_host,
                                self.runtime.request_timeout_seconds,
                                &context.crawler_headers,
                            );
                            futures.push_back(async move { self.http.fetch(&req, context).await });
                        }

                        let mut idx = 0usize;
                        while let Some(fetch_res) = futures.next().await {
                            let page = &batch[idx];
                            idx += 1;
                            check_active(control).await?;
                            let result = fetch_res?;
                            let final_url = result
                                .effective_url
                                .clone()
                                .unwrap_or_else(|| page.url.clone());
                            crawled_count += 1;

                            let found_links = self
                                .process_page_outcome(
                                    page,
                                    result,
                                    final_url.clone(),
                                    &target_url,
                                    &site_host,
                                    config,
                                    context,
                                    control,
                                    &mut observer,
                                    &mut parser,
                                    &mut retry_after,
                                )
                                .await?;

                            if page.depth < config.max_depth {
                                enqueue_internal_links(
                                    found_links,
                                    page.depth + 1,
                                    &final_url,
                                    &target_url,
                                    config,
                                    &forced,
                                    &excluded,
                                    &robots_txt,
                                    &self.runtime.user_agent,
                                    &mut visited,
                                    &mut queue,
                                );
                            }
                        }
                    }

                    if crawled_count >= config.max_pages && !queue.is_empty() {
                        page_cap_reached = true;
                    }
                }
            }
        }

        // 6. Validate root outcome (matching CrawlCollector::rootOutcome).
        check_active(control).await?;
        if let Some(root_failure) = observer.root_failure.take() {
            return Err(CollectorError::TargetUnavailable {
                failure: Box::new(root_failure),
            });
        }
        time_limit_reached = time_limit_reached || self.clock.now() >= context.deadline;
        let nothing_observed = observer.urls.is_empty() && observer.observed_pages.is_empty();
        if !time_limit_reached
            && observer.not_crawlable_reason.is_none()
            && (nothing_observed
                || observer.urls.first().is_some_and(|first| {
                    first.status_code.is_none()
                        && first.error_message.as_deref() != Some("private_target")
                        && first.crawled_url == target_url
                }))
        {
            return Err(CollectorError::Runtime(
                "Crawl target could not be collected.".to_owned(),
            ));
        }

        // 7. Concurrent status-only pool for same-site resources and external links.
        self.run_status_pool(
            &target_url,
            &site_host,
            config,
            &forced,
            &excluded,
            &robots_txt,
            context,
            control,
            &mut observer,
            &mut parser,
            &mut retry_after,
        )
        .await?;

        // 8. Transient retry pass (sequential per host, 2s/10s backoff, 30s timeout).
        self.retry_transient(
            &target_url,
            &site_host,
            context,
            control,
            &mut observer,
            &mut parser,
            &retry_after,
        )
        .await?;

        let _ = control
            .report_progress(
                observer.observed_pages.len().min(config.max_pages) as i32,
                config.max_pages as i32,
                "crawl",
            )
            .await;

        // 9. Assemble CrawlArtifact, redact secrets, enforce 16 MiB cap, upsert crawl_collections.
        time_limit_reached = time_limit_reached || self.clock.now() >= context.deadline;
        let rate_limited = observer.urls.iter().any(|f| {
            f.error_message.as_deref() == Some(AutomatedCheckBlockReason::RateLimited.as_str())
        });
        let resource_cap_reached = parser.resource_cap_reached || observer.mixed_cap_reached;
        let start_page_observed = observer.observed_pages_set.contains(&target_url);
        let truncated = time_limit_reached
            || page_cap_reached
            || parser.truncated
            || observer.invalid_truncated
            || observer.mixed_cap_reached
            || !start_page_observed;

        for (reason, applies) in [
            (CrawlDiscoveryReason::PageLimit, page_cap_reached),
            (CrawlDiscoveryReason::TimeLimit, time_limit_reached),
            (CrawlDiscoveryReason::ResourceLimit, resource_cap_reached),
            (
                CrawlDiscoveryReason::InvalidUrlLimit,
                observer.invalid_truncated,
            ),
            (CrawlDiscoveryReason::RateLimited, rate_limited),
            (
                CrawlDiscoveryReason::StartPageUnavailable,
                !start_page_observed,
            ),
        ] {
            if applies {
                parser.incomplete(reason);
            }
        }

        let mut observed_urls_set = HashSet::new();
        let mut observed_urls = Vec::new();
        for f in &observer.urls {
            if observed_urls_set.insert(f.crawled_url.clone()) {
                observed_urls.push(f.crawled_url.clone());
            }
        }
        for p in &observer.observed_pages {
            if observed_urls_set.insert(p.clone()) {
                observed_urls.push(p.clone());
            }
        }

        for &unreadable in observer.unreadable_pages.values() {
            parser.incomplete(unreadable);
        }

        let mut http_error_statuses: Vec<u16> = parser.http_error_pages.values().copied().collect();
        http_error_statuses.sort_unstable();
        http_error_statuses.dedup();

        let page_too_large_count = observer
            .unreadable_pages
            .values()
            .filter(|r| **r == CrawlDiscoveryReason::PageTooLarge)
            .count();

        let mut notes: Vec<PresentationPart> = parser
            .discovery_reasons_order
            .iter()
            .map(|reason| {
                let mut params = Map::new();
                match reason {
                    CrawlDiscoveryReason::HttpErrorPages => {
                        params.insert(
                            "count".to_owned(),
                            Value::from(parser.http_error_pages.len()),
                        );
                        let joined = http_error_statuses
                            .iter()
                            .map(u16::to_string)
                            .collect::<Vec<_>>()
                            .join(", ");
                        params.insert("statuses".to_owned(), Value::String(joined));
                    }
                    CrawlDiscoveryReason::PageTooLarge => {
                        params.insert("count".to_owned(), Value::from(page_too_large_count));
                    }
                    _ => {}
                }
                reason.note(params)
            })
            .collect();

        let depth_excluded_count = parser
            .depth_excluded
            .iter()
            .filter(|u| !observed_urls_set.contains(*u))
            .count();
        if depth_excluded_count > 0 {
            let mut params = Map::new();
            params.insert("count".to_owned(), Value::from(depth_excluded_count));
            params.insert("depth".to_owned(), Value::from(config.max_depth));
            notes.push(PresentationPart::with_params(
                "crawl.coverage.depth_limit",
                params,
            ));
        }

        let collected_at_dt = self.clock.now();
        let discovery_complete = !truncated && parser.discovery_reasons_order.is_empty();
        let secrets: Vec<String> = context
            .crawler_headers
            .iter()
            .map(|h| h.value.clone())
            .collect();

        let artifact = CrawlArtifact {
            site_url: target_url,
            collected_at: format_iso_utc(collected_at_dt),
            settings: config.to_full_map(),
            urls: observer.urls,
            mixed_content: observer.mixed,
            target_fingerprint: target_fp.to_owned(),
            truncated,
            observed_urls,
            observed_pages: observer.observed_pages,
            discovered_urls: parser.discovered_order,
            discovery_complete,
            page_cap_reached,
            time_limit_reached,
            resource_cap_reached,
            config_fingerprint: Some(fingerprint.to_owned()),
            not_crawlable_reason: observer.not_crawlable_reason,
            nofollow_pages: observer.nofollow_pages,
            notes,
            classification_policy_version: Some(LinkClassificationPolicy::VERSION),
            start_page_final_url: observer.start_page_final_url,
            start_page_too_large: observer.start_page_too_large,
        }
        .redact(&secrets, &[]);

        let encoded = serde_json::to_string(&artifact)
            .map_err(|e| CollectorError::Runtime(format!("artifact encoding failed: {e}")))?;
        if encoded.len() > MAX_ARTIFACT_BYTES {
            return Err(CollectorError::ArtifactTooLarge {
                bytes: encoded.len(),
                page_cap: config.max_pages,
            });
        }

        self.storage
            .upsert_collection(context.check_id, context.site_id, &encoded, collected_at_dt)
            .await?;

        Ok(artifact)
    }

    async fn fetch_robots_txt(
        &self,
        target_url: &str,
        site_host: &str,
        context: &CheckContext,
    ) -> Result<RobotsTxt, CollectorError> {
        let Ok(mut parsed) = Url::parse(target_url) else {
            return Ok(RobotsTxt::new(""));
        };
        parsed.set_path("/robots.txt");
        parsed.set_query(None);
        parsed.set_fragment(None);
        let _ = parsed.set_username("");
        let _ = parsed.set_password(None);

        let req = self.build_get_request(
            parsed.as_str(),
            target_url,
            site_host,
            self.runtime.request_timeout_seconds,
            &context.crawler_headers,
        );
        let result = self.http.fetch(&req, context).await?;
        if result.failure.is_none() && result.status.is_some_and(|s| (200..300).contains(&s)) {
            Ok(RobotsTxt::new(result.body_text().into_owned()))
        } else {
            Ok(RobotsTxt::new(""))
        }
    }

    async fn fetch_start_page_guarded(
        &self,
        target_url: &str,
        site_host: &str,
        context: &CheckContext,
    ) -> Result<StartFetchOutcome, CollectorError> {
        let mut current_url = target_url.to_owned();
        let mut hops = 0usize;
        let start_deadline = std::time::Instant::now()
            + std::time::Duration::from_secs(self.runtime.request_timeout_seconds.max(1) as u64);

        loop {
            let remaining = start_deadline
                .saturating_duration_since(std::time::Instant::now())
                .as_secs_f64();
            if remaining <= 0.0 {
                return Ok(StartFetchOutcome {
                    result: FetchResult::from_failure(
                        FetchFailure::new(FetchFailureKind::Timeout),
                        Vec::new(),
                    ),
                    final_url: current_url,
                });
            }

            let mut req = FetchRequest::new(&current_url)
                .max_wire_bytes(self.runtime.max_response_bytes)
                .max_decoded_bytes(self.runtime.max_response_bytes)
                .redirects(RedirectPolicy::Untrusted)
                .max_redirects(0)
                .site_host(site_host)
                .timeout_seconds(remaining)
                .accepted_statuses((200..=599).collect())
                .refusal_is_finding(true);

            if BrowserUrl::is_same_origin(target_url, &current_url) {
                for hdr in &context.crawler_headers {
                    req = req.header(&hdr.name, &hdr.value);
                }
            }

            let result = self.http.fetch(&req, context).await?;
            let status = result
                .status
                .or_else(|| result.failure.as_ref().and_then(|f| f.status))
                .unwrap_or(0);
            let is_redirect_with_location = matches!(status, 301 | 302 | 303 | 307 | 308)
                && !result.header_values("location").is_empty();
            if result.failure.is_some()
                && !(is_redirect_with_location
                    && result
                        .failure
                        .as_ref()
                        .is_some_and(|f| f.kind == FetchFailureKind::TooLarge))
            {
                return Ok(StartFetchOutcome {
                    result,
                    final_url: current_url,
                });
            }

            if matches!(status, 301 | 302 | 303 | 307 | 308)
                && let Some(location) = result.header_values("location").first().copied()
            {
                if hops >= MAX_START_REDIRECTS {
                    let mut failure = FetchFailure::new(FetchFailureKind::TooManyRedirects);
                    failure.status = Some(status);
                    return Ok(StartFetchOutcome {
                        result: FetchResult::from_failure(failure, result.transfers),
                        final_url: current_url,
                    });
                }

                let next_parsed = match Url::parse(&current_url)
                    .ok()
                    .and_then(|u| u.join(location.trim()).ok())
                {
                    Some(u) if matches!(u.scheme(), "http" | "https") => u,
                    _ => {
                        let mut failure = FetchFailure::new(FetchFailureKind::RedirectBlocked);
                        failure.status = Some(status);
                        return Ok(StartFetchOutcome {
                            result: FetchResult::from_failure(failure, result.transfers),
                            final_url: current_url,
                        });
                    }
                };

                if !next_parsed.username().is_empty() || next_parsed.password().is_some() {
                    let mut failure = FetchFailure::new(FetchFailureKind::PrivateTarget);
                    failure.target_class = Some("credentials".to_owned());
                    failure.redirected = true;
                    return Ok(StartFetchOutcome {
                        result: FetchResult::from_failure(failure, result.transfers),
                        final_url: current_url,
                    });
                }

                let next_url = next_parsed.to_string();
                if !BrowserUrl::is_same_site(&next_url, target_url) {
                    return Err(CollectorError::StartRedirectOffSite {
                        target_url: next_url,
                    });
                }
                if !context.crawler_headers.is_empty()
                    && !BrowserUrl::is_same_origin(target_url, &next_url)
                {
                    return Err(CollectorError::StartRedirectOriginChanged {
                        target_url: next_url,
                    });
                }

                hops += 1;
                current_url = next_url;
                continue;
            }

            return Ok(StartFetchOutcome {
                result,
                final_url: current_url,
            });
        }
    }

    #[expect(clippy::too_many_arguments)]
    async fn process_page_outcome(
        &self,
        page: &QueuedPage,
        result: FetchResult,
        final_url: String,
        target_url: &str,
        site_host: &str,
        config: &CrawlSettings,
        context: &CheckContext,
        control: &dyn CrawlRunControl,
        observer: &mut ObserverState,
        parser: &mut ParserState,
        retry_after: &mut HashMap<String, String>,
    ) -> Result<Vec<(String, Option<String>)>, CollectorError> {
        check_active(control).await?;

        if let Some(failure) = result.failure {
            // Failure path: mirrors CrawlFailureHandler + CrawlObserver::crawlFailed.
            if failure.kind == FetchFailureKind::TooLarge {
                let head_req = FetchRequest::new(&page.url)
                    .method("HEAD")
                    .max_wire_bytes(self.runtime.max_response_bytes)
                    .max_decoded_bytes(self.runtime.max_response_bytes)
                    .redirects(RedirectPolicy::Untrusted)
                    .site_host(site_host)
                    .timeout_seconds(self.runtime.request_timeout_seconds as f64)
                    .accepted_statuses((200..=299).collect())
                    .refusal_is_finding(true);
                let head_result = self.http.fetch(&head_req, context).await?;
                if page.url == target_url {
                    observer.start_page_too_large = true;
                    observer.start_page_final_url = head_result.effective_url.clone();
                }
                let mime = extract_mime(
                    head_result
                        .header_line("content-type")
                        .as_deref()
                        .unwrap_or(""),
                );
                let confirmed_non_html = head_result.failure.is_none()
                    && !mime.is_empty()
                    && !matches!(mime.as_str(), "text/html" | "application/xhtml+xml");
                let head_failed = head_result
                    .failure
                    .as_ref()
                    .is_some_and(|f| f.kind != FetchFailureKind::HttpStatus);
                let final_status = failure.status.or(head_result.status);
                let diagnostic = if confirmed_non_html {
                    None
                } else if head_failed && final_status.is_none() {
                    Some("request_failed".to_owned())
                } else {
                    Some("page too large (links not extracted)".to_owned())
                };
                if !confirmed_non_html {
                    observer
                        .unreadable_pages
                        .insert(page.url.clone(), CrawlDiscoveryReason::PageTooLarge);
                }
                observer.record(
                    &page.url,
                    final_status,
                    page.found_on_url.as_deref(),
                    page.link_text.as_deref(),
                    page.resource_type,
                    diagnostic,
                    true,
                );
                return Ok(Vec::new());
            }

            let http_status = if failure.kind == FetchFailureKind::HttpStatus {
                failure.status
            } else {
                None
            };
            if !matches!(http_status, Some(404 | 410)) {
                match http_status {
                    None => parser.request_failed(&page.url),
                    Some(st) => parser.http_error_page(&page.url, st),
                }
            }

            if page.url == target_url && matches!(failure.status, Some(401 | 403)) {
                observer.authentication_required(
                    failure.status.unwrap_or(401),
                    !context.crawler_headers.is_empty(),
                );
                return Ok(Vec::new());
            }
            if page.url == target_url {
                observer.root_failure = Some(failure);
                return Ok(Vec::new());
            }

            let label = LinkClassificationPolicy::failure_label(&failure);
            observer.record(
                &page.url,
                failure.status,
                page.found_on_url.as_deref(),
                page.link_text.as_deref(),
                page.resource_type,
                Some(label),
                true,
            );
            return Ok(Vec::new());
        }

        // Fulfilled response path: mirrors CrawlResponseHandler.
        let status = result.status.unwrap_or(0);
        if page.depth == 0 {
            observer.start_page_final_url = Some(final_url.clone());
        }
        if let Some(ra) = result.header_line("retry-after") {
            retry_after.insert(page.url.clone(), ra);
        }

        let prefix = &result.body[..result.body.len().min(BODY_PREFIX_BYTES)];
        if let Some(block) = AutomatedCheckBlock::reason(Some(status), &result.headers, prefix) {
            parser.incomplete(match block {
                AutomatedCheckBlockReason::RateLimited => CrawlDiscoveryReason::RateLimited,
                AutomatedCheckBlockReason::BotProtection => CrawlDiscoveryReason::BotProtection,
            });
            observer.record(
                &page.url,
                Some(status),
                page.found_on_url.as_deref(),
                page.link_text.as_deref(),
                page.resource_type,
                Some(block.as_str().to_owned()),
                true,
            );
            if page.depth == 0 {
                observer.not_crawlable_reason = Some(match block {
                    AutomatedCheckBlockReason::BotProtection => NotCrawlableReason::BotProtection,
                    AutomatedCheckBlockReason::RateLimited => NotCrawlableReason::RateLimited,
                });
            }
            return Ok(Vec::new());
        }

        let body_text = result.body_text();
        let content_type = result.header_line("content-type").unwrap_or_default();
        let page_robots = PageRobots::parse(&result.headers, &body_text, config.respect_robots);

        if !page_robots.may_follow {
            observer.exclude_page_from_link_coverage(&page.url, &final_url);
        }

        if page.depth == 0 {
            let reason = HtmlPage::unavailable_reason(
                Some(status),
                &content_type,
                &body_text,
                &page.url,
                &final_url,
            )
            .map_err(CollectorError::Runtime)?;

            if reason == Some("http_status") {
                let mut failure = FetchFailure::new(FetchFailureKind::HttpStatus);
                failure.status = Some(status);
                observer.root_failure = Some(failure);
                return Ok(Vec::new());
            }
            if reason.is_none() && !page_robots.may_follow {
                // Nofollow prohibits traversal, not inspecting the HTML already fetched.
                if observer.inspect_page(&page.url, &final_url, status, &content_type, &body_text) {
                    let _ = control
                        .report_progress(
                            observer.observed_pages.len().min(observer.page_cap) as i32,
                            observer.page_cap as i32,
                            "crawl",
                        )
                        .await;
                }
                parser.incomplete(CrawlDiscoveryReason::Nofollow);
                observer.not_crawlable_reason = Some(NotCrawlableReason::Nofollow);
                return Ok(Vec::new());
            }
            if let Some(reason_str) = reason {
                if reason_str == "authentication_required" {
                    observer.authentication_required(status, !context.crawler_headers.is_empty());
                } else {
                    observer.not_crawlable_reason = NotCrawlableReason::from_reason_str(reason_str);
                }
                return Ok(Vec::new());
            }
        }

        if status >= 400 {
            if !matches!(status, 404 | 410) {
                parser.http_error_page(&page.url, status);
            }
            observer.record(
                &page.url,
                Some(status),
                page.found_on_url.as_deref(),
                page.link_text.as_deref(),
                page.resource_type,
                None,
                true,
            );
            return Ok(Vec::new());
        }

        let mime = extract_mime(&content_type);
        let is_successful_html = (200..300).contains(&status)
            && matches!(mime.as_str(), "text/html" | "application/xhtml+xml");

        if !page_robots.may_index && is_successful_html {
            // Spatie skips crawled() for noindex pages; retain mixed-content & observed_pages coverage.
            if observer.inspect_page(&page.url, &final_url, status, &content_type, &body_text) {
                let _ = control
                    .report_progress(
                        observer.observed_pages.len().min(observer.page_cap) as i32,
                        observer.page_cap as i32,
                        "crawl",
                    )
                    .await;
            }
        } else if page_robots.may_index {
            observer.record(
                &page.url,
                Some(status),
                page.found_on_url.as_deref(),
                page.link_text.as_deref(),
                page.resource_type,
                None,
                true,
            );
            if observer.inspect_page(&page.url, &final_url, status, &content_type, &body_text) {
                let _ = control
                    .report_progress(
                        observer.observed_pages.len().min(observer.page_cap) as i32,
                        observer.page_cap as i32,
                        "crawl",
                    )
                    .await;
            }
        }

        if is_successful_html && !page_robots.may_follow {
            parser.incomplete(CrawlDiscoveryReason::Nofollow);
            return Ok(Vec::new());
        }

        if is_successful_html && page_robots.may_follow {
            return Ok(parser.extract_urls(&body_text, &final_url, page.depth, observer));
        }

        Ok(Vec::new())
    }

    #[expect(clippy::too_many_arguments)]
    async fn run_status_pool(
        &self,
        target_url: &str,
        site_host: &str,
        config: &CrawlSettings,
        forced: &CrawlWhitelist,
        excluded: &CrawlWhitelist,
        robots_txt: &RobotsTxt,
        context: &CheckContext,
        control: &dyn CrawlRunControl,
        observer: &mut ObserverState,
        parser: &mut ParserState,
        retry_after: &mut HashMap<String, String>,
    ) -> Result<(), CollectorError> {
        let mut checked_urls: HashSet<String> = observer
            .urls
            .iter()
            .map(|f| f.crawled_url.clone())
            .collect();
        let mut candidates =
            Vec::with_capacity(parser.resources_order.len() + parser.external_order.len());
        candidates.extend(parser.resources_order.iter().cloned());
        candidates.extend(parser.external_order.iter().cloned());

        let mut dispatch: Vec<StatusCandidate> = Vec::new();
        for candidate in candidates {
            if checked_urls.contains(&candidate.url) {
                continue;
            }
            let is_forced = forced.matches(&candidate.url);
            if !is_forced && excluded.matches(&candidate.url) {
                continue;
            }
            let same_site = BrowserUrl::is_same_site(&candidate.url, target_url);
            if same_site
                && !is_forced
                && config.respect_robots
                && !robots_txt.allows_for(&candidate.url, &self.runtime.user_agent)
            {
                continue;
            }
            if self.clock.now() >= context.deadline {
                parser.truncated = true;
                parser.incomplete(CrawlDiscoveryReason::TimeLimit);
                break;
            }
            if BrowserUrl::has_userinfo(&candidate.url) {
                observer.record_external(
                    &candidate.url,
                    &FetchResult::from_failure(
                        FetchFailure::new(FetchFailureKind::RedirectBlocked),
                        Vec::new(),
                    ),
                    &candidate.found_on_url,
                    candidate.link_text.as_deref(),
                    candidate.resource_type,
                    None,
                );
                continue;
            }
            checked_urls.insert(candidate.url.clone());
            dispatch.push(candidate);
        }

        if dispatch.is_empty() {
            return Ok(());
        }

        let concurrency = self.runtime.concurrency.max(1);
        let mut cursor = 0usize;
        let mut in_flight: FuturesOrdered<_> = FuturesOrdered::new();

        loop {
            while in_flight.len() < concurrency && cursor < dispatch.len() {
                if self.clock.now() >= context.deadline {
                    parser.truncated = true;
                    parser.incomplete(CrawlDiscoveryReason::TimeLimit);
                    cursor = dispatch.len();
                    break;
                }
                let candidate = dispatch[cursor].clone();
                cursor += 1;
                let req = self.build_get_request(
                    &candidate.url,
                    target_url,
                    site_host,
                    self.runtime.request_timeout_seconds,
                    &context.crawler_headers,
                );
                in_flight.push_back(async move {
                    let res = self.http.fetch(&req, context).await;
                    (candidate, res)
                });
            }

            let Some((candidate, res)) = in_flight.next().await else {
                break;
            };
            let mut result = res?;
            check_active(control).await?;
            let same_site = BrowserUrl::is_same_site(&candidate.url, target_url);
            let mut label: Option<String> = None;

            if result.failure.is_none()
                && let Some(status) = result.status
            {
                let prefix = &result.body[..result.body.len().min(BODY_PREFIX_BYTES)];
                label = LinkClassificationPolicy::response_label(
                    same_site,
                    status,
                    &result.headers,
                    prefix,
                );
                if let Some(ra) = result.header_line("retry-after") {
                    retry_after.insert(candidate.url.clone(), ra);
                }
            }

            if result
                .failure
                .as_ref()
                .is_some_and(|f| f.kind == FetchFailureKind::TooLarge)
            {
                let get_status = result.status;
                let head_req = FetchRequest::new(&candidate.url)
                    .method("HEAD")
                    .max_wire_bytes(self.runtime.max_response_bytes)
                    .max_decoded_bytes(self.runtime.max_response_bytes)
                    .redirects(RedirectPolicy::Untrusted)
                    .site_host(site_host)
                    .timeout_seconds(self.runtime.request_timeout_seconds as f64)
                    .accepted_statuses((200..=599).collect())
                    .refusal_is_finding(true);
                result = self.http.fetch(&head_req, context).await?;
                if let Some(st) = get_status {
                    result = FetchResult {
                        status: Some(st),
                        body: Vec::new(),
                        headers: Vec::new(),
                        failure: None,
                        transfers: result.transfers,
                        effective_url: result.effective_url,
                        certificate: None,
                        certificate_unavailable_reason: None,
                    };
                }
                if result.failure.is_none()
                    && let Some(st) = result.status
                {
                    label = LinkClassificationPolicy::response_label(same_site, st, &[], &[]);
                }
            }

            if result
                .failure
                .as_ref()
                .is_some_and(|f| f.kind == FetchFailureKind::Timeout)
                && self.clock.now() >= context.deadline
            {
                parser.truncated = true;
                parser.incomplete(CrawlDiscoveryReason::TimeLimit);
                continue;
            }

            observer.record_external(
                &candidate.url,
                &result,
                &candidate.found_on_url,
                candidate.link_text.as_deref(),
                candidate.resource_type,
                label,
            );
        }

        Ok(())
    }

    #[expect(clippy::too_many_arguments)]
    async fn retry_transient(
        &self,
        target_url: &str,
        site_host: &str,
        context: &CheckContext,
        control: &dyn CrawlRunControl,
        observer: &mut ObserverState,
        parser: &mut ParserState,
        retry_after: &HashMap<String, String>,
    ) -> Result<(), CollectorError> {
        if observer.not_crawlable_reason.is_some() {
            return Ok(());
        }

        let retry_timeout = RETRY_TIMEOUT_FACTOR * self.runtime.request_timeout_seconds;
        let deadline_secs = timestamp_secs_f64(context.deadline);
        let main_pass_end = timestamp_secs_f64(self.clock.now());

        struct RetryEntry {
            url: String,
            finding_indices: Vec<usize>,
            internal: bool,
            attempts: usize,
            answered_at: f64,
            retry_after: Option<i64>,
        }

        let mut host_order: Vec<String> = Vec::new();
        let mut by_host: HashMap<String, Vec<RetryEntry>> = HashMap::new();

        for (idx, finding) in observer.urls.iter().enumerate() {
            let url = &finding.crawled_url;
            let wait = retry_after
                .get(url)
                .and_then(|v| parse_retry_after_seconds(v, main_pass_end));
            if url == target_url
                || url.contains('#')
                || !LinkClassificationPolicy::transient(
                    finding.status_code,
                    finding.error_message.as_deref(),
                    wait,
                )
            {
                continue;
            }
            let authority = BrowserUrl::authority(url);
            if !by_host.contains_key(&authority) {
                host_order.push(authority.clone());
            }
            let entries = by_host.entry(authority).or_default();
            if let Some(existing) = entries.iter_mut().find(|e| e.url == *url) {
                existing.finding_indices.push(idx);
            } else {
                entries.push(RetryEntry {
                    url: url.clone(),
                    finding_indices: vec![idx],
                    internal: finding.internal,
                    attempts: 1,
                    answered_at: main_pass_end,
                    retry_after: wait,
                });
            }
        }

        let mut recovered_page = false;

        for host in host_order {
            let Some(mut links) = by_host.remove(&host) else {
                continue;
            };
            for _ in 0..RETRIES_PER_HOST {
                if links.is_empty() {
                    break;
                }
                let mut best_pos = 0usize;
                let mut best_due = f64::INFINITY;
                for (pos, link) in links.iter().enumerate() {
                    let base_delay = RETRY_DELAYS_SECONDS
                        .get(link.attempts.saturating_sub(1))
                        .copied()
                        .unwrap_or(10);
                    let wait_secs = base_delay.max(link.retry_after.unwrap_or(0)) as f64;
                    let due = link.answered_at + wait_secs;
                    if due < best_due {
                        best_due = due;
                        best_pos = pos;
                    }
                }

                if deadline_secs < best_due + (retry_timeout as f64) {
                    break;
                }

                let now_secs = timestamp_secs_f64(self.clock.now());
                self.wait_for(best_due - now_secs, control).await?;
                check_active(control).await?;
                if timestamp_secs_f64(self.clock.now()) + (retry_timeout as f64) > deadline_secs {
                    break;
                }

                let url = links[best_pos].url.clone();
                let internal = links[best_pos].internal;
                let req = self.build_get_request(
                    &url,
                    target_url,
                    site_host,
                    retry_timeout,
                    &context.crawler_headers,
                );
                let result = self.http.fetch(&req, context).await?;
                let answered_now = timestamp_secs_f64(self.clock.now());

                let (status, label, header_ra, failure) = match result.failure {
                    None => {
                        let st = result.status.unwrap_or(0);
                        let prefix = &result.body[..result.body.len().min(BODY_PREFIX_BYTES)];
                        let lbl = LinkClassificationPolicy::response_label(
                            internal,
                            st,
                            &result.headers,
                            prefix,
                        );
                        let ra = result.header_line("retry-after").unwrap_or_default();
                        (Some(st), lbl, ra, None)
                    }
                    Some(fail) => {
                        let st = fail.status;
                        let lbl = if fail.kind == FetchFailureKind::HttpStatus {
                            let code = st.ok_or_else(|| {
                                CollectorError::Runtime(
                                    "Status failure without a status.".to_owned(),
                                )
                            })?;
                            LinkClassificationPolicy::response_label(internal, code, &[], &[])
                        } else {
                            Some(LinkClassificationPolicy::failure_label(&fail))
                        };
                        (st, lbl, String::new(), Some(fail))
                    }
                };

                if LinkClassificationPolicy::conclusive_retry(
                    status,
                    label.as_deref(),
                    internal,
                    failure.as_ref(),
                ) {
                    for &fidx in &links[best_pos].finding_indices {
                        if let Some(finding) = observer.urls.get_mut(fidx) {
                            finding.status_code = status;
                            finding.error_message = label.clone();
                        }
                    }
                    if observer.crawled_pages.contains(&url) {
                        recovered_page = recovered_page
                            || !LinkClassificationPolicy::broken(
                                status,
                                label.as_deref(),
                                internal,
                            );
                        if matches!(status, Some(404 | 410)) {
                            parser.page_missing(&url);
                        }
                    }
                }

                let next_attempts = links[best_pos].attempts + 1;
                let next_ra = parse_retry_after_seconds(&header_ra, answered_now);
                let drop_link = failure
                    .as_ref()
                    .is_some_and(|f| f.kind == FetchFailureKind::TooLarge)
                    || next_attempts > RETRY_DELAYS_SECONDS.len()
                    || !LinkClassificationPolicy::transient(status, label.as_deref(), next_ra);

                if drop_link {
                    links.remove(best_pos);
                } else {
                    links[best_pos].attempts = next_attempts;
                    links[best_pos].answered_at = answered_now;
                    links[best_pos].retry_after = next_ra;
                }
            }
        }

        if recovered_page {
            parser.truncated = true;
            parser.incomplete(CrawlDiscoveryReason::RequestFailed);
        }

        Ok(())
    }

    async fn wait_for(
        &self,
        seconds: f64,
        control: &dyn CrawlRunControl,
    ) -> Result<(), CollectorError> {
        let mut remaining = seconds;
        while remaining > 0.0 {
            check_active(control).await?;
            let slice_ms = (remaining.min(1.0) * 1000.0).ceil() as u64;
            if slice_ms > 0 {
                self.sleeper.sleep_millis(slice_ms).await;
            }
            remaining -= 1.0;
        }
        Ok(())
    }

    fn build_get_request(
        &self,
        url: &str,
        target_url: &str,
        site_host: &str,
        timeout_seconds: i64,
        crawler_headers: &[HeaderPair],
    ) -> FetchRequest {
        let mut req = FetchRequest::new(url)
            .max_wire_bytes(self.runtime.max_response_bytes)
            .max_decoded_bytes(self.runtime.max_response_bytes)
            .redirects(RedirectPolicy::Untrusted)
            .site_host(site_host)
            .timeout_seconds(timeout_seconds as f64)
            .accepted_statuses((200..=599).collect())
            .refusal_is_finding(true);

        // Sharing crawl coverage never grants configured headers to a different origin.
        if BrowserUrl::is_same_origin(target_url, url) {
            for hdr in crawler_headers {
                req = req.header(&hdr.name, &hdr.value);
            }
        }
        req
    }

    fn is_fresh(
        &self,
        artifact: &CrawlArtifact,
        context: &CheckContext,
        fingerprint: &str,
        target_fp: &str,
    ) -> bool {
        if artifact.classification_policy_version != Some(LinkClassificationPolicy::VERSION) {
            return false;
        }
        if artifact.not_crawlable_reason == Some(NotCrawlableReason::NoIndex) {
            return false;
        }
        if artifact.not_crawlable_reason == Some(NotCrawlableReason::AuthenticationRequired)
            && !context.crawler_headers.is_empty()
        {
            return false;
        }
        let Some(ref stored_fp) = artifact.config_fingerprint else {
            return false;
        };
        if !ct_eq_str(stored_fp, fingerprint) || !ct_eq_str(&artifact.target_fingerprint, target_fp)
        {
            return false;
        }
        let Ok(collected_at) = DateTime::parse_from_rfc3339(&artifact.collected_at) else {
            return false;
        };
        collected_at.with_timezone(&Utc) + Duration::seconds(self.runtime.interval_seconds)
            > context.started_at
    }
}

struct StartFetchOutcome {
    result: FetchResult,
    final_url: String,
}

#[expect(clippy::too_many_arguments)]
fn enqueue_internal_links(
    links: Vec<(String, Option<String>)>,
    next_depth: usize,
    found_on_url: &str,
    target_url: &str,
    config: &CrawlSettings,
    forced: &CrawlWhitelist,
    excluded: &CrawlWhitelist,
    robots_txt: &RobotsTxt,
    user_agent: &str,
    visited: &mut HashSet<String>,
    queue: &mut VecDeque<QueuedPage>,
) {
    if next_depth > config.max_depth {
        return;
    }
    for (url, link_text) in links {
        if visited.contains(&url) {
            continue;
        }
        if !BrowserUrl::is_same_site(&url, target_url) {
            continue;
        }
        let is_forced = forced.matches(&url);
        if !is_forced && excluded.matches(&url) {
            continue;
        }
        if !is_forced && config.respect_robots && !robots_txt.allows_for(&url, user_agent) {
            continue;
        }
        visited.insert(url.clone());
        queue.push_back(QueuedPage {
            url,
            depth: next_depth,
            found_on_url: Some(found_on_url.to_owned()),
            link_text,
            resource_type: ResourceKind::Link,
        });
    }
}

async fn check_active(control: &dyn CrawlRunControl) -> Result<(), CollectorError> {
    match control.assert_active().await {
        Ok(()) => Ok(()),
        Err(DbError::Cancelled) => Err(CollectorError::Cancelled),
        Err(err) => Err(CollectorError::Db(err)),
    }
}

fn extract_mime(content_type: &str) -> String {
    content_type
        .split(';')
        .next()
        .unwrap_or("")
        .trim()
        .to_ascii_lowercase()
}

fn ct_eq_str(a: &str, b: &str) -> bool {
    if a.len() != b.len() {
        return false;
    }
    let diff = a
        .as_bytes()
        .iter()
        .zip(b.as_bytes())
        .fold(0u8, |acc, (&x, &y)| acc | (x ^ y));
    diff == 0
}

fn timestamp_secs_f64(dt: DateTime<Utc>) -> f64 {
    dt.timestamp_millis() as f64 / 1000.0
}

/// Parses `Retry-After` delay seconds or strict IMF-fixdate (`Sun, 06 Nov 1994 08:49:37 GMT`).
pub fn parse_retry_after_seconds(raw: &str, now_secs: f64) -> Option<i64> {
    let value = raw.trim();
    if value.is_empty() {
        return None;
    }
    if value.bytes().all(|b| b.is_ascii_digit()) {
        return value.parse::<i64>().ok();
    }
    let parsed = NaiveDateTime::parse_from_str(value, "%a, %d %b %Y %H:%M:%S GMT").ok()?;
    if parsed.format("%a, %d %b %Y %H:%M:%S GMT").to_string() != value {
        return None;
    }
    let ts = parsed.and_utc().timestamp() as f64;
    Some(((ts - now_secs).ceil() as i64).max(0))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn parses_retry_after_seconds_and_imf_date_strictly() {
        assert_eq!(parse_retry_after_seconds("45", 1000.0), Some(45));
        assert_eq!(parse_retry_after_seconds(" 0 ", 1000.0), Some(0));
        assert_eq!(parse_retry_after_seconds("-5", 1000.0), None);
        assert_eq!(
            parse_retry_after_seconds("Sun, 06 Nov 1994 08:49:37 GMT", 784_111_767.0),
            Some(10)
        );
        // Wrong weekday rejected by round-trip formatting check.
        assert_eq!(
            parse_retry_after_seconds("Mon, 06 Nov 1994 08:49:37 GMT", 784_111_767.0),
            None
        );
        assert_eq!(parse_retry_after_seconds("garbage", 1000.0), None);
    }
}
