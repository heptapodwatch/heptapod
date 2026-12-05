use std::collections::BTreeMap;
use std::str::FromStr;
use std::sync::Arc;
use std::time::Duration as StdDuration;

use heptapod_core::{
    AvailabilityFailure, CheckContext, Clock, FetchFailure, FetchFailureKind, TlsFailureReason,
};
use heptapod_db::{BoxFuture, DbError};
use heptapod_http::{FetchRequest, FetchResult, GuardedHttpClient, HttpConfigError, TargetHost};
use serde::Deserialize;
use serde_json::{Map, Value, json};
use thiserror::Error;

use crate::uptime::{
    AttemptLiveness, HttpFetcher, TlsDiagnosticFetcher, certificate_failure_summary,
    tls_reason_summary,
};

const EMBEDDED_AUDIT_BUDGET_JSON: &str =
    include_str!("../../../../../docker/lighthouse/audit-budget.json");

pub const DEFAULT_SERVICE_URL: &str = "http://lighthouse:3000";
pub const DEFAULT_PROXY_CONTROL_URL: &str = "http://lighthouse-proxy-control:3129";
pub const CLEANUP_RESERVE_SECONDS: f64 = 5.0;
pub const CONTROL_REQUEST_TIMEOUT_SECONDS: f64 = 5.0;
pub const MAX_CONTROL_BYTES: usize = 4096;
pub const MAX_REPORT_BYTES: usize = 8 * 1024 * 1024;
pub const TLS_DIAGNOSTICS_MIN_REMAINING_SECONDS: f64 = 10.0;

pub const VALID_STAGES: [&str; 6] = [
    "browser_launch",
    "navigation",
    "gathering",
    "auditing",
    "reporting",
    "unknown",
];

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum LighthouseFailureCode {
    AuditBudgetExceeded,
    PageHung,
    PageCrashed,
    NoContent,
    NotHtml,
    PageLoadFailed,
    ReportUnscored,
    ReportTooLarge,
    AuditIncomplete,
}

impl LighthouseFailureCode {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::AuditBudgetExceeded => "audit_budget_exceeded",
            Self::PageHung => "page_hung",
            Self::PageCrashed => "page_crashed",
            Self::NoContent => "no_content",
            Self::NotHtml => "not_html",
            Self::PageLoadFailed => "page_load_failed",
            Self::ReportUnscored => "report_unscored",
            Self::ReportTooLarge => "report_too_large",
            Self::AuditIncomplete => "audit_incomplete",
        }
    }

    pub fn summary_key(self) -> String {
        if self == Self::AuditIncomplete {
            "causes.engine.lighthouse_incomplete".to_owned()
        } else {
            format!("lighthouse.cause.{}", self.as_str())
        }
    }
}

impl FromStr for LighthouseFailureCode {
    type Err = ();

