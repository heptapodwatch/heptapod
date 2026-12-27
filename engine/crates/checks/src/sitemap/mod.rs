pub mod fetcher;
pub mod model;
pub mod persistence;
pub mod robots;
pub mod xml;

use std::collections::{BTreeMap, HashMap, HashSet, VecDeque};
use std::sync::Arc;

use heptapod_core::{
    AddonEvent, AvailabilityFailure, CheckContext, CheckOutcome, Clock, FetchFailure,
    FetchFailureKind, RunResult,
};
use heptapod_db::{AttemptControl, BoxFuture, DbError, PersistenceFinalizer, RunOutcome};
use heptapod_http::{FetchResult, GuardedHttpClient, HttpConfigError, PacedHttpClient};
use serde_json::{Map, Value, json};
use sqlx::PgPool;
use thiserror::Error;
use url::Url;

use crate::automated_block::{AutomatedCheckBlock, AutomatedCheckBlockReason, BODY_PREFIX_BYTES};

pub use fetcher::{
    MAX_REACHABILITY_BATCH_SIZE, SitemapPacedFetcher, answered, build_sitemap_request,
    classify_response, fetch_document, fetch_probe_batches, is_same_origin, reachability_issues,
};
pub use model::{
    COVERAGE_LIMIT_TYPES, LEGACY_READING_LIMIT_TYPES, MAX_BOUNDED_DOCUMENTS, MAX_BOUNDED_ISSUES,
    MAX_BOUNDED_NOT_VERIFIABLE, MAX_PER_DOCUMENT_ISSUES, ReadingLimitReason, SitemapEntry,
    SitemapFindingsCoverage, SitemapIndexEntry, SitemapIssue, SitemapIssueCounts,
    SitemapIssueSummary, SitemapMetrics, SitemapNotVerifiable, SitemapReadingLimit,
    SitemapReadingLimitItem, SitemapSnapshot, SitemapTimeLimit, canonical_issues, has_userinfo,
    php_json_encode, public_url, sha256_hex, strip_userinfo_and_fragment,
};
pub use persistence::{
    FindingInsertRow, PgSitemapStore, SitemapBaseline, SitemapPersistenceFinalizer, SitemapStore,
    StagedSitemapRow,
};
pub use robots::sitemap_locations_from_robots;
pub use xml::{
    DecodeResult, MAX_LOCATION_BYTES, MAX_SITEMAP_BYTES, MAX_SITEMAP_ENTRIES, SitemapDocument,
    SitemapDocumentReader, SitemapXmlProblem, SitemapXmlReason, is_valid_http_url,
};

/// `robots.txt` is read only for its `Sitemap:` directives.
pub const MAX_ROBOTS_BYTES: usize = 2 * 1024 * 1024;

/// Maximum new and resolved issues embedded in one `sitemap.issues_changed` event payload.
pub const MAX_EVENT_DIFF_ISSUES: usize = 100;

/// Reachability probes only need status, headers, and bot-block prefix (16 KiB).
pub const MAX_REACHABILITY_PROBE_BYTES: usize = 64 * 1024;

/// One slow answer is not a broken URL: a timed-out probe is asked once more, with the crawl's retry timeout and cap.
const TIMEOUT_RETRY_SECONDS: f64 = 30.0;
const MAX_TIMEOUT_RETRIES: usize = 10;

#[derive(Debug, Error)]
pub enum SitemapError {
    #[error("invalid sitemap configuration: {0}")]
    InvalidConfig(String),

    #[error("outbound HTTP request failed: {}", .0.detail())]
    FetchFailed(Box<FetchFailure>),

