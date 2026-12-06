pub mod advisories;
pub mod model;
pub mod persistence;

#[cfg(test)]
mod tests;

use std::collections::BTreeMap;
use std::sync::Arc;

use chrono::{DateTime, Utc};
use heptapod_core::{
    AddonEvent, CheckContext, CheckError, CheckOutcome, CheckResult, Clock, FetchFailureKind,
    HeaderPair, RunResult, SecretRedactor, SuppressionComponent, SuppressionSubject,
};
use heptapod_db::{BoxFuture, DbError, PersistenceFinalizer, RunOutcome};
use heptapod_http::{
    FetchRequest, FetchResult, GuardedHttpClient, HttpConfigError, RedirectPolicy,
};
use serde_json::{Map, Value, json};
use sqlx::PgPool;
use thiserror::Error;
use url::Url;

use crate::sitemap::sha256_hex;

pub use advisories::{MAX_ADVISORIES, SECURITY_ADVISORIES_COMPONENT, SecurityAdvisoryData};
pub use model::{
    ApplicationHealthComponent, ApplicationHealthEvidence, ApplicationHealthMetrics,
    ComponentBaseline, ComponentBaselineSnapshot, MAX_JSON_DEPTH, MAX_META_BYTES, MAX_META_DEPTH,
    MAX_META_ENTRIES, MAX_TOTAL_META_BYTES, StagedComponentRow, StagedComponentSnapshot,
    ValidatedCheckResultItem, ValidatedPayload, check_meta_bounds, component_change_identity,
    extract_redirect_host, json_nesting_depth, parse_bounded_json, redact_text, validate_payload,
};
pub use persistence::{
    ApplicationHealthPersistenceFinalizer, ApplicationHealthStore, PgApplicationHealthStore,
};

pub const DEFAULT_STALE_AFTER_SECONDS: i64 = 300;
pub const DEFAULT_CLOCK_SKEW_SECONDS: i64 = 60;
pub const DEFAULT_MAX_COMPONENTS: usize = 1000;
pub const DEFAULT_MAX_RESPONSE_BYTES: usize = 1024 * 1024;
pub const DEFAULT_TIMEOUT_SECONDS: f64 = 30.0;

pub const RECLASSIFIED_CHECK_ERROR_CLASS: &str = "Heptapod\\Contracts\\ReclassifiedCheckError";
pub const UNEXPECTED_VALUE_EXCEPTION_CLASS: &str = "UnexpectedValueException";

#[derive(Debug, Error)]
pub enum ApplicationHealthError {
    #[error("invalid application health configuration: {0}")]
    InvalidConfig(String),