    fn from_str(s: &str) -> Result<Self, Self::Err> {
        match s {
            "audit_budget_exceeded" => Ok(Self::AuditBudgetExceeded),
            "page_hung" => Ok(Self::PageHung),
            "page_crashed" => Ok(Self::PageCrashed),
            "no_content" => Ok(Self::NoContent),
            "not_html" => Ok(Self::NotHtml),
            "page_load_failed" => Ok(Self::PageLoadFailed),
            "report_unscored" => Ok(Self::ReportUnscored),
            "report_too_large" => Ok(Self::ReportTooLarge),
            "audit_incomplete" => Ok(Self::AuditIncomplete),
            _ => Err(()),
        }
    }
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct LighthouseAuditFailure {
    pub code: LighthouseFailureCode,
    pub stage: Option<String>,
    pub diagnostic: Option<String>,
    pub budget_seconds: Option<i64>,
    pub last_unrecognised_event: Option<String>,
    pub stage_seconds: BTreeMap<String, i64>,
}

impl LighthouseAuditFailure {
    pub fn incomplete(diagnostic: Option<String>) -> Self {
        Self {
            code: LighthouseFailureCode::AuditIncomplete,
            stage: None,
            diagnostic,
            budget_seconds: None,
            last_unrecognised_event: None,
            stage_seconds: BTreeMap::new(),
        }
    }
}

#[derive(Debug, Clone)]
pub struct LighthouseRenderOptions {
    pub desktop: bool,
    pub cpu_slowdown_multiplier: Value,
    pub extra_headers: Map<String, Value>,
}

impl LighthouseRenderOptions {
    pub fn to_json_value(&self) -> Value {
        let mut map = Map::with_capacity(3);
        map.insert("desktop".to_owned(), Value::Bool(self.desktop));
        map.insert(
            "cpuSlowdownMultiplier".to_owned(),
            self.cpu_slowdown_multiplier.clone(),
        );
        map.insert(
            "extraHeaders".to_owned(),
            Value::Object(self.extra_headers.clone()),
        );
        Value::Object(map)
    }
}

#[derive(Debug, Clone)]
pub struct LighthouseRenderReport {
    pub raw: Map<String, Value>,
    pub final_url: String,
    pub load_timed_out: bool,
}

#[derive(Debug, Deserialize)]
struct AuditBudgetFile {
    #[serde(rename = "budgetSeconds")]
    budget_seconds: Option<i64>,
    #[serde(rename = "marginSeconds")]
    margin_seconds: Option<i64>,
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct LighthouseServiceConfig {
    pub service_url: String,
    pub proxy_control_url: String,
    pub audit_seconds: i64,
}

impl LighthouseServiceConfig {
    pub fn from_env() -> Result<Self, RenderError> {
        let service_url =
            first_non_empty_env(&["LIGHTHOUSE_SERVICE_URL", "HEPTAPOD_LIGHTHOUSE_URL"])
                .unwrap_or_else(|| DEFAULT_SERVICE_URL.to_owned());
        let proxy_control_url = first_non_empty_env(&[
            "LIGHTHOUSE_PROXY_CONTROL_URL",
            "HEPTAPOD_LIGHTHOUSE_PROXY_CONTROL_URL",
        ])
        .unwrap_or_else(|| DEFAULT_PROXY_CONTROL_URL.to_owned());
        let audit_seconds = Self::audit_seconds_from_embedded()?;
        Ok(Self {
            service_url,
            proxy_control_url,
            audit_seconds,
        })
    }

    pub fn audit_seconds_from_embedded() -> Result<i64, RenderError> {
        Self::parse_audit_budget_json(EMBEDDED_AUDIT_BUDGET_JSON)
    }

    pub fn parse_audit_budget_json(raw: &str) -> Result<i64, RenderError> {
        let parsed: AuditBudgetFile = serde_json::from_str(raw).map_err(|_| {
            RenderError::InvalidConfig(
                "docker/lighthouse/audit-budget.json must hold whole budget and margin seconds."
                    .to_owned(),
            )
        })?;
        match (parsed.budget_seconds, parsed.margin_seconds) {
            (Some(budget), Some(margin)) if budget >= 1 && margin >= 0 => Ok(budget + margin),
            _ => Err(RenderError::InvalidConfig(
                "docker/lighthouse/audit-budget.json must hold whole budget and margin seconds."
                    .to_owned(),
            )),
        }
    }
}

#[derive(Debug, Error)]
pub enum RenderError {
    #[error("Lighthouse check run cancelled or lease lost")]
    Cancelled,

    #[error("Lighthouse was busy; the audit did not run")]
    Busy,

    #[error("Lighthouse service could not be reached.")]
    ServiceUnavailable,

    #[error("Lighthouse proxy scope could not be released.")]
    ScopeReleaseFailed,

    #[error("Lighthouse audit did not complete.")]
    AuditIncomplete,

    #[error("Lighthouse audit did not complete.")]
    AuditFailed(Box<LighthouseAuditFailure>),

    #[error("{}", .failure.detail())]
    TargetAvailability {
        failure: Box<FetchFailure>,
        tls_summary: Option<(String, BTreeMap<String, Value>)>,
    },

    #[error("{}", .0.detail())]
    Fetch(Box<FetchFailure>),

    #[error("{0}")]
    InvalidConfig(String),

    #[error("{0}")]
    InvalidServiceResponse(String),

    #[error("HTTP configuration error: {0}")]
    HttpConfig(#[from] HttpConfigError),

    #[error("database error: {0}")]
    Db(#[from] DbError),
}

pub trait LighthouseSleeper: Send + Sync {
    fn sleep_micros<'a>(&'a self, micros: u64) -> BoxFuture<'a, ()>;
}

#[derive(Debug, Default, Clone, Copy)]
pub struct TokioLighthouseSleeper;

impl LighthouseSleeper for TokioLighthouseSleeper {
    fn sleep_micros<'a>(&'a self, micros: u64) -> BoxFuture<'a, ()> {
        Box::pin(async move {
            tokio::time::sleep(StdDuration::from_micros(micros)).await;
        })
    }
}

pub trait LighthouseRenderer: Send + Sync {
    fn render<'a>(
        &'a self,
        url: &'a str,
        context: &'a CheckContext,
        options: &'a LighthouseRenderOptions,
        liveness: &'a dyn AttemptLiveness,
        clock: &'a dyn Clock,
    ) -> BoxFuture<'a, Result<LighthouseRenderReport, RenderError>>;
}

