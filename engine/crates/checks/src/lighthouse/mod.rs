pub mod persistence;
pub mod renderer;

use std::collections::BTreeMap;
use std::sync::Arc;

use chrono::{DateTime, NaiveDate, NaiveDateTime};
use heptapod_core::{
    AddonEvent, AvailabilityFailure, CheckContext, CheckError, CheckOutcome, Clock, FetchFailure,
    FetchFailureKind, HeaderPair, RunResult, SecretRedactor,
};
use heptapod_db::{AttemptControl, BoxFuture, DbError, PersistenceFinalizer, RunOutcome};
use heptapod_http::GuardedHttpClient;
use serde::{Deserialize, Serialize};
use serde_json::{Map, Number, Value, json};
use sqlx::PgPool;
use thiserror::Error;

use crate::uptime::{AlwaysActiveLiveness, AttemptLiveness, TlsDiagnosticFetcher};

pub use persistence::{
    LighthouseBaseline, LighthousePersistenceFinalizer, LighthouseStore, PgLighthouseStore,
    StagedLighthouseRow,
};
pub use renderer::{
    CLEANUP_RESERVE_SECONDS, CONTROL_REQUEST_TIMEOUT_SECONDS, DEFAULT_PROXY_CONTROL_URL,
    DEFAULT_SERVICE_URL, HttpChromiumRenderer, LighthouseAuditFailure, LighthouseFailureCode,
    LighthouseRenderOptions, LighthouseRenderReport, LighthouseRenderer, LighthouseServiceConfig,
    LighthouseSleeper, MAX_CONTROL_BYTES, MAX_REPORT_BYTES, RenderError,
    TLS_DIAGNOSTICS_MIN_REMAINING_SECONDS, TokioLighthouseSleeper, VALID_STAGES,
    parse_audit_failure, tls_reason_from_native_error,
};

const CATEGORIES: [(&str, &str); 4] = [
    ("performance", "performance"),
    ("accessibility", "accessibility"),
    ("best_practices", "best-practices"),
    ("seo", "seo"),
];

const AUDITS: [(&str, &str); 6] = [
    ("first_contentful_paint_in_ms", "first-contentful-paint"),
    ("speed_index_in_ms", "speed-index"),
    ("largest_contentful_paint_in_ms", "largest-contentful-paint"),
    ("time_to_interactive_in_ms", "interactive"),
    ("total_blocking_time_in_ms", "total-blocking-time"),
    ("cumulative_layout_shift", "cumulative-layout-shift"),
];

const MAX_HEADERS: usize = 20;
const MAX_HEADER_NAME_CHARS: usize = 255;
const MAX_HEADER_VALUE_CHARS: usize = 4096;
const MAX_CONTINENT_CHARS: usize = 100;
const SCORE_DROP_WARNING_THRESHOLD: i64 = 10;

const LIGHTHOUSE_AUDIT_FAILED_CLASS: &str = "Heptapod\\Addons\\Lighthouse\\LighthouseAuditFailed";
const LIGHTHOUSE_SERVICE_UNAVAILABLE_CLASS: &str =
    "Heptapod\\Addons\\Lighthouse\\LighthouseServiceUnavailable";
const LIGHTHOUSE_SCOPE_RELEASE_FAILED_CLASS: &str =
    "Heptapod\\Addons\\Lighthouse\\LighthouseScopeReleaseFailed";
const LIGHTHOUSE_BUSY_CLASS: &str = "Heptapod\\Addons\\Lighthouse\\LighthouseBusyException";
const LIGHTHOUSE_INCOMPLETE_CLASS: &str =
    "Heptapod\\Addons\\Lighthouse\\LighthouseAuditIncompleteException";
const TARGET_AVAILABILITY_CLASS: &str = "Heptapod\\Contracts\\TargetAvailabilityException";
const FETCH_EXCEPTION_CLASS: &str = "Heptapod\\Contracts\\Http\\FetchException";
const UNEXPECTED_VALUE_CLASS: &str = "UnexpectedValueException";
const RUNTIME_EXCEPTION_CLASS: &str = "RuntimeException";

#[derive(Debug, Error)]
pub enum LighthouseError {
    #[error("invalid lighthouse configuration: {0}")]
    InvalidConfig(String),

    #[error("check run cancelled or lease lost")]
    Cancelled,

    #[error("database error: {0}")]
    Db(#[from] DbError),

    #[error("JSON serialization error: {0}")]
    Serialization(#[from] serde_json::Error),
}

pub trait LighthouseProgress: Send + Sync {
    fn report<'a>(
        &'a self,
        done: i32,
        total: i32,
        phase_label: &'a str,
    ) -> BoxFuture<'a, Result<(), DbError>>;
}

impl LighthouseProgress for AttemptControl {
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
pub enum DeviceEmulation {
    Mobile,
    Desktop,
}

impl DeviceEmulation {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::Mobile => "mobile",
            Self::Desktop => "desktop",
        }
    }

    pub const fn is_desktop(self) -> bool {
        matches!(self, Self::Desktop)
    }
}

#[derive(Debug, Clone, PartialEq)]
pub struct LighthouseConfig {
    pub continent: Option<String>,
    pub device_emulation: DeviceEmulation,
    pub cpu_slowdown_modifier: Option<Number>,
    pub notification_settings: BTreeMap<String, Option<i64>>,
    pub http_client_headers: Vec<HeaderPair>,
}

impl Default for LighthouseConfig {
    fn default() -> Self {
        Self {
            continent: None,
            device_emulation: DeviceEmulation::Mobile,
            cpu_slowdown_modifier: None,
            notification_settings: BTreeMap::new(),
            http_client_headers: Vec::new(),
        }
    }
}

impl LighthouseConfig {
    pub fn from_value(value: &Value) -> Result<Self, LighthouseError> {
        let obj = match value {
            Value::Object(map) => Some(map),
            Value::Null => None,
            Value::Array(items) if items.is_empty() => None,
            _ => {
                return Err(LighthouseError::InvalidConfig(
                    "Lighthouse config must be an object.".to_owned(),
                ));
            }
        };

        let Some(obj) = obj else {
            return Ok(Self::default());
        };
        // Keys only a newer release stores are ignored, like Schema::knownValues in PHP: validate on write, tolerate on read.

        let continent = match obj.get("continent") {
            None | Some(Value::Null) => None,
            Some(Value::String(s)) => {
                if s.chars().count() > MAX_CONTINENT_CHARS {
                    return Err(LighthouseError::InvalidConfig(
                        "Lighthouse continent exceeds maximum length.".to_owned(),
                    ));
                }
                Some(s.clone())
            }
            Some(_) => {
                return Err(LighthouseError::InvalidConfig(
                    "Lighthouse continent must be a string.".to_owned(),
                ));
            }
        };

        let device_emulation = match obj.get("device_emulation") {
            None | Some(Value::Null) => DeviceEmulation::Mobile,
            Some(Value::String(s)) => match s.as_str() {
                "mobile" => DeviceEmulation::Mobile,
                "desktop" => DeviceEmulation::Desktop,
                // An option only a newer release offers falls back to the default, like Schema::knownValues in PHP.
                _ => DeviceEmulation::Mobile,
            },
            Some(_) => {
                return Err(LighthouseError::InvalidConfig(
                    "Invalid Lighthouse device_emulation.".to_owned(),
                ));
            }
        };

        let cpu_slowdown_modifier = match obj.get("cpu_slowdown_modifier") {
            None | Some(Value::Null) => None,
            Some(Value::Number(num)) => {
                let Some(f) = num.as_f64() else {
                    return Err(LighthouseError::InvalidConfig(
                        "Invalid Lighthouse cpu_slowdown_modifier.".to_owned(),
                    ));
                };
                if !f.is_finite() || !(1.0..=20.0).contains(&f) {
                    return Err(LighthouseError::InvalidConfig(
                        "Lighthouse cpu_slowdown_modifier must be between 1 and 20.".to_owned(),
                    ));
                }
                Some(num.clone())
            }
            Some(_) => {
                return Err(LighthouseError::InvalidConfig(
                    "Invalid Lighthouse cpu_slowdown_modifier.".to_owned(),
                ));
            }
        };

        let mut notification_settings = BTreeMap::new();
        match obj.get("notification_settings") {
            None | Some(Value::Null) => {}
            Some(Value::Array(items)) if items.is_empty() => {}
            Some(Value::Object(settings)) => {
                for (category, _) in CATEGORIES {
                    if let Some(val) = settings.get(category) {
                        match val {
                            Value::Null => {
                                notification_settings.insert(category.to_owned(), None);
                            }
                            Value::Number(n) => {
                                let Some(score) = n.as_i64() else {
                                    return Err(LighthouseError::InvalidConfig(format!(
                                        "Lighthouse threshold for {category} must be an integer."
                                    )));
                                };
                                if !(0..=100).contains(&score) {
                                    return Err(LighthouseError::InvalidConfig(format!(
                                        "Lighthouse threshold for {category} must be between 0 and 100."
                                    )));
                                }
                                notification_settings.insert(category.to_owned(), Some(score));
                            }
                            _ => {
                                return Err(LighthouseError::InvalidConfig(format!(
                                    "Lighthouse threshold for {category} must be an integer."
                                )));
                            }
                        }
                    }
                }
            }
            Some(_) => {
                return Err(LighthouseError::InvalidConfig(
                    "Lighthouse notification_settings must be an object.".to_owned(),
                ));
            }
        }

        let mut http_client_headers = Vec::new();
        match obj.get("http_client_headers") {
            None | Some(Value::Null) => {}
            Some(Value::Array(items)) => {
                if items.len() > MAX_HEADERS {
                    return Err(LighthouseError::InvalidConfig(
                        "Lighthouse http_client_headers exceeds maximum of 20.".to_owned(),
                    ));
                }
                for item in items {
                    let header_obj = item.as_object().ok_or_else(|| {
                        LighthouseError::InvalidConfig(
                            "Each Lighthouse HTTP header must be an object.".to_owned(),
                        )
                    })?;
                    let name = header_obj
                        .get("name")
                        .and_then(Value::as_str)
                        .ok_or_else(|| {
                            LighthouseError::InvalidConfig(
                                "Lighthouse HTTP header name is required.".to_owned(),
                            )
                        })?;
                    let val = header_obj
                        .get("value")
                        .and_then(Value::as_str)
                        .ok_or_else(|| {
                            LighthouseError::InvalidConfig(
                                "Lighthouse HTTP header value is required.".to_owned(),
                            )
                        })?;
                    if !is_valid_header_name(name) {
                        return Err(LighthouseError::InvalidConfig(
                            "Invalid Lighthouse HTTP header name.".to_owned(),
                        ));
                    }
                    if val.is_empty()
                        || val.chars().count() > MAX_HEADER_VALUE_CHARS
                        || val.contains('\r')
                        || val.contains('\n')
                    {
                        return Err(LighthouseError::InvalidConfig(
                            "Invalid Lighthouse HTTP header value.".to_owned(),
                        ));
                    }
                    http_client_headers.push(HeaderPair {
                        name: name.to_owned(),
                        value: val.to_owned(),
                    });
                }
            }
            Some(_) => {
                return Err(LighthouseError::InvalidConfig(
                    "Lighthouse http_client_headers must be an array.".to_owned(),
                ));
            }
        }

        Ok(Self {
            continent,
            device_emulation,
            cpu_slowdown_modifier,
            notification_settings,
            http_client_headers,
        })
    }