    #[error("HTTP configuration error: {0}")]
    HttpConfig(#[from] HttpConfigError),

    #[error("check run cancelled or lease lost")]
    Cancelled,

    #[error("database error: {0}")]
    Db(#[from] DbError),

    #[error("JSON serialization error: {0}")]
    Serialization(#[from] serde_json::Error),
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct SitemapLimits {
    pub max_urls: usize,
    pub max_sitemaps: usize,
    pub max_depth: usize,
    pub max_total_xml_bytes: usize,
    pub max_total_url_bytes: usize,
}

impl Default for SitemapLimits {
    fn default() -> Self {
        Self {
            max_urls: 50_000,
            max_sitemaps: 100,
            max_depth: 5,
            max_total_xml_bytes: 100 * 1024 * 1024,
            max_total_url_bytes: 16 * 1024 * 1024,
        }
    }
}

impl SitemapLimits {
    pub fn from_env() -> Result<Self, SitemapError> {
        let max_urls = bounded_env("HEPTAPOD_SITEMAP_MAX_URLS", 50_000, 1_000_000)?;
        let max_sitemaps = bounded_env("HEPTAPOD_SITEMAP_MAX_SITEMAPS", 100, 50_000)?;
        let max_total_xml_mb = bounded_env("HEPTAPOD_SITEMAP_MAX_TOTAL_XML_MB", 100, 4_096)?;
        let max_total_url_mb = bounded_env("HEPTAPOD_SITEMAP_MAX_TOTAL_URL_MB", 16, 1_024)?;
        Ok(Self {
            max_urls,
            max_sitemaps,
            max_depth: 5,
            max_total_xml_bytes: max_total_xml_mb * 1024 * 1024,
            max_total_url_bytes: max_total_url_mb * 1024 * 1024,
        })
    }

    pub fn validate(&self) -> Result<(), SitemapError> {
        if self.max_urls < 1
            || self.max_sitemaps < 1
            || self.max_depth < 1
            || self.max_total_xml_bytes < 1
            || self.max_total_url_bytes < 1
        {
            return Err(SitemapError::InvalidConfig(
                "Sitemap limits must be positive integers.".to_owned(),
            ));
        }
        Ok(())
    }

    fn to_json_with_probe_limit(self, probe_limit: usize) -> Value {
        let mut map = Map::new();
        map.insert(
            "max_reachability_urls".to_owned(),
            Value::from(probe_limit as u64),
        );
        map.insert("max_urls".to_owned(), Value::from(self.max_urls as u64));
        map.insert(
            "max_sitemaps".to_owned(),
            Value::from(self.max_sitemaps as u64),
        );
        map.insert("max_depth".to_owned(), Value::from(self.max_depth as u64));
        map.insert(
            "max_total_xml_bytes".to_owned(),
            Value::from(self.max_total_xml_bytes as u64),
        );
        map.insert(
            "max_total_url_bytes".to_owned(),
            Value::from(self.max_total_url_bytes as u64),
        );
        Value::Object(map)
    }
}

fn bounded_env(name: &str, default: usize, max: usize) -> Result<usize, SitemapError> {
    let Ok(raw) = std::env::var(name) else {
        return Ok(default);
    };
    let trimmed = raw.trim();
    if trimmed.is_empty() {
        return Ok(default);
    }
    let parsed: usize = trimmed.parse().map_err(|_| {
        SitemapError::InvalidConfig(format!("{name} must be an integer from 1 to {max}."))
    })?;
    if parsed < 1 || parsed > max {
        return Err(SitemapError::InvalidConfig(format!(
            "{name} must be an integer from 1 to {max}."
        )));
    }
    Ok(parsed)
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum SitemapSpeed {
    Default,
    Fast,
    Slow,
    Slowest,
    Fastest,
}

impl SitemapSpeed {
    pub const fn delay_ms(self) -> u64 {
        match self {
            Self::Default => 25,
            Self::Fast => 10,
            Self::Slow => 50,
            Self::Slowest => 100,
            Self::Fastest => 0,
        }
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum UrlsPerRun {
    Zero,
    N100,
    N500,
    N1000,
    Max,
}

impl UrlsPerRun {
    pub const fn probe_limit(self, max_urls: usize) -> usize {
        match self {
            Self::Zero => 0,
            Self::N100 => 100,
            Self::N500 => 500,
            Self::N1000 => 1_000,
            Self::Max => max_urls,
        }
    }
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct SitemapConfig {
    pub path: String,
    pub speed: SitemapSpeed,
    pub urls_per_run: UrlsPerRun,
}

impl SitemapConfig {
    pub fn from_value(value: &Value) -> Result<Self, SitemapError> {
        let obj = match value {
            Value::Object(map) => Some(map),
            Value::Null => None,
            Value::Array(items) if items.is_empty() => None,
            _ => {
                return Err(SitemapError::InvalidConfig(
                    "Sitemap config must be an object.".to_owned(),
                ));
            }
        };

        let path = match obj.and_then(|m| m.get("path")) {
            None | Some(Value::Null) => "/sitemap.xml".to_owned(),
            Some(Value::String(s)) => s.clone(),
            Some(_) => {
                return Err(SitemapError::InvalidConfig(
                    "Invalid sitemap path.".to_owned(),
                ));
            }
        };

        let speed = match obj.and_then(|m| m.get("speed")) {
            None | Some(Value::Null) => SitemapSpeed::Default,
            Some(Value::String(s)) => match s.as_str() {
                "default" => SitemapSpeed::Default,
                "fast" => SitemapSpeed::Fast,
                "slow" => SitemapSpeed::Slow,
                "slowest" => SitemapSpeed::Slowest,
                "fastest" => SitemapSpeed::Fastest,
                // An option only a newer release offers falls back to the default, like Schema::knownValues in PHP.
                _ => SitemapSpeed::Default,
            },
            Some(_) => {
                return Err(SitemapError::InvalidConfig(
                    "Invalid sitemap speed.".to_owned(),
                ));
            }
        };

        let urls_per_run = match obj.and_then(|m| m.get("urls_per_run")) {
            None | Some(Value::Null) => UrlsPerRun::N500,
            Some(Value::String(s)) => match s.as_str() {
                "0" => UrlsPerRun::Zero,
                "100" => UrlsPerRun::N100,
                "500" => UrlsPerRun::N500,
                "1000" => UrlsPerRun::N1000,
                "max" => UrlsPerRun::Max,
                _ => UrlsPerRun::N500,
            },
            Some(_) => {
                return Err(SitemapError::InvalidConfig(
                    "Invalid sitemap URLs per run.".to_owned(),
                ));
            }
        };

        Ok(Self {
            path,
            speed,
            urls_per_run,
        })
    }
}

pub trait SitemapProgress: Send + Sync {
    fn report<'a>(
        &'a self,
        done: i32,
        total: i32,
        phase_label: &'a str,
    ) -> BoxFuture<'a, Result<(), DbError>>;
}

impl SitemapProgress for AttemptControl {
    fn report<'a>(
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

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
enum StopReason {
    Complete,
    PlannedStop,
    BudgetCutReading,
    BudgetCutProbing,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
enum UnreadRoot {
    TooLarge,
    RobotsTooLarge,
}

impl UnreadRoot {
    const fn as_str(self) -> &'static str {
        match self {
            Self::TooLarge => "too_large",
            Self::RobotsTooLarge => "robots_too_large",
        }
    }
}

struct ParsedUrlset {
    url: String,
    url_count: usize,
    keys: Vec<(String, String)>,
    all_checked: bool,
    issues: Vec<SitemapIssue>,
}

/// Ordered string set preserving first-insertion order (matching PHP associative arrays).
#[derive(Default)]
struct OrderedSet {
    items: Vec<String>,
    seen: HashSet<String>,
}

impl OrderedSet {
    fn insert(&mut self, value: String) -> bool {
        if self.seen.insert(value.clone()) {
            self.items.push(value);
            true
        } else {
            false
        }
    }

    fn contains(&self, value: &str) -> bool {
        self.seen.contains(value)
    }

    fn len(&self) -> usize {
        self.items.len()
    }
}

#[derive(Default)]
struct OrderedNotVerifiable {
    items: Vec<SitemapNotVerifiable>,
    positions: HashMap<String, usize>,
}

impl OrderedNotVerifiable {
    fn insert(&mut self, entry: SitemapNotVerifiable) {
        if let Some(&idx) = self.positions.get(&entry.url) {
            self.items[idx] = entry;
        } else {
            self.positions.insert(entry.url.clone(), self.items.len());
            self.items.push(entry);
        }
    }

    fn get(&self, url: &str) -> Option<&SitemapNotVerifiable> {
        self.positions.get(url).map(|&idx| &self.items[idx])
    }

    fn contains(&self, url: &str) -> bool {
        self.positions.contains_key(url)
    }

    fn is_empty(&self) -> bool {
        self.items.is_empty()
    }

    fn len(&self) -> usize {
        self.items.len()
    }
}

#[derive(Default)]
struct OrderedReadingLimits {
    items: Vec<ReadingLimitReason>,
    seen: HashSet<ReadingLimitReason>,
}

impl OrderedReadingLimits {
    fn insert(&mut self, reason: ReadingLimitReason) {
        if self.seen.insert(reason) {
            self.items.push(reason);
        }
    }

    fn is_empty(&self) -> bool {
        self.items.is_empty()
    }

    fn has_any(&self, candidates: &[ReadingLimitReason]) -> bool {
        candidates.iter().any(|c| self.seen.contains(c))
    }
}

#[derive(Debug, Default, Clone)]
pub struct SitemapCheck {
    limits: SitemapLimits,
    reader: SitemapDocumentReader,
}

impl SitemapCheck {
    pub fn new(limits: SitemapLimits) -> Result<Self, SitemapError> {
        limits.validate()?;
        Ok(Self {
            limits,
            reader: SitemapDocumentReader,
        })
    }

    pub fn from_env() -> Result<Self, SitemapError> {
        Self::new(SitemapLimits::from_env()?)
    }

    pub async fn execute(
        &self,
        http: Arc<GuardedHttpClient>,
        pool: PgPool,
        context: &CheckContext,
        control: Option<&AttemptControl>,
        clock: &dyn Clock,
    ) -> Result<(RunOutcome, Box<dyn PersistenceFinalizer>), SitemapError> {
        let config = SitemapConfig::from_value(&context.config)?;
        let paced = PacedHttpClient::new(http, context.clone(), config.speed.delay_ms())?;
        let store = PgSitemapStore::new(pool);
        let progress = control.map(|c| c as &dyn SitemapProgress);
        let outcome = self
            .execute_with(&paced, &store, context, progress, clock)
            .await?;
        Ok((
            RunOutcome::Completed(Box::new(outcome)),
            Box::new(SitemapPersistenceFinalizer),
        ))
    }

    pub async fn execute_with<F, S>(
        &self,
        fetcher: &F,
        store: &S,
        context: &CheckContext,
        progress: Option<&dyn SitemapProgress>,
        clock: &dyn Clock,
    ) -> Result<CheckOutcome, SitemapError>
    where
        F: SitemapPacedFetcher + ?Sized,
        S: SitemapStore + ?Sized,
    {
        self.limits.validate()?;
        let config = SitemapConfig::from_value(&context.config)?;
        let delay = config.speed.delay_ms();
        let probe_limit = config.urls_per_run.probe_limit(self.limits.max_urls);
        let limits_json = self.limits.to_json_with_probe_limit(probe_limit);
        let comparison_key = compute_comparison_key(context, &limits_json);

        let secrets: Vec<String> = context
            .crawler_headers
            .iter()
            .map(|h| h.value.clone())
            .collect();

        let check_url = resolve_url(&context.url, &config.path)?;
        let legacy_check_url = if config.path.contains('?') {
            Some(strip_userinfo_and_fragment(&check_url))
        } else {
            None
        };
        let default_check_url = resolve_url(&context.url, "/sitemap.xml")?;
        let checks_default_path = check_url == default_check_url;

        let mut queue: VecDeque<(String, usize)> = VecDeque::new();
        queue.push_back((check_url.clone(), 0));

        let mut scheduled = OrderedSet::default();
        scheduled.insert(check_url.clone());

        let mut url_issues: HashMap<String, Option<Vec<SitemapIssue>>> = HashMap::new();
        let mut checked_urls: HashSet<String> = HashSet::new();
        let mut validated_documents: HashSet<String> = HashSet::new();
        let mut fully_read_documents: HashSet<String> = HashSet::new();

        let initial_public_url = public_url(&check_url, &secrets, legacy_check_url.as_deref());
        let mut listed_urls = OrderedSet::default();
        listed_urls.insert(initial_public_url.clone());

        let mut discovery_complete = true;
        let mut processed_urls: usize = 0;
        let mut total_xml_bytes: usize = 0;
        let mut total_url_bytes: usize = initial_public_url.len();

        let mut issues: Vec<SitemapIssue> = Vec::new();
        let mut indexes: Vec<SitemapIndexEntry> = Vec::new();
        let mut sitemaps: Vec<SitemapEntry> = Vec::new();
        let mut stop = StopReason::Complete;
        let mut availability_failure: Option<AvailabilityFailure> = None;
        let mut not_verifiable = OrderedNotVerifiable::default();
        let mut rate_limited_urls: HashSet<String> = HashSet::new();
        let mut blocked_root_reason: Option<AutomatedCheckBlockReason> = None;
        let mut probeable = OrderedSet::default();
        let mut documents: Vec<ParsedUrlset> = Vec::new();
        let mut reading_limits = OrderedReadingLimits::default();
        let mut unscheduled: HashSet<String> = HashSet::new();
        let mut total_unknown = false;
        let mut unread_root: Option<UnreadRoot> = None;
        let mut files_read: usize = 0;

        while let Some((url, depth)) = queue.pop_front() {
            report_progress(progress, files_read, scheduled.len(), "sitemap_files").await?;
            if remaining_milliseconds(context, clock) <= 0 {
                discovery_complete = false;
                stop = StopReason::BudgetCutReading;
                break;
            }
            if processed_urls >= self.limits.max_urls {
                reading_limits.insert(ReadingLimitReason::UrlLimit);
            }
            if reading_limits.has_any(&[
                ReadingLimitReason::UrlLimit,
                ReadingLimitReason::XmlBytesLimit,
                ReadingLimitReason::UrlBytesLimit,
            ]) {
                discovery_complete = false;
                break;
            }
            if depth > self.limits.max_depth {
                discovery_complete = false;
                reading_limits.insert(ReadingLimitReason::DepthLimit);
                continue;
            }

            let pub_doc_url = public_url(&url, &secrets, legacy_check_url.as_deref());
            checked_urls.insert(pub_doc_url.clone());
            let mut local_issues: Vec<SitemapIssue> = Vec::new();

            if has_userinfo(&url) {
                discovery_complete = false;
                local_issues.push(SitemapIssue::simple(
                    pub_doc_url.clone(),
                    "sitemap.issue.credentials",
                ));
            } else {
                let is_root = url == check_url;
                let response = fetch_document(
                    fetcher,
                    context,
                    "GET",
                    &url,
                    SitemapDocumentReader::MAX_BYTES,
                    is_root,
                )
                .await?;

                match response {
                    None => {
                        checked_urls.remove(&pub_doc_url);
                        discovery_complete = false;
                        stop = StopReason::BudgetCutReading;
                    }
                    Some(_) if remaining_milliseconds(context, clock) <= 0 => {
                        checked_urls.remove(&pub_doc_url);
                        discovery_complete = false;
                        stop = StopReason::BudgetCutReading;
                    }
                    Some(resp) => {
                        let prefix_len = resp.body.len().min(BODY_PREFIX_BYTES);
                        if let Some(block) = AutomatedCheckBlock::reason(
                            resp.status,
                            &resp.headers,
                            &resp.body[..prefix_len],
                        ) {
                            not_verifiable.insert(SitemapNotVerifiable {
                                url: pub_doc_url.clone(),
                                reason: block,
                                status: resp.status,
                            });
                            discovery_complete = false;
                            if is_root {
                                blocked_root_reason = Some(block);
                            }
                        } else if checks_default_path
                            && is_root
                            && resp
                                .failure
                                .as_ref()
                                .is_some_and(|f| f.kind == FetchFailureKind::HttpStatus)
                            && resp.status == Some(404)
                        {
                            let robots_url = resolve_url(&context.url, "/robots.txt")?;
                            let pub_robots_url =
                                public_url(&robots_url, &secrets, legacy_check_url.as_deref());
                            let robots = fetch_document(
                                fetcher,
                                context,
                                "GET",
                                &robots_url,
                                MAX_ROBOTS_BYTES,
                                true,
                            )
                            .await?;

                            match robots {
                                None => {
                                    checked_urls.remove(&pub_doc_url);
                                    discovery_complete = false;
                                    stop = StopReason::BudgetCutReading;
                                }
                                Some(robots_resp) => {
                                    let rprefix = robots_resp.body.len().min(BODY_PREFIX_BYTES);
                                    if let Some(block) = AutomatedCheckBlock::reason(
                                        robots_resp.status,
                                        &robots_resp.headers,
                                        &robots_resp.body[..rprefix],
                                    ) {
                                        not_verifiable.insert(SitemapNotVerifiable {
                                            url: pub_robots_url,
                                            reason: block,
                                            status: robots_resp.status,
                                        });
                                        discovery_complete = false;
                                        blocked_root_reason = Some(block);
                                    } else if robots_resp
                                        .failure
                                        .as_ref()
                                        .is_some_and(|f| f.kind == FetchFailureKind::TooLarge)
                                    {
                                        discovery_complete = false;
                                        unread_root = Some(UnreadRoot::RobotsTooLarge);
                                    } else if let Some(ref rf) = robots_resp.failure
                                        && !(rf.kind == FetchFailureKind::HttpStatus
                                            && robots_resp.status == Some(404))
                                    {
                                        discovery_complete = false;
                                        local_issues
                                            .push(SitemapIssue::from_failure(pub_robots_url, rf));
                                    } else {
                                        let mut locations = sitemap_locations_from_robots(
                                            &robots_resp.body_text(),
                                            self.limits.max_sitemaps + 1,
                                        )
                                        .map_err(SitemapError::InvalidConfig)?;
                                        if locations.len() > self.limits.max_sitemaps {
                                            discovery_complete = false;
                                            reading_limits.insert(ReadingLimitReason::SitemapLimit);
                                            total_unknown = true;
                                            locations.truncate(self.limits.max_sitemaps);
                                        }
                                        if locations.is_empty() {
                                            let snapshot = SitemapSnapshot::new(
                                                pub_doc_url,
                                                0,
                                                0,
                                                false,
                                                Vec::new(),
                                                Vec::new(),
                                                Vec::new(),
                                                vec!["sitemap.not_published".to_owned()],
                                                None,
                                                Vec::new(),
                                                None,
                                                0,
                                                None,
                                            );
                                            let coverage = SitemapFindingsCoverage {
                                                discovery_complete: Some(true),
                                                crawl_truncated: Some(false),
                                                page_cap_reached: Some(false),
                                                resource_cap_reached: Some(false),
                                                time_limit_reached: Some(false),
                                                comparison_limit_reached: Some(false),
                                                stored_rows_complete: Some(true),
                                                stored_not_verifiable_complete: Some(true),
                                                unchecked_rows_available: true,
                                                legacy: false,
                                                counters: json!({
                                                    "documents": 0,
                                                    "discovered_urls": 0,
                                                    "reachability_checked": 0,
                                                }),
                                                limits: limits_json,
                                            };
                                            let staged = StagedSitemapRow::build(
                                                &snapshot,
                                                Some(&[]),
                                                &[],
                                                &coverage,
                                                comparison_key,
                                                None,
                                            );
                                            store.stage(context, staged, clock.now()).await?;

                                            let metrics = SitemapMetrics {
                                                total_issues_count: 0,
                                                total_url_count: 0,
                                                has_issues: false,
                                            };
                                            let mut outcome = CheckOutcome::new(
                                                RunResult::Succeeded,
                                                "sitemap.not_published",
                                                BTreeMap::new(),
                                                Some(serde_json::to_value(&metrics)?),
                                            );
                                            outcome.evidence = Some(snapshot.to_evidence_value());
                                            return Ok(outcome);
                                        }

                                        for location in locations {
                                            if !is_valid_http_url(&location) {
                                                discovery_complete = false;
                                                local_issues.push(SitemapIssue::simple(
                                                    pub_robots_url.clone(),
                                                    "sitemap.issue.invalid_url",
                                                ));
                                                continue;
                                            }
                                            if scheduled.insert(location.clone()) {
                                                listed_urls.insert(public_url(
                                                    &location,
                                                    &secrets,
                                                    legacy_check_url.as_deref(),
                                                ));
                                                queue.push_back((location, 0));
                                            } else if location == check_url
                                                && let Some(ref root_failure) = resp.failure
                                            {
                                                local_issues.push(SitemapIssue::from_failure(
                                                    pub_doc_url.clone(),
                                                    root_failure,
                                                ));
                                            }
                                        }
                                    }
                                }
                            }
                        } else if let Some(ref failure) = resp.failure
                            && failure.kind != FetchFailureKind::TooLarge
                        {
                            if is_root && is_same_origin(&url, &context.url) {
                                availability_failure = availability_failure_from_fetch(failure);
                            }
                            discovery_complete = false;
                            local_issues.push(SitemapIssue::from_failure(pub_doc_url, failure));
                        } else if resp.failure.is_some() {
                            checked_urls.remove(&pub_doc_url);
                            discovery_complete = false;
                            reading_limits.insert(ReadingLimitReason::FileBytesLimit);
                            if is_root {
                                unread_root = Some(UnreadRoot::TooLarge);
                            }
                        } else {
                            match self.reader.decode(&resp.body) {
                                DecodeResult::TooLarge => {
                                    checked_urls.remove(&pub_doc_url);
                                    discovery_complete = false;
                                    reading_limits.insert(ReadingLimitReason::FileBytesLimit);
                                    if is_root {
                                        unread_root = Some(UnreadRoot::TooLarge);
                                    }
                                }
                                DecodeResult::Xml(xml_bytes)
                                    if total_xml_bytes.saturating_add(xml_bytes.len())
                                        > self.limits.max_total_xml_bytes =>
                                {
                                    checked_urls.remove(&pub_doc_url);
                                    discovery_complete = false;
                                    reading_limits.insert(ReadingLimitReason::XmlBytesLimit);
                                }
                                decoded => {
                                    validated_documents.insert(pub_doc_url.clone());
                                    let parsed = match decoded {
                                        DecodeResult::Xml(xml_bytes) => {
                                            let len = xml_bytes.len();
                                            let res = self.reader.parse(&xml_bytes);
                                            total_xml_bytes += len;
                                            res
                                        }
                                        DecodeResult::Problem(problem) => Err(problem),
                                        DecodeResult::TooLarge => unreachable!(),
                                    };

                                    match parsed {
                                        Err(problem) => {
                                            discovery_complete = false;
                                            local_issues.push(SitemapIssue::from_xml_problem(
                                                pub_doc_url,
                                                &problem,
                                                &secrets,
                                            ));
                                        }
                                        Ok(doc) => {
                                            let mut long_locations = false;
                                            let mut read_all = true;
                                            if doc.locations.is_empty() {
                                                discovery_complete = false;
                                                local_issues.push(SitemapIssue::from_xml_problem(
                                                    pub_doc_url,
                                                    &SitemapXmlProblem::new(
                                                        SitemapXmlReason::NoEntries,
                                                        1,
                                                        None,
                                                    ),
                                                    &secrets,
                                                ));
                                            } else if doc.index {
                                                for entry_opt in doc.locations {
                                                    let is_oversized = entry_opt
                                                        .as_ref()
                                                        .is_none_or(|e| e.len() > 2_048);
                                                    if is_oversized {
                                                        if processed_urls >= self.limits.max_urls {
                                                            discovery_complete = false;
                                                            reading_limits.insert(
                                                                ReadingLimitReason::UrlLimit,
                                                            );
                                                            total_unknown = true;
                                                            read_all = false;
                                                            break;
                                                        }
                                                        processed_urls += 1;
                                                        match entry_opt {
                                                            None => long_locations = true,
                                                            Some(entry) => {
                                                                local_issues.push(
                                                                    SitemapIssue::simple(
                                                                        public_url(
                                                                            &entry,
                                                                            &secrets,
                                                                            legacy_check_url
                                                                                .as_deref(),
                                                                        ),
                                                                        "sitemap.issue.url_length",
                                                                    ),
                                                                );
                                                            }
                                                        }
                                                        discovery_complete = false;
                                                        continue;
                                                    }

                                                    let Some(entry) = entry_opt else {
                                                        continue;
                                                    };
                                                    if scheduled.contains(&entry) {
                                                        continue;
                                                    }
                                                    if scheduled.len() >= self.limits.max_sitemaps {
                                                        discovery_complete = false;
                                                        reading_limits.insert(
                                                            ReadingLimitReason::SitemapLimit,
                                                        );
                                                        unscheduled.insert(entry);
                                                        continue;
                                                    }
                                                    let pub_entry = public_url(
                                                        &entry,
                                                        &secrets,
                                                        legacy_check_url.as_deref(),
                                                    );
                                                    if !listed_urls.contains(&pub_entry) {
                                                        if total_url_bytes
                                                            .saturating_add(pub_entry.len())
                                                            > self.limits.max_total_url_bytes
                                                        {
                                                            discovery_complete = false;
                                                            reading_limits.insert(
                                                                ReadingLimitReason::UrlBytesLimit,
                                                            );
                                                            total_unknown = true;
                                                            read_all = false;
                                                            break;
                                                        }
                                                        total_url_bytes += pub_entry.len();
                                                        listed_urls.insert(pub_entry);
                                                    }
                                                    scheduled.insert(entry.clone());
                                                    queue.push_back((entry, depth + 1));
                                                }
                                                if long_locations {
                                                    local_issues.push(SitemapIssue::simple(
                                                        pub_doc_url.clone(),
                                                        "sitemap.issue.long_location",
                                                    ));
                                                }
                                                if read_all {
                                                    fully_read_documents
                                                        .insert(pub_doc_url.clone());
                                                }
                                                indexes.push(SitemapIndexEntry {
                                                    url: pub_doc_url,
                                                    issues: local_issues
                                                        .iter()
                                                        .take(MAX_PER_DOCUMENT_ISSUES)
                                                        .cloned()
                                                        .collect(),
                                                });
                                            } else {
                                                let url_count = doc.locations.len();
                                                let mut all_checked = true;
                                                let mut keys: Vec<(String, String)> = Vec::new();
                                                for entry_opt in doc.locations {
                                                    if remaining_milliseconds(context, clock) <= 0 {
                                                        discovery_complete = false;
                                                        all_checked = false;
                                                        stop = StopReason::BudgetCutReading;
                                                        read_all = false;
                                                        break;
                                                    }
                                                    if processed_urls >= self.limits.max_urls {
                                                        discovery_complete = false;
                                                        reading_limits
                                                            .insert(ReadingLimitReason::UrlLimit);
                                                        all_checked = false;
                                                        read_all = false;
                                                        break;
                                                    }
                                                    let Some(entry) = entry_opt else {
                                                        processed_urls += 1;
                                                        long_locations = true;
                                                        continue;
                                                    };
                                                    let pub_entry = public_url(
                                                        &entry,
                                                        &secrets,
                                                        legacy_check_url.as_deref(),
                                                    );
                                                    if !listed_urls.contains(&pub_entry) {
                                                        if total_url_bytes
                                                            .saturating_add(pub_entry.len())
                                                            > self.limits.max_total_url_bytes
                                                        {
                                                            discovery_complete = false;
                                                            reading_limits.insert(
                                                                ReadingLimitReason::UrlBytesLimit,
                                                            );
                                                            all_checked = false;
                                                            read_all = false;
                                                            break;
                                                        }
                                                        total_url_bytes += pub_entry.len();
                                                        listed_urls.insert(pub_entry.clone());
                                                    }
                                                    processed_urls += 1;
                                                    let oversized = entry.len() > 2_048;
                                                    let url_key = if oversized {
                                                        pub_entry.clone()
                                                    } else {
                                                        entry.clone()
                                                    };
                                                    keys.push((url_key.clone(), pub_entry.clone()));
                                                    if !url_issues.contains_key(&url_key) {
                                                        if oversized {
                                                            url_issues.insert(
                                                                url_key,
                                                                Some(vec![SitemapIssue::simple(
                                                                    pub_entry,
                                                                    "sitemap.issue.url_length",
                                                                )]),
                                                            );
                                                        } else if has_userinfo(&entry) {
                                                            url_issues.insert(
                                                                url_key,
                                                                Some(vec![SitemapIssue::simple(
                                                                    pub_entry,
                                                                    "sitemap.issue.credentials",
                                                                )]),
                                                            );
                                                        } else {
                                                            url_issues
                                                                .insert(url_key.clone(), None);
                                                            probeable.insert(url_key);
                                                        }
                                                    }
                                                }
                                                if long_locations {
                                                    local_issues.push(SitemapIssue::simple(
                                                        pub_doc_url.clone(),
                                                        "sitemap.issue.long_location",
                                                    ));
                                                }
                                                if read_all {
                                                    fully_read_documents.insert(pub_doc_url);
                                                }
                                                documents.push(ParsedUrlset {
                                                    url: url.clone(),
                                                    url_count,
                                                    keys,
                                                    all_checked,
                                                    issues: local_issues.clone(),
                                                });
                                            }
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            }

            issues.extend(local_issues);
            if stop == StopReason::BudgetCutReading {
                break;
            }
            files_read += 1;
        }

        let mut baseline = store.baseline(context.check_id).await?;
        if let Some(base) = baseline.as_mut() {
            base.issues
                .retain(|issue| !LEGACY_READING_LIMIT_TYPES.contains(&issue.issue_type.as_str()));
            for issue in &mut base.issues {
                issue.url = public_url(&issue.url, &secrets, legacy_check_url.as_deref());
            }
        }

        let open_urls: HashSet<&str> = baseline
            .as_ref()
            .map(|b| b.issues.iter().map(|i| i.url.as_str()).collect())
            .unwrap_or_default();

        let mut recheck_set = OrderedSet::default();
        for doc in &documents {
            for (url_key, pub_entry) in &doc.keys {
                if probeable.contains(url_key) && open_urls.contains(pub_entry.as_str()) {
                    recheck_set.insert(url_key.clone());
                }
            }
        }
        let recheck = recheck_set.items;
        let probe_order = probeable.items;

        let prior_rotation = store.rotation_start(context.check_id).await?;
        let rotation_start = if prior_rotation >= probe_order.len() {
            0
        } else {
            prior_rotation
        };

        let batch_size = if config.urls_per_run == UrlsPerRun::Max {
            100
        } else {
            probe_limit
        };
        let recheck_share = batch_size / 2;
        let mut recheck_next: usize = 0;
        let mut rotation_next: usize = rotation_start;
        let mut checked: usize = 0;
        let mut timeout_retries_left = MAX_TIMEOUT_RETRIES;
        let mut probed_urls: HashSet<String> = HashSet::new();

        if stop == StopReason::Complete && batch_size > 0 {
            let recheck_slice = if config.urls_per_run == UrlsPerRun::Max {
                &recheck[..]
            } else {
                &recheck[..recheck_share.min(recheck.len())]
            };
            let mut total_set: HashSet<&str> = HashSet::new();
            for u in recheck_slice {
                total_set.insert(u.as_str());
            }
            for u in &probe_order[rotation_start..] {
                total_set.insert(u.as_str());
            }
            let total = if config.urls_per_run == UrlsPerRun::Max {
                total_set.len()
            } else {
                batch_size.min(total_set.len())
            };

            let mut batch_ms: i64 = 100 * (110 + delay as i64);
            if total > 0 {
                report_progress(progress, 0, total, "sitemap").await?;
            }

            loop {
                let mut batch = OrderedSet::default();
                fill_batch(
                    &recheck,
                    &mut recheck_next,
                    recheck_share,
                    &mut batch,
                    &probed_urls,
                );
                let batch_rotation_start = rotation_next;
                fill_batch(
                    &probe_order,
                    &mut rotation_next,
                    batch_size,
                    &mut batch,
                    &probed_urls,
                );
                if batch.items.is_empty() {
                    break;
                }

                let remaining = remaining_milliseconds(context, clock);
                if remaining <= 0
                    || (config.urls_per_run == UrlsPerRun::Max && remaining < 2 * batch_ms + 10_000)
                {
                    stop = if remaining <= 0 {
                        StopReason::BudgetCutProbing
                    } else {
                        StopReason::PlannedStop
                    };
                    rotation_next = batch_rotation_start;
                    break;
                }

                let batch_targets = batch.items;
                let batch_started = clock.now();
                let mut pending = Vec::with_capacity(batch_targets.len());
                for target in &batch_targets {
                    pending.push((
                        target.clone(),
                        build_sitemap_request(
                            context,
                            "HEAD",
                            target,
                            MAX_REACHABILITY_PROBE_BYTES,
                            false,
                        )?,
                    ));
                }

                let head_cb = if total > 0 {
                    Some(|settled: &[(String, Option<FetchResult>)]| {
                        let done = checked + answered(settled, true);
                        async move { report_progress(progress, done, total, "sitemap").await }
                    })
                } else {
                    None
                };
                let mut results = fetch_probe_batches(fetcher, pending, head_cb).await?;

                let mut fallback_reqs = Vec::new();
                let mut fallback_targets: HashSet<String> = HashSet::new();
                for (target, res) in &results {
                    if res
                        .as_ref()
                        .and_then(|r| r.failure.as_ref())
                        .is_some_and(|f| f.kind == FetchFailureKind::HttpStatus)
                    {
                        fallback_targets.insert(target.clone());
                        fallback_reqs.push((
                            target.clone(),
                            build_sitemap_request(
                                context,
                                "GET",
                                target,
                                MAX_REACHABILITY_PROBE_BYTES,
                                false,
                            )?,
                        ));
                    }
                }

                let head_answered = answered(&results, true);
                let get_cb = if total > 0 {
                    Some(|settled: &[(String, Option<FetchResult>)]| {
                        let done = checked + head_answered + answered(settled, false);
                        async move { report_progress(progress, done, total, "sitemap").await }
                    })
                } else {
                    None
                };
                let fallback_results = fetch_probe_batches(fetcher, fallback_reqs, get_cb).await?;
                let mut fallback_map: HashMap<String, Option<FetchResult>> =
                    fallback_results.into_iter().collect();
                for (target, slot) in &mut results {
                    if let Some(replaced) = fallback_map.remove(target) {
                        *slot = replaced;
                    }
                }

                let timed_out: Vec<usize> = results
                    .iter()
                    .enumerate()
                    .filter(|(_, (_, res))| {
                        res.as_ref()
                            .and_then(|r| r.failure.as_ref())
                            .is_some_and(|f| f.kind == FetchFailureKind::Timeout)
                    })
                    .map(|(index, _)| index)
                    .take(timeout_retries_left)
                    .collect();
                timeout_retries_left -= timed_out.len();
                let mut retry_reqs = Vec::with_capacity(timed_out.len());
                for &index in &timed_out {
                    let target = &results[index].0;
                    retry_reqs.push(
                        build_sitemap_request(
                            context,
                            "GET",
                            target,
                            MAX_REACHABILITY_PROBE_BYTES,
                            false,
                        )?
                        .timeout_seconds(TIMEOUT_RETRY_SECONDS),
                    );
                    fallback_targets.insert(target.clone());
                }
                // None means no time was left for the retry: the URL stays unchecked, as its timeout is unconfirmed.
                let retried = fetcher.fetch_many(retry_reqs).await?;
                for (index, answer) in timed_out.into_iter().zip(retried) {
                    results[index].1 = answer.map(classify_response);
                }

                for (target, maybe_res) in &results {
                    let Some(res) = maybe_res else {
                        stop = StopReason::BudgetCutProbing;
                        rotation_next = batch_rotation_start;
                        continue;
                    };
                    let pub_target = public_url(target, &secrets, legacy_check_url.as_deref());
                    let prefix_len = res.body.len().min(BODY_PREFIX_BYTES);
                    let block = AutomatedCheckBlock::reason(
                        res.status,
                        &res.headers,
                        &res.body[..prefix_len],
                    );
                    if let Some(reason) = block {
                        not_verifiable.insert(SitemapNotVerifiable {
                            url: pub_target.clone(),
                            reason,
                            status: res.status,
                        });
                    }
                    if block == Some(AutomatedCheckBlockReason::RateLimited) {
                        rate_limited_urls.insert(pub_target);
                        discovery_complete = false;
                        url_issues.insert(target.clone(), None);
                    } else if fallback_targets.contains(target)
                        && res.failure.as_ref().is_some_and(|f| {
                            f.kind == FetchFailureKind::TooLarge && f.status != Some(200)
                        })
                    {
                        discovery_complete = false;
                        url_issues.insert(target.clone(), None);
                    } else {
                        let found = reachability_issues(
                            target,
                            res,
                            &secrets,
                            legacy_check_url.as_deref(),
                        )?;
                        url_issues.insert(target.clone(), Some(found));
                    }
                }

                checked += answered(&results, false);
                for target in batch_targets {
                    probed_urls.insert(target);
                }
                if total > 0 {
                    report_progress(progress, checked, total, "sitemap").await?;
                }
                batch_ms = (clock.now() - batch_started).num_milliseconds().max(0);
                if stop != StopReason::Complete || config.urls_per_run != UrlsPerRun::Max {
                    break;
                }
            }
        }

        let reachability_cap_reached = probed_urls.len() < probe_order.len();
        if stop == StopReason::BudgetCutReading {
            rotation_next = prior_rotation;
        } else if rotation_next >= probe_order.len() {
            rotation_next = 0;
        }

        for doc in documents {
            let mut document_issues = doc.issues;
            let mut all_checked = doc.all_checked;
            for (url_key, pub_entry) in doc.keys {
                match url_issues.get(&url_key).and_then(Option::as_ref) {
                    None => {
                        all_checked = false;
                    }
                    Some(found) => {
                        if !not_verifiable.contains(&pub_entry) {
                            checked_urls.insert(pub_entry);
                        }
                        document_issues.extend(found.iter().cloned());
                        issues.extend(found.iter().cloned());
                    }
                }
            }
            let issues_count = document_issues.len();
            sitemaps.push(SitemapEntry {
                url: public_url(&doc.url, &secrets, legacy_check_url.as_deref()),
                url_count: doc.url_count,
                checked_reachability_of_all_urls: all_checked,
                issues_count,
                issues: document_issues
                    .into_iter()
                    .take(MAX_PER_DOCUMENT_ISSUES)
                    .collect(),
            });
        }

        let issues = canonical_issues(issues, true);
        let limited = sitemaps.iter().any(|s| !s.checked_reachability_of_all_urls)
            || !reading_limits.is_empty();

        if let Some(base) = baseline.as_mut()
            && discovery_complete
        {
            base.issues.retain(|issue| listed_urls.contains(&issue.url));
        }

        let mut comparison_issues = issues.clone();
        let observed_failure = !issues.is_empty();
        if (limited || !discovery_complete || !not_verifiable.is_empty())
            && let Some(ref base) = baseline
        {
            for issue in &base.issues {
                let observed = match issue.issue_type.as_str() {
                    "sitemap.issue.invalid" => &validated_documents,
                    "sitemap.issue.long_location" => &fully_read_documents,
                    _ => &checked_urls,
                };
                if !observed.contains(&issue.url)
                    && (limited || !discovery_complete || not_verifiable.contains(&issue.url))
                {
                    comparison_issues.push(issue.clone());
                }
            }
        }

        let comparison_issues = canonical_issues(comparison_issues, false);
        let overflow = comparison_issues.len() > self.limits.max_urls + self.limits.max_sitemaps;
        let comparable = !overflow;
        let checked_total = url_issues.values().filter(|v| v.is_some()).count();

        let budget_cut = matches!(
            stop,
            StopReason::BudgetCutReading | StopReason::BudgetCutProbing
        );
        let time_limit = match stop {
            StopReason::BudgetCutReading => Some(SitemapTimeLimit {
                phase: "reading".to_owned(),
                done: files_read,
                total: scheduled.len(),
            }),
            StopReason::BudgetCutProbing | StopReason::PlannedStop => Some(SitemapTimeLimit {
                phase: "probing".to_owned(),
                done: checked_total,
                total: url_issues.len(),
            }),
            StopReason::Complete => None,
        };

        let current_identities: HashSet<String> =
            issues.iter().map(SitemapIssue::identity_json).collect();
        let carried_count = if comparable {
            comparison_issues
                .iter()
                .filter(|issue| !current_identities.contains(&issue.identity_json()))
                .count()
        } else {
            0
        };

        let reading_limit = if reading_limits.is_empty() {
            None
        } else {
            let unscheduled_extra = unscheduled
                .iter()
                .filter(|u| !scheduled.contains(u))
                .count();
            let limit_items = reading_limits
                .items
                .iter()
                .map(|&reason| SitemapReadingLimitItem {
                    reason,
                    limit: match reason {
                        ReadingLimitReason::UrlLimit => self.limits.max_urls,
                        ReadingLimitReason::SitemapLimit => self.limits.max_sitemaps,
                        ReadingLimitReason::DepthLimit => self.limits.max_depth,
                        ReadingLimitReason::XmlBytesLimit => self.limits.max_total_xml_bytes,
                        ReadingLimitReason::UrlBytesLimit => self.limits.max_total_url_bytes,
                        ReadingLimitReason::FileBytesLimit => SitemapDocumentReader::MAX_BYTES,
                    },
                })
                .collect();
            Some(SitemapReadingLimit {
                urls_read: processed_urls,
                documents_read: sitemaps.len() + indexes.len(),
                documents_total: scheduled.len() + unscheduled_extra,
                documents_total_is_minimum: total_unknown,
                limits: limit_items,
            })
        };

        let notes = if overflow {
            vec!["sitemap.note.comparison_limit".to_owned()]
        } else {
            Vec::new()
        };

        let snapshot = SitemapSnapshot::new(
            public_url(&check_url, &secrets, legacy_check_url.as_deref()),
            issues.len(),
            url_issues.len(),
            !issues.is_empty(),
            issues.clone(),
            indexes.clone(),
            sitemaps.clone(),
            notes,
            None,
            not_verifiable.items.clone(),
            reading_limit,
            carried_count,
            time_limit,
        );

        let unchecked: Vec<String> = listed_urls
            .items
            .iter()
            .filter(|u| !checked_urls.contains(u.as_str()) && !not_verifiable.contains(u.as_str()))
            .cloned()
            .collect();

        let coverage = SitemapFindingsCoverage {
            discovery_complete: Some(discovery_complete && !budget_cut),
            crawl_truncated: Some(limited || budget_cut || !discovery_complete),
            page_cap_reached: Some(reading_limits.has_any(&[
                ReadingLimitReason::SitemapLimit,
                ReadingLimitReason::DepthLimit,
            ])),
            resource_cap_reached: Some(
                reachability_cap_reached
                    || reading_limits.has_any(&[
                        ReadingLimitReason::UrlLimit,
                        ReadingLimitReason::XmlBytesLimit,
                        ReadingLimitReason::UrlBytesLimit,
                        ReadingLimitReason::FileBytesLimit,
                    ]),
            ),
            time_limit_reached: Some(budget_cut),
            comparison_limit_reached: Some(overflow),
            stored_rows_complete: Some(true),
            stored_not_verifiable_complete: Some(true),
            unchecked_rows_available: true,
            legacy: false,
            counters: json!({
                "documents": sitemaps.len() + indexes.len(),
                "discovered_urls": listed_urls.len(),
                "reachability_checked": checked_total,
                "not_verifiable": not_verifiable.len(),
                "unchecked": unchecked.len(),
            }),
            limits: limits_json,
        };

        let staged = StagedSitemapRow::build(
            &snapshot,
            if comparable {
                Some(&comparison_issues)
            } else {
                None
            },
            &unchecked,
            &coverage,
            comparison_key,
            Some(rotation_next),
        );
        store.stage(context, staged, clock.now()).await?;

        let mut events = Vec::new();
        if comparable && let Some(ref base) = baseline {
            let canonical_baseline = canonical_issues(base.issues.clone(), false);
            if canonical_baseline != comparison_issues {
                let new_map: Vec<(String, &SitemapIssue)> = comparison_issues
                    .iter()
                    .map(|i| (i.identity_json(), i))
                    .collect();
                let old_map: Vec<(String, &SitemapIssue)> = canonical_baseline
                    .iter()
                    .map(|i| (i.identity_json(), i))
                    .collect();
                let old_keys: HashSet<&str> = old_map.iter().map(|(k, _)| k.as_str()).collect();
                let new_keys: HashSet<&str> = new_map.iter().map(|(k, _)| k.as_str()).collect();

                let new_issues: Vec<Value> = new_map
                    .iter()
                    .filter(|(k, _)| !old_keys.contains(k.as_str()))
                    .map(|(_, i)| i.to_sorted_value(false))
                    .collect();
                let resolved_issues: Vec<Value> = old_map
                    .iter()
                    .filter(|(k, i)| {
                        !new_keys.contains(k.as_str())
                            && not_verifiable.get(&i.url).is_none_or(|nv| {
                                nv.reason != AutomatedCheckBlockReason::BotProtection
                            })
                    })
                    .map(|(_, i)| i.to_sorted_value(false))
                    .collect();

                let diff_truncated = new_issues.len() > MAX_EVENT_DIFF_ISSUES
                    || resolved_issues.len() > MAX_EVENT_DIFF_ISSUES;
                let mut payload = Map::new();
                payload.insert(
                    "new".to_owned(),
                    Value::Array(
                        new_issues
                            .iter()
                            .take(MAX_EVENT_DIFF_ISSUES)
                            .cloned()
                            .collect(),
                    ),
                );
                payload.insert(
                    "resolved".to_owned(),
                    Value::Array(
                        resolved_issues
                            .iter()
                            .take(MAX_EVENT_DIFF_ISSUES)
                            .cloned()
                            .collect(),
                    ),
                );
                if diff_truncated {
                    payload.insert("truncated".to_owned(), Value::Bool(true));
                    payload.insert("new_count".to_owned(), Value::from(new_issues.len() as u64));
                    payload.insert(
                        "resolved_count".to_owned(),
                        Value::from(resolved_issues.len() as u64),
                    );
                }

                let comparison_value = Value::Array(
                    comparison_issues
                        .iter()
                        .map(|i| i.to_sorted_value(false))
                        .collect(),
                );
                let dedupe = format!(
                    "sitemap:{}:{}:{}",
                    context.check_id,
                    base.run_id,
                    sha256_hex(php_json_encode(&comparison_value).as_bytes())
                );
                events.push(AddonEvent {
                    event_type: "sitemap.issues_changed".to_owned(),
                    dedupe_key: dedupe,
                    payload_version: 1,
                    payload: Value::Object(payload),
                    subject: None,
                    presentation_params: None,
                });
            }
        }

        let has_failures = !comparison_issues.is_empty();
        let result = if has_failures {
            RunResult::Failed
        } else {
            RunResult::Succeeded
        };

        let scheduled_public: Vec<String> = scheduled
            .items
            .iter()
            .map(|u| public_url(u, &secrets, legacy_check_url.as_deref()))
            .collect();
        let (mut summary, mut summary_params) = if has_failures {
            if issues.is_empty() {
                (
                    "sitemap.summary.retained_issues".to_owned(),
                    BTreeMap::new(),
                )
            } else {
                SitemapIssueSummary::for_snapshot(&snapshot, &scheduled_public)
            }
        } else {
            let key = if config.urls_per_run == UrlsPerRun::Zero {
                "sitemap.succeeded_structure_only"
            } else {
                "sitemap.succeeded"
            };
            (key.to_owned(), BTreeMap::new())
        };

        let bot_protection_count = not_verifiable
            .items
            .iter()
            .filter(|f| f.reason == AutomatedCheckBlockReason::BotProtection)
            .count();
        if result == RunResult::Succeeded
            && bot_protection_count > 0
            && blocked_root_reason.is_none()
            && rate_limited_urls.is_empty()
        {
            summary = if bot_protection_count == 1 {
                "sitemap.no_verified_issues_one".to_owned()
            } else {
                "sitemap.no_verified_issues_other".to_owned()
            };
            summary_params = BTreeMap::new();
            summary_params.insert("count".to_owned(), Value::from(bot_protection_count as u64));
            summary_params.insert(
                "presentation".to_owned(),
                Value::String("direct".to_owned()),
            );
        }

        let not_checked = blocked_root_reason
            .map(AutomatedCheckBlockReason::as_str)
            .or_else(|| unread_root.map(UnreadRoot::as_str))
            .or(if budget_cut { Some("time_limit") } else { None });
        let verified_nothing =
            not_checked.is_some() && sitemaps.is_empty() && indexes.is_empty() && !observed_failure;
        let incomplete = not_checked.is_some() || !rate_limited_urls.is_empty() || budget_cut;
        if verified_nothing && let Some(reason) = not_checked {
            summary = format!("sitemap.not_checked.{reason}");
            summary_params = BTreeMap::new();
        }

        let metrics = SitemapMetrics {
            total_issues_count: issues.len(),
            total_url_count: url_issues.len(),
            has_issues: !issues.is_empty(),
        };

        let mut outcome = CheckOutcome::new(
            result,
            summary,
            summary_params,
            Some(serde_json::to_value(&metrics)?),
        );
        outcome.evidence = Some(snapshot.bounded().to_evidence_value());
        outcome.events = events;
        outcome.incomplete = incomplete;
        outcome.confirmed_incomplete_failure = incomplete && observed_failure;
        outcome.verified_nothing = verified_nothing;
        outcome.time_budget_reached = budget_cut;
        outcome.availability_failure = availability_failure;

        Ok(outcome)
    }
}

/// Public entrypoint executing a sitemap check and returning its outcome and DB persistence finalizer.
pub async fn execute_sitemap(
    http: Arc<GuardedHttpClient>,
    pool: PgPool,
    context: &CheckContext,
    control: Option<&AttemptControl>,
    clock: &dyn Clock,
) -> Result<(RunOutcome, Box<dyn PersistenceFinalizer>), SitemapError> {
    let check = SitemapCheck::from_env()?;
    check.execute(http, pool, context, control, clock).await
}

fn fill_batch(
    urls: &[String],
    next: &mut usize,
    target_size: usize,
    batch: &mut OrderedSet,
    probed: &HashSet<String>,
) {
    while batch.len() < target_size && *next < urls.len() {
        let url = &urls[*next];
        *next += 1;
        if !probed.contains(url.as_str()) {
            batch.insert(url.clone());
        }
    }
}

fn remaining_milliseconds(context: &CheckContext, clock: &dyn Clock) -> i64 {
    (context.deadline - clock.now()).num_milliseconds()
}

fn resolve_url(base: &str, relative: &str) -> Result<String, SitemapError> {
    let parsed_base = Url::parse(base)
        .map_err(|_| SitemapError::InvalidConfig(format!("Invalid site URL: {base}")))?;
    parsed_base
        .join(relative)
        .map(|u| u.to_string())
        .map_err(|_| SitemapError::InvalidConfig(format!("Invalid sitemap path: {relative}")))
}

fn availability_failure_from_fetch(failure: &FetchFailure) -> Option<AvailabilityFailure> {
    match failure.kind {
        FetchFailureKind::Tls => Some(AvailabilityFailure::Tls),
        FetchFailureKind::HttpStatus => AvailabilityFailure::from_status(failure.status),
        _ => None,
    }
}

fn compute_comparison_key(context: &CheckContext, limits_json: &Value) -> String {
    let config_for_php = match &context.config {
        Value::Object(map) if map.is_empty() => Value::Array(Vec::new()),
        other => other.clone(),
    };
    let headers_json = Value::Array(
        context
            .crawler_headers
            .iter()
            .map(|h| json!({ "name": h.name, "value": h.value }))
            .collect(),
    );
    let payload = json!([context.url, config_for_php, headers_json, limits_json]);
    sha256_hex(php_json_encode(&payload).as_bytes())
}

async fn report_progress(
    progress: Option<&dyn SitemapProgress>,
    done: usize,
    total: usize,
    phase: &str,
) -> Result<(), SitemapError> {
    let Some(progress) = progress else {
        return Ok(());
    };
    if total == 0 {
        return Ok(());
    }
    let total_i32 = i32::try_from(total).unwrap_or(i32::MAX);
    let done_i32 = i32::try_from(done.min(total)).unwrap_or(total_i32);
    match progress.report(done_i32, total_i32, phase).await {
        Ok(()) => Ok(()),
        Err(DbError::Cancelled) => Err(SitemapError::Cancelled),
        Err(err) => Err(SitemapError::Db(err)),
    }
}

#[cfg(test)]
mod tests {
    use std::io::Write;
    use std::sync::{Arc, Mutex};

    use chrono::{DateTime, Duration, Utc};
    use flate2::Compression;
    use flate2::write::GzEncoder;
    use heptapod_core::{CheckKey, HeaderPair, PolicyRefusals};
    use heptapod_http::{FetchRequest, RedirectPolicy};
    use uuid::Uuid;

    use super::*;

    #[test]
    fn options_only_a_newer_release_offers_fall_back_to_the_defaults() {
        assert_eq!(
            SitemapConfig::from_value(&json!({ "speed": "newer", "urls_per_run": "newer" }))
                .unwrap(),
            SitemapConfig::from_value(&json!({})).unwrap()
        );
        assert!(SitemapConfig::from_value(&json!({ "speed": 1 })).is_err());
    }

    #[derive(Clone)]
    struct TestClock {
        now: Arc<Mutex<DateTime<Utc>>>,
    }

    impl TestClock {
        fn new(ts: DateTime<Utc>) -> Self {
            Self {
                now: Arc::new(Mutex::new(ts)),
            }
        }

        fn advance_ms(&self, ms: i64) {
            if let Ok(mut guard) = self.now.lock() {
                *guard += Duration::milliseconds(ms);
            }
        }

        fn set(&self, ts: DateTime<Utc>) {
            if let Ok(mut guard) = self.now.lock() {
                *guard = ts;
            }
        }
    }

    impl Clock for TestClock {
        fn now(&self) -> DateTime<Utc> {
            *self.now.lock().expect("clock lock")
        }
    }

    type Responder = Box<dyn Fn(&FetchRequest) -> Option<FetchResult> + Send + Sync>;

    struct FakeFetcher {
        responder: Responder,
        requests: Mutex<Vec<FetchRequest>>,
    }

    impl FakeFetcher {
        fn new<F>(f: F) -> Self
        where
            F: Fn(&FetchRequest) -> Option<FetchResult> + Send + Sync + 'static,
        {
            Self {
                responder: Box::new(f),
                requests: Mutex::new(Vec::new()),
            }
        }

        fn recorded(&self) -> Vec<FetchRequest> {
            self.requests.lock().expect("requests lock").clone()
        }
    }

    impl SitemapPacedFetcher for FakeFetcher {
        fn fetch<'a>(
            &'a self,
            request: FetchRequest,
        ) -> BoxFuture<'a, Result<Option<FetchResult>, HttpConfigError>> {
            Box::pin(async move {
                self.requests
                    .lock()
                    .expect("requests lock")
                    .push(request.clone());
                Ok((self.responder)(&request))
            })
        }

        fn fetch_many<'a>(
            &'a self,
            requests: Vec<FetchRequest>,
        ) -> BoxFuture<'a, Result<Vec<Option<FetchResult>>, HttpConfigError>> {
            Box::pin(async move {
                let mut out = Vec::with_capacity(requests.len());
                for req in requests {
                    self.requests
                        .lock()
                        .expect("requests lock")
                        .push(req.clone());
                    out.push((self.responder)(&req));
                }
                Ok(out)
            })
        }
    }

    #[derive(Default)]
    struct InMemoryStore {
        baseline: Mutex<Option<SitemapBaseline>>,
        rotation: Mutex<usize>,
        staged: Mutex<Vec<StagedSitemapRow>>,
    }

    impl InMemoryStore {
        fn accept_latest(&self, run_id: i64) {
            let staged = self.staged.lock().expect("staged");
            if let Some(last) = staged.last() {
                if let Some(rot) = last
                    .snapshot_json
                    .get("rotation_next")
                    .and_then(Value::as_u64)
                {
                    *self.rotation.lock().expect("rotation") = rot as usize;
                }
                if let Some(ref ci) = last.comparison_issues_json {
                    let issues: Vec<SitemapIssue> =
                        serde_json::from_value(ci.clone()).expect("comparison issues");
                    *self.baseline.lock().expect("baseline") =
                        Some(SitemapBaseline { run_id, issues });
                }
            }
        }

        fn last_staged(&self) -> Option<StagedSitemapRow> {
            self.staged.lock().expect("staged").last().cloned()
        }
    }

    impl SitemapStore for InMemoryStore {
        fn baseline(
            &self,
            _check_id: i64,
        ) -> BoxFuture<'_, Result<Option<SitemapBaseline>, DbError>> {
            Box::pin(async move { Ok(self.baseline.lock().expect("baseline").clone()) })
        }

        fn rotation_start(&self, _check_id: i64) -> BoxFuture<'_, Result<usize, DbError>> {
            Box::pin(async move { Ok(*self.rotation.lock().expect("rotation")) })
        }

        fn stage<'a>(
            &'a self,
            _context: &'a CheckContext,
            row: StagedSitemapRow,
            _created_at: DateTime<Utc>,
        ) -> BoxFuture<'a, Result<(), DbError>> {
            Box::pin(async move {
                self.staged.lock().expect("staged").push(row);
                Ok(())
            })
        }
    }

    fn ok_result(status: u16, body: impl Into<Vec<u8>>) -> FetchResult {
        FetchResult {
            status: Some(status),
            body: body.into(),
            headers: Vec::new(),
            failure: None,
            transfers: Vec::new(),
            effective_url: None,
            certificate: None,
            certificate_unavailable_reason: None,
        }
    }

    fn failed_result(kind: FetchFailureKind, status: Option<u16>) -> FetchResult {
        let mut f = FetchFailure::new(kind);
        f.status = status;
        FetchResult::from_failure(f, Vec::new())
    }

    fn sitemap_xml(urls: &[&str], index: bool) -> String {
        let root = if index { "sitemapindex" } else { "urlset" };
        let tag = if index { "sitemap" } else { "url" };
        let mut out = format!("<{root} xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">");
        for u in urls {
            out.push_str(&format!("<{tag}><loc>{u}</loc></{tag}>"));
        }
        out.push_str(&format!("</{root}>"));
        out
    }

    fn base_context(config: Value, clock: &TestClock) -> CheckContext {
        let started_at = clock.now();
        CheckContext {
            site_id: 1,
            check_id: 10,
            check_type: CheckKey::Sitemap,
            run_id: 100,
            claim_token: Uuid::new_v4(),
            url: "http://fixtures.test".to_owned(),
            started_at,
            deadline: started_at + Duration::seconds(300),
            next_run_at: started_at + Duration::seconds(86_400),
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

    #[tokio::test]
    async fn executes_index_child_and_head_to_get_fallback_with_exact_snapshot() {
        let clock = TestClock::new(Utc::now());
        let ctx = base_context(json!({"speed": "fastest"}), &clock);
        let fetcher = FakeFetcher::new(|req| match (req.method.as_str(), req.url.as_str()) {
            ("GET", "http://fixtures.test/sitemap.xml") => {
                assert_eq!(req.redirects, RedirectPolicy::Operator);
                assert!(!req.refusal_is_finding);
                Some(ok_result(
                    200,
                    sitemap_xml(&["http://fixtures.test/child.xml"], true),
                ))
            }
            ("GET", "http://fixtures.test/child.xml") => {
                assert_eq!(req.redirects, RedirectPolicy::Untrusted);
                assert!(req.refusal_is_finding);
                Some(ok_result(
                    200,
                    sitemap_xml(&["http://fixtures.test/page"], false),
                ))
            }
            ("HEAD", "http://fixtures.test/page") => {
                Some(failed_result(FetchFailureKind::HttpStatus, Some(405)))
            }
            ("GET", "http://fixtures.test/page") => Some(ok_result(200, "page body")),
            _ => panic!("unexpected request: {} {}", req.method, req.url),
        });
        let store = InMemoryStore::default();
        let check = SitemapCheck::new(SitemapLimits::default()).expect("limits");

        let outcome = check
            .execute_with(&fetcher, &store, &ctx, None, &clock)
            .await
            .expect("outcome");

        assert_eq!(outcome.result, RunResult::Succeeded);
        assert_eq!(outcome.summary, "sitemap.succeeded");
        assert_eq!(
            outcome.metrics,
            Some(json!({"totalIssuesCount": 0, "totalUrlCount": 1, "hasIssues": false}))
        );
        assert_eq!(fetcher.recorded().len(), 4);

        let staged = store.last_staged().expect("staged row");
        assert_eq!(staged.snapshot_json["rotation_next"], json!(0));
        assert_eq!(staged.snapshot_json["sitemaps"][0]["urlCount"], json!(1));
        assert_eq!(
            staged.snapshot_json["sitemaps"][0]["checkedReachabilityOfAllUrls"],
            json!(true)
        );
    }

    #[tokio::test]
    async fn sends_crawler_headers_only_to_same_origin_targets() {
        let clock = TestClock::new(Utc::now());
        let mut ctx = base_context(json!({"speed": "fastest"}), &clock);
        ctx.url = "https://fixtures.test".to_owned();
        ctx.crawler_headers = vec![HeaderPair {
            name: "X-Crawler-Key".to_owned(),
            value: "origin-secret42".to_owned(),
        }];

        let fetcher = FakeFetcher::new(|req| match req.url.as_str() {
            "https://fixtures.test/sitemap.xml" => Some(ok_result(
                200,
                sitemap_xml(
                    &[
                        "http://fixtures.test/child.xml",
                        "https://fixtures.test:8443/child.xml",
                        "https://fixtures.test/child.xml",
                    ],
                    true,
                ),
            )),
            "http://fixtures.test/child.xml"
            | "https://fixtures.test:8443/child.xml"
            | "https://fixtures.test/child.xml" => {
                let page = req.url.replace("/child.xml", "/page");
                Some(ok_result(200, sitemap_xml(&[page.as_str()], false)))
            }
            _ => Some(ok_result(200, "")),
        });
        let store = InMemoryStore::default();
        let check = SitemapCheck::new(SitemapLimits::default()).expect("limits");

        let outcome = check
            .execute_with(&fetcher, &store, &ctx, None, &clock)
            .await
            .expect("outcome");
        assert_eq!(outcome.result, RunResult::Succeeded);

        for req in fetcher.recorded() {
            let has_header = req.headers.iter().any(|(k, _)| k == "x-crawler-key");
            if req.url.starts_with("https://fixtures.test/") {
                assert!(has_header, "expected crawler header on {}", req.url);
            } else {
                assert!(!has_header, "unexpected crawler header on {}", req.url);
            }
        }
    }

    #[tokio::test]
    async fn falls_back_to_robots_txt_and_reports_not_published_when_empty() {
        let clock = TestClock::new(Utc::now());
        let ctx = base_context(json!({}), &clock);
        let fetcher = FakeFetcher::new(|req| match req.url.as_str() {
            "http://fixtures.test/sitemap.xml" => {
                Some(failed_result(FetchFailureKind::HttpStatus, Some(404)))
            }
            "http://fixtures.test/robots.txt" => {
                assert_eq!(req.redirects, RedirectPolicy::Operator);
                assert_eq!(req.max_wire_bytes, MAX_ROBOTS_BYTES);
                Some(ok_result(200, "User-agent: *\nDisallow:\n"))
            }
            _ => panic!("unexpected {}", req.url),
        });
        let store = InMemoryStore::default();
        let check = SitemapCheck::new(SitemapLimits::default()).expect("limits");

        let outcome = check
            .execute_with(&fetcher, &store, &ctx, None, &clock)
            .await
            .expect("outcome");

        assert_eq!(outcome.result, RunResult::Succeeded);
        assert_eq!(outcome.summary, "sitemap.not_published");
        assert_eq!(
            outcome.metrics,
            Some(json!({"totalIssuesCount": 0, "totalUrlCount": 0, "hasIssues": false}))
        );
        let staged = store.last_staged().expect("staged");
        assert!(staged.snapshot_json.get("rotation_next").is_none());
        assert_eq!(
            staged.snapshot_json["notes"],
            json!(["sitemap.not_published"])
        );
    }

    #[tokio::test]
    async fn handles_gzipped_sitemap_and_bot_protection_and_rate_limiting() {
        let clock = TestClock::new(Utc::now());
        let ctx = base_context(json!({"speed": "fastest"}), &clock);
        let xml = sitemap_xml(
            &["http://fixtures.test/cf-page", "http://fixtures.test/ok"],
            false,
        );
        let mut gz = GzEncoder::new(Vec::new(), Compression::default());
        gz.write_all(xml.as_bytes()).expect("gz write");
        let gz_bytes = gz.finish().expect("gz finish");

        let fetcher = FakeFetcher::new(move |req| match (req.method.as_str(), req.url.as_str()) {
            ("GET", "http://fixtures.test/sitemap.xml") => Some(ok_result(200, gz_bytes.clone())),
            ("HEAD", "http://fixtures.test/cf-page") => {
                let mut res = ok_result(403, "");
                res.headers = vec![("CF-Mitigated".to_owned(), vec!["challenge".to_owned()])];
                Some(res)
            }
            ("HEAD", "http://fixtures.test/ok") => Some(ok_result(200, "")),
            _ => panic!("unexpected {} {}", req.method, req.url),
        });
        let store = InMemoryStore::default();
        let check = SitemapCheck::new(SitemapLimits::default()).expect("limits");

        let outcome = check
            .execute_with(&fetcher, &store, &ctx, None, &clock)
            .await
            .expect("outcome");

        assert_eq!(outcome.result, RunResult::Succeeded);
        assert_eq!(outcome.summary, "sitemap.no_verified_issues_one");
        assert_eq!(outcome.summary_params.get("count"), Some(&json!(1)));
        assert_eq!(
            outcome.summary_params.get("presentation"),
            Some(&json!("direct"))
        );
        let staged = store.last_staged().expect("staged");
        assert_eq!(
            staged.snapshot_json["not_verifiable"][0]["reason"],
            json!("bot_protection")
        );
    }

    #[tokio::test]
    async fn prioritizes_open_findings_advances_rotation_carries_forward_and_emits_diff_event() {
        let clock = TestClock::new(Utc::now());
        let store = InMemoryStore::default();
        let check = SitemapCheck::new(SitemapLimits::default()).expect("limits");

        let pages: Vec<String> = (1..=150)
            .map(|i| format!("http://fixtures.test/p-{i}"))
            .collect();
        let page_refs: Vec<&str> = pages.iter().map(String::as_str).collect();
        let root_xml = sitemap_xml(&page_refs, false);

        // Run 1: urls_per_run = 100, p-10 returns 404.
        let ctx1 = base_context(json!({"speed": "fastest", "urls_per_run": "100"}), &clock);
        let xml1 = root_xml.clone();
        let fetcher1 = FakeFetcher::new(move |req| match req.url.as_str() {
            "http://fixtures.test/sitemap.xml" => Some(ok_result(200, xml1.clone())),
            "http://fixtures.test/p-10" => {
                Some(failed_result(FetchFailureKind::HttpStatus, Some(404)))
            }
            _ => Some(ok_result(200, "")),
        });
        let outcome1 = check
            .execute_with(&fetcher1, &store, &ctx1, None, &clock)
            .await
            .expect("run 1");
        assert_eq!(outcome1.result, RunResult::Failed);
        assert_eq!(outcome1.summary, "sitemap.summary.url_404");
        assert!(outcome1.events.is_empty());
        assert_eq!(
            store.last_staged().expect("staged 1").snapshot_json["rotation_next"],
            json!(100)
        );
        store.accept_latest(100);

        // Run 2: p-10 is now fixed (200), p-120 is broken (404). Open finding p-10 is rechecked first!
        let mut ctx2 = base_context(json!({"speed": "fastest", "urls_per_run": "100"}), &clock);
        ctx2.run_id = 101;
        let xml2 = root_xml.clone();
        let fetcher2 = FakeFetcher::new(move |req| match req.url.as_str() {
            "http://fixtures.test/sitemap.xml" => Some(ok_result(200, xml2.clone())),
            "http://fixtures.test/p-120" => {
                Some(failed_result(FetchFailureKind::HttpStatus, Some(404)))
            }
            _ => Some(ok_result(200, "")),
        });
        let outcome2 = check
            .execute_with(&fetcher2, &store, &ctx2, None, &clock)
            .await
            .expect("run 2");
        assert_eq!(outcome2.result, RunResult::Failed);
        assert_eq!(outcome2.events.len(), 1);
        let ev = &outcome2.events[0];
        assert_eq!(ev.event_type, "sitemap.issues_changed");
        assert_eq!(ev.payload_version, 1);
        assert!(ev.dedupe_key.starts_with("sitemap:10:100:"));
        assert_eq!(
            ev.payload["new"][0]["url"],
            json!("http://fixtures.test/p-120")
        );
        assert_eq!(
            ev.payload["resolved"][0]["url"],
            json!("http://fixtures.test/p-10")
        );
        assert_eq!(
            store.last_staged().expect("staged 2").snapshot_json["rotation_next"],
            json!(0)
        );
    }

    #[tokio::test]
    async fn budget_cutoff_marks_unchecked_without_broken_link_finding_and_carries_baseline() {
        let clock = TestClock::new(Utc::now());
        let store = InMemoryStore::default();
        let check = SitemapCheck::new(SitemapLimits::default()).expect("limits");

        // Run 1 records broken p-1.
        let ctx1 = base_context(json!({"speed": "fastest"}), &clock);
        let fetcher1 = FakeFetcher::new(|req| match req.url.as_str() {
            "http://fixtures.test/sitemap.xml" => Some(ok_result(
                200,
                sitemap_xml(&["http://fixtures.test/p-1"], false),
            )),
            "http://fixtures.test/p-1" => {
                Some(failed_result(FetchFailureKind::HttpStatus, Some(404)))
            }
            _ => Some(ok_result(200, "")),
        });
        check
            .execute_with(&fetcher1, &store, &ctx1, None, &clock)
            .await
            .expect("run 1");
        store.accept_latest(100);

        // Run 2 hits PacedHttpClient budget cutoff (returns None) on p-1.
        let mut ctx2 = base_context(json!({"speed": "fastest"}), &clock);
        ctx2.run_id = 101;
        let fetcher2 = FakeFetcher::new(|req| match req.url.as_str() {
            "http://fixtures.test/sitemap.xml" => Some(ok_result(
                200,
                sitemap_xml(&["http://fixtures.test/p-1"], false),
            )),
            "http://fixtures.test/p-1" => None,
            _ => None,
        });
        let outcome2 = check
            .execute_with(&fetcher2, &store, &ctx2, None, &clock)
            .await
            .expect("run 2");

        assert_eq!(outcome2.result, RunResult::Failed);
        assert_eq!(outcome2.summary, "sitemap.summary.retained_issues");
        assert!(outcome2.time_budget_reached);
        assert!(outcome2.incomplete);
        assert!(!outcome2.confirmed_incomplete_failure);
        assert!(outcome2.events.is_empty());

        let evidence = outcome2.evidence.expect("evidence");
        assert_eq!(evidence["issues"], json!([]));
        assert_eq!(evidence["carried_count"], json!(1));
        assert_eq!(evidence["time_limit"]["phase"], json!("probing"));

        let staged = store.last_staged().expect("staged");
        assert!(
            staged
                .finding_rows
                .iter()
                .any(|r| r.status == "broken" && r.carried_forward)
        );
    }

    /// The sitemap lists p-1 to p-12; `answer` gets the page and how often it was asked before.
    async fn run_with_pages(
        answer: impl Fn(&str, usize) -> Option<FetchResult> + Send + Sync + 'static,
    ) -> (CheckOutcome, Vec<FetchRequest>) {
        let clock = TestClock::new(Utc::now());
        let ctx = base_context(json!({"speed": "fastest"}), &clock);
        let urls: Vec<String> = (1..=12)
            .map(|n| format!("http://fixtures.test/p-{n}"))
            .collect();
        let asked: Mutex<HashMap<String, usize>> = Mutex::new(HashMap::new());
        let fetcher = FakeFetcher::new(move |req| {
            if req.url == "http://fixtures.test/sitemap.xml" {
                let listed: Vec<&str> = urls.iter().map(String::as_str).collect();
                return Some(ok_result(200, sitemap_xml(&listed, false)));
            }
            let mut asked = asked.lock().expect("asked lock");
            let before = asked.entry(req.url.clone()).or_default();
            *before += 1;
            answer(
                req.url.trim_start_matches("http://fixtures.test/"),
                *before - 1,
            )
        });
        let outcome = SitemapCheck::new(SitemapLimits::default())
            .expect("limits")
            .execute_with(&fetcher, &InMemoryStore::default(), &ctx, None, &clock)
            .await
            .expect("outcome");
        (outcome, fetcher.recorded())
    }

    #[tokio::test]
    async fn a_url_that_times_out_once_is_not_a_finding() {
        let (outcome, requests) = run_with_pages(|page, before| {
            Some(if page == "p-1" && before == 0 {
                failed_result(FetchFailureKind::Timeout, None)
            } else {
                ok_result(200, "")
            })
        })
        .await;

        assert_eq!(outcome.result, RunResult::Succeeded);
        let retry = requests.last().expect("retry");
        assert_eq!(
            (
                retry.method.as_str(),
                retry.url.as_str(),
                retry.timeout_seconds
            ),
            ("GET", "http://fixtures.test/p-1", Some(30.0))
        );
    }

    #[tokio::test]
    async fn a_retried_timeout_reports_what_the_retry_found() {
        let (outcome, _) = run_with_pages(|page, before| {
            Some(match (page, before) {
                ("p-1", _) | ("p-2", 0) => failed_result(FetchFailureKind::Timeout, None),
                ("p-2", _) => ok_result(404, ""),
                _ => ok_result(200, ""),
            })
        })
        .await;

        assert_eq!(outcome.result, RunResult::Failed);
        let evidence = outcome.evidence.expect("evidence");
        let found: Vec<(&Value, &Value, &Value)> = evidence["issues"]
            .as_array()
            .expect("issues")
            .iter()
            .map(|issue| (&issue["url"], &issue["kind"], &issue["status"]))
            .collect();
        assert_eq!(
            found,
            [
                (
                    &json!("http://fixtures.test/p-2"),
                    &json!("http_status"),
                    &json!(404)
                ),
                (
                    &json!("http://fixtures.test/p-1"),
                    &json!("timeout"),
                    &Value::Null
                ),
            ]
        );
    }

    #[tokio::test]
    async fn a_timeout_without_time_for_a_retry_stays_unchecked() {
        let (outcome, _) = run_with_pages(|page, before| match (page, before) {
            ("p-1", 0) => Some(failed_result(FetchFailureKind::Timeout, None)),
            ("p-1", _) => None,
            _ => Some(ok_result(200, "")),
        })
        .await;

        assert_eq!(outcome.result, RunResult::Succeeded);
        assert!(outcome.time_budget_reached);
        let evidence = outcome.evidence.expect("evidence");
        assert_eq!(evidence["issues"], json!([]));
        assert_eq!(evidence["time_limit"]["done"], json!(11));
    }

    #[tokio::test]
    async fn retries_at_most_ten_timeouts_per_run() {
        let (outcome, requests) =
            run_with_pages(|_, _| Some(failed_result(FetchFailureKind::Timeout, None))).await;

        assert_eq!(outcome.result, RunResult::Failed);
        assert_eq!(
            outcome.evidence.expect("evidence")["issues"]
                .as_array()
                .expect("issues")
                .len(),
            12
        );
        // The sitemap, twelve probes and ten retries.
        assert_eq!(requests.len(), 1 + 12 + 10);
    }

    #[tokio::test]
    async fn records_reading_limits_as_coverage_notes_not_site_issues() {
        let clock = TestClock::new(Utc::now());
        let ctx = base_context(json!({"speed": "fastest", "urls_per_run": "0"}), &clock);
        let limits = SitemapLimits {
            max_urls: 2,
            ..SitemapLimits::default()
        };
        let check = SitemapCheck::new(limits).expect("limits");
        let fetcher = FakeFetcher::new(|_| {
            Some(ok_result(
                200,
                sitemap_xml(
                    &[
                        "http://fixtures.test/a",
                        "http://fixtures.test/b",
                        "http://fixtures.test/c",
                    ],
                    false,
                ),
            ))
        });
        let store = InMemoryStore::default();

        let outcome = check
            .execute_with(&fetcher, &store, &ctx, None, &clock)
            .await
            .expect("outcome");

        assert_eq!(outcome.result, RunResult::Succeeded);
        assert_eq!(outcome.summary, "sitemap.succeeded_structure_only");
        let evidence = outcome.evidence.expect("evidence");
        assert_eq!(evidence["issues"], json!([]));
        assert_eq!(evidence["reading_limit"]["urls_read"], json!(2));
        assert_eq!(
            evidence["reading_limit"]["limits"][0]["reason"],
            json!("url_limit")
        );
    }

    #[tokio::test]
    async fn max_mode_stops_planned_when_remaining_budget_below_two_batches_plus_10s() {
        let clock = TestClock::new(Utc::now());
        let mut ctx = base_context(json!({"speed": "fastest", "urls_per_run": "max"}), &clock);
        // 100 * 110ms = 11_000ms -> 2 * 11_000 + 10_000 = 32_000ms needed.
        // Give 45s initially; after first batch takes 20s, remaining is 25s < 2*20s + 10s = 50s -> planned_stop!
        ctx.deadline = clock.now() + Duration::seconds(45);

        let pages: Vec<String> = (1..=250)
            .map(|i| format!("http://fixtures.test/p-{i}"))
            .collect();
        let page_refs: Vec<&str> = pages.iter().map(String::as_str).collect();
        let root_xml = sitemap_xml(&page_refs, false);

        let clock_clone = clock.clone();
        let batch_counter = Arc::new(Mutex::new(0usize));
        let counter_clone = Arc::clone(&batch_counter);
        let fetcher = FakeFetcher::new(move |req| {
            if req.url == "http://fixtures.test/sitemap.xml" {
                return Some(ok_result(200, root_xml.clone()));
            }
            let mut n = counter_clone.lock().expect("counter");
            *n += 1;
            if *n == 100 {
                clock_clone.advance_ms(20_000);
            }
            Some(ok_result(200, ""))
        });
        let store = InMemoryStore::default();
        let check = SitemapCheck::new(SitemapLimits::default()).expect("limits");

        let outcome = check
            .execute_with(&fetcher, &store, &ctx, None, &clock)
            .await
            .expect("outcome");

        assert_eq!(outcome.result, RunResult::Succeeded);
        assert!(!outcome.time_budget_reached);
        let evidence = outcome.evidence.expect("evidence");
        assert_eq!(
            evidence["time_limit"],
            json!({"phase": "probing", "done": 100, "total": 250})
        );
        assert_eq!(
            store.last_staged().expect("staged").snapshot_json["rotation_next"],
            json!(100)
        );
    }

    #[tokio::test]
    async fn root_too_large_and_robots_too_large_mark_verified_nothing() {
        let clock = TestClock::new(Utc::now());
        let ctx = base_context(json!({}), &clock);
        let check = SitemapCheck::new(SitemapLimits::default()).expect("limits");

        let fetcher =
            FakeFetcher::new(|_| Some(failed_result(FetchFailureKind::TooLarge, Some(200))));
        let store = InMemoryStore::default();
        let outcome = check
            .execute_with(&fetcher, &store, &ctx, None, &clock)
            .await
            .expect("outcome");
        assert_eq!(outcome.result, RunResult::Succeeded);
        assert_eq!(outcome.summary, "sitemap.not_checked.too_large");
        assert!(outcome.verified_nothing);
        assert!(outcome.incomplete);

        // Now test robots_too_large:
        let fetcher2 = FakeFetcher::new(|req| {
            if req.url.ends_with("/robots.txt") {
                Some(failed_result(FetchFailureKind::TooLarge, Some(200)))
            } else {
                Some(failed_result(FetchFailureKind::HttpStatus, Some(404)))
            }
        });
        let outcome2 = check
            .execute_with(&fetcher2, &store, &ctx, None, &clock)
            .await
            .expect("outcome2");
        assert_eq!(outcome2.result, RunResult::Succeeded);
        assert_eq!(outcome2.summary, "sitemap.not_checked.robots_too_large");
        assert!(outcome2.verified_nothing);
    }

    #[tokio::test]
    async fn availability_failure_only_set_for_same_origin_root_tls_and_5xx() {
        let clock = TestClock::new(Utc::now());
        let ctx = base_context(json!({"path": "/custom.xml"}), &clock);
        let check = SitemapCheck::new(SitemapLimits::default()).expect("limits");
        let store = InMemoryStore::default();

        let fetcher_503 =
            FakeFetcher::new(|_| Some(failed_result(FetchFailureKind::HttpStatus, Some(503))));
        let out_503 = check
            .execute_with(&fetcher_503, &store, &ctx, None, &clock)
            .await
            .expect("503");
        assert_eq!(
            out_503.availability_failure,
            Some(AvailabilityFailure::Http5xx)
        );

        let fetcher_tls = FakeFetcher::new(|_| Some(failed_result(FetchFailureKind::Tls, None)));
        let out_tls = check
            .execute_with(&fetcher_tls, &store, &ctx, None, &clock)
            .await
            .expect("tls");
        assert_eq!(out_tls.availability_failure, Some(AvailabilityFailure::Tls));
        assert_eq!(out_tls.summary, "sitemap.summary.unreachable_tls");

        let fetcher_timeout =
            FakeFetcher::new(|_| Some(failed_result(FetchFailureKind::Timeout, None)));
        let out_timeout = check
            .execute_with(&fetcher_timeout, &store, &ctx, None, &clock)
            .await
            .expect("timeout");
        assert_eq!(out_timeout.availability_failure, None);
    }

    #[tokio::test]
    async fn deadline_during_robots_fallback_carries_baseline_and_reports_reading_time_limit() {
        let clock = TestClock::new(Utc::now());
        let store = InMemoryStore::default();
        let check = SitemapCheck::new(SitemapLimits::default()).expect("limits");

        // Run 1 fails with root 500.
        let ctx1 = base_context(json!({"speed": "fastest"}), &clock);
        let f1 = FakeFetcher::new(|_| Some(failed_result(FetchFailureKind::HttpStatus, Some(500))));
        check
            .execute_with(&f1, &store, &ctx1, None, &clock)
            .await
            .expect("run 1");
        store.accept_latest(100);

        // Run 2 gets 404 on root, then clock hits deadline during robots.txt fetch.
        let mut ctx2 = base_context(json!({"speed": "fastest"}), &clock);
        ctx2.run_id = 101;
        let deadline = ctx2.deadline;
        let clock_clone = clock.clone();
        let f2 = FakeFetcher::new(move |req| {
            if req.url.ends_with("/robots.txt") {
                clock_clone.set(deadline);
                return None;
            }
            Some(failed_result(FetchFailureKind::HttpStatus, Some(404)))
        });
        let out2 = check
            .execute_with(&f2, &store, &ctx2, None, &clock)
            .await
            .expect("run 2");
        assert_eq!(out2.result, RunResult::Failed);
        assert!(out2.time_budget_reached);
        let ev = out2.evidence.expect("evidence");
        assert_eq!(ev["carried_count"], json!(1));
        assert_eq!(ev["time_limit"]["phase"], json!("reading"));
    }

    #[tokio::test]
    async fn too_large_on_200_passes_and_too_large_on_non_200_fallback_get_is_unverified() {
        let clock = TestClock::new(Utc::now());
        let ctx = base_context(json!({"speed": "fastest"}), &clock);
        let check = SitemapCheck::new(SitemapLimits::default()).expect("limits");
        let store = InMemoryStore::default();

        let fetcher = FakeFetcher::new(|req| match (req.method.as_str(), req.url.as_str()) {
            ("GET", "http://fixtures.test/sitemap.xml") => Some(ok_result(
                200,
                sitemap_xml(
                    &[
                        "http://fixtures.test/big-ok",
                        "http://fixtures.test/big-403",
                    ],
                    false,
                ),
            )),
            ("HEAD", "http://fixtures.test/big-ok") => {
                Some(failed_result(FetchFailureKind::HttpStatus, Some(405)))
            }
            ("GET", "http://fixtures.test/big-ok") => {
                Some(failed_result(FetchFailureKind::TooLarge, Some(200)))
            }
            ("HEAD", "http://fixtures.test/big-403") => {
                Some(failed_result(FetchFailureKind::HttpStatus, Some(403)))
            }
            ("GET", "http://fixtures.test/big-403") => {
                Some(failed_result(FetchFailureKind::TooLarge, Some(403)))
            }
            _ => panic!("unexpected {} {}", req.method, req.url),
        });

        let outcome = check
            .execute_with(&fetcher, &store, &ctx, None, &clock)
            .await
            .expect("outcome");
        assert_eq!(outcome.result, RunResult::Succeeded);
        let ev = outcome.evidence.expect("evidence");
        assert_eq!(ev["issues"], json!([]));
        assert_eq!(
            ev["sitemaps"][0]["checkedReachabilityOfAllUrls"],
            json!(false)
        );
    }

    #[tokio::test]
    async fn rate_limited_url_sets_incomplete_and_preserves_prior_broken_finding() {
        let clock = TestClock::new(Utc::now());
        let store = InMemoryStore::default();
        let check = SitemapCheck::new(SitemapLimits::default()).expect("limits");

        let ctx1 = base_context(json!({"speed": "fastest"}), &clock);
        let f1 = FakeFetcher::new(|req| match req.url.as_str() {
            "http://fixtures.test/sitemap.xml" => Some(ok_result(
                200,
                sitemap_xml(&["http://fixtures.test/page"], false),
            )),
            _ => Some(failed_result(FetchFailureKind::HttpStatus, Some(404))),
        });
        check
            .execute_with(&f1, &store, &ctx1, None, &clock)
            .await
            .expect("run 1");
        store.accept_latest(100);

        // Run 2 gets 429 on /page: must NOT resolve the 404 finding.
        let mut ctx2 = base_context(json!({"speed": "fastest"}), &clock);
        ctx2.run_id = 101;
        let f2 = FakeFetcher::new(|req| match req.url.as_str() {
            "http://fixtures.test/sitemap.xml" => Some(ok_result(
                200,
                sitemap_xml(&["http://fixtures.test/page"], false),
            )),
            _ => Some(ok_result(429, "Too Many Requests")),
        });
        let out2 = check
            .execute_with(&f2, &store, &ctx2, None, &clock)
            .await
            .expect("run 2");
        assert_eq!(out2.result, RunResult::Failed);
        assert!(out2.incomplete);
        assert!(out2.events.is_empty());
        let ev = out2.evidence.expect("evidence");
        assert_eq!(ev["carried_count"], json!(1));
        assert_eq!(ev["not_verifiable"][0]["reason"], json!("rate_limited"));
    }

    #[tokio::test]
    async fn changing_only_xml_reason_emits_no_issues_changed_event() {
        let clock = TestClock::new(Utc::now());
        let store = InMemoryStore::default();
        let check = SitemapCheck::new(SitemapLimits::default()).expect("limits");

        let ctx1 = base_context(json!({}), &clock);
        let f1 = FakeFetcher::new(|_| Some(ok_result(200, "<urlset><url/></urlset>")));
        let out1 = check
            .execute_with(&f1, &store, &ctx1, None, &clock)
            .await
            .expect("run 1");
        assert_eq!(out1.summary, "sitemap.summary.invalid_xml");
        assert_eq!(
            out1.summary_params.get("xml_reason"),
            Some(&json!("missing_loc"))
        );
        store.accept_latest(100);

        let mut ctx2 = base_context(json!({}), &clock);
        ctx2.run_id = 101;
        let f2 = FakeFetcher::new(|_| Some(ok_result(200, "<html><body>Error</body></html>")));
        let out2 = check
            .execute_with(&f2, &store, &ctx2, None, &clock)
            .await
            .expect("run 2");
        assert_eq!(out2.summary_params.get("xml_reason"), Some(&json!("html")));
        assert!(out2.events.is_empty());
    }

    #[tokio::test]
    async fn bounds_evidence_to_50_issues_while_staging_all_findings_and_truncating_event_diff_at_100()
     {
        let clock = TestClock::new(Utc::now());
        let store = InMemoryStore::default();
        let check = SitemapCheck::new(SitemapLimits::default()).expect("limits");

        // Run 1: clean baseline with 110 pages.
        let pages: Vec<String> = (1..=110)
            .map(|i| format!("http://fixtures.test/p-{i}"))
            .collect();
        let refs: Vec<&str> = pages.iter().map(String::as_str).collect();
        let xml = sitemap_xml(&refs, false);

        let ctx1 = base_context(json!({"speed": "fastest", "urls_per_run": "500"}), &clock);
        let xml1 = xml.clone();
        let f1 = FakeFetcher::new(move |req| {
            if req.url == "http://fixtures.test/sitemap.xml" {
                Some(ok_result(200, xml1.clone()))
            } else {
                Some(ok_result(200, ""))
            }
        });
        check
            .execute_with(&f1, &store, &ctx1, None, &clock)
            .await
            .expect("run 1");
        store.accept_latest(100);

        // Run 2: all 110 pages return 404.
        let mut ctx2 = base_context(json!({"speed": "fastest", "urls_per_run": "500"}), &clock);
        ctx2.run_id = 101;
        let xml2 = xml.clone();
        let f2 = FakeFetcher::new(move |req| {
            if req.url == "http://fixtures.test/sitemap.xml" {
                Some(ok_result(200, xml2.clone()))
            } else {
                Some(failed_result(FetchFailureKind::HttpStatus, Some(404)))
            }
        });
        let out2 = check
            .execute_with(&f2, &store, &ctx2, None, &clock)
            .await
            .expect("run 2");

        let ev = out2.evidence.expect("evidence");
        assert_eq!(ev["totalIssuesCount"], json!(110));
        assert_eq!(ev["issues"].as_array().expect("issues").len(), 50);

        let staged = store.last_staged().expect("staged");
        assert_eq!(
            staged
                .finding_rows
                .iter()
                .filter(|r| r.status == "broken")
                .count(),
            110
        );

        assert_eq!(out2.events.len(), 1);
        let payload = &out2.events[0].payload;
        assert_eq!(payload["new"].as_array().expect("new").len(), 100);
        assert_eq!(payload["truncated"], json!(true));
        assert_eq!(payload["new_count"], json!(110));
        assert_eq!(payload["resolved_count"], json!(0));
    }

    #[tokio::test]
    async fn legacy_query_string_path_redacts_query_in_public_url_and_invalid_operator_request_errors()
     {
        let clock = TestClock::new(Utc::now());
        let store = InMemoryStore::default();
        let check = SitemapCheck::new(SitemapLimits::default()).expect("limits");

        let ctx = base_context(json!({"path": "/sitemap.xml?key=secret-token"}), &clock);
        let f = FakeFetcher::new(|req| {
            assert_eq!(req.url, "http://fixtures.test/sitemap.xml?key=secret-token");
            Some(ok_result(200, "<urlset/>"))
        });
        let out = check
            .execute_with(&f, &store, &ctx, None, &clock)
            .await
            .expect("outcome");
        let ev = out.evidence.expect("evidence");
        assert_eq!(ev["checkUrl"], json!("http://fixtures.test/sitemap.xml"));
        assert!(!ev.to_string().contains("secret-token"));

        let f_invalid =
            FakeFetcher::new(|_| Some(failed_result(FetchFailureKind::InvalidRequest, None)));
        let err = check
            .execute_with(&f_invalid, &store, &ctx, None, &clock)
            .await
            .expect_err("operator invalid request must error");
        assert!(matches!(err, SitemapError::FetchFailed(_)));
    }
}