pub struct HttpChromiumRenderer {
    http: Arc<dyn HttpFetcher>,
    certificates: Option<Arc<dyn TlsDiagnosticFetcher>>,
    sleeper: Arc<dyn LighthouseSleeper>,
    config: LighthouseServiceConfig,
}

impl HttpChromiumRenderer {
    pub fn production(
        http: Arc<GuardedHttpClient>,
        certificates: Option<Arc<dyn TlsDiagnosticFetcher>>,
        config: LighthouseServiceConfig,
    ) -> Self {
        Self {
            http,
            certificates,
            sleeper: Arc::new(TokioLighthouseSleeper),
            config,
        }
    }

    pub fn with_components(
        http: Arc<dyn HttpFetcher>,
        certificates: Option<Arc<dyn TlsDiagnosticFetcher>>,
        sleeper: Arc<dyn LighthouseSleeper>,
        config: LighthouseServiceConfig,
    ) -> Self {
        Self {
            http,
            certificates,
            sleeper,
            config,
        }
    }

    async fn render_inner(
        &self,
        url: &str,
        context: &CheckContext,
        options: &LighthouseRenderOptions,
        liveness: &dyn AttemptLiveness,
        clock: &dyn Clock,
    ) -> Result<LighthouseRenderReport, RenderError> {
        let service_url = self.config.service_url.trim_end_matches('/');
        let control_url = self.config.proxy_control_url.trim_end_matches('/');
        if service_url.is_empty() || control_url.is_empty() {
            return Err(RenderError::InvalidConfig(
                "Lighthouse service and proxy control URLs must be configured.".to_owned(),
            ));
        }

        let audit_timeout = self.config.audit_seconds as f64;
        let site_host = TargetHost::from_url(&context.url)
            .map_err(|err| RenderError::InvalidConfig(err.to_string()))?;

        let mut busy = false;

        let (audit_response, target_host) = loop {
            assert_active_mapped(liveness).await?;
            let usable = remaining_seconds(context, clock) - CLEANUP_RESERVE_SECONDS;
            if usable < audit_timeout {
                return Err(if busy {
                    RenderError::Busy
                } else {
                    RenderError::Fetch(Box::new(FetchFailure::new(FetchFailureKind::Timeout)))
                });
            }

            // Busy responses never start an audit; each admission gets a fresh proxy scope.
            let scope_body = serde_json::to_vec(&json!({ "siteHost": site_host }))
                .map_err(|err| RenderError::InvalidServiceResponse(err.to_string()))?;
            let scope_req = FetchRequest::new(format!("{control_url}/scopes"))
                .method("POST")
                .header("Content-Type", "application/json")
                .header("Accept", "application/json")
                .body(scope_body)
                .max_wire_bytes(MAX_CONTROL_BYTES)
                .max_decoded_bytes(MAX_CONTROL_BYTES)
                .timeout_seconds(CONTROL_REQUEST_TIMEOUT_SECONDS.min(usable));
            let scope_res = self.fetch_service(&scope_req, context).await?;
            let token = parse_scope_token(&scope_res.body)?;

            // Always revoke the proxy scope, even on error or cancellation.
            let attempt_outcome = self
                .run_scoped_audit(
                    service_url,
                    control_url,
                    &token,
                    url,
                    context,
                    options,
                    audit_timeout,
                    busy,
                    liveness,
                    clock,
                )
                .await;

            // Fail closed: a live scope is our proxy's fault, not the site's.
            self.release_scope(control_url, &token, context).await?;

            match attempt_outcome? {
                ScopedAttempt::Completed {
                    response,
                    target_host,
                } => {
                    break (response, target_host);
                }
                ScopedAttempt::Busy => {
                    busy = true;
                }
            }

            assert_active_mapped(liveness).await?;
            let wait_seconds = 1.0_f64
                .min(remaining_seconds(context, clock) - CLEANUP_RESERVE_SECONDS - audit_timeout);
            let wait_micros = (wait_seconds * 1_000_000.0).floor();
            if wait_micros < 1.0 {
                return Err(RenderError::Busy);
            }
            self.sleeper.sleep_micros(wait_micros as u64).await;
        };

        self.decode_audit_response(
            &audit_response.body,
            url,
            &site_host,
            target_host,
            context,
            clock,
        )
        .await
    }

