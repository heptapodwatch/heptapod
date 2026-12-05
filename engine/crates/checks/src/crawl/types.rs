use std::collections::BTreeMap;

use heptapod_core::SecretRedactor;
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value, json};
use sha2::{Digest, Sha256};

use crate::crawl::policy::LinkClassificationPolicy;

pub const COMPARISON_LIMIT: usize = 25_000;
pub const MAX_URL_BYTES: usize = 8192;
pub const MAX_LINK_TEXT_BYTES: usize = 1000;
pub const MAX_ARTIFACT_BYTES: usize = 16 * 1024 * 1024;
pub const HTML_SCAN_VERSION: i64 = 14;

#[derive(Debug, Clone, Copy, PartialEq, Eq, Hash, Serialize, Deserialize)]
pub enum ResourceKind {
    #[serde(rename = "link")]
    Link,
    #[serde(rename = "image")]
    Image,
    #[serde(rename = "script")]
    Script,
    #[serde(rename = "stylesheet")]
    Stylesheet,
    #[serde(rename = "og:image")]
    OpenGraphImage,
}

impl ResourceKind {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::Link => "link",
            Self::Image => "image",
            Self::Script => "script",
            Self::Stylesheet => "stylesheet",
            Self::OpenGraphImage => "og:image",
        }
    }

    pub fn from_config_str(s: &str) -> Option<Self> {
        match s {
            "link" => Some(Self::Link),
            "image" => Some(Self::Image),
            "script" => Some(Self::Script),
            "stylesheet" => Some(Self::Stylesheet),
            "og:image" => Some(Self::OpenGraphImage),
            _ => None,
        }
    }

    pub const ALL_DEFAULT: &'static [Self] = &[
        Self::Link,
        Self::Image,
        Self::Script,
        Self::Stylesheet,
        Self::OpenGraphImage,
    ];
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Hash, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum NotCrawlableReason {
    AuthenticationRequired,
    NonHtml,
    LoginRedirect,
    LoginPage,
    #[serde(rename = "noindex")]
    NoIndex,
    Nofollow,
    StartUrlExcluded,
    RobotsDisallowed,
    BotProtection,
    RateLimited,
}

impl NotCrawlableReason {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::AuthenticationRequired => "authentication_required",
            Self::NonHtml => "non_html",
            Self::LoginRedirect => "login_redirect",
            Self::LoginPage => "login_page",
            Self::NoIndex => "noindex",
            Self::Nofollow => "nofollow",
            Self::StartUrlExcluded => "start_url_excluded",
            Self::RobotsDisallowed => "robots_disallowed",
            Self::BotProtection => "bot_protection",
            Self::RateLimited => "rate_limited",
        }
    }

    pub fn from_reason_str(s: &str) -> Option<Self> {
        match s {
            "authentication_required" => Some(Self::AuthenticationRequired),
            "non_html" => Some(Self::NonHtml),
            "login_redirect" => Some(Self::LoginRedirect),
            "login_page" => Some(Self::LoginPage),
            "noindex" => Some(Self::NoIndex),
            "nofollow" => Some(Self::Nofollow),
            "start_url_excluded" => Some(Self::StartUrlExcluded),
            "robots_disallowed" => Some(Self::RobotsDisallowed),
            "bot_protection" => Some(Self::BotProtection),
            "rate_limited" => Some(Self::RateLimited),
            _ => None,
        }
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Hash, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum CrawlDiscoveryReason {
    RequestFailed,
    HttpErrorPages,
    PageTooLarge,
    BotProtection,
    RateLimited,
    Nofollow,
    PageLimit,
    TimeLimit,
    ResourceLimit,
    InvalidUrlLimit,
    StartPageUnavailable,
}

impl CrawlDiscoveryReason {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::RequestFailed => "request_failed",
            Self::HttpErrorPages => "http_error_pages",
            Self::PageTooLarge => "page_too_large",
            Self::BotProtection => "bot_protection",
            Self::RateLimited => "rate_limited",
            Self::Nofollow => "nofollow",
            Self::PageLimit => "page_limit",
            Self::TimeLimit => "time_limit",
            Self::ResourceLimit => "resource_limit",
            Self::InvalidUrlLimit => "invalid_url_limit",
            Self::StartPageUnavailable => "start_page_unavailable",
        }
    }

    pub const ALL: &'static [Self] = &[
        Self::RequestFailed,
        Self::HttpErrorPages,
        Self::PageTooLarge,
        Self::BotProtection,
        Self::RateLimited,
        Self::Nofollow,
        Self::PageLimit,
        Self::TimeLimit,
        Self::ResourceLimit,
        Self::InvalidUrlLimit,
        Self::StartPageUnavailable,
    ];

    pub fn note(self, params: Map<String, Value>) -> PresentationPart {
        PresentationPart::with_params(format!("crawl.discovery.{}", self.as_str()), params)
    }
}