    /// Merges check-specific headers over site `crawler_headers`, matching HTTP case-insensitivity
    /// while preserving PHP's associative-array slot order.
    pub fn merged_headers(&self, crawler_headers: &[HeaderPair]) -> Map<String, Value> {
        let mut entries: Vec<(String, HeaderPair)> = Vec::new();
        for header in crawler_headers
            .iter()
            .chain(self.http_client_headers.iter())
        {
            let lower = header.name.to_ascii_lowercase();
            if let Some(existing) = entries.iter_mut().find(|(k, _)| k == &lower) {
                existing.1 = header.clone();
            } else {
                entries.push((lower, header.clone()));
            }
        }
        let mut map = Map::with_capacity(entries.len());
        for (_, pair) in entries {
            map.insert(pair.name, Value::String(pair.value));
        }
        map
    }

    pub fn effective_cpu_slowdown_value(&self) -> Value {
        match &self.cpu_slowdown_modifier {
            Some(num) => Value::Number(num.clone()),
            None => Value::from(if self.device_emulation.is_desktop() {
                1_i64
            } else {
                4_i64
            }),
        }
    }
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct LighthouseMetrics {
    pub performance_score: i64,
    pub accessibility_score: i64,
    pub best_practices_score: i64,
    pub seo_score: i64,
    pub progressive_web_app_score: Option<i64>,
    #[serde(serialize_with = "serialize_php_float")]
    pub first_contentful_paint_in_ms: Option<f64>,
    #[serde(serialize_with = "serialize_php_float")]
    pub speed_index_in_ms: Option<f64>,
    #[serde(serialize_with = "serialize_php_float")]
    pub largest_contentful_paint_in_ms: Option<f64>,
    #[serde(serialize_with = "serialize_php_float")]
    pub time_to_interactive_in_ms: Option<f64>,
    #[serde(serialize_with = "serialize_php_float")]
    pub total_blocking_time_in_ms: Option<f64>,
    #[serde(serialize_with = "serialize_php_float")]
    pub cumulative_layout_shift: Option<f64>,
}

/// PHP's json_encode writes a whole float without its fraction (13.0 as 13); the stored metrics match it.
fn serialize_php_float<S: serde::Serializer>(
    value: &Option<f64>,
    serializer: S,
) -> Result<S::Ok, S::Error> {
    match *value {
        Some(v) if v.fract() == 0.0 && v.abs() < 1e15 => serializer.serialize_i64(v as i64),
        Some(v) => serializer.serialize_f64(v),
        None => serializer.serialize_none(),
    }
}

impl LighthouseMetrics {
    pub fn category_scores(&self) -> [(&'static str, i64); 4] {
        [
            ("performance", self.performance_score),
            ("accessibility", self.accessibility_score),
            ("best_practices", self.best_practices_score),
            ("seo", self.seo_score),
        ]
    }
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct LighthouseThresholdIssue {
    pub category: String,
    #[serde(rename = "actualScore")]
    pub actual_score: i64,
    #[serde(rename = "notificationThreshold")]
    pub notification_threshold: i64,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct LighthouseScoreDrop {
    pub category: String,
    #[serde(rename = "previousScore")]
    pub previous_score: i64,
    #[serde(rename = "actualScore")]
    pub actual_score: i64,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct LighthouseEvidence {
    pub issues: Vec<LighthouseThresholdIssue>,
    pub score_drops: Vec<LighthouseScoreDrop>,
    pub performed_on_checker_server: String,
    pub device_emulation: Option<String>,
    pub load_timed_out: bool,
}

impl LighthouseEvidence {
    pub fn new(
        issues: Vec<LighthouseThresholdIssue>,
        score_drops: Vec<LighthouseScoreDrop>,
        device_emulation: DeviceEmulation,
        load_timed_out: bool,
    ) -> Self {
        Self {
            issues,
            score_drops,
            performed_on_checker_server: "local".to_owned(),
            device_emulation: Some(device_emulation.as_str().to_owned()),
            load_timed_out,
        }
    }
}

pub fn round_score(score: f64) -> i64 {
    (score * 100.0).round() as i64
}

pub fn validate_and_parse_lhr(
    raw: &Map<String, Value>,
) -> Result<(LighthouseMetrics, bool), String> {
    let serialized = serde_json::to_vec(raw).map_err(|err| err.to_string())?;
    if raw.get("runtimeError").is_some_and(|v| !v.is_null()) || serialized.len() > MAX_REPORT_BYTES
    {
        return Err("Lighthouse did not produce a complete bounded report.".to_owned());
    }

    let version = raw
        .get("lighthouseVersion")
        .and_then(Value::as_str)
        .filter(|s| !s.is_empty());
    let fetch_time = raw
        .get("fetchTime")
        .and_then(Value::as_str)
        .filter(|s| is_valid_lhr_date(s));
    let audits = raw
        .get("audits")
        .and_then(Value::as_object)
        .filter(|m| !m.is_empty());
    let categories = raw
        .get("categories")
        .and_then(Value::as_object)
        .filter(|m| !m.is_empty());

    let (Some(_), Some(_), Some(audits), Some(categories)) =
        (version, fetch_time, audits, categories)
    else {
        return Err("Lighthouse report has invalid scores or audit metrics.".to_owned());
    };

    let mut category_scores = [0_i64; 4];
    for (idx, (_, lhr_id)) in CATEGORIES.iter().enumerate() {
        let score = categories
            .get(*lhr_id)
            .and_then(Value::as_object)
            .and_then(|c| c.get("score"))
            .and_then(strict_unit_score)
            .ok_or_else(|| "Lighthouse report has invalid scores or audit metrics.".to_owned())?;
        category_scores[idx] = round_score(score);
    }

    let progressive_web_app_score = match categories
        .get("pwa")
        .and_then(Value::as_object)
        .and_then(|c| c.get("score"))
    {
        None | Some(Value::Null) => None,
        Some(val) => {
            let score = strict_unit_score(val).ok_or_else(|| {
                "Lighthouse report has invalid scores or audit metrics.".to_owned()
            })?;
            Some(round_score(score))
        }
    };

    let mut audit_values = [None; 6];
    for (idx, (_, lhr_id)) in AUDITS.iter().enumerate() {
        if let Some(val) = audits
            .get(*lhr_id)
            .and_then(Value::as_object)
            .and_then(|a| a.get("numericValue"))
        {
            match val {
                Value::Null => {}
                other => {
                    let num = strict_nonnegative_number(other).ok_or_else(|| {
                        "Lighthouse report has invalid scores or audit metrics.".to_owned()
                    })?;
                    audit_values[idx] = Some(num);
                }
            }
        }
    }

    let load_timed_out = raw
        .get("load_timed_out")
        .and_then(Value::as_bool)
        .unwrap_or(false);

    let metrics = LighthouseMetrics {
        performance_score: category_scores[0],
        accessibility_score: category_scores[1],
        best_practices_score: category_scores[2],
        seo_score: category_scores[3],
        progressive_web_app_score,
        first_contentful_paint_in_ms: audit_values[0],
        speed_index_in_ms: audit_values[1],
        largest_contentful_paint_in_ms: audit_values[2],
        time_to_interactive_in_ms: audit_values[3],
        total_blocking_time_in_ms: audit_values[4],
        cumulative_layout_shift: audit_values[5],
    };

    Ok((metrics, load_timed_out))
}

#[derive(Debug, Default, Clone, Copy)]
pub struct LighthouseCheck;

impl LighthouseCheck {
    pub const fn new() -> Self {
        Self
    }

    pub async fn execute_with<R, S>(
        &self,
        renderer: &R,
        store: &S,
        context: &CheckContext,
        liveness: &dyn AttemptLiveness,
        progress: Option<&dyn LighthouseProgress>,
        clock: &dyn Clock,
    ) -> Result<CheckOutcome, LighthouseError>
    where
        R: LighthouseRenderer + ?Sized,
        S: LighthouseStore + ?Sized,
    {
        let config = LighthouseConfig::from_value(&context.config)?;
        let render_options = LighthouseRenderOptions {
            desktop: config.device_emulation.is_desktop(),
            cpu_slowdown_multiplier: config.effective_cpu_slowdown_value(),
            extra_headers: config.merged_headers(&context.crawler_headers),
        };

        let mut redaction_secrets: Vec<String> = context
            .crawler_headers
            .iter()
            .chain(config.http_client_headers.iter())
            .map(|h| h.value.clone())
            .collect();
        redaction_secrets.extend(context.secrets.iter().cloned());

        report_progress(progress, 0, 3, "lighthouse").await?;

        let report = match renderer
            .render(&context.url, context, &render_options, liveness, clock)
            .await
        {
            Ok(report) => report,
            Err(RenderError::Cancelled) | Err(RenderError::Db(DbError::Cancelled)) => {
                return Err(LighthouseError::Cancelled);
            }
            Err(RenderError::Db(err)) => return Err(LighthouseError::Db(err)),
            Err(RenderError::InvalidConfig(msg)) => {
                return Err(LighthouseError::InvalidConfig(msg));
            }
            Err(err) => {
                return Ok(map_render_error_to_outcome(
                    err,
                    &redaction_secrets,
                    &context.url,
                ));
            }
        };

        report_progress(progress, 1, 3, "lighthouse").await?;
        assert_active(liveness).await?;

        let (metrics, load_timed_out) = match validate_and_parse_lhr(&report.raw) {
            Ok(parsed) => parsed,
            Err(message) => {
                let mut outcome = CheckOutcome::new(
                    RunResult::Errored,
                    "checks.engine.errored",
                    BTreeMap::new(),
                    None,
                );
                outcome.error = Some(CheckError::new(UNEXPECTED_VALUE_CLASS, message));
                return Ok(outcome);
            }
        };

        report_progress(progress, 2, 3, "lighthouse").await?;

        let baseline = store.baseline(context.check_id).await?;
        let mut issues = Vec::new();
        let mut score_drops = Vec::new();
        let mut events = Vec::new();

        for (category, score) in metrics.category_scores() {
            let threshold = config
                .notification_settings
                .get(category)
                .copied()
                .flatten();
            let below = threshold.is_some_and(|t| score < t);
            if let Some(t) = threshold
                && below
            {
                issues.push(LighthouseThresholdIssue {
                    category: category.to_owned(),
                    actual_score: score,
                    notification_threshold: t,
                });
            }

            let Some(ref base) = baseline else {
                continue;
            };
            let Some(&previous) = base.scores.get(category) else {
                continue;
            };

            if previous - score >= SCORE_DROP_WARNING_THRESHOLD {
                score_drops.push(LighthouseScoreDrop {
                    category: category.to_owned(),
                    previous_score: previous,
                    actual_score: score,
                });
            }

            // Compare both observations under the current threshold; settings edits alone are not a crossing.
            if let Some(t) = threshold
                && (previous < t) != below
            {
                let direction = if below { "below" } else { "above" };
                events.push(AddonEvent {
                    event_type: "lighthouse.score_threshold_crossed".to_owned(),
                    dedupe_key: format!(
                        "lighthouse:{}:{}:{}:{}:{}",
                        context.check_id, base.run_id, category, t, direction
                    ),
                    payload_version: 1,
                    payload: json!({
                        "category": category,
                        "direction": direction,
                        "previousScore": previous,
                        "actualScore": score,
                        "notificationThreshold": t,
                    }),
                    subject: None,
                    presentation_params: None,
                });
            }
        }

        let effective_load_timed_out = load_timed_out || report.load_timed_out;
        let evidence = LighthouseEvidence::new(
            issues,
            score_drops,
            config.device_emulation,
            effective_load_timed_out,
        );

        let metrics_value = serde_json::to_value(&metrics)?;
        let evidence_value = serde_json::to_value(&evidence)?;

        store
            .stage(
                context,
                StagedLighthouseRow {
                    metrics: metrics_value.clone(),
                    evidence: evidence_value.clone(),
                },
                clock.now(),
            )
            .await?;

        let threshold_warning = !evidence.issues.is_empty() || !evidence.score_drops.is_empty();
        let warning = threshold_warning || effective_load_timed_out;
        let summary = if threshold_warning {
            "lighthouse.warning"
        } else if effective_load_timed_out {
            "lighthouse.load_timed_out"
        } else {
            "lighthouse.succeeded"
        };

        let mut outcome = CheckOutcome::new(
            if warning {
                RunResult::Warning
            } else {
                RunResult::Succeeded
            },
            summary,
            BTreeMap::new(),
            Some(metrics_value),
        );
        outcome.evidence = Some(evidence_value);
        outcome.events = events;
        Ok(outcome)
    }
}

pub async fn execute_lighthouse(
    http: Arc<GuardedHttpClient>,
    tls: Option<Arc<dyn TlsDiagnosticFetcher>>,
    pool: PgPool,
    context: &CheckContext,
    control: Option<&AttemptControl>,
    clock: &dyn Clock,
) -> Result<(RunOutcome, Box<dyn PersistenceFinalizer>), LighthouseError> {
    let service_config = LighthouseServiceConfig::from_env().map_err(|err| match err {
        RenderError::InvalidConfig(msg) => LighthouseError::InvalidConfig(msg),
        other => LighthouseError::InvalidConfig(other.to_string()),
    })?;
    let renderer = HttpChromiumRenderer::production(http, tls, service_config);
    let store = PgLighthouseStore::new(pool);
    let fallback_liveness = AlwaysActiveLiveness;
    let liveness: &dyn AttemptLiveness = match control {
        Some(c) => c,
        None => &fallback_liveness,
    };
    let progress = control.map(|c| c as &dyn LighthouseProgress);

    let outcome = LighthouseCheck::new()
        .execute_with(&renderer, &store, context, liveness, progress, clock)
        .await?;
    Ok((
        RunOutcome::Completed(Box::new(outcome)),
        Box::new(LighthousePersistenceFinalizer),
    ))
}

fn map_render_error_to_outcome(
    err: RenderError,
    redaction_secrets: &[String],
    url: &str,
) -> CheckOutcome {
    let urls = [url.to_owned()];
    match err {
        RenderError::AuditFailed(failure) => {
            let mut params = BTreeMap::new();
            if let Some(seconds) = failure.budget_seconds {
                params.insert("seconds".to_owned(), Value::from(seconds));
            }
            if let Some(ref stage) = failure.stage {
                params.insert("stage".to_owned(), Value::String(stage.clone()));
            }
            for (stage, seconds) in &failure.stage_seconds {
                params.insert(format!("stage_seconds_{stage}"), Value::from(*seconds));
            }
            if let Some(ref diagnostic) = failure.diagnostic {
                let redacted = SecretRedactor::redact(diagnostic, redaction_secrets, &urls);
                params.insert("message".to_owned(), Value::String(redacted));
            }
            if let Some(ref event) = failure.last_unrecognised_event {
                let redacted = SecretRedactor::redact(event, redaction_secrets, &urls);
                params.insert(
                    "last_unrecognised_event".to_owned(),
                    Value::String(redacted),
                );
            }
            let mut outcome =
                CheckOutcome::new(RunResult::Errored, failure.code.summary_key(), params, None);
            outcome.error = Some(CheckError::new(
                LIGHTHOUSE_AUDIT_FAILED_CLASS,
                "Lighthouse audit did not complete.",
            ));
            // An audit over its budget hit our limit, not a site failure: a Check error without an incident or alert.
            outcome.monitor_outage = failure.code == LighthouseFailureCode::AuditBudgetExceeded;
            outcome
        }
        RenderError::ServiceUnavailable => {
            let mut outcome = CheckOutcome::new(
                RunResult::Errored,
                "lighthouse.cause.service_unavailable",
                BTreeMap::new(),
                None,
            );
            outcome.error = Some(CheckError::new(
                LIGHTHOUSE_SERVICE_UNAVAILABLE_CLASS,
                "Lighthouse service could not be reached.",
            ));
            outcome
        }
        RenderError::ScopeReleaseFailed => {
            let mut outcome = CheckOutcome::new(
                RunResult::Errored,
                "lighthouse.cause.scope_release_failed",
                BTreeMap::new(),
                None,
            );
            outcome.error = Some(CheckError::new(
                LIGHTHOUSE_SCOPE_RELEASE_FAILED_CLASS,
                "Lighthouse proxy scope could not be released.",
            ));
            outcome
        }
        RenderError::Busy => {
            let mut outcome =
                CheckOutcome::new(RunResult::Errored, "lighthouse.busy", BTreeMap::new(), None);
            outcome.error = Some(CheckError::new(
                LIGHTHOUSE_BUSY_CLASS,
                "Lighthouse was busy; the audit did not run",
            ));
            outcome
        }
        RenderError::AuditIncomplete => {
            let mut outcome = CheckOutcome::new(
                RunResult::Errored,
                "causes.engine.lighthouse_incomplete",
                BTreeMap::new(),
                None,
            );
            outcome.error = Some(CheckError::new(
                LIGHTHOUSE_INCOMPLETE_CLASS,
                "Lighthouse audit did not complete.",
            ));
            outcome
        }
        RenderError::TargetAvailability {
            failure,
            tls_summary,
        } => {
            let (summary_key, summary_params) = if failure.kind == FetchFailureKind::HttpStatus {
                let mut params = BTreeMap::new();
                if let Some(status) = failure.status {
                    params.insert("status".to_owned(), Value::from(status));
                }
                ("causes.http".to_owned(), params)
            } else if failure.kind == FetchFailureKind::Tls {
                tls_summary.unwrap_or_else(|| ("causes.tls.handshake".to_owned(), BTreeMap::new()))
            } else {
                outbound_failure_summary(&failure)
            };

            let mut outcome =
                CheckOutcome::new(RunResult::Errored, summary_key, summary_params, None);
            outcome.availability_failure = AvailabilityFailure::from_status(failure.status)
                .or_else(|| AvailabilityFailure::from_failure_kind(failure.kind));
            outcome.error = Some(CheckError::new(TARGET_AVAILABILITY_CLASS, failure.detail()));
            outcome
        }
        RenderError::Fetch(failure) => {
            let (summary_key, summary_params) = if failure.is_policy_refusal() {
                failure.policy_summary()
            } else {
                outbound_failure_summary(&failure)
            };
            let mut outcome =
                CheckOutcome::new(RunResult::Errored, summary_key, summary_params, None);
            outcome.error = Some(CheckError::new(FETCH_EXCEPTION_CLASS, failure.detail()));
            outcome
        }
        RenderError::InvalidServiceResponse(message) => {
            let redacted =
                truncate_error(&SecretRedactor::redact(&message, redaction_secrets, &urls));
            let mut outcome = CheckOutcome::new(
                RunResult::Errored,
                "checks.engine.errored",
                BTreeMap::new(),
                None,
            );
            outcome.error = Some(CheckError::new(UNEXPECTED_VALUE_CLASS, redacted));
            outcome
        }
        RenderError::HttpConfig(err) => {
            let redacted = truncate_error(&SecretRedactor::redact(
                &err.to_string(),
                redaction_secrets,
                &urls,
            ));
            let mut outcome = CheckOutcome::new(
                RunResult::Errored,
                "checks.engine.errored",
                BTreeMap::new(),
                None,
            );
            outcome.error = Some(CheckError::new(RUNTIME_EXCEPTION_CLASS, redacted));
            outcome
        }
        RenderError::Cancelled | RenderError::Db(_) | RenderError::InvalidConfig(_) => {
            let mut outcome = CheckOutcome::new(
                RunResult::Errored,
                "checks.engine.errored",
                BTreeMap::new(),
                None,
            );
            outcome.error = Some(CheckError::new(
                RUNTIME_EXCEPTION_CLASS,
                "Check execution did not complete.",
            ));
            outcome
        }
    }
}

fn outbound_failure_summary(failure: &FetchFailure) -> (String, BTreeMap<String, Value>) {
    if failure.kind == FetchFailureKind::HttpStatus
        && let Some(status) = failure.status
    {
        let mut params = BTreeMap::new();
        params.insert("status".to_owned(), Value::from(status));
        return ("causes.outbound.http_status_with_status".to_owned(), params);
    }
    (
        format!("causes.outbound.{}", failure.kind.as_str()),
        BTreeMap::new(),
    )
}

fn strict_unit_score(value: &Value) -> Option<f64> {
    let n = value.as_f64()?;
    if n.is_finite() && (0.0..=1.0).contains(&n) {
        Some(n)
    } else {
        None
    }
}

fn strict_nonnegative_number(value: &Value) -> Option<f64> {
    let n = value.as_f64()?;
    if n.is_finite() && n >= 0.0 {
        Some(n)
    } else {
        None
    }
}

fn is_valid_lhr_date(value: &str) -> bool {
    let trimmed = value.trim();
    if trimmed.is_empty() {
        return false;
    }
    DateTime::parse_from_rfc3339(trimmed).is_ok()
        || DateTime::parse_from_rfc2822(trimmed).is_ok()
        || NaiveDateTime::parse_from_str(trimmed, "%Y-%m-%dT%H:%M:%S%.f").is_ok()
        || NaiveDateTime::parse_from_str(trimmed, "%Y-%m-%dT%H:%M:%S").is_ok()
        || NaiveDateTime::parse_from_str(trimmed, "%Y-%m-%dT%H:%M").is_ok()
        || NaiveDateTime::parse_from_str(trimmed, "%Y-%m-%d %H:%M:%S%.f").is_ok()
        || NaiveDateTime::parse_from_str(trimmed, "%Y-%m-%d %H:%M:%S").is_ok()
        || NaiveDateTime::parse_from_str(trimmed, "%Y-%m-%d %H:%M").is_ok()
        || NaiveDate::parse_from_str(trimmed, "%Y-%m-%d").is_ok()
}

fn is_valid_header_name(name: &str) -> bool {
    if name.is_empty() || name.chars().count() > MAX_HEADER_NAME_CHARS {
        return false;
    }
    name.bytes().all(|b| {
        b.is_ascii_alphanumeric()
            || matches!(
                b,
                b'!' | b'#'
                    | b'$'
                    | b'%'
                    | b'&'
                    | b'\''
                    | b'*'
                    | b'+'
                    | b'.'
                    | b'^'
                    | b'_'
                    | b'`'
                    | b'|'
                    | b'~'
                    | b'-'
            )
    })
}

fn truncate_error(msg: &str) -> String {
    if msg.is_empty() {
        return "Check execution did not complete.".to_owned();
    }
    msg.chars().take(2048).collect()
}

async fn assert_active(liveness: &dyn AttemptLiveness) -> Result<(), LighthouseError> {
    match liveness.assert_active().await {
        Ok(()) => Ok(()),
        Err(DbError::Cancelled) => Err(LighthouseError::Cancelled),
        Err(err) => Err(LighthouseError::Db(err)),
    }
}

async fn report_progress(
    progress: Option<&dyn LighthouseProgress>,
    done: i32,
    total: i32,
    label: &str,
) -> Result<(), LighthouseError> {
    if let Some(p) = progress {
        match p.report(done, total, label).await {
            Ok(()) => {}
            Err(DbError::Cancelled) => return Err(LighthouseError::Cancelled),
            Err(err) => return Err(LighthouseError::Db(err)),
        }
    }
    Ok(())
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::uptime::HttpFetcher;
    use chrono::{Duration, TimeZone, Utc};
    use heptapod_core::{CheckKey, FrozenClock, PolicyRefusals, TlsFailureReason};
    use heptapod_http::{
        CertificateFetchResult, FetchRequest, FetchResult, ParsedCertificate, TlsFetchError,
    };
    use std::sync::Mutex;
    use uuid::Uuid;

    const MOBILE_FIXTURE: &str =
        include_str!("../../../../../addons/lighthouse/tests/Fixtures/mobile.json");
    const DESKTOP_FIXTURE: &str =
        include_str!("../../../../../addons/lighthouse/tests/Fixtures/desktop.json");

    fn test_clock() -> Arc<FrozenClock> {
        Arc::new(FrozenClock::new(
            Utc.with_ymd_and_hms(2026, 10, 5, 12, 0, 0).unwrap(),
        ))
    }

    fn test_context(clock: &dyn Clock, config: Value) -> CheckContext {
        let now = clock.now();
        CheckContext {
            site_id: 1,
            check_id: 42,
            check_type: CheckKey::Lighthouse,
            run_id: 1001,
            claim_token: Uuid::new_v4(),
            url: "https://example.com/".to_owned(),
            started_at: now,
            deadline: now + Duration::seconds(170),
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

    fn test_service_config() -> LighthouseServiceConfig {
        LighthouseServiceConfig {
            service_url: "http://lighthouse.test:3000".to_owned(),
            proxy_control_url: "http://proxy-control.test:3129".to_owned(),
            audit_seconds: LighthouseServiceConfig::audit_seconds_from_embedded().unwrap(),
        }
    }

    fn ok_result(status: u16, body: Vec<u8>) -> FetchResult {
        FetchResult {
            status: Some(status),
            body,
            headers: Vec::new(),
            failure: None,
            transfers: Vec::new(),
            effective_url: None,
            certificate: None,
            certificate_unavailable_reason: None,
        }
    }

    type FetchHandler = Box<dyn Fn(&FetchRequest, &CheckContext) -> FetchResult + Send + Sync>;

    struct FnHttpFetcher {
        handler: FetchHandler,
        recorded: Mutex<Vec<FetchRequest>>,
    }

    impl FnHttpFetcher {
        fn new(
            handler: impl Fn(&FetchRequest, &CheckContext) -> FetchResult + Send + Sync + 'static,
        ) -> Self {
            Self {
                handler: Box::new(handler),
                recorded: Mutex::new(Vec::new()),
            }
        }

        fn requests(&self) -> Vec<FetchRequest> {
            self.recorded.lock().unwrap().clone()
        }
    }

    impl HttpFetcher for FnHttpFetcher {
        fn fetch<'a>(
            &'a self,
            request: &'a FetchRequest,
            context: &'a CheckContext,
        ) -> BoxFuture<'a, Result<FetchResult, heptapod_http::HttpConfigError>> {
            self.recorded.lock().unwrap().push(request.clone());
            let result = (self.handler)(request, context);
            Box::pin(async move { Ok(result) })
        }
    }

    struct AdvancingSleeper {
        clock: Arc<FrozenClock>,
        sleeps: Mutex<Vec<u64>>,
    }

    impl AdvancingSleeper {
        fn new(clock: Arc<FrozenClock>) -> Self {
            Self {
                clock,
                sleeps: Mutex::new(Vec::new()),
            }
        }

        fn count(&self) -> usize {
            self.sleeps.lock().unwrap().len()
        }
    }

    impl LighthouseSleeper for AdvancingSleeper {
        fn sleep_micros<'a>(&'a self, micros: u64) -> BoxFuture<'a, ()> {
            self.sleeps.lock().unwrap().push(micros);
            self.clock.advance(Duration::microseconds(micros as i64));
            Box::pin(async {})
        }
    }

    #[derive(Default)]
    struct MemoryLighthouseStore {
        baseline: Mutex<Option<LighthouseBaseline>>,
        staged: Mutex<Vec<StagedLighthouseRow>>,
    }

    impl MemoryLighthouseStore {
        fn with_baseline(baseline: LighthouseBaseline) -> Self {
            Self {
                baseline: Mutex::new(Some(baseline)),
                staged: Mutex::new(Vec::new()),
            }
        }

        fn staged_count(&self) -> usize {
            self.staged.lock().unwrap().len()
        }
    }

    impl LighthouseStore for MemoryLighthouseStore {
        fn baseline<'a>(
            &'a self,
            _check_id: i64,
        ) -> BoxFuture<'a, Result<Option<LighthouseBaseline>, DbError>> {
            let b = self.baseline.lock().unwrap().clone();
            Box::pin(async move { Ok(b) })
        }

        fn stage<'a>(
            &'a self,
            _context: &'a CheckContext,
            row: StagedLighthouseRow,
            _created_at: chrono::DateTime<Utc>,
        ) -> BoxFuture<'a, Result<(), DbError>> {
            self.staged.lock().unwrap().push(row);
            Box::pin(async { Ok(()) })
        }
    }

    #[derive(Default)]
    struct RecordingProgress {
        calls: Mutex<Vec<(i32, i32, String)>>,
    }

    impl LighthouseProgress for RecordingProgress {
        fn report<'a>(
            &'a self,
            done: i32,
            total: i32,
            phase_label: &'a str,
        ) -> BoxFuture<'a, Result<(), DbError>> {
            self.calls
                .lock()
                .unwrap()
                .push((done, total, phase_label.to_owned()));
            Box::pin(async { Ok(()) })
        }
    }

    struct FakeTlsFetcher {
        result: Result<CertificateFetchResult, TlsFetchError>,
        calls: Mutex<Vec<(String, u16, Option<String>)>>,
    }

    impl TlsDiagnosticFetcher for FakeTlsFetcher {
        fn fetch_certificate<'a>(
            &'a self,
            hostname: &'a str,
            port: u16,
            site_host: Option<&'a str>,
        ) -> BoxFuture<'a, Result<CertificateFetchResult, TlsFetchError>> {
            self.calls.lock().unwrap().push((
                hostname.to_owned(),
                port,
                site_host.map(ToOwned::to_owned),
            ));
            let res = self.result.clone();
            Box::pin(async move { res })
        }
    }

    struct CancelAfterCallsLiveness {
        remaining_ok: Mutex<usize>,
    }

    impl AttemptLiveness for CancelAfterCallsLiveness {
        fn assert_active<'a>(&'a self) -> BoxFuture<'a, Result<(), DbError>> {
            let mut guard = self.remaining_ok.lock().unwrap();
            if *guard == 0 {
                return Box::pin(async { Err(DbError::Cancelled) });
            }
            *guard -= 1;
            Box::pin(async { Ok(()) })
        }
    }

    fn standard_lighthouse_http(audit_body: String) -> Arc<FnHttpFetcher> {
        let token = "a".repeat(64);
        Arc::new(FnHttpFetcher::new(move |req, _| {
            if req.method == "POST" && req.url == "http://proxy-control.test:3129/scopes" {
                return ok_result(200, json!({ "token": token }).to_string().into_bytes());
            }
            if req.method == "DELETE"
                && req.url == format!("http://proxy-control.test:3129/scopes/{token}")
            {
                return ok_result(204, Vec::new());
            }
            if req.method == "GET"
                && req.url.starts_with(&format!(
                    "http://proxy-control.test:3129/scopes/{token}?host="
                ))
            {
                return ok_result(200, br#"{"blockedTarget":false}"#.to_vec());
            }
            if req.method == "POST" && req.url == "http://lighthouse.test:3000/lighthouse" {
                return ok_result(200, audit_body.as_bytes().to_vec());
            }
            panic!("unexpected request: {} {}", req.method, req.url);
        }))
    }

    #[test]
    fn embedded_audit_budget_matches_shared_json() {
        assert_eq!(
            LighthouseServiceConfig::audit_seconds_from_embedded().unwrap(),
            155
        );
    }

    #[test]
    fn config_validates_defaults_and_rejects_invalid_values() {
        let default = LighthouseConfig::from_value(&json!({})).unwrap();
        assert_eq!(default.device_emulation, DeviceEmulation::Mobile);
        assert_eq!(default.effective_cpu_slowdown_value(), json!(4));

        let desktop =
            LighthouseConfig::from_value(&json!({ "device_emulation": "desktop" })).unwrap();
        assert_eq!(desktop.effective_cpu_slowdown_value(), json!(1));

        let custom = LighthouseConfig::from_value(&json!({
            "continent": "Europe",
            "device_emulation": "desktop",
            "cpu_slowdown_modifier": 2.5,
            "notification_settings": { "performance": null, "seo": 80, "future": { "enabled": true } },
            "http_client_headers": [
                { "name": "X-Key", "value": "first-secret" },
                { "name": "x-key", "value": "final-secret" }
            ]
        }))
        .unwrap();
        let merged = custom.merged_headers(&[
            HeaderPair {
                name: "X-Key".to_owned(),
                value: "site-secret".to_owned(),
            },
            HeaderPair {
                name: "X-Site".to_owned(),
                value: "site-only-secret".to_owned(),
            },
        ]);
        assert_eq!(
            Value::Object(merged),
            json!({ "x-key": "final-secret", "X-Site": "site-only-secret" })
        );

        for invalid in [
            json!({ "cpu_slowdown_modifier": 0 }),
            json!({ "cpu_slowdown_modifier": 21 }),
            json!({ "notification_settings": { "performance": 101 } }),
            json!({ "notification_settings": { "seo": "90" } }),
            json!({ "http_client_headers": [{ "name": "X-Bad", "value": "bad\r\nheader" }] }),
        ] {
            assert!(
                LighthouseConfig::from_value(&invalid).is_err(),
                "expected invalid config to fail: {invalid}"
            );
        }
        // An option only a newer release offers falls back to the default, as Schema::knownValues drops it in PHP.
        assert_eq!(
            LighthouseConfig::from_value(&json!({ "device_emulation": "tablet" })).unwrap(),
            default
        );
        // A key only a newer release stores is ignored, as Schema::knownValues drops it in PHP.
        assert_eq!(
            LighthouseConfig::from_value(
                &json!({ "newer_release_key": true, "device_emulation": "desktop" })
            )
            .unwrap(),
            desktop
        );
    }

    #[test]
    fn rounds_scores_without_float_truncation() {
        assert_eq!(round_score(0.29), 29);
        assert_eq!(round_score(0.955), 96);
        assert_eq!(round_score(0.0), 0);
        assert_eq!(round_score(1.0), 100);
    }

    #[tokio::test]
    async fn executes_mobile_and_desktop_fixtures_with_progress_and_exact_metrics() {
        // The metrics exactly as PHP stores them for the same fixture: json_encode writes a whole float as an integer.
        for (device, fixture, expected_tti, stored_metrics) in [
            (
                "mobile",
                MOBILE_FIXTURE,
                787.2195000000002_f64,
                json!({
                    "performance_score": 100, "accessibility_score": 96, "best_practices_score": 100,
                    "seo_score": 80, "progressive_web_app_score": null,
                    "first_contentful_paint_in_ms": 787.2195, "speed_index_in_ms": 787.2195,
                    "largest_contentful_paint_in_ms": 787.2195, "time_to_interactive_in_ms": 787.2195000000002,
                    "total_blocking_time_in_ms": 0, "cumulative_layout_shift": 0.005102622397998007,
                }),
            ),
            (
                "desktop",
                DESKTOP_FIXTURE,
                300.0_f64,
                json!({
                    "performance_score": 100, "accessibility_score": 96, "best_practices_score": 100,
                    "seo_score": 80, "progressive_web_app_score": null,
                    "first_contentful_paint_in_ms": 300, "speed_index_in_ms": 300,
                    "largest_contentful_paint_in_ms": 300, "time_to_interactive_in_ms": 300,
                    "total_blocking_time_in_ms": 0, "cumulative_layout_shift": 0.001251874616933719,
                }),
            ),
        ] {
            let clock = test_clock();
            let http = standard_lighthouse_http(fixture.to_owned());
            let renderer = HttpChromiumRenderer::with_components(
                http.clone(),
                None,
                Arc::new(AdvancingSleeper::new(clock.clone())),
                test_service_config(),
            );
            let store = MemoryLighthouseStore::default();
            let progress = RecordingProgress::default();
            let ctx = test_context(clock.as_ref(), json!({ "device_emulation": device }));

            let outcome = LighthouseCheck::new()
                .execute_with(
                    &renderer,
                    &store,
                    &ctx,
                    &AlwaysActiveLiveness,
                    Some(&progress),
                    clock.as_ref(),
                )
                .await
                .unwrap();

            assert_eq!(outcome.result, RunResult::Succeeded);
            assert_eq!(outcome.summary, "lighthouse.succeeded");
            assert_eq!(outcome.metrics.as_ref(), Some(&stored_metrics), "{device}");
            let metrics: LighthouseMetrics =
                serde_json::from_value(outcome.metrics.unwrap()).unwrap();
            assert_eq!(metrics.performance_score, 100);
            assert_eq!(metrics.accessibility_score, 96);
            assert_eq!(metrics.best_practices_score, 100);
            assert_eq!(metrics.seo_score, 80);
            assert_eq!(metrics.progressive_web_app_score, None);
            assert_eq!(metrics.time_to_interactive_in_ms, Some(expected_tti));
            assert_eq!(store.staged_count(), 1);
            assert_eq!(http.requests().len(), 3);
            assert_eq!(
                *progress.calls.lock().unwrap(),
                vec![
                    (0, 3, "lighthouse".to_owned()),
                    (1, 3, "lighthouse".to_owned()),
                    (2, 3, "lighthouse".to_owned()),
                ]
            );
        }
    }

    #[tokio::test]
    async fn detects_threshold_breaches_ten_point_drops_and_crossings() {
        let clock = test_clock();
        let mut fixture: Value = serde_json::from_str(MOBILE_FIXTURE).unwrap();
        fixture["categories"]["performance"]["score"] = json!(0.80);
        let http = standard_lighthouse_http(fixture.to_string());
        let renderer = HttpChromiumRenderer::with_components(
            http,
            None,
            Arc::new(AdvancingSleeper::new(clock.clone())),
            test_service_config(),
        );
        let mut base_scores = BTreeMap::new();
        base_scores.insert("performance".to_owned(), 95);
        base_scores.insert("accessibility".to_owned(), 96);
        base_scores.insert("best_practices".to_owned(), 100);
        base_scores.insert("seo".to_owned(), 80);
        let store = MemoryLighthouseStore::with_baseline(LighthouseBaseline {
            run_id: 500,
            scores: base_scores,
        });
        let ctx = test_context(
            clock.as_ref(),
            json!({ "notification_settings": { "performance": 90, "seo": 90 } }),
        );

        let outcome = LighthouseCheck::new()
            .execute_with(
                &renderer,
                &store,
                &ctx,
                &AlwaysActiveLiveness,
                None,
                clock.as_ref(),
            )
            .await
            .unwrap();

        assert_eq!(outcome.result, RunResult::Warning);
        assert_eq!(outcome.summary, "lighthouse.warning");
        let evidence: LighthouseEvidence =
            serde_json::from_value(outcome.evidence.unwrap()).unwrap();
        assert_eq!(evidence.issues.len(), 2);
        assert_eq!(
            evidence.score_drops,
            vec![LighthouseScoreDrop {
                category: "performance".to_owned(),
                previous_score: 95,
                actual_score: 80,
            }]
        );
        assert_eq!(outcome.events.len(), 1);
        assert_eq!(
            outcome.events[0].event_type,
            "lighthouse.score_threshold_crossed"
        );
        assert_eq!(
            outcome.events[0].dedupe_key,
            "lighthouse:42:500:performance:90:below"
        );
        assert_eq!(outcome.events[0].payload_version, 1);
        assert_eq!(
            outcome.events[0].payload,
            json!({
                "category": "performance",
                "direction": "below",
                "previousScore": 95,
                "actualScore": 80,
                "notificationThreshold": 90,
            })
        );
    }

    #[tokio::test]
    async fn load_timed_out_warns_without_score_issues_or_uses_warning_when_combined() {
        let clock = test_clock();
        let mut fixture: Value = serde_json::from_str(MOBILE_FIXTURE).unwrap();
        fixture["load_timed_out"] = json!(true);
        let http = standard_lighthouse_http(fixture.to_string());
        let renderer = HttpChromiumRenderer::with_components(
            http,
            None,
            Arc::new(AdvancingSleeper::new(clock.clone())),
            test_service_config(),
        );
        let store = MemoryLighthouseStore::default();
        let ctx = test_context(clock.as_ref(), json!({}));

        let outcome = LighthouseCheck::new()
            .execute_with(
                &renderer,
                &store,
                &ctx,
                &AlwaysActiveLiveness,
                None,
                clock.as_ref(),
            )
            .await
            .unwrap();
        assert_eq!(outcome.result, RunResult::Warning);
        assert_eq!(outcome.summary, "lighthouse.load_timed_out");
        let evidence: LighthouseEvidence =
            serde_json::from_value(outcome.evidence.unwrap()).unwrap();
        assert!(evidence.load_timed_out);

        let ctx_with_threshold = test_context(
            clock.as_ref(),
            json!({ "notification_settings": { "seo": 95 } }),
        );
        let combined = LighthouseCheck::new()
            .execute_with(
                &renderer,
                &store,
                &ctx_with_threshold,
                &AlwaysActiveLiveness,
                None,
                clock.as_ref(),
            )
            .await
            .unwrap();
        assert_eq!(combined.result, RunResult::Warning);
        assert_eq!(combined.summary, "lighthouse.warning");
    }

    #[tokio::test]
    async fn retries_429_with_fresh_scope_and_returns_busy_when_budget_exhausted() {
        let clock = test_clock();
        let sleeper = Arc::new(AdvancingSleeper::new(clock.clone()));
        let scopes = Arc::new(Mutex::new(0usize));
        let audits = Arc::new(Mutex::new(0usize));
        let scopes_c = scopes.clone();
        let audits_c = audits.clone();
        let clock_c = clock.clone();

        let http = Arc::new(FnHttpFetcher::new(move |req, ctx| {
            if req.method == "POST" && req.url.ends_with("/scopes") {
                let mut s = scopes_c.lock().unwrap();
                *s += 1;
                let ch = if *s == 1 { "a" } else { "b" };
                return ok_result(
                    200,
                    json!({ "token": ch.repeat(64) }).to_string().into_bytes(),
                );
            }
            if req.method == "DELETE" {
                return ok_result(204, Vec::new());
            }
            let mut a = audits_c.lock().unwrap();
            *a += 1;
            if *a == 1 {
                clock_c.set(ctx.deadline - Duration::seconds(163));
                let mut failure = FetchFailure::new(FetchFailureKind::HttpStatus);
                failure.status = Some(429);
                return FetchResult::from_failure(failure, Vec::new());
            }
            ok_result(200, MOBILE_FIXTURE.as_bytes().to_vec())
        }));

        let renderer = HttpChromiumRenderer::with_components(
            http.clone(),
            None,
            sleeper.clone(),
            test_service_config(),
        );
        let store = MemoryLighthouseStore::default();
        let ctx = test_context(clock.as_ref(), json!({}));

        let outcome = LighthouseCheck::new()
            .execute_with(
                &renderer,
                &store,
                &ctx,
                &AlwaysActiveLiveness,
                None,
                clock.as_ref(),
            )
            .await
            .unwrap();
        assert_eq!(outcome.result, RunResult::Succeeded);
        assert_eq!(sleeper.count(), 1);
        let methods: Vec<String> = http.requests().into_iter().map(|r| r.method).collect();
        assert_eq!(
            methods,
            vec!["POST", "POST", "DELETE", "POST", "POST", "DELETE"]
        );

        // Now test budget exhaustion after 429 -> lighthouse.busy
        let clock2 = test_clock();
        let clock2_c = clock2.clone();
        let http2 = Arc::new(FnHttpFetcher::new(move |req, ctx| {
            if req.method == "POST" && req.url.ends_with("/scopes") {
                return ok_result(
                    200,
                    json!({ "token": "a".repeat(64) }).to_string().into_bytes(),
                );
            }
            if req.method == "DELETE" {
                return ok_result(204, Vec::new());
            }
            clock2_c.set(ctx.started_at + Duration::seconds(30));
            let mut failure = FetchFailure::new(FetchFailureKind::HttpStatus);
            failure.status = Some(429);
            FetchResult::from_failure(failure, Vec::new())
        }));
        let renderer2 = HttpChromiumRenderer::with_components(
            http2.clone(),
            None,
            Arc::new(AdvancingSleeper::new(clock2.clone())),
            test_service_config(),
        );
        let ctx2 = test_context(clock2.as_ref(), json!({}));
        let busy_outcome = LighthouseCheck::new()
            .execute_with(
                &renderer2,
                &store,
                &ctx2,
                &AlwaysActiveLiveness,
                None,
                clock2.as_ref(),
            )
            .await
            .unwrap();
        assert_eq!(busy_outcome.result, RunResult::Errored);
        assert_eq!(busy_outcome.summary, "lighthouse.busy");
        assert_eq!(http2.requests().len(), 3);
    }

    #[tokio::test]
    async fn releases_scope_even_on_cancellation_and_maps_release_failure() {
        let clock = test_clock();
        let http = standard_lighthouse_http(MOBILE_FIXTURE.to_owned());
        let renderer = HttpChromiumRenderer::with_components(
            http.clone(),
            None,
            Arc::new(AdvancingSleeper::new(clock.clone())),
            test_service_config(),
        );
        let store = MemoryLighthouseStore::default();
        let ctx = test_context(clock.as_ref(), json!({}));
        // First liveness check succeeds (before scope POST), second fails (inside scope before audit POST).
        let liveness = CancelAfterCallsLiveness {
            remaining_ok: Mutex::new(1),
        };

        let err = LighthouseCheck::new()
            .execute_with(&renderer, &store, &ctx, &liveness, None, clock.as_ref())
            .await
            .unwrap_err();
        assert!(matches!(err, LighthouseError::Cancelled));
        let methods: Vec<String> = http.requests().into_iter().map(|r| r.method).collect();
        assert_eq!(methods, vec!["POST", "DELETE"]);

        // Scope release failure overrides success and maps to scope_release_failed
        let token = "a".repeat(64);
        let http_fail = Arc::new(FnHttpFetcher::new(move |req, _| {
            if req.method == "POST" && req.url.ends_with("/scopes") {
                return ok_result(200, json!({ "token": token }).to_string().into_bytes());
            }
            if req.method == "DELETE" {
                return FetchResult::from_failure(
                    FetchFailure::new(FetchFailureKind::Connect),
                    Vec::new(),
                );
            }
            ok_result(200, MOBILE_FIXTURE.as_bytes().to_vec())
        }));
        let renderer_fail = HttpChromiumRenderer::with_components(
            http_fail,
            None,
            Arc::new(AdvancingSleeper::new(clock.clone())),
            test_service_config(),
        );
        let outcome = LighthouseCheck::new()
            .execute_with(
                &renderer_fail,
                &store,
                &ctx,
                &AlwaysActiveLiveness,
                None,
                clock.as_ref(),
            )
            .await
            .unwrap();
        assert_eq!(outcome.result, RunResult::Errored);
        assert_eq!(outcome.summary, "lighthouse.cause.scope_release_failed");
        assert_eq!(store.staged_count(), 0);
    }

    #[tokio::test]
    async fn maps_audit_failure_codes_stage_seconds_and_redacts_secrets() {
        let clock = test_clock();
        let payload = json!({
            "auditFailure": {
                "code": "audit_budget_exceeded",
                "stage": "gathering",
                "budgetSeconds": 150,
                "stageSeconds": { "browser_launch": 3, "navigation": 47, "gathering": 100 },
                "message": "Diagnostic private-header at https://example.com/?token=secret-value",
                "last_unrecognised_event": "CustomEvent"
            }
        });
        let http = standard_lighthouse_http(payload.to_string());
        let renderer = HttpChromiumRenderer::with_components(
            http,
            None,
            Arc::new(AdvancingSleeper::new(clock.clone())),
            test_service_config(),
        );
        let store = MemoryLighthouseStore::default();
        let mut ctx = test_context(
            clock.as_ref(),
            json!({
                "http_client_headers": [{ "name": "Authorization", "value": "private-header" }]
            }),
        );
        ctx.url = "https://example.com/?token=secret-value".to_owned();

        let outcome = LighthouseCheck::new()
            .execute_with(
                &renderer,
                &store,
                &ctx,
                &AlwaysActiveLiveness,
                None,
                clock.as_ref(),
            )
            .await
            .unwrap();

        assert_eq!(outcome.result, RunResult::Errored);
        assert_eq!(outcome.summary, "lighthouse.cause.audit_budget_exceeded");
        assert_eq!(outcome.summary_params.get("seconds"), Some(&json!(150)));
        assert_eq!(
            outcome.summary_params.get("stage"),
            Some(&json!("gathering"))
        );
        assert_eq!(
            outcome.summary_params.get("stage_seconds_browser_launch"),
            Some(&json!(3))
        );
        assert_eq!(
            outcome.summary_params.get("stage_seconds_navigation"),
            Some(&json!(47))
        );
        assert_eq!(
            outcome.summary_params.get("stage_seconds_gathering"),
            Some(&json!(100))
        );
        let message = outcome
            .summary_params
            .get("message")
            .and_then(Value::as_str)
            .unwrap();
        assert!(message.contains("[redacted]"));
        assert!(!message.contains("private-header"));
        assert!(!message.contains("secret-value"));
        assert_eq!(
            outcome.summary_params.get("last_unrecognised_event"),
            Some(&json!("CustomEvent"))
        );
    }

    /// PHP: LighthouseFailureCauseTest 'records each audit ending as a named check error ...' and 'records an audit over
    /// its budget as a Check error without an incident': only an overrun is monitor-side.
    #[tokio::test]
    async fn records_each_audit_ending_as_a_check_error_and_only_an_overrun_as_monitor_side() {
        let clock = test_clock();
        for (code, summary) in [
            (
                "audit_budget_exceeded",
                "lighthouse.cause.audit_budget_exceeded",
            ),
            ("page_hung", "lighthouse.cause.page_hung"),
            ("page_crashed", "lighthouse.cause.page_crashed"),
            ("no_content", "lighthouse.cause.no_content"),
            ("not_html", "lighthouse.cause.not_html"),
            ("page_load_failed", "lighthouse.cause.page_load_failed"),
            ("report_unscored", "lighthouse.cause.report_unscored"),
            ("report_too_large", "lighthouse.cause.report_too_large"),
            ("audit_incomplete", "causes.engine.lighthouse_incomplete"),
        ] {
            let mut failure = json!({ "code": code, "stage": "gathering", "message": null });
            if code == "audit_budget_exceeded" {
                failure["budgetSeconds"] = json!(120);
            }
            let http = standard_lighthouse_http(json!({ "auditFailure": failure }).to_string());
            let renderer = HttpChromiumRenderer::with_components(
                http,
                None,
                Arc::new(AdvancingSleeper::new(clock.clone())),
                test_service_config(),
            );
            let store = MemoryLighthouseStore::default();
            let ctx = test_context(clock.as_ref(), json!({}));

            let outcome = LighthouseCheck::new()
                .execute_with(
                    &renderer,
                    &store,
                    &ctx,
                    &AlwaysActiveLiveness,
                    None,
                    clock.as_ref(),
                )
                .await
                .unwrap();

            assert_eq!(outcome.result, RunResult::Errored, "{code}");
            assert_eq!(outcome.summary, summary, "{code}");
            assert!(outcome.metrics.is_none(), "{code}");
            assert_eq!(
                outcome.monitor_outage,
                code == "audit_budget_exceeded",
                "{code}"
            );
        }
    }

    #[tokio::test]
    async fn maps_proxy_policy_verdict_and_tls_diagnostics() {
        let clock = test_clock();
        let token = "a".repeat(64);
        let token_c = token.clone();
        let http = Arc::new(FnHttpFetcher::new(move |req, _| {
            if req.method == "POST" && req.url.ends_with("/scopes") {
                return ok_result(200, json!({ "token": token_c }).to_string().into_bytes());
            }
            if req.method == "DELETE" {
                return ok_result(204, Vec::new());
            }
            if req.method == "GET" {
                return ok_result(
                    200,
                    json!({
                        "blockedTarget": true,
                        "targetAddress": "10.0.0.5",
                        "targetClass": "private_network"
                    })
                    .to_string()
                    .into_bytes(),
                );
            }
            ok_result(
                200,
                json!({
                    "runtimeError": { "code": "ERR_CONNECTION_REFUSED" },
                    "target_host": "internal.example.net"
                })
                .to_string()
                .into_bytes(),
            )
        }));
        let renderer = HttpChromiumRenderer::with_components(
            http,
            None,
            Arc::new(AdvancingSleeper::new(clock.clone())),
            test_service_config(),
        );
        let store = MemoryLighthouseStore::default();
        let ctx = test_context(clock.as_ref(), json!({}));

        let outcome = LighthouseCheck::new()
            .execute_with(
                &renderer,
                &store,
                &ctx,
                &AlwaysActiveLiveness,
                None,
                clock.as_ref(),
            )
            .await
            .unwrap();
        assert_eq!(outcome.result, RunResult::Errored);
        assert_eq!(
            outcome.summary,
            "checks.policy.redirect_private_network_address"
        );
        assert_eq!(
            outcome.summary_params.get("address"),
            Some(&json!("10.0.0.5"))
        );

        // TLS diagnostics when target_port is present
        let tls_http = standard_lighthouse_http(
            json!({
                "runtimeError": { "code": "ERR_CERT_COMMON_NAME_INVALID", "message": "TLS error" },
                "target_host": "redirected.example.net",
                "target_port": 8444
            })
            .to_string(),
        );
        let tls_fetcher = Arc::new(FakeTlsFetcher {
            result: Ok(CertificateFetchResult {
                chain_pem: Vec::new(),
                parsed_chain: vec![ParsedCertificate {
                    pem: String::new(),
                    subject_cn: Some("fixtures.test".to_owned()),
                    issuer_cn: Some("Test CA".to_owned()),
                    issuer_organization: None,
                    subject_raw: "CN=fixtures.test".to_owned(),
                    issuer_raw: "CN=Test CA".to_owned(),
                    subject_alt_names: vec!["fixtures.test".to_owned()],
                    valid_from: Utc.with_ymd_and_hms(2026, 1, 1, 0, 0, 0).unwrap(),
                    valid_to: Utc.with_ymd_and_hms(2027, 1, 1, 0, 0, 0).unwrap(),
                    serial_number: "1".to_owned(),
                    sha256_fingerprint: "aa".to_owned(),
                    is_self_signed: false,
                }],
                hostname: "redirected.example.net".to_owned(),
                port: 8444,
                verified: false,
                failure_reason: Some(TlsFailureReason::NameMismatch),
                explains_only: true,
            }),
            calls: Mutex::new(Vec::new()),
        });
        let tls_renderer = HttpChromiumRenderer::with_components(
            tls_http,
            Some(tls_fetcher.clone()),
            Arc::new(AdvancingSleeper::new(clock.clone())),
            test_service_config(),
        );
        let tls_outcome = LighthouseCheck::new()
            .execute_with(
                &tls_renderer,
                &store,
                &ctx,
                &AlwaysActiveLiveness,
                None,
                clock.as_ref(),
            )
            .await
            .unwrap();
        assert_eq!(tls_outcome.result, RunResult::Errored);
        assert_eq!(tls_outcome.summary, "causes.tls.name_mismatch_subject");
        assert_eq!(
            tls_outcome.summary_params.get("host"),
            Some(&json!("redirected.example.net"))
        );
        assert_eq!(
            tls_outcome.summary_params.get("subject"),
            Some(&json!("fixtures.test"))
        );
        assert_eq!(
            tls_outcome.availability_failure,
            Some(AvailabilityFailure::Tls)
        );
        assert_eq!(
            *tls_fetcher.calls.lock().unwrap(),
            vec![(
                "redirected.example.net".to_owned(),
                8444,
                Some("example.com".to_owned())
            )]
        );
    }

    #[test]
    fn validates_audit_failure_boundaries() {
        let max_s = 155;
        assert!(parse_audit_failure(&json!({ "code": "unknown" }), max_s).is_err());
        assert!(
            parse_audit_failure(&json!({ "code": "page_hung", "stage": "raw" }), max_s).is_err()
        );
        assert!(
            parse_audit_failure(
                &json!({ "code": "page_hung", "message": "ü".repeat(501) }),
                max_s
            )
            .is_err()
        );
        assert!(
            parse_audit_failure(
                &json!({ "code": "page_hung", "message": format!("{}😀", "ü".repeat(499)) }),
                max_s
            )
            .is_ok()
        );
        assert!(
            parse_audit_failure(
                &json!({ "code": "page_hung", "last_unrecognised_event": "Event\n" }),
                max_s
            )
            .is_err()
        );
        assert!(
            parse_audit_failure(
                &json!({ "code": "page_hung", "stageSeconds": { "navigation": 156 } }),
                max_s
            )
            .is_err()
        );
        assert!(
            parse_audit_failure(
                &json!({ "code": "audit_budget_exceeded", "budgetSeconds": 120.5 }),
                max_s
            )
            .is_err()
        );
        assert!(
            parse_audit_failure(&json!({ "code": "page_hung", "budgetSeconds": 120 }), max_s)
                .is_err()
        );
    }

    #[tokio::test]
    async fn rejects_malformed_lhr_without_staging_and_preserves_zero_pwa() {
        let clock = test_clock();
        let mut valid_zero_pwa: Value = serde_json::from_str(MOBILE_FIXTURE).unwrap();
        valid_zero_pwa["audits"]
            .as_object_mut()
            .unwrap()
            .remove("interactive");
        valid_zero_pwa["audits"]
            .as_object_mut()
            .unwrap()
            .remove("speed-index");
        valid_zero_pwa["categories"]["pwa"] = json!({ "score": 0 });

        let http = standard_lighthouse_http(valid_zero_pwa.to_string());
        let renderer = HttpChromiumRenderer::with_components(
            http,
            None,
            Arc::new(AdvancingSleeper::new(clock.clone())),
            test_service_config(),
        );
        let store = MemoryLighthouseStore::default();
        let ctx = test_context(clock.as_ref(), json!({ "notification_settings": null }));
        let ok = LighthouseCheck::new()
            .execute_with(
                &renderer,
                &store,
                &ctx,
                &AlwaysActiveLiveness,
                None,
                clock.as_ref(),
            )
            .await
            .unwrap();
        assert_eq!(ok.result, RunResult::Succeeded);
        let m: LighthouseMetrics = serde_json::from_value(ok.metrics.unwrap()).unwrap();
        assert_eq!(m.progressive_web_app_score, Some(0));
        assert_eq!(m.time_to_interactive_in_ms, None);
        assert_eq!(m.speed_index_in_ms, None);

        for mutator in [
            Box::new(|v: &mut Value| v["categories"]["performance"]["score"] = json!(null))
                as Box<dyn Fn(&mut Value)>,
            Box::new(|v: &mut Value| v["categories"] = json!({})),
            Box::new(|v: &mut Value| {
                v["audits"]["first-contentful-paint"]["numericValue"] = json!("not numeric")
            }),
            Box::new(|v: &mut Value| v["categories"]["performance"]["score"] = json!(1.1)),
        ] {
            let mut bad: Value = serde_json::from_str(MOBILE_FIXTURE).unwrap();
            mutator(&mut bad);
            let bad_store = MemoryLighthouseStore::default();
            let bad_http = standard_lighthouse_http(bad.to_string());
            let bad_renderer = HttpChromiumRenderer::with_components(
                bad_http,
                None,
                Arc::new(AdvancingSleeper::new(clock.clone())),
                test_service_config(),
            );
            let res = LighthouseCheck::new()
                .execute_with(
                    &bad_renderer,
                    &bad_store,
                    &ctx,
                    &AlwaysActiveLiveness,
                    None,
                    clock.as_ref(),
                )
                .await
                .unwrap();
            assert_eq!(res.result, RunResult::Errored);
            assert!(res.metrics.is_none());
            assert_eq!(bad_store.staged_count(), 0);
        }
    }

    #[tokio::test]
    async fn threshold_crossing_above_and_settings_only_edit_behaviour() {
        let clock = test_clock();
        let mut fixture: Value = serde_json::from_str(MOBILE_FIXTURE).unwrap();
        fixture["categories"]["performance"]["score"] = json!(0.95);
        let http = standard_lighthouse_http(fixture.to_string());
        let renderer = HttpChromiumRenderer::with_components(
            http,
            None,
            Arc::new(AdvancingSleeper::new(clock.clone())),
            test_service_config(),
        );
        let mut base_scores = BTreeMap::new();
        base_scores.insert("performance".to_owned(), 80);
        base_scores.insert("accessibility".to_owned(), 96);
        base_scores.insert("best_practices".to_owned(), 100);
        base_scores.insert("seo".to_owned(), 80);
        let store = MemoryLighthouseStore::with_baseline(LighthouseBaseline {
            run_id: 501,
            scores: base_scores,
        });

        let ctx_above = test_context(
            clock.as_ref(),
            json!({ "notification_settings": { "performance": 90 } }),
        );
        let out_above = LighthouseCheck::new()
            .execute_with(
                &renderer,
                &store,
                &ctx_above,
                &AlwaysActiveLiveness,
                None,
                clock.as_ref(),
            )
            .await
            .unwrap();
        assert_eq!(out_above.result, RunResult::Succeeded);
        assert_eq!(out_above.events.len(), 1);
        assert_eq!(
            out_above.events[0].dedupe_key,
            "lighthouse:42:501:performance:90:above"
        );
        assert_eq!(out_above.events[0].payload["direction"], json!("above"));

        let ctx_edit = test_context(
            clock.as_ref(),
            json!({ "notification_settings": { "seo": 90 } }),
        );
        let out_edit = LighthouseCheck::new()
            .execute_with(
                &renderer,
                &store,
                &ctx_edit,
                &AlwaysActiveLiveness,
                None,
                clock.as_ref(),
            )
            .await
            .unwrap();
        assert_eq!(out_edit.result, RunResult::Warning);
        assert!(out_edit.events.is_empty());
    }

    #[tokio::test]
    async fn maps_service_and_navigation_failure_causes() {
        let clock = test_clock();
        let store = MemoryLighthouseStore::default();
        let ctx = test_context(clock.as_ref(), json!({}));

        let http_502 = Arc::new(FnHttpFetcher::new(|req, _| {
            if req.method == "POST" && req.url.ends_with("/scopes") {
                return ok_result(
                    200,
                    json!({ "token": "a".repeat(64) }).to_string().into_bytes(),
                );
            }
            if req.method == "DELETE" {
                return ok_result(204, Vec::new());
            }
            let mut f = FetchFailure::new(FetchFailureKind::HttpStatus);
            f.status = Some(502);
            FetchResult::from_failure(f, Vec::new())
        }));
        let out_502 = LighthouseCheck::new()
            .execute_with(
                &HttpChromiumRenderer::with_components(
                    http_502,
                    None,
                    Arc::new(AdvancingSleeper::new(clock.clone())),
                    test_service_config(),
                ),
                &store,
                &ctx,
                &AlwaysActiveLiveness,
                None,
                clock.as_ref(),
            )
            .await
            .unwrap();
        assert_eq!(out_502.summary, "causes.engine.lighthouse_incomplete");

        let http_conn = Arc::new(FnHttpFetcher::new(|req, _| {
            if req.method == "POST" && req.url.ends_with("/scopes") {
                return FetchResult::from_failure(
                    FetchFailure::new(FetchFailureKind::Connect),
                    Vec::new(),
                );
            }
            panic!("should not reach audit after scope connect failure");
        }));
        let out_conn = LighthouseCheck::new()
            .execute_with(
                &HttpChromiumRenderer::with_components(
                    http_conn,
                    None,
                    Arc::new(AdvancingSleeper::new(clock.clone())),
                    test_service_config(),
                ),
                &store,
                &ctx,
                &AlwaysActiveLiveness,
                None,
                clock.as_ref(),
            )
            .await
            .unwrap();
        assert_eq!(out_conn.summary, "lighthouse.cause.service_unavailable");

        let http_target_503 = standard_lighthouse_http(
            json!({ "target_status_code": 503, "target_host": "example.com" }).to_string(),
        );
        let out_503 = LighthouseCheck::new()
            .execute_with(
                &HttpChromiumRenderer::with_components(
                    http_target_503,
                    None,
                    Arc::new(AdvancingSleeper::new(clock.clone())),
                    test_service_config(),
                ),
                &store,
                &ctx,
                &AlwaysActiveLiveness,
                None,
                clock.as_ref(),
            )
            .await
            .unwrap();
        assert_eq!(out_503.summary, "causes.http");
        assert_eq!(out_503.summary_params.get("status"), Some(&json!(503)));
        assert_eq!(
            out_503.availability_failure,
            Some(AvailabilityFailure::Http5xx)
        );

        let http_dns = standard_lighthouse_http(
            json!({
                "runtimeError": { "code": "ERR_NAME_NOT_RESOLVED", "message": "DNS fail" },
                "target_host": "example.com"
            })
            .to_string(),
        );
        let out_dns = LighthouseCheck::new()
            .execute_with(
                &HttpChromiumRenderer::with_components(
                    http_dns,
                    None,
                    Arc::new(AdvancingSleeper::new(clock.clone())),
                    test_service_config(),
                ),
                &store,
                &ctx,
                &AlwaysActiveLiveness,
                None,
                clock.as_ref(),
            )
            .await
            .unwrap();
        assert_eq!(out_dns.summary, "causes.outbound.dns");
        assert_eq!(out_dns.availability_failure, Some(AvailabilityFailure::Dns));

        let http_ctrl_500 = Arc::new(FnHttpFetcher::new(|_, _| {
            let mut f = FetchFailure::new(FetchFailureKind::HttpStatus);
            f.status = Some(500);
            FetchResult::from_failure(f, Vec::new())
        }));
        let out_ctrl_500 = LighthouseCheck::new()
            .execute_with(
                &HttpChromiumRenderer::with_components(
                    http_ctrl_500,
                    None,
                    Arc::new(AdvancingSleeper::new(clock.clone())),
                    test_service_config(),
                ),
                &store,
                &ctx,
                &AlwaysActiveLiveness,
                None,
                clock.as_ref(),
            )
            .await
            .unwrap();
        assert_eq!(out_ctrl_500.summary, "causes.engine.lighthouse_incomplete");
        assert_eq!(
            out_ctrl_500.summary_params.get("message"),
            Some(&json!("proxy control HTTP 500"))
        );
    }
}