    #[error("HTTP configuration error: {0}")]
    HttpConfig(#[from] HttpConfigError),

    #[error("database error: {0}")]
    Db(#[from] DbError),

    #[error("JSON serialization error: {0}")]
    Serialization(#[from] serde_json::Error),
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct ApplicationHealthLimits {
    pub stale_after_seconds: i64,
    pub clock_skew_seconds: i64,
    pub max_components: usize,
    pub max_response_bytes: usize,
}

impl Default for ApplicationHealthLimits {
    fn default() -> Self {
        Self {
            stale_after_seconds: DEFAULT_STALE_AFTER_SECONDS,
            clock_skew_seconds: DEFAULT_CLOCK_SKEW_SECONDS,
            max_components: DEFAULT_MAX_COMPONENTS,
            max_response_bytes: DEFAULT_MAX_RESPONSE_BYTES,
        }
    }
}

impl ApplicationHealthLimits {
    pub fn validate(&self) -> Result<(), ApplicationHealthError> {
        if self.stale_after_seconds < 1 {
            return Err(ApplicationHealthError::InvalidConfig(
                "Invalid application health limit: stale_after_seconds".to_owned(),
            ));
        }
        if self.clock_skew_seconds < 0 {
            return Err(ApplicationHealthError::InvalidConfig(
                "Invalid application health limit: clock_skew_seconds".to_owned(),
            ));
        }
        if self.max_components < 1 || self.max_components > 1000 {
            return Err(ApplicationHealthError::InvalidConfig(
                "Invalid application health limit: max_components".to_owned(),
            ));
        }
        if self.max_response_bytes < 1 {
            return Err(ApplicationHealthError::InvalidConfig(
                "Invalid application health limit: max_response_bytes".to_owned(),
            ));
        }
        Ok(())
    }
}

#[derive(Clone, PartialEq, Eq)]
pub struct ApplicationHealthConfig {
    pub result_url: String,
    pub secret: String,
    pub headers: Vec<HeaderPair>,
}

impl std::fmt::Debug for ApplicationHealthConfig {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("ApplicationHealthConfig")
            .field("headers_count", &self.headers.len())
            .finish()
    }
}

impl ApplicationHealthConfig {
    pub fn from_value(value: &Value) -> Result<Self, ApplicationHealthError> {
        let obj = value.as_object().ok_or_else(|| {
            ApplicationHealthError::InvalidConfig(
                "Application health config must be an object.".to_owned(),
            )
        })?;

        let result_url = obj
            .get("result_url")
            .and_then(Value::as_str)
            .filter(|s| !s.trim().is_empty() && s.chars().count() <= 2048)
            .ok_or_else(|| {
                ApplicationHealthError::InvalidConfig(
                    "Application health result_url is required.".to_owned(),
                )
            })?;
        let parsed_url = Url::parse(result_url).map_err(|_| {
            ApplicationHealthError::InvalidConfig(
                "Application health result_url must be a valid HTTP(S) URL.".to_owned(),
            )
        })?;
        if !matches!(parsed_url.scheme(), "http" | "https") || parsed_url.host_str().is_none() {
            return Err(ApplicationHealthError::InvalidConfig(
                "Application health result_url must be a valid HTTP(S) URL.".to_owned(),
            ));
        }

        let secret = obj
            .get("secret")
            .and_then(Value::as_str)
            .filter(|s| {
                !s.trim().is_empty() && s.chars().count() <= 10_000 && !s.contains(['\r', '\n'])
            })
            .ok_or_else(|| {
                ApplicationHealthError::InvalidConfig(
                    "Application health secret is required and must not contain CR/LF.".to_owned(),
                )
            })?;

        let headers = match obj.get("headers") {
            None | Some(Value::Null) => Vec::new(),
            Some(Value::Array(items)) => {
                if items.len() > 100 {
                    return Err(ApplicationHealthError::InvalidConfig(
                        "Application health headers must have at most 100 entries.".to_owned(),
                    ));
                }
                let mut out = Vec::with_capacity(items.len());
                for item in items {
                    let item_obj = item.as_object().ok_or_else(|| {
                        ApplicationHealthError::InvalidConfig(
                            "Application health header must be an object.".to_owned(),
                        )
                    })?;
                    let name = item_obj
                        .get("name")
                        .and_then(Value::as_str)
                        .filter(|s| {
                            !s.is_empty()
                                && s.chars().count() <= 255
                                && is_valid_http_header_token(s)
                                && !s.eq_ignore_ascii_case("oh-dear-health-check-secret")
                        })
                        .ok_or_else(|| {
                            ApplicationHealthError::InvalidConfig(
                                "Invalid application health header name.".to_owned(),
                            )
                        })?;
                    let val = item_obj
                        .get("value")
                        .and_then(Value::as_str)
                        .filter(|s| s.chars().count() <= 10_000 && !s.contains(['\r', '\n']))
                        .ok_or_else(|| {
                            ApplicationHealthError::InvalidConfig(
                                "Invalid application health header value.".to_owned(),
                            )
                        })?;
                    out.push(HeaderPair {
                        name: name.to_owned(),
                        value: val.to_owned(),
                    });
                }
                out
            }
            Some(_) => {
                return Err(ApplicationHealthError::InvalidConfig(
                    "Application health headers must be a list.".to_owned(),
                ));
            }
        };

        Ok(Self {
            result_url: result_url.to_owned(),
            secret: secret.to_owned(),
            headers,
        })
    }
}

fn is_valid_http_header_token(name: &str) -> bool {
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

pub trait ApplicationHealthHttpFetcher: Send + Sync {
    fn fetch<'a>(
        &'a self,
        request: &'a FetchRequest,
        context: &'a CheckContext,
    ) -> BoxFuture<'a, Result<FetchResult, HttpConfigError>>;
}

impl ApplicationHealthHttpFetcher for GuardedHttpClient {
    fn fetch<'a>(
        &'a self,
        request: &'a FetchRequest,
        context: &'a CheckContext,
    ) -> BoxFuture<'a, Result<FetchResult, HttpConfigError>> {
        Box::pin(GuardedHttpClient::fetch(self, request, context))
    }
}

impl<T: ApplicationHealthHttpFetcher + ?Sized> ApplicationHealthHttpFetcher for Arc<T> {
    fn fetch<'a>(
        &'a self,
        request: &'a FetchRequest,
        context: &'a CheckContext,
    ) -> BoxFuture<'a, Result<FetchResult, HttpConfigError>> {
        (**self).fetch(request, context)
    }
}