/// Wire-compatible with PHP `Heptapod\Contracts\CheckRunPresentationPartData`.
#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct PresentationPart {
    pub key: String,
    #[serde(default)]
    pub params: Map<String, Value>,
    #[serde(default)]
    pub labels: BTreeMap<String, String>,
    #[serde(default, rename = "shortKey")]
    pub short_key: Option<String>,
    #[serde(default)]
    pub untrusted: BTreeMap<String, String>,
    #[serde(default)]
    pub trusted: Vec<String>,
    #[serde(default)]
    pub lists: BTreeMap<String, Vec<String>>,
}

impl PresentationPart {
    pub fn new(key: impl Into<String>) -> Self {
        Self::with_params(key, Map::new())
    }

    pub fn with_params(key: impl Into<String>, params: Map<String, Value>) -> Self {
        Self {
            key: key.into(),
            params,
            labels: BTreeMap::new(),
            short_key: None,
            untrusted: BTreeMap::new(),
            trusted: Vec::new(),
            lists: BTreeMap::new(),
        }
    }
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct CrawlFinding {
    pub crawled_url: String,
    pub relative_crawled_url: String,
    pub status_code: Option<u16>,
    pub found_on_url: Option<String>,
    pub relative_found_on_url: Option<String>,
    pub link_text: Option<String>,
    #[serde(rename = "type")]
    pub resource_type: String,
    pub error_message: Option<String>,
    pub internal: bool,
    #[serde(default)]
    pub carried_forward: Option<bool>,
    #[serde(default)]
    pub current_error_message: Option<String>,
    #[serde(default)]
    pub failing_since: Option<String>,
    #[serde(default)]
    pub failing_days: Option<i32>,
    #[serde(default)]
    pub current_failing_since: Option<String>,
}

impl CrawlFinding {
    pub fn redact(&mut self, secrets: &[String], urls: &[String]) {
        self.crawled_url = SecretRedactor::redact(&self.crawled_url, secrets, urls);
        self.relative_crawled_url =
            SecretRedactor::redact(&self.relative_crawled_url, secrets, urls);
        self.found_on_url = self
            .found_on_url
            .as_deref()
            .map(|v| SecretRedactor::redact(v, secrets, urls));
        self.relative_found_on_url = self
            .relative_found_on_url
            .as_deref()
            .map(|v| SecretRedactor::redact(v, secrets, urls));
        self.link_text = self
            .link_text
            .as_deref()
            .map(|v| SecretRedactor::redact(v, secrets, urls));
    }

    pub fn broken(&self) -> bool {
        LinkClassificationPolicy::broken(
            self.status_code,
            self.error_message.as_deref(),
            self.internal,
        )
    }

    pub fn identity(&self) -> String {
        sha256_hex(&self.crawled_url)
    }