    #[expect(
        clippy::too_many_arguments,
        reason = "passes scope, audit options, and runtime seams through the single guarded scope boundary"
    )]
    async fn run_scoped_audit(
        &self,
        service_url: &str,
        control_url: &str,
        token: &str,
        url: &str,
        context: &CheckContext,
        options: &LighthouseRenderOptions,
        audit_timeout: f64,
        busy: bool,
        liveness: &dyn AttemptLiveness,
        clock: &dyn Clock,
    ) -> Result<ScopedAttempt, RenderError> {
        assert_active_mapped(liveness).await?;
        if remaining_seconds(context, clock) - CLEANUP_RESERVE_SECONDS < audit_timeout {
            return Err(if busy {
                RenderError::Busy
            } else {
                RenderError::Fetch(Box::new(FetchFailure::new(FetchFailureKind::Timeout)))
            });
        }

        let payload = json!({
            "url": url,
            "options": options.to_json_value(),
            "proxyToken": token,
        });
        let audit_body = serde_json::to_vec(&payload)
            .map_err(|err| RenderError::InvalidServiceResponse(err.to_string()))?;
        let audit_req = FetchRequest::new(format!("{service_url}/lighthouse"))
            .method("POST")
            .header("Content-Type", "application/json")
            .header("Accept", "application/json")
            .body(audit_body)
            .max_wire_bytes(MAX_REPORT_BYTES)
            .max_decoded_bytes(MAX_REPORT_BYTES)
            .timeout_seconds(audit_timeout);

        let response = self.http.fetch(&audit_req, context).await?;
        if let Some(failure) = response.failure {
            if failure.kind == FetchFailureKind::HttpStatus && failure.status == Some(429) {
                return Ok(ScopedAttempt::Busy);
            }
            if failure.kind == FetchFailureKind::HttpStatus {
                if failure.status == Some(502) {
                    return Err(RenderError::AuditIncomplete);
                }
                let status = failure.status.unwrap_or(0);
                return Err(RenderError::InvalidServiceResponse(format!(
                    "Lighthouse service returned HTTP {status}."
                )));
            }
            return Err(map_service_failure(failure));
        }

        let parsed: Value = serde_json::from_slice(&response.body)
            .map_err(|err| RenderError::InvalidServiceResponse(err.to_string()))?;
        let mut captured_host: Option<String> = None;

        if let Some(obj) = parsed.as_object() {
            let has_runtime_error = obj.get("runtimeError").is_some_and(|v| !v.is_null());
            let target_status = obj.get("target_status_code").and_then(Value::as_i64);
            let has_error_status = target_status.is_some_and(|s| s >= 400);

            if has_runtime_error || has_error_status {
                let raw_host = obj
                    .get("target_host")
                    .and_then(Value::as_str)
                    .ok_or_else(|| {
                        RenderError::InvalidServiceResponse(
                            "Lighthouse returned no navigation host for a failed audit.".to_owned(),
                        )
                    })?;
                let normalized_host = TargetHost::normalize(raw_host)
                    .map_err(|err| RenderError::InvalidServiceResponse(err.to_string()))?;

                let remaining = remaining_seconds(context, clock);
                if remaining <= 0.0 {
                    return Err(RenderError::ServiceUnavailable);
                }
                let verdict_url = format!(
                    "{control_url}/scopes/{token}?host={}",
                    raw_urlencode(&normalized_host)
                );
                let verdict_req = FetchRequest::new(verdict_url)
                    .max_wire_bytes(MAX_CONTROL_BYTES)
                    .max_decoded_bytes(MAX_CONTROL_BYTES)
                    .timeout_seconds(CONTROL_REQUEST_TIMEOUT_SECONDS.min(remaining));
                let verdict_res = self.fetch_service(&verdict_req, context).await?;
                check_proxy_policy_verdict(&verdict_res.body, url, &normalized_host)?;
                captured_host = Some(normalized_host);
            }
        }

        Ok(ScopedAttempt::Completed {
            response: Box::new(response),
            target_host: captured_host,
        })
    }

    async fn release_scope(
        &self,
        control_url: &str,
        token: &str,
        context: &CheckContext,
    ) -> Result<(), RenderError> {
        let req = FetchRequest::new(format!("{control_url}/scopes/{token}"))
            .method("DELETE")
            .max_wire_bytes(MAX_CONTROL_BYTES)
            .max_decoded_bytes(MAX_CONTROL_BYTES)
            .timeout_seconds(CLEANUP_RESERVE_SECONDS);
        let res = self.http.fetch(&req, context).await?;
        if res.failure.is_some() {
            return Err(RenderError::ScopeReleaseFailed);
        }
        Ok(())
    }

    async fn fetch_service(
        &self,
        request: &FetchRequest,
        context: &CheckContext,
    ) -> Result<FetchResult, RenderError> {
        let result = self.http.fetch(request, context).await?;
        if let Some(failure) = result.failure {
            if !matches!(
                failure.kind,
                FetchFailureKind::Connect
                    | FetchFailureKind::Dns
                    | FetchFailureKind::Timeout
                    | FetchFailureKind::HttpStatus
            ) {
                return Err(RenderError::AuditFailed(Box::new(
                    LighthouseAuditFailure::incomplete(Some(format!(
                        "proxy control {}",
                        failure.kind.as_str()
                    ))),
                )));
            }
            return Err(map_service_failure(failure));
        }
        Ok(result)
    }

    async fn decode_audit_response(
        &self,
        body: &[u8],
        url: &str,
        site_host: &str,
        target_host: Option<String>,
        context: &CheckContext,
        clock: &dyn Clock,
    ) -> Result<LighthouseRenderReport, RenderError> {
        let decoded: Value = serde_json::from_slice(body)
            .map_err(|err| RenderError::InvalidServiceResponse(err.to_string()))?;
        let obj = decoded.as_object().ok_or_else(|| {
            RenderError::InvalidServiceResponse(
                "Lighthouse service returned an invalid report.".to_owned(),
            )
        })?;

        let load_timed_out = if let Some(flag) = obj.get("load_timed_out") {
            flag.as_bool().ok_or_else(|| {
                RenderError::InvalidServiceResponse(
                    "Invalid Lighthouse load timeout flag.".to_owned(),
                )
            })?
        } else {
            false
        };

        let target_status: Option<u16> = match obj.get("target_status_code") {
            None | Some(Value::Null) => None,
            Some(val) => {
                let code = val.as_i64().ok_or_else(|| {
                    RenderError::InvalidServiceResponse(
                        "Invalid Lighthouse target status.".to_owned(),
                    )
                })?;
                if !(100..=599).contains(&code) {
                    return Err(RenderError::InvalidServiceResponse(
                        "Invalid Lighthouse target status.".to_owned(),
                    ));
                }
                Some(code as u16)
            }
        };

        let target_port: Option<u16> = match obj.get("target_port") {
            None | Some(Value::Null) => None,
            Some(val) => {
                let port = val.as_i64().ok_or_else(|| {
                    RenderError::InvalidServiceResponse(
                        "Invalid Lighthouse target port.".to_owned(),
                    )
                })?;
                if !(1..=65535).contains(&port) {
                    return Err(RenderError::InvalidServiceResponse(
                        "Invalid Lighthouse target port.".to_owned(),
                    ));
                }
                Some(port as u16)
            }
        };

        if AvailabilityFailure::from_status(target_status).is_some() {
            let mut failure = FetchFailure::new(FetchFailureKind::HttpStatus);
            failure.status = target_status;
            return Err(RenderError::TargetAvailability {
                failure: Box::new(failure),
                tls_summary: None,
            });
        }

        if let Some(audit_failure) = obj.get("auditFailure") {
            return Err(RenderError::AuditFailed(Box::new(parse_audit_failure(
                audit_failure,
                self.config.audit_seconds,
            )?)));
        }

        if let Some(runtime_error) = obj.get("runtimeError").filter(|v| v.is_object()) {
            let code = runtime_error.get("code").and_then(Value::as_str);
            let mapped_kind = match code {
                Some(
                    "ERR_CERT_COMMON_NAME_INVALID"
                    | "ERR_CERT_DATE_INVALID"
                    | "ERR_CERT_AUTHORITY_INVALID"
                    | "ERR_SSL_PROTOCOL_ERROR",
                ) => Some(FetchFailureKind::Tls),
                Some("ERR_NAME_NOT_RESOLVED") => Some(FetchFailureKind::Dns),
                Some("ERR_CONNECTION_REFUSED") => Some(FetchFailureKind::Connect),
                Some("ERR_TIMED_OUT" | "ERR_CONNECTION_TIMED_OUT") => {
                    Some(FetchFailureKind::Timeout)
                }
                _ => None,
            };

            let Some(kind) = mapped_kind else {
                if code == Some("AUDIT_FAILED") {
                    return Err(RenderError::AuditIncomplete);
                }
                return Err(RenderError::AuditFailed(Box::new(parse_audit_failure(
                    runtime_error,
                    self.config.audit_seconds,
                )?)));
            };

            let mut tls_summary = None;
            if kind == FetchFailureKind::Tls {
                let host = match target_host {
                    Some(h) => h,
                    None => TargetHost::from_url(url)
                        .map_err(|err| RenderError::InvalidServiceResponse(err.to_string()))?,
                };
                let native_reason = tls_reason_from_native_error(code.unwrap_or_default());
                let mut resolved_summary =
                    tls_reason_summary(native_reason, &host, None, None, None);

                match (&self.certificates, target_port) {
                    (Some(cert_fetcher), Some(port)) => {
                        if remaining_seconds(context, clock)
                            >= TLS_DIAGNOSTICS_MIN_REMAINING_SECONDS
                        {
                            match cert_fetcher
                                .fetch_certificate(&host, port, Some(site_host))
                                .await
                            {
                                Ok(cert_result) => {
                                    resolved_summary = certificate_failure_summary(
                                        &cert_result,
                                        Some(native_reason),
                                    );
                                }
                                Err(err) => {
                                    tracing::info!(
                                        check_id = context.check_id,
                                        run_id = context.run_id,
                                        diagnostic_error = %err,
                                        "Certificate diagnostics failed; native navigation reason retained."
                                    );
                                }
                            }
                        }
                    }
                    _ => {
                        tracing::info!(
                            check_id = context.check_id,
                            run_id = context.run_id,
                            diagnostics_available = false,
                            native_reason = native_reason.as_str(),
                            summary = %resolved_summary.0,
                            "Certificate diagnostics unavailable; native TLS reason retained."
                        );
                    }
                }
                tls_summary = Some(resolved_summary);
            }

            return Err(RenderError::TargetAvailability {
                failure: Box::new(FetchFailure::new(kind)),
                tls_summary,
            });
        }

        let final_url = obj
            .get("finalDisplayedUrl")
            .and_then(Value::as_str)
            .or_else(|| obj.get("finalUrl").and_then(Value::as_str))
            .ok_or_else(|| {
                RenderError::InvalidServiceResponse(
                    "Lighthouse service returned an invalid report.".to_owned(),
                )
            })?
            .to_owned();

        Ok(LighthouseRenderReport {
            raw: obj.clone(),
            final_url,
            load_timed_out,
        })
    }
}

