use std::collections::{BTreeMap, HashSet};
use std::fmt::Write as _;

use heptapod_core::{FetchFailure, FetchFailureKind, SecretRedactor};
use serde::{Deserialize, Deserializer, Serialize};
use serde_json::{Map, Value, json};
use sha2::{Digest, Sha256};

use crate::automated_block::AutomatedCheckBlockReason;
use crate::sitemap::xml::SitemapXmlProblem;

pub const LEGACY_READING_LIMIT_TYPES: &[&str] = &[
    "sitemap.issue.url_limit",
    "sitemap.issue.recursion_limit",
    "sitemap.issue.size_limit",
];

pub const COVERAGE_LIMIT_TYPES: &[&str] = &[
    "sitemap.issue.time_limit",
    "sitemap.issue.url_limit",
    "sitemap.issue.recursion_limit",
];

pub const MAX_PER_DOCUMENT_ISSUES: usize = 5;
pub const MAX_BOUNDED_ISSUES: usize = 50;
pub const MAX_BOUNDED_DOCUMENTS: usize = 20;
pub const MAX_BOUNDED_NOT_VERIFIABLE: usize = 50;

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct SitemapMetrics {
    #[serde(rename = "totalIssuesCount")]
    pub total_issues_count: usize,
    #[serde(rename = "totalUrlCount")]
    pub total_url_count: usize,
    #[serde(rename = "hasIssues")]
    pub has_issues: bool,
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct SitemapIssue {
    pub url: String,
    pub issue_type: String,
    pub kind: Option<String>,
    /// `None` omits the `"status"` key; `Some(None)` serializes `"status": null`; `Some(Some(n))` serializes `"status": n`.
    pub status: Option<Option<u16>>,
    pub xml_reason: Option<String>,
    pub xml_line: Option<usize>,
    pub xml_element: Option<String>,
}

impl SitemapIssue {
    pub fn simple(url: String, issue_type: impl Into<String>) -> Self {
        Self {
            url,
            issue_type: issue_type.into(),
            kind: None,
            status: None,
            xml_reason: None,
            xml_line: None,
            xml_element: None,
        }
    }

    pub fn from_failure(url: String, failure: &FetchFailure) -> Self {
        let issue_type = match failure.kind {
            FetchFailureKind::PrivateTarget | FetchFailureKind::RedirectBlocked => {
                "sitemap.issue.blocked"
            }
            FetchFailureKind::InvalidRequest => "sitemap.issue.invalid_url",
            _ => "sitemap.issue.unreachable",
        };
        Self {
            url,
            issue_type: issue_type.to_owned(),
            kind: Some(failure.kind.as_str().to_owned()),
            status: Some(failure.status),
            xml_reason: None,
            xml_line: None,
            xml_element: None,
        }
    }

    pub fn from_xml_problem(url: String, problem: &SitemapXmlProblem, secrets: &[String]) -> Self {
        Self {
            url,
            issue_type: "sitemap.issue.invalid".to_owned(),
            kind: None,
            status: None,
            xml_reason: Some(problem.reason.as_str().to_owned()),
            xml_line: Some(problem.line.max(1)),
            xml_element: problem.redacted_element(secrets),
        }
    }

    /// Strips XML diagnostics (`xml_reason`, `xml_line`, `xml_element`) to produce the finding identity.
    pub fn without_diagnostics(&self) -> Self {
        Self {
            url: self.url.clone(),
            issue_type: self.issue_type.clone(),
            kind: self.kind.clone(),
            status: self.status,
            xml_reason: None,
            xml_line: None,
            xml_element: None,
        }
    }

    /// Serializes with keys in exact PHP `ksort()` alphabetical order.
    pub fn to_sorted_value(&self, include_diagnostics: bool) -> Value {
        let mut map = Map::new();
        if let Some(ref kind) = self.kind {
            map.insert("kind".to_owned(), Value::String(kind.clone()));
        }
        if let Some(status_opt) = self.status {
            map.insert(
                "status".to_owned(),
                status_opt.map_or(Value::Null, |s| Value::from(u64::from(s))),
            );
        }
        map.insert("type".to_owned(), Value::String(self.issue_type.clone()));
        map.insert("url".to_owned(), Value::String(self.url.clone()));
        if include_diagnostics {
            if let Some(ref el) = self.xml_element {
                map.insert("xml_element".to_owned(), Value::String(el.clone()));
            }
            if let Some(line) = self.xml_line {
                map.insert("xml_line".to_owned(), Value::from(line as u64));
            }
            if let Some(ref reason) = self.xml_reason {
                map.insert("xml_reason".to_owned(), Value::String(reason.clone()));
            }
        }
        Value::Object(map)
    }

    pub fn identity_json(&self) -> String {
        php_json_encode(&self.to_sorted_value(false))
    }

    pub fn bounded(&self) -> Self {
        let max_bytes = if self.issue_type == "sitemap.issue.url_length" {
            2_124
        } else {
            2_048
        };
        let mut copy = self.clone();
        copy.url = utf8_strcut(&self.url, max_bytes).to_owned();
        copy
    }
}

impl Serialize for SitemapIssue {
    fn serialize<S>(&self, serializer: S) -> Result<S::Ok, S::Error>
    where
        S: serde::Serializer,
    {
        self.to_sorted_value(true).serialize(serializer)
    }
}

impl<'de> Deserialize<'de> for SitemapIssue {
    fn deserialize<D>(deserializer: D) -> Result<Self, D::Error>
    where
        D: Deserializer<'de>,
    {
        let map = Map::<String, Value>::deserialize(deserializer)?;
        let url = map
            .get("url")
            .and_then(Value::as_str)
            .ok_or_else(|| serde::de::Error::missing_field("url"))?
            .to_owned();
        let issue_type = map
            .get("type")
            .and_then(Value::as_str)
            .ok_or_else(|| serde::de::Error::missing_field("type"))?
            .to_owned();
        let kind = map
            .get("kind")
            .and_then(Value::as_str)
            .map(ToOwned::to_owned);
        let status = match map.get("status") {
            None => None,
            Some(Value::Null) => Some(None),
            Some(v) => {
                let code = v
                    .as_u64()
                    .and_then(|n| u16::try_from(n).ok())
                    .ok_or_else(|| serde::de::Error::custom("invalid status code"))?;
                Some(Some(code))
            }
        };
        let xml_reason = map
            .get("xml_reason")
            .and_then(Value::as_str)
            .map(ToOwned::to_owned);
        let xml_line = map
            .get("xml_line")
            .and_then(Value::as_u64)
            .map(|n| n as usize);
        let xml_element = map
            .get("xml_element")
            .and_then(Value::as_str)
            .map(ToOwned::to_owned);

        Ok(Self {
            url,
            issue_type,
            kind,
            status,
            xml_reason,
            xml_line,
            xml_element,
        })
    }
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct SitemapNotVerifiable {
    pub url: String,
    pub reason: AutomatedCheckBlockReason,
    pub status: Option<u16>,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct SitemapIndexEntry {
    pub url: String,
    pub issues: Vec<SitemapIssue>,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct SitemapEntry {
    pub url: String,
    #[serde(rename = "urlCount")]
    pub url_count: usize,
    #[serde(rename = "checkedReachabilityOfAllUrls")]
    pub checked_reachability_of_all_urls: bool,
    #[serde(rename = "issuesCount")]
    pub issues_count: usize,
    pub issues: Vec<SitemapIssue>,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Hash, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum ReadingLimitReason {
    UrlLimit,
    SitemapLimit,
    DepthLimit,
    XmlBytesLimit,
    UrlBytesLimit,
    FileBytesLimit,
}

impl ReadingLimitReason {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::UrlLimit => "url_limit",
            Self::SitemapLimit => "sitemap_limit",
            Self::DepthLimit => "depth_limit",
            Self::XmlBytesLimit => "xml_bytes_limit",
            Self::UrlBytesLimit => "url_bytes_limit",
            Self::FileBytesLimit => "file_bytes_limit",
        }
    }
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct SitemapReadingLimitItem {
    pub reason: ReadingLimitReason,
    pub limit: usize,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct SitemapReadingLimit {
    pub urls_read: usize,
    pub documents_read: usize,
    pub documents_total: usize,
    pub documents_total_is_minimum: bool,
    pub limits: Vec<SitemapReadingLimitItem>,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct SitemapTimeLimit {
    pub phase: String,
    pub done: usize,
    pub total: usize,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct SitemapFindingsCoverage {
    pub discovery_complete: Option<bool>,
    pub crawl_truncated: Option<bool>,
    pub page_cap_reached: Option<bool>,
    pub resource_cap_reached: Option<bool>,
    pub time_limit_reached: Option<bool>,
    pub comparison_limit_reached: Option<bool>,
    pub stored_rows_complete: Option<bool>,
    pub stored_not_verifiable_complete: Option<bool>,
    pub unchecked_rows_available: bool,
    pub legacy: bool,
    pub counters: Value,
    pub limits: Value,
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct SitemapSnapshot {
    pub check_url: String,
    pub total_issues_count: usize,
    pub total_url_count: usize,
    pub has_issues: bool,
    pub issues: Vec<SitemapIssue>,
    pub sitemap_indexes: Vec<SitemapIndexEntry>,
    pub sitemaps: Vec<SitemapEntry>,
    pub notes: Vec<String>,
    pub issue_counts: Option<BTreeMap<String, usize>>,
    pub not_verifiable: Vec<SitemapNotVerifiable>,
    pub reading_limit: Option<SitemapReadingLimit>,
    pub carried_count: usize,
    pub time_limit: Option<SitemapTimeLimit>,
    pub issue_summary: String,
    pub issue_summary_params: BTreeMap<String, Value>,
}

impl SitemapSnapshot {
    #[expect(
        clippy::too_many_arguments,
        reason = "mirrors PHP SitemapSnapshot constructor fields"
    )]
    pub fn new(
        check_url: String,
        total_issues_count: usize,
        total_url_count: usize,
        has_issues: bool,
        issues: Vec<SitemapIssue>,
        sitemap_indexes: Vec<SitemapIndexEntry>,
        sitemaps: Vec<SitemapEntry>,
        notes: Vec<String>,
        issue_counts: Option<BTreeMap<String, usize>>,
        not_verifiable: Vec<SitemapNotVerifiable>,
        reading_limit: Option<SitemapReadingLimit>,
        carried_count: usize,
        time_limit: Option<SitemapTimeLimit>,
    ) -> Self {
        let computed_counts = issue_counts.or_else(|| {
            if total_issues_count == issues.len() {
                Some(SitemapIssueCounts::from_issues(&issues))
            } else {
                None
            }
        });

        let mut snapshot = Self {
            check_url,
            total_issues_count,
            total_url_count,
            has_issues,
            issues,
            sitemap_indexes,
            sitemaps,
            notes,
            issue_counts: computed_counts,
            not_verifiable,
            reading_limit,
            carried_count,
            time_limit,
            issue_summary: String::new(),
            issue_summary_params: BTreeMap::new(),
        };
        let (summary, params) = SitemapIssueSummary::for_snapshot(&snapshot, &[]);
        snapshot.issue_summary = summary;
        snapshot.issue_summary_params = params;
        snapshot
    }

    pub fn bounded(&self) -> Self {
        let indexes = self
            .sitemap_indexes
            .iter()
            .take(MAX_BOUNDED_DOCUMENTS)
            .map(|idx| SitemapIndexEntry {
                url: take_chars(&idx.url, 2_048),
                issues: idx
                    .issues
                    .iter()
                    .take(MAX_PER_DOCUMENT_ISSUES)
                    .map(SitemapIssue::bounded)
                    .collect(),
            })
            .collect();

        let sitemaps = self
            .sitemaps
            .iter()
            .take(MAX_BOUNDED_DOCUMENTS)
            .map(|sm| SitemapEntry {
                url: take_chars(&sm.url, 2_048),
                url_count: sm.url_count,
                checked_reachability_of_all_urls: sm.checked_reachability_of_all_urls,
                issues_count: sm.issues_count,
                issues: sm
                    .issues
                    .iter()
                    .take(MAX_PER_DOCUMENT_ISSUES)
                    .map(SitemapIssue::bounded)
                    .collect(),
            })
            .collect();

        let issues = self
            .issues
            .iter()
            .take(MAX_BOUNDED_ISSUES)
            .map(SitemapIssue::bounded)
            .collect();

        let not_verifiable = self
            .not_verifiable
            .iter()
            .take(MAX_BOUNDED_NOT_VERIFIABLE)
            .map(|nv| SitemapNotVerifiable {
                url: utf8_strcut(&nv.url, 2_048).to_owned(),
                reason: nv.reason,
                status: nv.status,
            })
            .collect();

        Self::new(
            take_chars(&self.check_url, 2_048),
            self.total_issues_count,
            self.total_url_count,
            self.has_issues,
            issues,
            indexes,
            sitemaps,
            self.notes.clone(),
            self.issue_counts.clone(),
            not_verifiable,
            self.reading_limit.clone(),
            self.carried_count,
            self.time_limit.clone(),
        )
    }

    /// JSON stored in `sitemap_snapshots.snapshot` (validated snapshot fields + optional `rotation_next`,
    /// with `not_verifiable` capped to 50 matching `SitemapPersistence::stage`).
    pub fn to_staged_snapshot_value(&self, rotation_next: Option<usize>) -> Value {
        let mut map = Map::new();
        map.insert("checkUrl".to_owned(), Value::String(self.check_url.clone()));
        map.insert(
            "totalIssuesCount".to_owned(),
            Value::from(self.total_issues_count as u64),
        );
        map.insert(
            "totalUrlCount".to_owned(),
            Value::from(self.total_url_count as u64),
        );
        map.insert("hasIssues".to_owned(), Value::Bool(self.has_issues));
        map.insert(
            "issues".to_owned(),
            Value::Array(
                self.issues
                    .iter()
                    .map(|i| i.to_sorted_value(true))
                    .collect(),
            ),
        );
        map.insert(
            "sitemapIndexes".to_owned(),
            serde_json::to_value(&self.sitemap_indexes).unwrap_or(Value::Array(Vec::new())),
        );
        map.insert(
            "sitemaps".to_owned(),
            serde_json::to_value(&self.sitemaps).unwrap_or(Value::Array(Vec::new())),
        );
        map.insert(
            "notes".to_owned(),
            Value::Array(self.notes.iter().cloned().map(Value::String).collect()),
        );
        map.insert(
            "issue_counts".to_owned(),
            match &self.issue_counts {
                Some(counts) => serde_json::to_value(counts).unwrap_or(Value::Object(Map::new())),
                None => Value::Null,
            },
        );
        let capped_nv: Vec<&SitemapNotVerifiable> = self
            .not_verifiable
            .iter()
            .take(MAX_BOUNDED_NOT_VERIFIABLE)
            .collect();
        map.insert(
            "not_verifiable".to_owned(),
            serde_json::to_value(&capped_nv).unwrap_or(Value::Array(Vec::new())),
        );
        map.insert(
            "reading_limit".to_owned(),
            match &self.reading_limit {
                Some(rl) => serde_json::to_value(rl).unwrap_or(Value::Null),
                None => Value::Null,
            },
        );
        map.insert(
            "carried_count".to_owned(),
            Value::from(self.carried_count as u64),
        );
        map.insert(
            "time_limit".to_owned(),
            match &self.time_limit {
                Some(tl) => serde_json::to_value(tl).unwrap_or(Value::Null),
                None => Value::Null,
            },
        );
        if let Some(next) = rotation_next {
            map.insert("rotation_next".to_owned(), Value::from(next as u64));
        }
        Value::Object(map)
    }

    /// JSON stored in `check_runs.evidence` (matching `SitemapSnapshot::toArray()`).
    pub fn to_evidence_value(&self) -> Value {
        json!({
            "check_type": "sitemap",
            "checkUrl": self.check_url,
            "totalIssuesCount": self.total_issues_count,
            "totalUrlCount": self.total_url_count,
            "hasIssues": self.has_issues,
            "issues": self.issues.iter().map(|i| i.to_sorted_value(true)).collect::<Vec<_>>(),
            "sitemapIndexes": self.sitemap_indexes,
            "sitemaps": self.sitemaps,
            "notes": self.notes,
            "issue_counts": self.issue_counts,
            "export_run": Value::Null,
            "not_verifiable": self.not_verifiable,
            "issues_pagination": Value::Null,
            "not_verifiable_pagination": Value::Null,
            "reading_limit": self.reading_limit,
            "carried_count": self.carried_count,
            "time_limit": self.time_limit,
            "issue_summary": self.issue_summary,
            "issue_summary_params": self.issue_summary_params,
        })
    }
}

pub struct SitemapIssueCounts;

impl SitemapIssueCounts {
    pub fn from_issues(issues: &[SitemapIssue]) -> BTreeMap<String, usize> {
        let mut counts = BTreeMap::new();
        for issue in issues {
            let key = if (issue.kind.as_deref() == Some("http_status") || issue.kind.is_none())
                && let Some(Some(status)) = issue.status
            {
                format!("http_{status}")
            } else if let Some(ref kind) = issue.kind {
                kind.clone()
            } else {
                issue
                    .issue_type
                    .strip_prefix("sitemap.issue.")
                    .unwrap_or(&issue.issue_type)
                    .to_owned()
            };
            *counts.entry(key).or_insert(0) += 1;
        }
        counts
    }
}

pub struct SitemapIssueSummary;

impl SitemapIssueSummary {
    pub fn for_snapshot(
        snapshot: &SitemapSnapshot,
        extra_documents: &[String],
    ) -> (String, BTreeMap<String, Value>) {
        let mut documents: HashSet<&str> = HashSet::new();
        for doc in extra_documents {
            documents.insert(doc.as_str());
        }
        documents.insert(snapshot.check_url.as_str());
        for idx in &snapshot.sitemap_indexes {
            documents.insert(idx.url.as_str());
        }
        for sm in &snapshot.sitemaps {
            documents.insert(sm.url.as_str());
        }

        let mut listed_404: HashSet<&str> = HashSet::new();
        for issue in &snapshot.issues {
            if documents.contains(issue.url.as_str()) {
                if issue.kind.as_deref() == Some(FetchFailureKind::Tls.as_str()) {
                    return (
                        "sitemap.summary.unreachable_tls".to_owned(),
                        BTreeMap::new(),
                    );
                }
                let path = php_url_basename(&issue.url);
                if issue.status == Some(Some(404)) {
                    let mut params = BTreeMap::new();
                    params.insert("path".to_owned(), Value::String(path));
                    return ("sitemap.summary.not_found".to_owned(), params);
                }
                if issue.issue_type == "sitemap.issue.invalid" {
                    let mut params = BTreeMap::new();
                    params.insert("path".to_owned(), Value::String(path));
                    if let Some(ref reason) = issue.xml_reason {
                        params.insert("xml_reason".to_owned(), Value::String(reason.clone()));
                    }
                    if let Some(line) = issue.xml_line {
                        params.insert("xml_line".to_owned(), Value::from(line as u64));
                    }
                    if let Some(ref element) = issue.xml_element {
                        params.insert("xml_element".to_owned(), Value::String(element.clone()));
                    }
                    return ("sitemap.summary.invalid_xml".to_owned(), params);
                }
            } else if issue.status == Some(Some(404)) {
                listed_404.insert(issue.url.as_str());
            }
        }

        let count_404 = listed_404.len();
        if count_404 > 0 {
            let mut params = BTreeMap::new();
            params.insert("count".to_owned(), Value::from(count_404 as u64));
            let key = if count_404 == 1 {
                "sitemap.summary.url_404"
            } else {
                "sitemap.summary.urls_404"
            };
            return (key.to_owned(), params);
        }

        if snapshot.issues.is_empty() {
            let key = if snapshot.notes.iter().any(|n| n == "sitemap.not_published") {
                "sitemap.not_published"
            } else {
                "sitemap.succeeded"
            };
            return (key.to_owned(), BTreeMap::new());
        }

        let mut params = BTreeMap::new();
        params.insert(
            "count".to_owned(),
            Value::from(snapshot.total_issues_count as u64),
        );
        let key = if snapshot.total_issues_count == 1 {
            "sitemap.summary.issue"
        } else {
            "sitemap.summary.issues"
        };
        (key.to_owned(), params)
    }
}

/// Deduplicates and sorts issues identically to PHP `SitemapCheck::canonicalIssues`.
pub fn canonical_issues(issues: Vec<SitemapIssue>, diagnostics: bool) -> Vec<SitemapIssue> {
    let mut unique: BTreeMap<String, SitemapIssue> = BTreeMap::new();
    for issue in issues {
        let key = issue.identity_json();
        unique.entry(key).or_insert_with(|| {
            if diagnostics {
                issue
            } else {
                issue.without_diagnostics()
            }
        });
    }
    unique.into_values().collect()
}

pub fn has_userinfo(url: &str) -> bool {
    let Some(scheme_sep) = url.find("://") else {
        return false;
    };
    let after_scheme = &url[scheme_sep + 3..];
    let authority_end = after_scheme
        .find(['/', '?', '#'])
        .unwrap_or(after_scheme.len());
    after_scheme[..authority_end].contains('@')
}

pub fn strip_userinfo_and_fragment(url: &str) -> String {
    let without_frag = url.split_once('#').map_or(url, |(head, _)| head);
    let Some(scheme_sep) = without_frag.find("://") else {
        return without_frag.to_owned();
    };
    let prefix = &without_frag[..scheme_sep + 3];
    let after_scheme = &without_frag[scheme_sep + 3..];
    let authority_end = after_scheme.find(['/', '?']).unwrap_or(after_scheme.len());
    let authority = &after_scheme[..authority_end];
    let rest = &after_scheme[authority_end..];
    if let Some(at_pos) = authority.rfind('@') {
        format!("{prefix}{}{rest}", &authority[at_pos + 1..])
    } else {
        without_frag.to_owned()
    }
}

pub fn public_url(url: &str, secrets: &[String], legacy_check_url: Option<&str>) -> String {
    let mut stripped = strip_userinfo_and_fragment(url);
    if let Some(legacy) = legacy_check_url
        && stripped.eq_ignore_ascii_case(legacy)
        && let Some((head, _)) = stripped.split_once('?')
    {
        stripped = head.to_owned();
    }
    let public = SecretRedactor::redact(&stripped, secrets, &[]);
    if public.len() <= 2_048 {
        public
    } else {
        let cut = utf8_strcut(&public, 2_048);
        let hash = sha256_hex(public.as_bytes());
        format!("{cut}\u{2026}#sha256={hash}")
    }
}

pub fn utf8_strcut(s: &str, max_bytes: usize) -> &str {
    if s.len() <= max_bytes {
        return s;
    }
    let mut end = max_bytes;
    while end > 0 && !s.is_char_boundary(end) {
        end -= 1;
    }
    &s[..end]
}

pub fn take_chars(s: &str, max_chars: usize) -> String {
    s.chars().take(max_chars).collect()
}

pub fn sha256_hex(bytes: &[u8]) -> String {
    hex::encode(Sha256::digest(bytes))
}

fn php_url_basename(url: &str) -> String {
    let before_query = url.split_once('?').map_or(url, |(head, _)| head);
    let trimmed = before_query.trim_end_matches('/');
    let base = match trimmed.rfind('/') {
        Some(pos) => &trimmed[pos + 1..],
        None => trimmed,
    };
    if base.is_empty() {
        "/".to_owned()
    } else {
        base.to_owned()
    }
}

/// Encodes JSON matching PHP `json_encode($value, JSON_THROW_ON_ERROR)` (escaping `/` and non-ASCII).
pub fn php_json_encode(value: &Value) -> String {
    let mut out = String::new();
    write_php_json(value, &mut out);
    out
}

fn write_php_json(value: &Value, out: &mut String) {
    match value {
        Value::Null => out.push_str("null"),
        Value::Bool(b) => out.push_str(if *b { "true" } else { "false" }),
        Value::Number(n) => out.push_str(&n.to_string()),
        Value::String(s) => write_php_json_string(s, out),
        Value::Array(items) => {
            out.push('[');
            for (idx, item) in items.iter().enumerate() {
                if idx > 0 {
                    out.push(',');
                }
                write_php_json(item, out);
            }
            out.push(']');
        }
        Value::Object(map) => {
            out.push('{');
            for (idx, (k, v)) in map.iter().enumerate() {
                if idx > 0 {
                    out.push(',');
                }
                write_php_json_string(k, out);
                out.push(':');
                write_php_json(v, out);
            }
            out.push('}');
        }
    }
}

fn write_php_json_string(s: &str, out: &mut String) {
    out.push('"');
    for ch in s.chars() {
        match ch {
            '"' => out.push_str("\\\""),
            '\\' => out.push_str("\\\\"),
            '/' => out.push_str("\\/"),
            '\u{0008}' => out.push_str("\\b"),
            '\u{000C}' => out.push_str("\\f"),
            '\n' => out.push_str("\\n"),
            '\r' => out.push_str("\\r"),
            '\t' => out.push_str("\\t"),
            c if (c as u32) < 0x20 => {
                let _ = write!(out, "\\u{:04x}", c as u32);
            }
            c if c.is_ascii() => out.push(c),
            c => {
                let mut buf = [0u16; 2];
                for unit in c.encode_utf16(&mut buf) {
                    let _ = write!(out, "\\u{unit:04x}");
                }
            }
        }
    }
    out.push('"');
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn public_url_strips_userinfo_fragment_redacts_secrets_and_hashes_overlong_urls() {
        let secrets = vec!["my-secret-key".to_owned()];
        assert_eq!(
            public_url(
                "https://user:pass@example.test/p?k=my-secret-key#frag",
                &secrets,
                None
            ),
            "https://example.test/p?k=[redacted]"
        );

        let long_url = format!("https://example.test/{}", "a".repeat(2_100));
        let truncated = public_url(&long_url, &[], None);
        assert!(truncated.starts_with("https://example.test/"));
        assert!(truncated.contains("\u{2026}#sha256="));
        assert!(truncated.len() <= 2_124);
    }

    #[test]
    fn canonical_issues_sorts_and_deduplicates_without_xml_diagnostics_in_identity() {
        let mut a =
            SitemapIssue::simple("https://example.test/b".to_owned(), "sitemap.issue.invalid");
        a.xml_reason = Some("html".to_owned());
        a.xml_line = Some(1);
        let mut b =
            SitemapIssue::simple("https://example.test/b".to_owned(), "sitemap.issue.invalid");
        b.xml_reason = Some("missing_loc".to_owned());
        b.xml_line = Some(2);

        let canon = canonical_issues(vec![a, b], true);
        assert_eq!(canon.len(), 1);
        assert_eq!(canon[0].xml_reason.as_deref(), Some("html"));

        let stripped = canonical_issues(canon, false);
        assert_eq!(stripped[0].xml_reason, None);
        assert_eq!(stripped[0].xml_line, None);
    }

    #[test]
    fn php_json_encode_matches_php_slash_and_unicode_escaping() {
        let val = json!({"type": "sitemap.issue.invalid", "url": "http://fixtures.test/a\u{2026}"});
        assert_eq!(
            php_json_encode(&val),
            r#"{"type":"sitemap.issue.invalid","url":"http:\/\/fixtures.test\/a\u2026"}"#
        );
    }

    #[test]
    fn issue_counts_maps_http_status_and_failure_kinds_and_types() {
        let mut f404 = FetchFailure::new(FetchFailureKind::HttpStatus);
        f404.status = Some(404);
        let f_timeout = FetchFailure::new(FetchFailureKind::Timeout);
        let issues = vec![
            SitemapIssue::from_failure("https://example.test/a".to_owned(), &f404),
            SitemapIssue::from_failure("https://example.test/b".to_owned(), &f_timeout),
            SitemapIssue::simple(
                "https://example.test/s.xml".to_owned(),
                "sitemap.issue.invalid",
            ),
        ];
        let counts = SitemapIssueCounts::from_issues(&issues);
        assert_eq!(counts.get("http_404"), Some(&1));
        assert_eq!(counts.get("timeout"), Some(&1));
        assert_eq!(counts.get("invalid"), Some(&1));
    }
}