    /// Plain OK links (100-399 without a label) are omitted from `crawl_findings` (#205).
    pub fn is_non_ok_finding(&self) -> bool {
        self.status_code.is_none()
            || self.status_code.is_some_and(|s| s >= 400)
            || self.error_message.is_some()
    }
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct MixedContentFinding {
    pub element_name: String,
    pub mixed_content_url: String,
    pub found_on_url: String,
    pub source_url: String,
    #[serde(default)]
    pub carried_forward: Option<bool>,
}

impl MixedContentFinding {
    pub fn redact(&mut self, secrets: &[String], urls: &[String]) {
        self.source_url = SecretRedactor::redact(&self.source_url, secrets, urls);
        self.mixed_content_url = SecretRedactor::redact(&self.mixed_content_url, secrets, urls);
        self.found_on_url = SecretRedactor::redact(&self.found_on_url, secrets, urls);
    }

    pub fn identity(&self) -> String {
        sha256_hex(&format!(
            "{}|{}|{}",
            self.element_name, self.mixed_content_url, self.found_on_url
        ))
    }
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct CrawlArtifact {
    pub site_url: String,
    pub collected_at: String,
    pub settings: Map<String, Value>,
    pub urls: Vec<CrawlFinding>,
    pub mixed_content: Vec<MixedContentFinding>,
    pub target_fingerprint: String,
    pub truncated: bool,
    pub observed_urls: Vec<String>,
    pub observed_pages: Vec<String>,
    pub discovered_urls: Vec<String>,
    pub discovery_complete: bool,
    #[serde(default)]
    pub page_cap_reached: bool,
    #[serde(default)]
    pub time_limit_reached: bool,
    #[serde(default)]
    pub resource_cap_reached: bool,
    #[serde(default)]
    pub config_fingerprint: Option<String>,
    #[serde(default)]
    pub not_crawlable_reason: Option<NotCrawlableReason>,
    #[serde(default)]
    pub nofollow_pages: Vec<String>,
    #[serde(default)]
    pub notes: Vec<PresentationPart>,
    #[serde(default)]
    pub classification_policy_version: Option<i32>,
    #[serde(default)]
    pub start_page_final_url: Option<String>,
    #[serde(default)]
    pub start_page_too_large: bool,
}

impl CrawlArtifact {
    /// Collections and snapshots without a version were labeled before LinkClassificationPolicy v1.
    pub fn under_current_policy(mut self) -> Result<Self, String> {
        if self.classification_policy_version == Some(LinkClassificationPolicy::VERSION) {
            return Ok(self);
        }
        if let Some(version) = self.classification_policy_version {
            return Err(format!(
                "No reclassification from crawl policy version {version}."
            ));
        }
        for finding in &mut self.urls {
            finding.error_message = LinkClassificationPolicy::legacy_label(
                finding.status_code,
                finding.error_message.as_deref(),
                finding.internal,
            );
        }
        self.classification_policy_version = Some(LinkClassificationPolicy::VERSION);
        Ok(self)
    }

    pub fn redact(mut self, secrets: &[String], operator_urls: &[String]) -> Self {
        let mut urls = Vec::with_capacity(1 + operator_urls.len());
        urls.push(self.site_url.clone());
        urls.extend(operator_urls.iter().cloned());

        self.site_url = SecretRedactor::redact(&self.site_url, secrets, &urls);
        if let Some(final_url) = &self.start_page_final_url {
            self.start_page_final_url = Some(SecretRedactor::redact(final_url, secrets, &urls));
        }
        redact_map_strings(&mut self.settings, secrets, &urls);
        for url in &mut self.discovered_urls {
            *url = SecretRedactor::redact(url, secrets, &urls);
        }
        for url in &mut self.observed_urls {
            *url = SecretRedactor::redact(url, secrets, &urls);
        }
        for url in &mut self.observed_pages {
            *url = SecretRedactor::redact(url, secrets, &urls);
        }
        for url in &mut self.nofollow_pages {
            *url = SecretRedactor::redact(url, secrets, &urls);
        }
        for finding in &mut self.urls {
            finding.redact(secrets, &urls);
        }
        for finding in &mut self.mixed_content {
            finding.redact(secrets, &urls);
        }
        self
    }