impl LighthouseRenderer for HttpChromiumRenderer {
    fn render<'a>(
        &'a self,
        url: &'a str,
        context: &'a CheckContext,
        options: &'a LighthouseRenderOptions,
        liveness: &'a dyn AttemptLiveness,
        clock: &'a dyn Clock,
    ) -> BoxFuture<'a, Result<LighthouseRenderReport, RenderError>> {
        Box::pin(self.render_inner(url, context, options, liveness, clock))
    }
}

enum ScopedAttempt {
    Completed {
        response: Box<FetchResult>,
        target_host: Option<String>,
    },
    Busy,
}

async fn assert_active_mapped(liveness: &dyn AttemptLiveness) -> Result<(), RenderError> {
    match liveness.assert_active().await {
        Ok(()) => Ok(()),
        Err(DbError::Cancelled) => Err(RenderError::Cancelled),
        Err(err) => Err(RenderError::Db(err)),
    }
}

fn remaining_seconds(context: &CheckContext, clock: &dyn Clock) -> f64 {
    let diff_ms = context.deadline.timestamp_millis() - clock.now().timestamp_millis();
    diff_ms as f64 / 1000.0
}

fn map_service_failure(failure: FetchFailure) -> RenderError {
    match failure.kind {
        FetchFailureKind::Connect | FetchFailureKind::Dns | FetchFailureKind::Timeout => {
            RenderError::ServiceUnavailable
        }
        FetchFailureKind::HttpStatus => {
            let status_text = failure.status.map(|s| s.to_string()).unwrap_or_default();
            RenderError::AuditFailed(Box::new(LighthouseAuditFailure::incomplete(Some(format!(
                "proxy control HTTP {status_text}"
            )))))
        }
        _ => RenderError::Fetch(Box::new(failure)),
    }
}