#[derive(Debug, Default, Clone, Copy)]
pub struct ApplicationHealthCheck {
    limits: ApplicationHealthLimits,
}

impl ApplicationHealthCheck {
    pub fn new(limits: ApplicationHealthLimits) -> Result<Self, ApplicationHealthError> {
        limits.validate()?;
        Ok(Self { limits })
    }

    pub async fn execute(
        &self,
        http: Arc<GuardedHttpClient>,
        pool: PgPool,
        context: &CheckContext,
        clock: &dyn Clock,
    ) -> Result<(RunOutcome, Box<dyn PersistenceFinalizer>), ApplicationHealthError> {
        let store = PgApplicationHealthStore::new(pool);
        let outcome = self
            .execute_with(http.as_ref(), &store, context, clock)
            .await?;
        Ok((
            RunOutcome::Completed(Box::new(outcome)),
            Box::new(ApplicationHealthPersistenceFinalizer),
        ))
    }

    pub fn probe_component_count(&self, body: &[u8], now: DateTime<Utc>) -> Option<usize> {
        let payload = parse_bounded_json(body)?;
        let validated = validate_payload(&payload, self.limits.max_components)?;
        let now_ts = now.timestamp();
        if validated.finished_at > now_ts + self.limits.clock_skew_seconds
            || validated.finished_at < now_ts - self.limits.stale_after_seconds
        {
            return None;
        }
        let mut meta_entries = 0usize;
        let mut meta_bytes = 0usize;
        for item in &validated.check_results {
            if check_meta_bounds(&item.meta, &mut meta_entries, &mut meta_bytes).is_some() {
                return None;
            }
        }
        Some(validated.check_results.len())
    }