    pub fn private_storage_value(&self) -> Result<Value, serde_json::Error> {
        serde_json::to_value(self)
    }

    pub fn max_pages(&self) -> Result<usize, String> {
        match self.settings.get("max_pages").and_then(Value::as_u64) {
            Some(v) if v >= 1 => Ok(v as usize),
            _ => Err("Crawl artifact requires a positive page cap.".to_owned()),
        }
    }
}

fn redact_map_strings(map: &mut Map<String, Value>, secrets: &[String], urls: &[String]) {
    for val in map.values_mut() {
        redact_value_strings(val, secrets, urls);
    }
}

fn redact_value_strings(val: &mut Value, secrets: &[String], urls: &[String]) {
    match val {
        Value::String(s) => *s = SecretRedactor::redact(s, secrets, urls),
        Value::Array(items) => {
            for item in items {
                redact_value_strings(item, secrets, urls);
            }
        }
        Value::Object(map) => redact_map_strings(map, secrets, urls),
        _ => {}
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
pub struct CrawlMetrics {
    pub total: usize,
    pub internal: usize,
    pub external: usize,
    pub broken_internal: usize,
    pub broken_external: usize,
    pub mixed_content: usize,
}

impl CrawlMetrics {
    pub const ZERO: Self = Self {
        total: 0,
        internal: 0,
        external: 0,
        broken_internal: 0,
        broken_external: 0,
        mixed_content: 0,
    };

    pub fn to_value(self) -> Value {
        json!({
            "total": self.total,
            "internal": self.internal,
            "external": self.external,
            "broken_internal": self.broken_internal,
            "broken_external": self.broken_external,
            "mixed_content": self.mixed_content,
        })
    }
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct CrawlEvidence {
    pub finding_ids: Vec<String>,
    pub truncated: bool,
    pub unchecked_count: usize,
    pub discovery_complete: bool,
    pub crawl_truncated: bool,
    pub page_cap: usize,
    pub observed_pages: usize,
    pub observed_urls: usize,
    pub discovered_urls: usize,
    pub page_cap_reached: bool,
    pub time_limit_reached: bool,
    pub resource_cap_reached: bool,
    pub comparison_limit_reached: bool,
    pub notes: Vec<PresentationPart>,
    pub not_verifiable_count: usize,
    pub external_not_verifiable_count: usize,
    pub external_not_verifiable_reason: Option<String>,
    pub external_refused_count: usize,
    pub external_refused_reason: Option<String>,
    pub not_verifiable_reasons: BTreeMap<String, usize>,
}

impl CrawlEvidence {
    pub fn to_value(&self) -> Value {
        serde_json::to_value(self).unwrap_or_else(|_| json!({}))
    }
}

pub fn sha256_hex(input: &str) -> String {
    let mut hasher = Sha256::new();
    hasher.update(input.as_bytes());
    hex::encode(hasher.finalize())
}

/// Encodes JSON escaping `/` as `\/` inside string literals to match PHP `json_encode` without `JSON_UNESCAPED_SLASHES`.
pub fn php_json_encode(value: &Value) -> Result<String, serde_json::Error> {
    let raw = serde_json::to_string(value)?;
    let mut out = String::with_capacity(raw.len());
    let mut in_string = false;
    let mut escaped = false;
    for ch in raw.chars() {
        if in_string {
            if escaped {
                out.push(ch);
                escaped = false;
            } else if ch == '\\' {
                out.push(ch);
                escaped = true;
            } else if ch == '"' {
                out.push(ch);
                in_string = false;
            } else if ch == '/' {
                out.push_str("\\/");
            } else {
                out.push(ch);
            }
        } else {
            if ch == '"' {
                in_string = true;
            }
            out.push(ch);
        }
    }
    Ok(out)
}