fn parse_scope_token(body: &[u8]) -> Result<String, RenderError> {
    let parsed: Value = serde_json::from_slice(body)
        .map_err(|err| RenderError::InvalidServiceResponse(err.to_string()))?;
    let token = parsed
        .as_object()
        .and_then(|o| o.get("token"))
        .and_then(Value::as_str);
    match token {
        Some(t) if t.len() == 64 && t.bytes().all(|b| matches!(b, b'0'..=b'9' | b'a'..=b'f')) => {
            Ok(t.to_owned())
        }
        _ => Err(RenderError::InvalidServiceResponse(
            "Proxy control returned an invalid scope.".to_owned(),
        )),
    }
}

fn check_proxy_policy_verdict(
    body: &[u8],
    url: &str,
    target_host: &str,
) -> Result<(), RenderError> {
    let parsed: Value = serde_json::from_slice(body)
        .map_err(|err| RenderError::InvalidServiceResponse(err.to_string()))?;
    let obj = parsed.as_object().ok_or_else(|| {
        RenderError::InvalidServiceResponse(
            "Proxy control returned an invalid policy verdict.".to_owned(),
        )
    })?;
    let blocked = obj
        .get("blockedTarget")
        .and_then(Value::as_bool)
        .ok_or_else(|| {
            RenderError::InvalidServiceResponse(
                "Proxy control returned an invalid policy verdict.".to_owned(),
            )
        })?;
    if !blocked {
        return Ok(());
    }

    let address = obj.get("targetAddress").and_then(Value::as_str);
    let class = obj.get("targetClass").and_then(Value::as_str);
    let (Some(address), Some(class)) = (address, class) else {
        return Err(RenderError::InvalidServiceResponse(
            "Proxy control returned no typed refusal cause.".to_owned(),
        ));
    };

    let original_host = TargetHost::from_url(url)
        .map_err(|err| RenderError::InvalidServiceResponse(err.to_string()))?;
    let mut failure = FetchFailure::new(FetchFailureKind::PrivateTarget);
    failure.target_address = if address.is_empty() {
        None
    } else {
        Some(address.to_owned())
    };
    failure.target_class = Some(class.to_owned());
    failure.redirected = target_host != original_host;
    Err(RenderError::Fetch(Box::new(failure)))
}