    pub async fn execute_with<F, S>(
        &self,
        http: &F,
        store: &S,
        context: &CheckContext,
        clock: &dyn Clock,
    ) -> Result<CheckOutcome, ApplicationHealthError>
    where
        F: ApplicationHealthHttpFetcher + ?Sized,
        S: ApplicationHealthStore + ?Sized,
    {
        self.limits.validate()?;
        let config = ApplicationHealthConfig::from_value(&context.config)?;

        let mut secrets =
            Vec::with_capacity(1 + config.headers.len() + context.crawler_headers.len());
        secrets.push(config.secret.clone());
        for h in &config.headers {
            secrets.push(h.value.clone());
        }
        for h in &context.crawler_headers {
            secrets.push(h.value.clone());
        }
        secrets.retain(|s| !s.is_empty());

        let urls = vec![config.result_url.clone(), context.url.clone()];
        let request = build_health_request(&config, self.limits.max_response_bytes);
        let response = http.fetch(&request, context).await?;
        let response_time = response.transfers.first().map(|t| t.total_time);

        if let Some(ref failure) = response.failure {
            let reason = match failure.kind {
                FetchFailureKind::TooLarge => "response_too_large",
                FetchFailureKind::HttpStatus => "http_status",
                FetchFailureKind::Timeout
                | FetchFailureKind::Tls
                | FetchFailureKind::Dns
                | FetchFailureKind::Connect
                | FetchFailureKind::RedirectBlocked
                | FetchFailureKind::TooManyRedirects
                | FetchFailureKind::PrivateTarget
                | FetchFailureKind::InvalidRequest => "unreachable",
            };
            return failure_outcome(
                reason,
                response_time,
                response.status,
                None,
                None,
                Some(failure.kind.as_str()),
            );
        }

        if let Some(status) = response.status
            && (300..400).contains(&status)
        {
            let redirect_host = extract_redirect_host(&response.headers, &config.result_url)
                .map(|host| redact_text(&host, &secrets, &urls));
            return failure_outcome(
                "redirect",
                response_time,
                Some(status),
                None,
                redirect_host,
                None,
            );
        }

        let Some(payload) = parse_bounded_json(&response.body) else {
            return failure_outcome(
                "invalid_json",
                response_time,
                response.status,
                None,
                None,
                None,
            );
        };
        let Some(validated) = validate_payload(&payload, self.limits.max_components) else {
            return failure_outcome(
                "invalid_payload",
                response_time,
                response.status,
                None,
                None,
                None,
            );
        };

        let finished_at = validated.finished_at;
        let started_ts = context.started_at.timestamp();
        if finished_at > started_ts + self.limits.clock_skew_seconds {
            return failure_outcome(
                "future_finished_at",
                response_time,
                response.status,
                Some(finished_at),
                None,
                None,
            );
        }
        if finished_at < started_ts - self.limits.stale_after_seconds {
            return failure_outcome(
                "stale",
                response_time,
                response.status,
                Some(finished_at),
                None,
                None,
            );
        }

        let names: Vec<String> = validated
            .check_results
            .iter()
            .map(|item| item.name.clone())
            .collect();
        let now = clock.now();
        let baselines = store.components(context.check_id, &names, now).await?;

        let mut succeeded_count = 0usize;
        let mut warning_count = 0usize;
        let mut failed_count = 0usize;
        let mut skipped_count = 0usize;
        let mut retained: Vec<String> = Vec::new();
        let mut evidence_components: Vec<ApplicationHealthComponent> =
            Vec::with_capacity(validated.check_results.len());
        let mut staged_rows: Vec<StagedComponentRow> =
            Vec::with_capacity(validated.check_results.len());
        let mut events: Vec<AddonEvent> = Vec::new();
        let mut meta_entries = 0usize;
        let mut meta_bytes = 0usize;

        for source in &validated.check_results {
            let source_key = sha256_hex(source.name.as_bytes());
            let baseline = baselines.get(&source_key).ok_or_else(|| {
                DbError::Invariant(format!(
                    "missing component identity row after upsert for key {source_key}"
                ))
            })?;

            // Only an explicit ok is healthy. Skipped is shown as unverified and never counts as
            // healthy.
            let component_result = match source.status.as_str() {
                "ok" => CheckResult::Succeeded,
                "failed" | "crashed" => CheckResult::Failed,
                "warning" => CheckResult::Warning,
                "skipped" => CheckResult::Pending,
                _ => {
                    let mut params = BTreeMap::new();
                    params.insert(
                        "status".to_owned(),
                        Value::String(redact_text(&source.status, &secrets, &urls)),
                    );
                    let display_name = if source.label.is_empty() {
                        source.name.as_str()
                    } else {
                        source.label.as_str()
                    };
                    params.insert(
                        "component".to_owned(),
                        Value::String(redact_text(display_name, &secrets, &urls)),
                    );
                    let metrics = ApplicationHealthMetrics {
                        succeeded: 0,
                        warning: 0,
                        failed: 0,
                        finished_at: Some(finished_at),
                        response_time_in_seconds: response_time,
                    };
                    let evidence = ApplicationHealthEvidence {
                        reason: Some("unknown_status".to_owned()),
                        http_status: response.status,
                        redirect_host: None,
                        components: Vec::new(),
                        failure_kind: None,
                    };
                    let mut outcome = CheckOutcome::new(
                        RunResult::Errored,
                        "application_health.unknown_status",
                        params,
                        Some(serde_json::to_value(&metrics)?),
                    );
                    outcome.evidence = Some(serde_json::to_value(&evidence)?);
                    outcome.error = Some(CheckError::new(
                        UNEXPECTED_VALUE_EXCEPTION_CLASS,
                        "Application health reported an unknown component status.",
                    ));
                    return Ok(outcome);
                }
            };

            if let Some(meta_failure) =
                check_meta_bounds(&source.meta, &mut meta_entries, &mut meta_bytes)
            {
                return failure_outcome(
                    meta_failure,
                    response_time,
                    response.status,
                    None,
                    None,
                    None,
                );
            }

            // The last verified non-ok severity survives skipped runs; Check-error runs never
            // replace the stored baseline.
            let unresolved: Option<String> = if component_result == CheckResult::Pending {
                skipped_count += 1;
                let previous = baseline
                    .snapshot
                    .as_ref()
                    .and_then(|s| s.latest_result.as_deref());
                let kept = match previous {
                    Some("failed") => Some("failed".to_owned()),
                    Some("warning") => Some("warning".to_owned()),
                    _ => baseline
                        .snapshot
                        .as_ref()
                        .and_then(|s| s.unresolved_result.clone()),
                };
                if let Some(ref kept_severity) = kept {
                    retained.push(kept_severity.clone());
                }
                kept
            } else {
                match component_result {
                    CheckResult::Succeeded => {
                        succeeded_count += 1;
                        None
                    }
                    CheckResult::Warning => {
                        warning_count += 1;
                        Some("warning".to_owned())
                    }
                    CheckResult::Failed => {
                        failed_count += 1;
                        Some("failed".to_owned())
                    }
                    CheckResult::Pending | CheckResult::Errored => None,
                }
            };

            let identity = component_change_identity(
                &source.status,
                &source.notification_message,
                &source.short_summary,
            );
            let meta = SecretRedactor::redact_value(&source.meta, &secrets, &urls, true);
            let name = redact_text(&source.name, &secrets, &urls);
            let label = redact_text(&source.label, &secrets, &urls);
            let status = redact_text(&source.status, &secrets, &urls);
            let notification_message = redact_text(&source.notification_message, &secrets, &urls);
            let short_summary = redact_text(&source.short_summary, &secrets, &urls);
            let latest_result = component_result.as_str().to_owned();

            // Only failed SecurityAdvisories meta is read from run evidence; omit other meta to
            // avoid duplicating snapshots.
            let keep_evidence_meta = name == SECURITY_ADVISORIES_COMPONENT
                && component_result == CheckResult::Failed
                && !SecurityAdvisoryData::parse_spatie_meta(&meta).is_empty();
            let evidence_meta = if keep_evidence_meta {
                meta.clone()
            } else {
                Value::Array(Vec::new())
            };

            evidence_components.push(ApplicationHealthComponent {
                id: baseline.id,
                name: name.clone(),
                label: label.clone(),
                status: status.clone(),
                notification_message: notification_message.clone(),
                short_summary: short_summary.clone(),
                meta: evidence_meta,
                latest_result: latest_result.clone(),
            });

            staged_rows.push(StagedComponentRow {
                snapshot: StagedComponentSnapshot {
                    id: baseline.id,
                    name: name.clone(),
                    label,
                    status: status.clone(),
                    notification_message,
                    short_summary,
                    meta,
                    latest_result: latest_result.clone(),
                    unresolved_result: unresolved,
                },
                change_identity: identity.clone(),
            });

            // A component that turned skipped is unverified; it reports no new state to alert on.
            if let Some(ref prev_identity) = baseline.change_identity
                && prev_identity != &identity
                && component_result != CheckResult::Pending
            {
                let old_status_raw = baseline
                    .snapshot
                    .as_ref()
                    .and_then(|s| s.status.as_deref())
                    .unwrap_or("");
                let from_result = baseline
                    .snapshot
                    .as_ref()
                    .and_then(|s| s.latest_result.clone());

                let mut payload_map = Map::new();
                payload_map.insert("component_id".to_owned(), json!(baseline.id));
                payload_map.insert("name".to_owned(), Value::String(name));
                payload_map.insert(
                    "old_status".to_owned(),
                    Value::String(redact_text(old_status_raw, &secrets, &urls)),
                );
                payload_map.insert("status".to_owned(), Value::String(status));
                payload_map.insert(
                    "change_identity".to_owned(),
                    Value::String(identity.clone()),
                );
                payload_map.insert("result".to_owned(), Value::String(latest_result));
                payload_map.insert(
                    "from_result".to_owned(),
                    from_result.map_or(Value::Null, Value::String),
                );

                for (key, raw_message) in [
                    ("notificationMessage", source.notification_message.as_str()),
                    ("shortSummary", source.short_summary.as_str()),
                ] {
                    if SecretRedactor::redact(raw_message, &secrets, &urls) == raw_message {
                        payload_map.insert(
                            key.to_owned(),
                            Value::String(raw_message.chars().take(255).collect()),
                        );
                    }
                }

                let prev_run_str = baseline.run_id.map(|id| id.to_string()).unwrap_or_default();
                events.push(AddonEvent {
                    event_type: "application_health.component_changed".to_owned(),
                    dedupe_key: format!(
                        "application_health:{}:{}:{}",
                        baseline.id, prev_run_str, identity
                    ),
                    payload_version: 1,
                    payload: Value::Object(payload_map),
                    subject: Some(SuppressionSubject::component(
                        context.check_id,
                        SuppressionComponent::ApplicationHealth,
                        baseline.id,
                    )),
                    presentation_params: None,
                });
            }
        }

        store.stage(context, &staged_rows, now).await?;

        let run_result = if failed_count > 0 {
            RunResult::Failed
        } else if warning_count > 0 {
            RunResult::Warning
        } else {
            RunResult::Succeeded
        };

        let (summary, summary_params) = if validated.check_results.is_empty() {
            ("application_health.no_checks", BTreeMap::new())
        } else if skipped_count > 0 {
            let mut params = BTreeMap::new();
            params.insert("succeeded".to_owned(), json!(succeeded_count));
            params.insert("warning".to_owned(), json!(warning_count));
            params.insert("failed".to_owned(), json!(failed_count));
            params.insert("skipped".to_owned(), json!(skipped_count));
            ("application_health.summary_skipped", params)
        } else {
            let mut params = BTreeMap::new();
            params.insert("succeeded".to_owned(), json!(succeeded_count));
            params.insert("warning".to_owned(), json!(warning_count));
            params.insert("failed".to_owned(), json!(failed_count));
            ("application_health.summary", params)
        };

        let verified_total = succeeded_count + warning_count + failed_count;
        let recovery_unproven = (skipped_count > 0 && verified_total == 0)
            || (!retained.is_empty() && run_result != RunResult::Failed);
        let verified_nothing = recovery_unproven && run_result == RunResult::Succeeded;
        let confirmed_incomplete_failure =
            recovery_unproven && !verified_nothing && run_result == RunResult::Warning;

        let metrics = ApplicationHealthMetrics {
            succeeded: succeeded_count,
            warning: warning_count,
            failed: failed_count,
            finished_at: Some(finished_at),
            response_time_in_seconds: response_time,
        };
        let evidence = ApplicationHealthEvidence {
            reason: None,
            http_status: response.status,
            redirect_host: None,
            components: evidence_components,
            failure_kind: None,
        };

        let mut outcome = CheckOutcome::new(
            run_result,
            summary,
            summary_params,
            Some(serde_json::to_value(&metrics)?),
        );
        outcome.evidence = Some(serde_json::to_value(&evidence)?);
        outcome.events = events;
        outcome.incomplete = recovery_unproven;
        outcome.confirmed_incomplete_failure = confirmed_incomplete_failure;
        outcome.verified_nothing = verified_nothing;

        Ok(outcome)
    }
}