pub fn parse_audit_failure(
    value: &Value,
    max_audit_seconds: i64,
) -> Result<LighthouseAuditFailure, RenderError> {
    let obj = value.as_object().ok_or_else(|| {
        RenderError::InvalidServiceResponse("Invalid Lighthouse failure code.".to_owned())
    })?;
    let code = obj
        .get("code")
        .and_then(Value::as_str)
        .and_then(|s| s.parse::<LighthouseFailureCode>().ok())
        .ok_or_else(|| {
            RenderError::InvalidServiceResponse("Invalid Lighthouse failure code.".to_owned())
        })?;

    let last_unrecognised_event = if let Some(raw_event) = obj.get("last_unrecognised_event") {
        let s = raw_event.as_str().ok_or_else(|| {
            RenderError::InvalidServiceResponse("Invalid Lighthouse unrecognised event.".to_owned())
        })?;
        if !is_valid_unrecognised_event(s) {
            return Err(RenderError::InvalidServiceResponse(
                "Invalid Lighthouse unrecognised event.".to_owned(),
            ));
        }
        Some(s.to_owned())
    } else {
        None
    };

    let stage = match obj.get("stage") {
        None | Some(Value::Null) => None,
        Some(val) => {
            let s = val.as_str().ok_or_else(|| {
                RenderError::InvalidServiceResponse("Invalid Lighthouse failure stage.".to_owned())
            })?;
            if !VALID_STAGES.contains(&s) {
                return Err(RenderError::InvalidServiceResponse(
                    "Invalid Lighthouse failure stage.".to_owned(),
                ));
            }
            Some(s.to_owned())
        }
    };

    let diagnostic = match obj.get("message") {
        None | Some(Value::Null) => None,
        Some(val) => {
            let s = val.as_str().ok_or_else(|| {
                RenderError::InvalidServiceResponse(
                    "Invalid Lighthouse failure message.".to_owned(),
                )
            })?;
            if s.chars().count() > 500 {
                return Err(RenderError::InvalidServiceResponse(
                    "Invalid Lighthouse failure message.".to_owned(),
                ));
            }
            Some(s.to_owned())
        }
    };

    let budget_seconds = match obj.get("budgetSeconds") {
        None | Some(Value::Null) => {
            if code == LighthouseFailureCode::AuditBudgetExceeded {
                return Err(RenderError::InvalidServiceResponse(
                    "Invalid Lighthouse audit budget.".to_owned(),
                ));
            }
            None
        }
        Some(val) => {
            if code != LighthouseFailureCode::AuditBudgetExceeded {
                return Err(RenderError::InvalidServiceResponse(
                    "Unexpected Lighthouse audit budget.".to_owned(),
                ));
            }
            let seconds = val.as_i64().ok_or_else(|| {
                RenderError::InvalidServiceResponse("Invalid Lighthouse audit budget.".to_owned())
            })?;
            if seconds <= 0 {
                return Err(RenderError::InvalidServiceResponse(
                    "Invalid Lighthouse audit budget.".to_owned(),
                ));
            }
            Some(seconds)
        }
    };

    let mut stage_seconds = BTreeMap::new();
    if let Some(raw_stages) = obj.get("stageSeconds") {
        let stage_obj = raw_stages.as_object().ok_or_else(|| {
            RenderError::InvalidServiceResponse("Invalid Lighthouse stage seconds.".to_owned())
        })?;
        for (key, val) in stage_obj {
            if !VALID_STAGES.contains(&key.as_str()) {
                return Err(RenderError::InvalidServiceResponse(
                    "Invalid Lighthouse stage seconds.".to_owned(),
                ));
            }
            let secs = val.as_i64().ok_or_else(|| {
                RenderError::InvalidServiceResponse("Invalid Lighthouse stage seconds.".to_owned())
            })?;
            if secs < 0 || secs > max_audit_seconds {
                return Err(RenderError::InvalidServiceResponse(
                    "Invalid Lighthouse stage seconds.".to_owned(),
                ));
            }
            stage_seconds.insert(key.clone(), secs);
        }
    }

    Ok(LighthouseAuditFailure {
        code,
        stage,
        diagnostic,
        budget_seconds,
        last_unrecognised_event,
        stage_seconds,
    })
}

fn is_valid_unrecognised_event(s: &str) -> bool {
    if s.is_empty() || s.chars().count() > 64 {
        return false;
    }
    let bytes = s.as_bytes();
    bytes[0].is_ascii_alphabetic()
        && bytes[1..]
            .iter()
            .all(|b| b.is_ascii_alphabetic() || matches!(b, b' ' | b'_' | b'-'))
}

pub fn tls_reason_from_native_error(error: &str) -> TlsFailureReason {
    let lower = error.to_ascii_lowercase();
    if lower.contains("did not match expected")
        || lower.contains("no alternative certificate subject name")
        || lower.contains("hostname mismatch")
        || lower.contains("err_cert_common_name_invalid")
    {
        TlsFailureReason::NameMismatch
    } else if lower.contains("err_cert_date_invalid") {
        TlsFailureReason::DateInvalid
    } else if lower.contains("certificate has expired") {
        TlsFailureReason::Expired
    } else if lower.contains("certificate is not yet valid") {
        TlsFailureReason::NotYetValid
    } else if lower.contains("self-signed certificate") || lower.contains("self signed certificate")
    {
        TlsFailureReason::SelfSigned
    } else if lower.contains("unable to get local issuer certificate")
        || lower.contains("unable to verify the first certificate")
        || lower.contains("unable to verify first certificate")
        || lower.contains("err_cert_authority_invalid")
    {
        TlsFailureReason::IncompleteChain
    } else {
        TlsFailureReason::Handshake
    }
}

fn raw_urlencode(input: &str) -> String {
    let mut out = String::with_capacity(input.len());
    for byte in input.bytes() {
        if byte.is_ascii_alphanumeric() || matches!(byte, b'-' | b'.' | b'_' | b'~') {
            out.push(byte as char);
        } else {
            use std::fmt::Write;
            let _ = write!(out, "%{byte:02X}");
        }
    }
    out
}

fn first_non_empty_env(names: &[&str]) -> Option<String> {
    for name in names {
        if let Ok(val) = std::env::var(name) {
            let trimmed = val.trim();
            if !trimmed.is_empty() {
                return Some(trimmed.to_owned());
            }
        }
    }
    None
}