pub async fn execute_application_health(
    http: Arc<GuardedHttpClient>,
    pool: PgPool,
    context: &CheckContext,
    clock: &dyn Clock,
) -> Result<(RunOutcome, Box<dyn PersistenceFinalizer>), ApplicationHealthError> {
    ApplicationHealthCheck::default()
        .execute(http, pool, context, clock)
        .await
}

pub fn build_health_request(config: &ApplicationHealthConfig, max_bytes: usize) -> FetchRequest {
    let mut grouped: Vec<(String, Vec<String>)> = Vec::with_capacity(config.headers.len() + 2);
    grouped.push((
        "oh-dear-health-check-secret".to_owned(),
        vec![config.secret.clone()],
    ));

    let mut has_accept = false;
    for header in &config.headers {
        let lower = header.name.to_ascii_lowercase();
        if lower == "accept" {
            has_accept = true;
        }
        if let Some((_, values)) = grouped.iter_mut().find(|(k, _)| k == &lower) {
            values.push(header.value.clone());
        } else {
            grouped.push((lower, vec![header.value.clone()]));
        }
    }
    if !has_accept {
        grouped.push(("accept".to_owned(), vec!["application/json".to_owned()]));
    }

    let mut request = FetchRequest::new(config.result_url.clone())
        .method("GET")
        .redirects(RedirectPolicy::Off)
        .timeout_seconds(DEFAULT_TIMEOUT_SECONDS)
        .accepted_statuses((200..=399).collect())
        .max_wire_bytes(max_bytes)
        .max_decoded_bytes(max_bytes);
    for (name, values) in grouped {
        request = request.headers_multi(name, values);
    }
    request
}

fn failure_outcome(
    reason: &str,
    response_time: Option<f64>,
    http_status: Option<u16>,
    finished_at: Option<i64>,
    redirect_host: Option<String>,
    failure_kind: Option<&str>,
) -> Result<CheckOutcome, ApplicationHealthError> {
    let metrics = ApplicationHealthMetrics {
        succeeded: 0,
        warning: 0,
        failed: 0,
        finished_at,
        response_time_in_seconds: response_time,
    };
    let evidence = ApplicationHealthEvidence {
        reason: Some(reason.to_owned()),
        http_status,
        redirect_host,
        components: Vec::new(),
        failure_kind: failure_kind.map(ToOwned::to_owned),
    };
    let mut outcome = CheckOutcome::new(
        RunResult::Errored,
        format!("application_health.{reason}"),
        BTreeMap::new(),
        Some(serde_json::to_value(&metrics)?),
    );
    outcome.evidence = Some(serde_json::to_value(&evidence)?);
    outcome.error = Some(CheckError::new(
        RECLASSIFIED_CHECK_ERROR_CLASS,
        format!("Application health result unavailable: {reason}"),
    ));
    Ok(outcome)
}
