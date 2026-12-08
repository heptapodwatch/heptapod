use std::borrow::Cow;
use std::collections::{HashMap, VecDeque};
use std::fmt;
use std::io::{self, Write};
use std::net::{IpAddr, SocketAddr};
use std::path::PathBuf;
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};

use bytes::Bytes;
use chrono::Utc;
use flate2::write::{DeflateDecoder, GzDecoder, ZlibDecoder};
use heptapod_core::{
    CheckContext, ConnectionFailureReason, FetchFailure, FetchFailureKind, TlsFailureReason,
};
use http::header::{HeaderName, HeaderValue};
use http::{Method, Request, StatusCode, Uri};
use http_body_util::{BodyExt, Full};
use hyper_util::rt::{TokioExecutor, TokioIo};
use rustls::RootCertStore;
use rustls_pki_types::ServerName;
use serde::{Deserialize, Serialize};
use tokio::net::TcpStream;
use tokio::time::{Instant as TokioInstant, timeout_at};
use tokio_rustls::TlsConnector;
use url::Url;

use crate::policy::{
    PolicyError, ResolveError, ScopeError, TargetAddressPolicy, TargetAddressScope, TargetHost,
    TargetResolver,
};
use crate::tls::{
    CertificateInfo, TlsConfigError, build_verified_tls_config, classify_rustls_error,
    load_root_store,
};

const MAX_CONNECT_TIMEOUT: Duration = Duration::from_secs(10);
const MIN_REMAINING_BUDGET: Duration = Duration::from_millis(1);
const MAX_TRACKED_SCOPES: usize = 1024;
const DEFAULT_MAX_WIRE_BYTES: usize = 1_048_576;
const DEFAULT_MAX_DECODED_BYTES: usize = 1_048_576;
const DEFAULT_MAX_REDIRECTS: usize = 5;

#[derive(Debug, Clone, thiserror::Error)]
pub enum HttpConfigError {
    #[error("Outbound HTTP requires an absolute HTTP(S) URL without credentials: {0}")]
    InvalidUrl(String),
    #[error("Invalid outbound HTTP limits: {0}")]
    InvalidLimits(String),
    #[error("Invalid accepted HTTP status: {0}")]
    InvalidAcceptedStatus(u16),
    #[error("Invalid redirect configuration: {0}")]
    InvalidRedirectConfig(String),
    #[error("Invalid outbound HTTP CA file: {0}")]
    InvalidCaFile(String),
    #[error("Invalid additional request delay: {0}ms")]
    InvalidPacingDelay(u64),
    #[error("Paced HTTP batches are bounded to {max} requests (got {count})")]
    BatchTooLarge { count: usize, max: usize },
    #[error(transparent)]
    TlsConfig(#[from] TlsConfigError),
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum RedirectPolicy {
    Off,
    Operator,
    Untrusted,
}

pub struct PublicRequestProfile;

impl PublicRequestProfile {
    pub fn headers(version: &str) -> Vec<(String, String)> {
        vec![
            (
                "User-Agent".to_owned(),
                format!("HeptapodBot/{version} (+https://heptapod.watch/bot)"),
            ),
            (
                "Accept".to_owned(),
                "text/html,application/xhtml+xml;q=0.9,*/*;q=0.8".to_owned(),
            ),
            (
                "Accept-Language".to_owned(),
                "en,de;q=0.9,*;q=0.5".to_owned(),
            ),
        ]
    }
}

/// Exact 10 cURL-compatible transfer timing metrics recorded per hop.
#[derive(Debug, Default, Clone, Copy, PartialEq, Serialize, Deserialize)]
pub struct TransferTiming {
    pub namelookup_time: f64,
    pub connect_time: f64,
    pub appconnect_time: f64,
    pub pretransfer_time: f64,
    pub starttransfer_time: f64,
    pub redirect_time: f64,
    pub total_time: f64,
    pub header_size: u64,
    pub size_download: u64,
    pub speed_download: f64,
}

impl TransferTiming {
    /// Restores pre-connect DNS resolution time into the cumulative timing markers.
    pub fn with_dns_time(mut self, dns_seconds: f64) -> Self {
        if dns_seconds == 0.0 {
            return self;
        }
        self.namelookup_time += dns_seconds;
        if self.connect_time > 0.0 {
            self.connect_time = (self.connect_time + dns_seconds).max(0.0);
        }
        if self.appconnect_time > 0.0 {
            self.appconnect_time = (self.appconnect_time + dns_seconds).max(0.0);
        }
        if self.pretransfer_time > 0.0 {
            self.pretransfer_time = (self.pretransfer_time + dns_seconds).max(0.0);
        }
        if self.starttransfer_time > 0.0 {
            self.starttransfer_time = (self.starttransfer_time + dns_seconds).max(0.0);
        }
        if self.total_time > 0.0 {
            self.total_time = (self.total_time + dns_seconds).max(0.0);
        }
        self
    }
}

#[derive(Clone)]
pub struct FetchRequest {
    pub url: String,
    pub method: String,
    pub headers: Vec<(String, Vec<String>)>,
    pub body: Option<Vec<u8>>,
    pub max_wire_bytes: usize,
    pub max_decoded_bytes: usize,
    pub redirects: RedirectPolicy,
    pub max_redirects: usize,
    pub site_host: Option<String>,
    pub timeout_seconds: Option<f64>,
    pub accepted_statuses: Option<Vec<u16>>,
    pub strict_redirects: bool,
    pub with_certificate_info: bool,
    pub public_targets_only: bool,
    pub refusal_is_finding: bool,
}

impl fmt::Debug for FetchRequest {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        // Deliberately omit url, headers, and body to avoid logging secrets.
        f.debug_struct("FetchRequest")
            .field("method", &self.method)
            .field("redirects", &self.redirects)
            .field("max_redirects", &self.max_redirects)
            .field("max_wire_bytes", &self.max_wire_bytes)
            .field("max_decoded_bytes", &self.max_decoded_bytes)
            .finish()
    }
}

impl FetchRequest {
    pub fn new(url: impl Into<String>) -> Self {
        Self {
            url: url.into(),
            method: "GET".to_owned(),
            headers: Vec::new(),
            body: None,
            max_wire_bytes: DEFAULT_MAX_WIRE_BYTES,
            max_decoded_bytes: DEFAULT_MAX_DECODED_BYTES,
            redirects: RedirectPolicy::Off,
            max_redirects: DEFAULT_MAX_REDIRECTS,
            site_host: None,
            timeout_seconds: None,
            accepted_statuses: None,
            strict_redirects: true,
            with_certificate_info: false,
            public_targets_only: false,
            refusal_is_finding: false,
        }
    }

    pub fn method(mut self, method: impl Into<String>) -> Self {
        self.method = method.into();
        self
    }

    pub fn header(mut self, name: impl Into<String>, value: impl Into<String>) -> Self {
        self.headers.push((name.into(), vec![value.into()]));
        self
    }

    pub fn headers_multi(mut self, name: impl Into<String>, values: Vec<String>) -> Self {
        self.headers.push((name.into(), values));
        self
    }

    pub fn body(mut self, body: impl Into<Vec<u8>>) -> Self {
        self.body = Some(body.into());
        self
    }

    pub fn max_wire_bytes(mut self, bytes: usize) -> Self {
        self.max_wire_bytes = bytes;
        self
    }

    pub fn max_decoded_bytes(mut self, bytes: usize) -> Self {
        self.max_decoded_bytes = bytes;
        self
    }

    pub fn redirects(mut self, policy: RedirectPolicy) -> Self {
        self.redirects = policy;
        self
    }

    pub fn max_redirects(mut self, max: usize) -> Self {
        self.max_redirects = max;
        self
    }

    pub fn site_host(mut self, host: impl Into<String>) -> Self {
        self.site_host = Some(host.into());
        self
    }

    pub fn timeout_seconds(mut self, seconds: f64) -> Self {
        self.timeout_seconds = Some(seconds);
        self
    }

    pub fn accepted_statuses(mut self, statuses: Vec<u16>) -> Self {
        self.accepted_statuses = Some(statuses);
        self
    }

    pub fn strict_redirects(mut self, strict: bool) -> Self {
        self.strict_redirects = strict;
        self
    }

    pub fn with_certificate_info(mut self, enabled: bool) -> Self {
        self.with_certificate_info = enabled;
        self
    }

    pub fn public_targets_only(mut self, enabled: bool) -> Self {
        self.public_targets_only = enabled;
        self
    }

    pub fn refusal_is_finding(mut self, enabled: bool) -> Self {
        self.refusal_is_finding = enabled;
        self
    }

    pub fn accepts_status(&self, status: u16) -> bool {
        match &self.accepted_statuses {
            None => (200..300).contains(&status),
            Some(list) => list.contains(&status),
        }
    }

    pub fn validate(&self) -> Result<Url, HttpConfigError> {
        let parsed =
            Url::parse(&self.url).map_err(|err| HttpConfigError::InvalidUrl(err.to_string()))?;
        if !matches!(parsed.scheme(), "http" | "https") {
            return Err(HttpConfigError::InvalidUrl(
                "scheme must be http or https".to_owned(),
            ));
        }
        if parsed.host_str().is_none() {
            return Err(HttpConfigError::InvalidUrl("URL missing host".to_owned()));
        }
        if !parsed.username().is_empty() || parsed.password().is_some() {
            return Err(HttpConfigError::InvalidUrl(
                "URL must not contain credentials".to_owned(),
            ));
        }
        if self.max_wire_bytes == 0 || self.max_decoded_bytes == 0 {
            return Err(HttpConfigError::InvalidLimits(
                "byte limits must be >= 1".to_owned(),
            ));
        }
        if let Some(t) = self.timeout_seconds
            && (!t.is_finite() || t <= 0.0)
        {
            return Err(HttpConfigError::InvalidLimits(
                "timeout_seconds must be finite and positive".to_owned(),
            ));
        }
        if let Some(statuses) = &self.accepted_statuses {
            for &status in statuses {
                if !(100..=599).contains(&status) {
                    return Err(HttpConfigError::InvalidAcceptedStatus(status));
                }
            }
        }
        if self.redirects == RedirectPolicy::Untrusted
            && self.site_host.is_none()
            && !self.public_targets_only
        {
            return Err(HttpConfigError::InvalidRedirectConfig(
                "Untrusted HTTP requires the operator site host.".to_owned(),
            ));
        }
        if self.public_targets_only
            && (self.redirects != RedirectPolicy::Untrusted || self.site_host.is_some())
        {
            return Err(HttpConfigError::InvalidRedirectConfig(
                "Public-only HTTP cannot trust an operator site host.".to_owned(),
            ));
        }
        if self.refusal_is_finding && self.redirects != RedirectPolicy::Untrusted {
            return Err(HttpConfigError::InvalidRedirectConfig(
                "Only untrusted discovered targets can report a policy refusal as a finding."
                    .to_owned(),
            ));
        }
        Ok(parsed)
    }
}

#[derive(Clone, Serialize, Deserialize)]
pub struct FetchResult {
    pub status: Option<u16>,
    pub body: Vec<u8>,
    pub headers: Vec<(String, Vec<String>)>,
    pub failure: Option<FetchFailure>,
    pub transfers: Vec<TransferTiming>,
    pub effective_url: Option<String>,
    pub certificate: Option<CertificateInfo>,
    pub certificate_unavailable_reason: Option<String>,
}

impl fmt::Debug for FetchResult {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("FetchResult")
            .field("status", &self.status)
            .field("failure", &self.failure)
            .finish()
    }
}

impl FetchResult {
    pub fn from_failure(failure: FetchFailure, transfers: Vec<TransferTiming>) -> Self {
        Self {
            status: failure.status,
            body: Vec::new(),
            headers: Vec::new(),
            failure: Some(failure),
            transfers,
            effective_url: None,
            certificate: None,
            certificate_unavailable_reason: None,
        }
    }

    pub fn is_ok(&self) -> bool {
        self.failure.is_none()
    }

    pub fn body_text(&self) -> Cow<'_, str> {
        String::from_utf8_lossy(&self.body)
    }

    pub fn header_values(&self, name: &str) -> Vec<&str> {
        self.headers
            .iter()
            .filter(|(k, _)| k.eq_ignore_ascii_case(name))
            .flat_map(|(_, vals)| vals.iter().map(String::as_str))
            .collect()
    }

    pub fn header_line(&self, name: &str) -> Option<String> {
        let vals = self.header_values(name);
        if vals.is_empty() {
            None
        } else {
            Some(vals.join(", "))
        }
    }
}

#[derive(Debug, Clone)]
pub struct GuardedHttpClientConfig {
    pub version: String,
    pub ca_file: Option<PathBuf>,
}

impl Default for GuardedHttpClientConfig {
    fn default() -> Self {
        Self {
            version: "0.1.0".to_owned(),
            ca_file: None,
        }
    }
}

impl GuardedHttpClientConfig {
    pub fn from_env() -> Self {
        let version = std::env::var("HEPTAPOD_VERSION")
            .ok()
            .filter(|v| !v.trim().is_empty())
            .unwrap_or_else(|| "0.1.0".to_owned());
        let ca_file = std::env::var("CERTIFICATE_HEALTH_CA_FILE")
            .ok()
            .filter(|v| !v.trim().is_empty())
            .map(PathBuf::from);
        Self { version, ca_file }
    }
}

#[derive(Default)]
struct ScopeRegistry {
    map: HashMap<[u8; 16], Arc<TargetAddressScope>>,
    order: VecDeque<[u8; 16]>,
}

impl ScopeRegistry {
    fn get_or_insert(&mut self, claim_token: [u8; 16]) -> Arc<TargetAddressScope> {
        if let Some(existing) = self.map.get(&claim_token) {
            return Arc::clone(existing);
        }
        if self.map.len() >= MAX_TRACKED_SCOPES
            && let Some(oldest) = self.order.pop_front()
        {
            self.map.remove(&oldest);
        }
        let scope = Arc::new(TargetAddressScope::new());
        self.map.insert(claim_token, Arc::clone(&scope));
        self.order.push_back(claim_token);
        scope
    }

    fn evict(&mut self, claim_token: [u8; 16]) {
        self.map.remove(&claim_token);
        self.order.retain(|t| t != &claim_token);
    }
}

pub struct GuardedHttpClient {
    resolver: Arc<dyn TargetResolver>,
    policy: Arc<TargetAddressPolicy>,
    config: GuardedHttpClientConfig,
    scopes: Mutex<ScopeRegistry>,
}

impl GuardedHttpClient {
    pub fn new(
        resolver: Arc<dyn TargetResolver>,
        policy: Arc<TargetAddressPolicy>,
        config: GuardedHttpClientConfig,
    ) -> Self {
        Self {
            resolver,
            policy,
            config,
            scopes: Mutex::new(ScopeRegistry::default()),
        }
    }

    pub fn policy(&self) -> &Arc<TargetAddressPolicy> {
        &self.policy
    }

    pub fn resolver(&self) -> &Arc<dyn TargetResolver> {
        &self.resolver
    }

    pub fn scope_for_context(&self, context: &CheckContext) -> Arc<TargetAddressScope> {
        if let Ok(mut guard) = self.scopes.lock() {
            guard.get_or_insert(*context.claim_token.as_bytes())
        } else {
            Arc::new(TargetAddressScope::new())
        }
    }

    pub fn evict_scope(&self, context: &CheckContext) {
        if let Ok(mut guard) = self.scopes.lock() {
            guard.evict(*context.claim_token.as_bytes());
        }
    }

    pub async fn fetch(
        &self,
        request: &FetchRequest,
        context: &CheckContext,
    ) -> Result<FetchResult, HttpConfigError> {
        let scope = self.scope_for_context(context);
        self.fetch_with_scope(request, context, &scope).await
    }

    pub async fn fetch_with_scope(
        &self,
        request: &FetchRequest,
        context: &CheckContext,
        scope: &TargetAddressScope,
    ) -> Result<FetchResult, HttpConfigError> {
        let mut hop = match self.prepare_hop(request.clone(), context)? {
            Ok(hop) => hop,
            Err(result) => return Ok(result),
        };

        let deadline = compute_request_deadline(context, request.timeout_seconds);

        loop {
            let pinned = match self.resolve_hop(&hop, scope, deadline).await {
                Ok(pinned) => pinned,
                Err(failure) => {
                    record_policy_refusal(context, &hop.request, &failure);
                    return Ok(FetchResult::from_failure(*failure, hop.transfers));
                }
            };

            match self
                .execute_pinned_hop(hop, pinned, deadline, context)
                .await
            {
                HopStep::Redirect(next_hop) => {
                    hop = next_hop;
                }
                HopStep::Finished(result) => return Ok(result),
            }
        }
    }

    pub(crate) fn prepare_hop(
        &self,
        request: FetchRequest,
        context: &CheckContext,
    ) -> Result<Result<HopExecution, FetchResult>, HttpConfigError> {
        let initial_url = request.validate()?;

        // Validate CA file eagerly so malformed operator CA always fails loud as config error.
        let root_store = load_root_store(self.config.ca_file.as_deref())
            .map_err(|err| HttpConfigError::InvalidCaFile(err.to_string()))?;

        if let Err(failure) = validate_configured_headers(&request.headers) {
            return Ok(Err(FetchResult::from_failure(*failure, Vec::new())));
        }

        if Method::from_bytes(request.method.as_bytes()).is_err() {
            let mut failure = FetchFailure::new(FetchFailureKind::InvalidRequest);
            failure.exception_class = Some("InvalidArgumentException".to_owned());
            return Ok(Err(FetchResult::from_failure(failure, Vec::new())));
        }

        let site_host = if request.redirects == RedirectPolicy::Untrusted {
            match &request.site_host {
                Some(h) => match TargetHost::normalize(h) {
                    Ok(norm) => Some(norm),
                    Err(_) => {
                        let mut failure = FetchFailure::new(FetchFailureKind::InvalidRequest);
                        failure.exception_class = Some("InvalidArgumentException".to_owned());
                        return Ok(Err(FetchResult::from_failure(failure, Vec::new())));
                    }
                },
                None => None,
            }
        } else {
            match TargetHost::from_url(&request.url) {
                Ok(norm) => Some(norm),
                Err(_) => {
                    let mut failure = FetchFailure::new(FetchFailureKind::InvalidRequest);
                    failure.exception_class = Some("InvalidArgumentException".to_owned());
                    return Ok(Err(FetchResult::from_failure(failure, Vec::new())));
                }
            }
        };

        let baseline_url = if request.redirects == RedirectPolicy::Untrusted {
            Url::parse(&context.url).unwrap_or_else(|_| initial_url.clone())
        } else {
            initial_url.clone()
        };
        let baseline_origin = origin_of(&baseline_url).unwrap_or_default();

        let method = request.method.to_ascii_uppercase();
        let body = request.body.clone().unwrap_or_default();

        Ok(Ok(HopExecution {
            request,
            current_url: initial_url,
            method,
            body,
            baseline_origin,
            stripped: false,
            hop_count: 0,
            site_host,
            transfers: Vec::new(),
            root_store,
        }))
    }

    pub(crate) async fn resolve_hop(
        &self,
        hop: &HopExecution,
        scope: &TargetAddressScope,
        deadline: Instant,
    ) -> Result<PinnedHop, Box<FetchFailure>> {
        let redirected = hop.hop_count > 0;

        if !matches!(hop.current_url.scheme(), "http" | "https") {
            let mut failure = FetchFailure::new(FetchFailureKind::PrivateTarget);
            failure.target_class = Some("unsupported_scheme".to_owned());
            failure.redirected = redirected;
            return Err(Box::new(failure));
        }
        if !hop.current_url.username().is_empty() || hop.current_url.password().is_some() {
            let mut failure = FetchFailure::new(FetchFailureKind::PrivateTarget);
            failure.target_class = Some("credentials".to_owned());
            failure.redirected = redirected;
            return Err(Box::new(failure));
        }

        let raw_host = hop.current_url.host_str().ok_or_else(|| {
            let mut failure = FetchFailure::new(FetchFailureKind::InvalidRequest);
            failure.exception_class = Some("InvalidArgumentException".to_owned());
            Box::new(failure)
        })?;
        let normalized_host = TargetHost::normalize(raw_host).map_err(|_| {
            let mut failure = FetchFailure::new(FetchFailureKind::InvalidRequest);
            failure.exception_class = Some("InvalidArgumentException".to_owned());
            Box::new(failure)
        })?;

        if let Err(mut failure) = self.policy.assert_host_allowed(&normalized_host) {
            failure.redirected = redirected;
            return Err(failure);
        }

        let remaining = deadline.saturating_duration_since(Instant::now());
        if remaining < MIN_REMAINING_BUDGET {
            return Err(Box::new(FetchFailure::new(FetchFailureKind::Timeout)));
        }

        let resolution = scope
            .resolve_and_verify(
                &normalized_host,
                hop.site_host.as_deref(),
                hop.request.public_targets_only,
                self.resolver.as_ref(),
                &self.policy,
                Some(deadline),
            )
            .await
            .map_err(|err| match err {
                ScopeError::Resolve(ResolveError::Timeout) => {
                    Box::new(FetchFailure::new(FetchFailureKind::Timeout))
                }
                ScopeError::Resolve(ResolveError::DnsFailed(_)) => {
                    let mut f = FetchFailure::new(FetchFailureKind::Dns);
                    f.exception_class = Some("TargetResolutionException".to_owned());
                    Box::new(f)
                }
                ScopeError::PolicyRefused(mut failure) => {
                    failure.redirected = redirected;
                    failure
                }
            })?;

        let port = hop.current_url.port_or_known_default().unwrap_or(
            if hop.current_url.scheme() == "https" {
                443
            } else {
                80
            },
        );

        Ok(PinnedHop {
            normalized_host,
            port,
            addresses: resolution.addresses,
            dns_seconds: resolution.dns_seconds,
        })
    }

    pub(crate) async fn execute_pinned_hop(
        &self,
        mut hop: HopExecution,
        pinned: PinnedHop,
        deadline: Instant,
        context: &CheckContext,
    ) -> HopStep {
        let now = Instant::now();
        if deadline.saturating_duration_since(now) < MIN_REMAINING_BUDGET {
            let failure = FetchFailure::new(FetchFailureKind::Timeout);
            return HopStep::Finished(FetchResult::from_failure(failure, hop.transfers));
        }

        let current_origin = origin_of(&hop.current_url).unwrap_or_default();
        hop.stripped = hop.stripped || current_origin != hop.baseline_origin;

        let authority = format_authority(&pinned.normalized_host, &hop.current_url);
        let is_https = hop.current_url.scheme() == "https";
        let tls_target = if is_https {
            Some(format!("https://{authority}"))
        } else {
            None
        };

        let request_headers = build_hop_headers(
            &hop.request.headers,
            &self.config.version,
            &authority,
            hop.stripped,
            &hop.body,
        );

        let req_start = Instant::now();
        let hop_outcome = self
            .send_single_http_request(
                &hop,
                &pinned,
                &authority,
                is_https,
                tls_target,
                request_headers,
                deadline,
            )
            .await;

        let response = match hop_outcome {
            Ok(resp) => resp,
            Err(failure) => {
                if failure.kind == FetchFailureKind::TooLarge {
                    // Match cURL on_stats: a body-size abort after headers still records a transfer sample.
                    hop.transfers.push(TransferTiming {
                        namelookup_time: pinned.dns_seconds,
                        total_time: req_start.elapsed().as_secs_f64().max(pinned.dns_seconds),
                        ..TransferTiming::default()
                    });
                }
                record_policy_refusal(context, &hop.request, &failure);
                return HopStep::Finished(FetchResult::from_failure(*failure, hop.transfers));
            }
        };

        hop.transfers.push(response.timing);

        if response.too_large {
            let failure = *too_large_failure(response.status);
            record_policy_refusal(context, &hop.request, &failure);
            let mut result = FetchResult::from_failure(failure, hop.transfers);
            result.headers = response.headers;
            return HopStep::Finished(result);
        }

        let should_follow = hop.request.redirects != RedirectPolicy::Off
            && hop.request.max_redirects > 0
            && is_redirect_status(response.status);

        if should_follow && let Some(location) = first_header_value(&response.headers, "location") {
            return self.handle_redirect(hop, response.status, location, context);
        }

        let effective_url = hop.current_url.to_string();
        let (certificate, certificate_unavailable_reason) = if hop.request.with_certificate_info {
            if !effective_url.starts_with("https://") {
                (None, Some("not_https".to_owned()))
            } else if let Some(der) = response.leaf_cert_der.as_deref() {
                match CertificateInfo::from_der(der) {
                    Some(info) => (Some(info), None),
                    None => (None, Some("invalid_certificate_info".to_owned())),
                }
            } else {
                (None, Some("not_available".to_owned()))
            }
        } else {
            (None, None)
        };

        let accepted = hop.request.accepts_status(response.status);
        if accepted {
            HopStep::Finished(FetchResult {
                status: Some(response.status),
                body: response.body,
                headers: response.headers,
                failure: None,
                transfers: hop.transfers,
                effective_url: Some(effective_url),
                certificate,
                certificate_unavailable_reason,
            })
        } else {
            let mut failure = FetchFailure::new(FetchFailureKind::HttpStatus);
            failure.status = Some(response.status);
            HopStep::Finished(FetchResult {
                status: Some(response.status),
                body: Vec::new(),
                headers: Vec::new(),
                failure: Some(failure),
                transfers: hop.transfers,
                effective_url: None,
                certificate: None,
                certificate_unavailable_reason,
            })
        }
    }

    fn handle_redirect(
        &self,
        mut hop: HopExecution,
        status: u16,
        location: &str,
        context: &CheckContext,
    ) -> HopStep {
        if hop.hop_count >= hop.request.max_redirects {
            let mut failure = FetchFailure::new(FetchFailureKind::TooManyRedirects);
            failure.status = Some(status);
            failure.exception_class = Some("TooManyRedirectsException".to_owned());
            return HopStep::Finished(FetchResult::from_failure(failure, hop.transfers));
        }

        let next_url = match hop.current_url.join(location.trim()) {
            Ok(url) => url,
            Err(_) => {
                let mut failure = FetchFailure::new(FetchFailureKind::RedirectBlocked);
                failure.status = Some(status);
                record_policy_refusal(context, &hop.request, &failure);
                return HopStep::Finished(FetchResult::from_failure(failure, hop.transfers));
            }
        };

        if !matches!(next_url.scheme(), "http" | "https") {
            let mut failure = FetchFailure::new(FetchFailureKind::RedirectBlocked);
            failure.status = Some(status);
            record_policy_refusal(context, &hop.request, &failure);
            return HopStep::Finished(FetchResult::from_failure(failure, hop.transfers));
        }

        if !next_url.username().is_empty() || next_url.password().is_some() {
            let mut failure = FetchFailure::new(FetchFailureKind::PrivateTarget);
            failure.target_class = Some("credentials".to_owned());
            failure.redirected = true;
            record_policy_refusal(context, &hop.request, &failure);
            return HopStep::Finished(FetchResult::from_failure(failure, hop.transfers));
        }

        let from_origin = origin_of(&hop.current_url).unwrap_or_default();
        let to_origin = origin_of(&next_url).unwrap_or_default();
        if !hop.body.is_empty() && from_origin != to_origin {
            let failure = FetchFailure::new(FetchFailureKind::RedirectBlocked);
            record_policy_refusal(context, &hop.request, &failure);
            return HopStep::Finished(FetchResult::from_failure(failure, hop.transfers));
        }

        let rewrite_to_get =
            status == 303 || (!hop.request.strict_redirects && matches!(status, 301 | 302));
        if rewrite_to_get && hop.method != "GET" && hop.method != "HEAD" {
            hop.method = "GET".to_owned();
            hop.body.clear();
        }

        hop.hop_count += 1;
        hop.current_url = next_url;
        HopStep::Redirect(hop)
    }

    #[expect(clippy::too_many_arguments)]
    async fn send_single_http_request(
        &self,
        hop: &HopExecution,
        pinned: &PinnedHop,
        authority: &str,
        is_https: bool,
        tls_target: Option<String>,
        request_headers: Vec<(String, String)>,
        deadline: Instant,
    ) -> Result<RawHttpResponse, Box<FetchFailure>> {
        let hop_start = Instant::now();
        let remaining = deadline.saturating_duration_since(hop_start);
        if remaining < MIN_REMAINING_BUDGET {
            return Err(Box::new(FetchFailure::new(FetchFailureKind::Timeout)));
        }
        let connect_deadline = hop_start + remaining.min(MAX_CONNECT_TIMEOUT);

        let tcp_stream =
            connect_pinned_tcp(&pinned.addresses, pinned.port, connect_deadline).await?;
        let connect_time = hop_start.elapsed().as_secs_f64().max(1e-9);

        let method = Method::from_bytes(hop.method.as_bytes()).map_err(|_| {
            let mut failure = FetchFailure::new(FetchFailureKind::InvalidRequest);
            failure.exception_class = Some("InvalidArgumentException".to_owned());
            Box::new(failure)
        })?;

        if is_https {
            let (tls_config, captured_chain) = build_verified_tls_config(
                Arc::clone(&hop.root_store),
                vec![b"h2".to_vec(), b"http/1.1".to_vec()],
            )
            .map_err(|_| Box::new(FetchFailure::new(FetchFailureKind::Tls)))?;

            let connector = TlsConnector::from(tls_config);
            let server_name =
                ServerName::try_from(pinned.normalized_host.clone()).map_err(|_| {
                    let mut failure = FetchFailure::new(FetchFailureKind::InvalidRequest);
                    failure.exception_class = Some("InvalidArgumentException".to_owned());
                    Box::new(failure)
                })?;

            let tls_stream = match timeout_at(
                TokioInstant::from_std(deadline),
                connector.connect(server_name, tcp_stream),
            )
            .await
            {
                Ok(Ok(stream)) => stream,
                Ok(Err(io_err)) => {
                    let chain = captured_chain.lock().map(|g| g.clone()).unwrap_or_default();
                    let reason = io_err
                        .get_ref()
                        .and_then(|e| e.downcast_ref::<rustls::Error>())
                        .map(|err| classify_rustls_error(err, &chain, Utc::now()))
                        .unwrap_or(TlsFailureReason::Handshake);
                    let mut failure = FetchFailure::new(FetchFailureKind::Tls);
                    failure.exception_class = Some("TlsError".to_owned());
                    failure.tls_reason = Some(reason);
                    failure.tls_target = tls_target;
                    return Err(Box::new(failure));
                }
                Err(_) => return Err(Box::new(FetchFailure::new(FetchFailureKind::Timeout))),
            };

            let appconnect_time = hop_start.elapsed().as_secs_f64().max(connect_time);
            let is_h2 = tls_stream.get_ref().1.alpn_protocol() == Some(b"h2".as_slice());
            let leaf_cert_der = captured_chain
                .lock()
                .ok()
                .and_then(|g| g.first().map(|c| c.as_ref().to_vec()));

            let io = TokioIo::new(tls_stream);
            if is_h2 {
                execute_http2(
                    io,
                    hop,
                    method,
                    authority,
                    request_headers,
                    hop_start,
                    pinned.dns_seconds,
                    connect_time,
                    appconnect_time,
                    leaf_cert_der,
                    deadline,
                )
                .await
            } else {
                execute_http1(
                    io,
                    hop,
                    method,
                    request_headers,
                    hop_start,
                    pinned.dns_seconds,
                    connect_time,
                    appconnect_time,
                    leaf_cert_der,
                    deadline,
                )
                .await
            }
        } else {
            let io = TokioIo::new(tcp_stream);
            execute_http1(
                io,
                hop,
                method,
                request_headers,
                hop_start,
                pinned.dns_seconds,
                connect_time,
                0.0,
                None,
                deadline,
            )
            .await
        }
    }
}

pub(crate) struct HopExecution {
    pub(crate) request: FetchRequest,
    pub(crate) current_url: Url,
    pub(crate) method: String,
    pub(crate) body: Vec<u8>,
    pub(crate) baseline_origin: String,
    pub(crate) stripped: bool,
    pub(crate) hop_count: usize,
    pub(crate) site_host: Option<String>,
    pub(crate) transfers: Vec<TransferTiming>,
    pub(crate) root_store: Arc<RootCertStore>,
}

impl HopExecution {
    pub(crate) fn normalized_host(&self) -> Result<String, PolicyError> {
        let raw = self
            .current_url
            .host_str()
            .ok_or_else(|| PolicyError::InvalidHost("missing host".to_owned()))?;
        TargetHost::normalize(raw)
    }
}

pub(crate) struct PinnedHop {
    pub(crate) normalized_host: String,
    pub(crate) port: u16,
    pub(crate) addresses: Vec<IpAddr>,
    pub(crate) dns_seconds: f64,
}

pub(crate) enum HopStep {
    Redirect(HopExecution),
    Finished(FetchResult),
}

struct RawHttpResponse {
    status: u16,
    headers: Vec<(String, Vec<String>)>,
    body: Vec<u8>,
    timing: TransferTiming,
    leaf_cert_der: Option<Vec<u8>>,
    too_large: bool,
}

#[expect(clippy::too_many_arguments)]
async fn execute_http1<T>(
    io: TokioIo<T>,
    hop: &HopExecution,
    method: Method,
    request_headers: Vec<(String, String)>,
    hop_start: Instant,
    dns_seconds: f64,
    connect_time: f64,
    appconnect_time: f64,
    leaf_cert_der: Option<Vec<u8>>,
    deadline: Instant,
) -> Result<RawHttpResponse, Box<FetchFailure>>
where
    T: tokio::io::AsyncRead + tokio::io::AsyncWrite + Unpin + Send + 'static,
{
    let (mut sender, conn) = timeout_at(
        TokioInstant::from_std(deadline),
        hyper::client::conn::http1::handshake(io),
    )
    .await
    .map_err(|_| Box::new(FetchFailure::new(FetchFailureKind::Timeout)))?
    .map_err(|_| connect_reset_failure(None))?;

    let conn_task = tokio::spawn(async move {
        let _ = conn.await;
    });
    let _abort_guard = AbortOnDrop(conn_task);

    let path_and_query = request_target(&hop.current_url);
    let uri = Uri::try_from(path_and_query.as_str()).map_err(|_| {
        let mut f = FetchFailure::new(FetchFailureKind::InvalidRequest);
        f.exception_class = Some("InvalidArgumentException".to_owned());
        Box::new(f)
    })?;

    let mut req_builder = Request::builder().method(method).uri(uri);
    for (name, value) in &request_headers {
        let header_name = HeaderName::from_bytes(name.as_bytes()).map_err(|_| {
            let mut f = FetchFailure::new(FetchFailureKind::InvalidRequest);
            f.exception_class = Some("InvalidArgumentException".to_owned());
            Box::new(f)
        })?;
        let header_value = HeaderValue::from_bytes(value.as_bytes()).map_err(|_| {
            let mut f = FetchFailure::new(FetchFailureKind::InvalidRequest);
            f.exception_class = Some("InvalidArgumentException".to_owned());
            Box::new(f)
        })?;
        req_builder = req_builder.header(header_name, header_value);
    }

    let req = req_builder
        .body(Full::new(Bytes::from(hop.body.clone())))
        .map_err(|_| {
            let mut f = FetchFailure::new(FetchFailureKind::InvalidRequest);
            f.exception_class = Some("InvalidArgumentException".to_owned());
            Box::new(f)
        })?;

    let pretransfer_time = hop_start
        .elapsed()
        .as_secs_f64()
        .max(appconnect_time.max(connect_time));

    let response = timeout_at(TokioInstant::from_std(deadline), sender.send_request(req))
        .await
        .map_err(|_| Box::new(FetchFailure::new(FetchFailureKind::Timeout)))?
        .map_err(|_| connect_reset_failure(None))?;

    let starttransfer_time = hop_start.elapsed().as_secs_f64().max(pretransfer_time);

    read_hyper_response(
        response,
        hop,
        hop_start,
        dns_seconds,
        connect_time,
        appconnect_time,
        pretransfer_time,
        starttransfer_time,
        leaf_cert_der,
        deadline,
    )
    .await
}

#[expect(clippy::too_many_arguments)]
async fn execute_http2<T>(
    io: TokioIo<T>,
    hop: &HopExecution,
    method: Method,
    authority: &str,
    request_headers: Vec<(String, String)>,
    hop_start: Instant,
    dns_seconds: f64,
    connect_time: f64,
    appconnect_time: f64,
    leaf_cert_der: Option<Vec<u8>>,
    deadline: Instant,
) -> Result<RawHttpResponse, Box<FetchFailure>>
where
    T: tokio::io::AsyncRead + tokio::io::AsyncWrite + Unpin + Send + 'static,
{
    let (mut sender, conn) = timeout_at(
        TokioInstant::from_std(deadline),
        hyper::client::conn::http2::handshake(TokioExecutor::new(), io),
    )
    .await
    .map_err(|_| Box::new(FetchFailure::new(FetchFailureKind::Timeout)))?
    .map_err(|_| connect_reset_failure(None))?;

    let conn_task = tokio::spawn(async move {
        let _ = conn.await;
    });
    let _abort_guard = AbortOnDrop(conn_task);

    let full_uri = format!(
        "{}://{}{}",
        hop.current_url.scheme(),
        authority,
        request_target(&hop.current_url)
    );
    let uri = Uri::try_from(full_uri.as_str()).map_err(|_| {
        let mut f = FetchFailure::new(FetchFailureKind::InvalidRequest);
        f.exception_class = Some("InvalidArgumentException".to_owned());
        Box::new(f)
    })?;

    let mut req_builder = Request::builder().method(method).uri(uri);
    for (name, value) in &request_headers {
        if name.eq_ignore_ascii_case("host") || name.eq_ignore_ascii_case("connection") {
            continue;
        }
        let header_name = HeaderName::from_bytes(name.as_bytes()).map_err(|_| {
            let mut f = FetchFailure::new(FetchFailureKind::InvalidRequest);
            f.exception_class = Some("InvalidArgumentException".to_owned());
            Box::new(f)
        })?;
        let header_value = HeaderValue::from_bytes(value.as_bytes()).map_err(|_| {
            let mut f = FetchFailure::new(FetchFailureKind::InvalidRequest);
            f.exception_class = Some("InvalidArgumentException".to_owned());
            Box::new(f)
        })?;
        req_builder = req_builder.header(header_name, header_value);
    }

    let req = req_builder
        .body(Full::new(Bytes::from(hop.body.clone())))
        .map_err(|_| {
            let mut f = FetchFailure::new(FetchFailureKind::InvalidRequest);
            f.exception_class = Some("InvalidArgumentException".to_owned());
            Box::new(f)
        })?;

    let pretransfer_time = hop_start
        .elapsed()
        .as_secs_f64()
        .max(appconnect_time.max(connect_time));

    let response = timeout_at(TokioInstant::from_std(deadline), sender.send_request(req))
        .await
        .map_err(|_| Box::new(FetchFailure::new(FetchFailureKind::Timeout)))?
        .map_err(|_| connect_reset_failure(None))?;

    let starttransfer_time = hop_start.elapsed().as_secs_f64().max(pretransfer_time);

    read_hyper_response(
        response,
        hop,
        hop_start,
        dns_seconds,
        connect_time,
        appconnect_time,
        pretransfer_time,
        starttransfer_time,
        leaf_cert_der,
        deadline,
    )
    .await
}

#[expect(clippy::too_many_arguments)]
async fn read_hyper_response(
    response: hyper::Response<hyper::body::Incoming>,
    hop: &HopExecution,
    hop_start: Instant,
    dns_seconds: f64,
    connect_time: f64,
    appconnect_time: f64,
    pretransfer_time: f64,
    starttransfer_time: f64,
    leaf_cert_der: Option<Vec<u8>>,
    deadline: Instant,
) -> Result<RawHttpResponse, Box<FetchFailure>> {
    let status = response.status().as_u16();
    let header_size = estimate_header_size(response.status(), response.headers());
    let headers = collect_response_headers(response.headers());

    // HEAD, 1xx, 204, and 304 responses describe a representation rather than an incoming body.
    // Redirects that will be followed automatically also do not need their body read.
    let auto_redirect = hop.request.redirects != RedirectPolicy::Off
        && hop.request.max_redirects > 0
        && is_redirect_status(status)
        && first_header_value(&headers, "location").is_some();
    let has_body =
        hop.method != "HEAD" && status >= 200 && status != 204 && status != 304 && !auto_redirect;

    let mut wire_bytes: usize = 0;
    let mut too_large = false;

    let body = if has_body
        && let Some(content_length) = parse_content_length(&headers)
        && content_length > hop.request.max_wire_bytes as u128
    {
        too_large = true;
        Vec::new()
    } else {
        let encodings = parse_content_encodings(&headers);
        if encodings.len() > 5 {
            return Err(connect_reset_failure(Some(status)));
        }

        if has_body {
            let mut incoming = response.into_body();
            let mut decoder = StreamingDecoder::new(&encodings, hop.request.max_decoded_bytes);

            loop {
                let next_frame = timeout_at(TokioInstant::from_std(deadline), incoming.frame())
                    .await
                    .map_err(|_| {
                        let mut f = FetchFailure::new(FetchFailureKind::Timeout);
                        f.status = Some(status);
                        Box::new(f)
                    })?;

                match next_frame {
                    None => break,
                    Some(Ok(frame)) => {
                        if let Some(chunk) = frame.data_ref() {
                            if chunk.is_empty() {
                                continue;
                            }
                            wire_bytes = wire_bytes.saturating_add(chunk.len());
                            if wire_bytes > hop.request.max_wire_bytes {
                                too_large = true;
                                break;
                            }
                            match decoder.write_chunk(chunk) {
                                Ok(()) => {}
                                Err(DecodeError::TooLarge) => {
                                    too_large = true;
                                    break;
                                }
                                Err(DecodeError::Corrupt) => {
                                    return Err(connect_reset_failure(Some(status)));
                                }
                            }
                        }
                    }
                    Some(Err(_)) => return Err(connect_reset_failure(Some(status))),
                }
            }

            if too_large || wire_bytes == 0 {
                Vec::new()
            } else {
                match decoder.finish() {
                    Ok(decoded) => decoded,
                    Err(DecodeError::TooLarge) => {
                        too_large = true;
                        Vec::new()
                    }
                    Err(DecodeError::Corrupt) => {
                        return Err(connect_reset_failure(Some(status)));
                    }
                }
            }
        } else {
            Vec::new()
        }
    };

    let total_time = hop_start.elapsed().as_secs_f64().max(starttransfer_time);
    let size_download = wire_bytes as u64;
    let speed_download = if total_time > 0.0 {
        size_download as f64 / total_time
    } else {
        0.0
    };

    let timing = TransferTiming {
        namelookup_time: 0.0,
        connect_time,
        appconnect_time,
        pretransfer_time,
        starttransfer_time,
        redirect_time: 0.0,
        total_time,
        header_size,
        size_download,
        speed_download,
    }
    .with_dns_time(dns_seconds);

    Ok(RawHttpResponse {
        status,
        headers,
        body,
        timing,
        leaf_cert_der,
        too_large,
    })
}

async fn connect_pinned_tcp(
    addresses: &[IpAddr],
    port: u16,
    connect_deadline: Instant,
) -> Result<TcpStream, Box<FetchFailure>> {
    let mut had_connect_error = false;
    for &ip in addresses {
        if Instant::now() >= connect_deadline {
            return Err(Box::new(FetchFailure::new(FetchFailureKind::Timeout)));
        }
        let addr = SocketAddr::new(ip, port);
        match timeout_at(
            TokioInstant::from_std(connect_deadline),
            TcpStream::connect(addr),
        )
        .await
        {
            Ok(Ok(stream)) => return Ok(stream),
            Ok(Err(_)) => had_connect_error = true,
            Err(_) => return Err(Box::new(FetchFailure::new(FetchFailureKind::Timeout))),
        }
    }
    let mut failure = FetchFailure::new(FetchFailureKind::Connect);
    failure.exception_class = Some("ConnectException".to_owned());
    failure.connection_reason = if had_connect_error {
        Some(ConnectionFailureReason::ConnectFailed)
    } else {
        None
    };
    Err(Box::new(failure))
}

struct AbortOnDrop(tokio::task::JoinHandle<()>);

impl Drop for AbortOnDrop {
    fn drop(&mut self) {
        self.0.abort();
    }
}

pub(crate) fn compute_request_deadline(
    context: &CheckContext,
    timeout_seconds: Option<f64>,
) -> Instant {
    let now_utc = Utc::now();
    let now_std = Instant::now();
    let context_remaining = (context.deadline - now_utc)
        .to_std()
        .unwrap_or(Duration::ZERO);
    let effective = match timeout_seconds {
        Some(secs) => context_remaining.min(Duration::from_secs_f64(secs)),
        None => context_remaining,
    };
    now_std + effective
}

pub(crate) fn record_policy_refusal(
    context: &CheckContext,
    request: &FetchRequest,
    failure: &FetchFailure,
) {
    if !request.refusal_is_finding && failure.is_policy_refusal() {
        context.policy_refusals.record(failure.clone());
    }
}

fn too_large_failure(status: u16) -> Box<FetchFailure> {
    let mut f = FetchFailure::new(FetchFailureKind::TooLarge);
    f.status = Some(status);
    Box::new(f)
}

fn connect_reset_failure(status: Option<u16>) -> Box<FetchFailure> {
    let mut f = FetchFailure::new(FetchFailureKind::Connect);
    f.status = status;
    f.exception_class = Some("TransferException".to_owned());
    f.connection_reason = Some(ConnectionFailureReason::Reset);
    Box::new(f)
}

fn is_redirect_status(status: u16) -> bool {
    matches!(status, 301 | 302 | 303 | 307 | 308)
}

fn first_header_value<'a>(headers: &'a [(String, Vec<String>)], name: &str) -> Option<&'a str> {
    headers
        .iter()
        .find(|(k, _)| k.eq_ignore_ascii_case(name))
        .and_then(|(_, vals)| vals.first())
        .map(String::as_str)
}

fn origin_of(url: &Url) -> Result<String, PolicyError> {
    let scheme = url.scheme().to_ascii_lowercase();
    let raw_host = url
        .host_str()
        .ok_or_else(|| PolicyError::InvalidHost("missing host".to_owned()))?;
    let host = TargetHost::normalize(raw_host)?;
    let port = url
        .port_or_known_default()
        .unwrap_or(if scheme == "https" { 443 } else { 80 });
    if host.contains(':') {
        Ok(format!("{scheme}://[{host}]:{port}"))
    } else {
        Ok(format!("{scheme}://{host}:{port}"))
    }
}

fn format_authority(normalized_host: &str, url: &Url) -> String {
    let host_part = if normalized_host.contains(':') {
        format!("[{normalized_host}]")
    } else {
        normalized_host.to_owned()
    };
    match url.port() {
        Some(port) => format!("{host_part}:{port}"),
        None => host_part,
    }
}

fn request_target(url: &Url) -> String {
    let path = if url.path().is_empty() {
        "/"
    } else {
        url.path()
    };
    match url.query() {
        Some(q) => format!("{path}?{q}"),
        None => path.to_owned(),
    }
}

fn build_hop_headers(
    configured: &[(String, Vec<String>)],
    version: &str,
    authority: &str,
    stripped: bool,
    body: &[u8],
) -> Vec<(String, String)> {
    let mut out = Vec::new();
    out.push(("Host".to_owned(), authority.to_owned()));

    if stripped {
        // Off-origin hops get only the app-owned public profile, never configured headers.
        for (name, value) in PublicRequestProfile::headers(version) {
            out.push((name, value));
        }
        out.push(("Accept-Encoding".to_owned(), "gzip, deflate, br".to_owned()));
        out.push(("Connection".to_owned(), "close".to_owned()));
        return out;
    }

    for (name, values) in configured {
        for value in values {
            out.push((name.clone(), value.clone()));
        }
    }

    for (name, value) in PublicRequestProfile::headers(version) {
        if !configured
            .iter()
            .any(|(k, _)| k.eq_ignore_ascii_case(&name))
        {
            out.push((name, value));
        }
    }

    if !configured
        .iter()
        .any(|(k, _)| k.eq_ignore_ascii_case("Accept-Encoding"))
    {
        out.push(("Accept-Encoding".to_owned(), "gzip, deflate, br".to_owned()));
    }

    if !body.is_empty()
        && !configured
            .iter()
            .any(|(k, _)| k.eq_ignore_ascii_case("Content-Length"))
    {
        out.push(("Content-Length".to_owned(), body.len().to_string()));
    }

    if !configured
        .iter()
        .any(|(k, _)| k.eq_ignore_ascii_case("Connection"))
    {
        out.push(("Connection".to_owned(), "close".to_owned()));
    }

    out
}

/// Validates configured headers before dispatch: forbids `Host`, enforces RFC 9110 field-name
/// tokens, forbids ASCII control characters (including `\t`), and never leaks header values.
pub fn validate_configured_headers(
    headers: &[(String, Vec<String>)],
) -> Result<(), Box<FetchFailure>> {
    for (position, (name, values)) in headers.iter().enumerate() {
        if name.eq_ignore_ascii_case("host") {
            return Err(invalid_header_failure(name, position, None));
        }
        if !is_rfc9110_token(name) {
            return Err(invalid_header_failure(name, position, None));
        }
        if values.is_empty() {
            return Err(invalid_header_failure(name, position, None));
        }
        for (value_position, value) in values.iter().enumerate() {
            if value.bytes().any(|b| b <= 0x1F || b == 0x7F) {
                return Err(invalid_header_failure(name, position, Some(value_position)));
            }
        }
    }
    Ok(())
}

fn is_rfc9110_token(name: &str) -> bool {
    !name.is_empty()
        && name.bytes().all(|b| {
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
                        | b'-'
                        | b'.'
                        | b'^'
                        | b'_'
                        | b'`'
                        | b'|'
                        | b'~'
                )
        })
}

fn invalid_header_failure(
    name: &str,
    position: usize,
    value_position: Option<usize>,
) -> Box<FetchFailure> {
    let mut failure = FetchFailure::new(FetchFailureKind::InvalidRequest);
    failure.exception_class = Some("InvalidArgumentException".to_owned());
    failure.header_name = Some(escape_and_truncate_header_name(name));
    failure.header_position = Some(position);
    failure.header_value_position = value_position;
    Box::new(failure)
}

/// Matches PHP `substr(addcslashes($name, "\0..\37\177..\377"), 0, 128)`.
pub fn escape_and_truncate_header_name(name: &str) -> String {
    let mut escaped = String::with_capacity(name.len().min(128));
    for byte in name.bytes() {
        if escaped.len() >= 128 {
            break;
        }
        match byte {
            0x07 => escaped.push_str("\\a"),
            0x08 => escaped.push_str("\\b"),
            0x09 => escaped.push_str("\\t"),
            0x0A => escaped.push_str("\\n"),
            0x0B => escaped.push_str("\\v"),
            0x0C => escaped.push_str("\\f"),
            0x0D => escaped.push_str("\\r"),
            0x00..=0x1F | 0x7F..=0xFF => {
                let octal = format!("\\{byte:03o}");
                escaped.push_str(&octal);
            }
            0x20..=0x7E => escaped.push(byte as char),
        }
    }
    escaped.truncate(128);
    escaped
}

fn estimate_header_size(status: StatusCode, headers: &http::HeaderMap) -> u64 {
    // "HTTP/1.1 200 OK\r\n" + each "name: value\r\n" + "\r\n"
    let reason_len = status.canonical_reason().map_or(0, str::len);
    let mut total = "HTTP/1.1 ".len() + 3 + 1 + reason_len + 2 + 2;
    for (name, value) in headers {
        total += name.as_str().len() + 2 + value.as_bytes().len() + 2;
    }
    total as u64
}

fn collect_response_headers(headers: &http::HeaderMap) -> Vec<(String, Vec<String>)> {
    let mut grouped: Vec<(String, Vec<String>)> = Vec::new();
    for (name, value) in headers {
        let key = name.as_str();
        let val = String::from_utf8_lossy(value.as_bytes()).into_owned();
        if let Some((_, existing)) = grouped
            .iter_mut()
            .find(|(k, _)| k.eq_ignore_ascii_case(key))
        {
            existing.push(val);
        } else {
            grouped.push((key.to_owned(), vec![val]));
        }
    }
    grouped
}

fn parse_content_length(headers: &[(String, Vec<String>)]) -> Option<u128> {
    let val = first_header_value(headers, "content-length")?.trim();
    if !val.is_empty() && val.bytes().all(|b| b.is_ascii_digit()) {
        val.parse::<u128>().ok()
    } else {
        None
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
enum ContentEncoding {
    Gzip,
    Deflate,
    Brotli,
}

fn parse_content_encodings(headers: &[(String, Vec<String>)]) -> Vec<ContentEncoding> {
    let mut layers = Vec::new();
    for (name, values) in headers {
        if !name.eq_ignore_ascii_case("content-encoding") {
            continue;
        }
        for value in values {
            for token in value.split(',') {
                match token.trim().to_ascii_lowercase().as_str() {
                    "" | "identity" => {}
                    "gzip" | "x-gzip" => layers.push(ContentEncoding::Gzip),
                    "deflate" => layers.push(ContentEncoding::Deflate),
                    "br" => layers.push(ContentEncoding::Brotli),
                    _ => {}
                }
            }
        }
    }
    // Reverse so outermost encoding (applied last by server) is decoded first.
    layers.reverse();
    layers
}

enum DecodeError {
    TooLarge,
    Corrupt,
}

struct BoundedSink {
    buf: Arc<Mutex<Vec<u8>>>,
    limit: usize,
    overflow: Arc<AtomicBool>,
}

impl Write for BoundedSink {
    fn write(&mut self, data: &[u8]) -> io::Result<usize> {
        if self.overflow.load(Ordering::Relaxed) {
            return Err(io::Error::new(
                io::ErrorKind::WriteZero,
                "decoded limit exceeded",
            ));
        }
        let Ok(mut guard) = self.buf.lock() else {
            return Err(io::Error::other("sink lock poisoned"));
        };
        if guard.len().saturating_add(data.len()) > self.limit {
            self.overflow.store(true, Ordering::Relaxed);
            return Err(io::Error::new(
                io::ErrorKind::WriteZero,
                "decoded limit exceeded",
            ));
        }
        guard.extend_from_slice(data);
        Ok(data.len())
    }

    fn flush(&mut self) -> io::Result<()> {
        Ok(())
    }
}

/// Transparently decodes either RFC 1950 zlib-wrapped deflate or raw RFC 1951 deflate.
enum AutoDeflateWriter<W: Write> {
    Pending { inner: Option<W>, prefix: Vec<u8> },
    Zlib(ZlibDecoder<W>),
    Raw(DeflateDecoder<W>),
}

impl<W: Write> AutoDeflateWriter<W> {
    fn new(inner: W) -> Self {
        Self::Pending {
            inner: Some(inner),
            prefix: Vec::with_capacity(2),
        }
    }

    fn promote_if_ready(&mut self, final_flush: bool) -> io::Result<()> {
        let should_promote = match self {
            Self::Pending { prefix, .. } => {
                prefix.len() >= 2 || (final_flush && !prefix.is_empty())
            }
            _ => false,
        };
        if !should_promote {
            return Ok(());
        }
        if let Self::Pending { inner, prefix } = self {
            let writer = inner
                .take()
                .ok_or_else(|| io::Error::other("deflate writer missing inner"))?;
            let buffered = std::mem::take(prefix);
            let is_zlib = buffered.len() >= 2
                && (buffered[0] & 0x0f) == 8
                && ((u16::from(buffered[0]) * 256 + u16::from(buffered[1])) % 31) == 0;
            if is_zlib {
                let mut dec = ZlibDecoder::new(writer);
                dec.write_all(&buffered)?;
                *self = Self::Zlib(dec);
            } else {
                let mut dec = DeflateDecoder::new(writer);
                dec.write_all(&buffered)?;
                *self = Self::Raw(dec);
            }
        }
        Ok(())
    }
}

impl<W: Write> Write for AutoDeflateWriter<W> {
    fn write(&mut self, buf: &[u8]) -> io::Result<usize> {
        match self {
            Self::Pending { prefix, .. } => {
                let need = 2usize.saturating_sub(prefix.len());
                let take = need.min(buf.len());
                prefix.extend_from_slice(&buf[..take]);
                self.promote_if_ready(false)?;
                if take < buf.len() {
                    self.write_all(&buf[take..])?;
                }
                Ok(buf.len())
            }
            Self::Zlib(dec) => dec.write(buf),
            Self::Raw(dec) => dec.write(buf),
        }
    }

    fn flush(&mut self) -> io::Result<()> {
        self.promote_if_ready(true)?;
        match self {
            Self::Pending { .. } => Ok(()),
            Self::Zlib(dec) => dec.flush(),
            Self::Raw(dec) => dec.flush(),
        }
    }
}

trait FinishWrite: Write + Send {
    fn finish_stream(self: Box<Self>) -> io::Result<()>;
}

impl FinishWrite for BoundedSink {
    fn finish_stream(self: Box<Self>) -> io::Result<()> {
        Ok(())
    }
}

struct GzLayer(GzDecoder<Box<dyn FinishWrite>>);

impl Write for GzLayer {
    fn write(&mut self, buf: &[u8]) -> io::Result<usize> {
        self.0.write(buf)
    }

    fn flush(&mut self) -> io::Result<()> {
        self.0.flush()
    }
}

impl FinishWrite for GzLayer {
    fn finish_stream(self: Box<Self>) -> io::Result<()> {
        let inner = self.0.finish()?;
        inner.finish_stream()
    }
}

struct DeflateLayer(AutoDeflateWriter<Box<dyn FinishWrite>>);

impl Write for DeflateLayer {
    fn write(&mut self, buf: &[u8]) -> io::Result<usize> {
        self.0.write(buf)
    }

    fn flush(&mut self) -> io::Result<()> {
        self.0.flush()
    }
}

impl FinishWrite for DeflateLayer {
    fn finish_stream(mut self: Box<Self>) -> io::Result<()> {
        self.0.promote_if_ready(true)?;
        match self.0 {
            AutoDeflateWriter::Pending { inner, .. } => {
                if let Some(w) = inner {
                    w.finish_stream()?;
                }
                Ok(())
            }
            AutoDeflateWriter::Zlib(dec) => {
                let inner = dec.finish()?;
                inner.finish_stream()
            }
            AutoDeflateWriter::Raw(dec) => {
                let inner = dec.finish()?;
                inner.finish_stream()
            }
        }
    }
}

struct BrotliLayer(brotli::DecompressorWriter<Box<dyn FinishWrite>>);

impl Write for BrotliLayer {
    fn write(&mut self, buf: &[u8]) -> io::Result<usize> {
        self.0.write(buf)
    }

    fn flush(&mut self) -> io::Result<()> {
        self.0.flush()
    }
}

impl FinishWrite for BrotliLayer {
    fn finish_stream(mut self: Box<Self>) -> io::Result<()> {
        self.0.flush()?;
        let inner = self
            .0
            .into_inner()
            .map_err(|_| io::Error::other("brotli stream incomplete"))?;
        inner.finish_stream()
    }
}

struct StreamingDecoder {
    writer: Box<dyn FinishWrite>,
    buf: Arc<Mutex<Vec<u8>>>,
    overflow: Arc<AtomicBool>,
}

impl StreamingDecoder {
    fn new(encodings: &[ContentEncoding], max_decoded_bytes: usize) -> Self {
        let buf = Arc::new(Mutex::new(Vec::new()));
        let overflow = Arc::new(AtomicBool::new(false));
        let mut writer: Box<dyn FinishWrite> = Box::new(BoundedSink {
            buf: Arc::clone(&buf),
            limit: max_decoded_bytes,
            overflow: Arc::clone(&overflow),
        });
        // Encodings are ordered outermost-first; build from innermost to outermost.
        for &encoding in encodings.iter().rev() {
            writer = match encoding {
                ContentEncoding::Gzip => Box::new(GzLayer(GzDecoder::new(writer))),
                ContentEncoding::Deflate => Box::new(DeflateLayer(AutoDeflateWriter::new(writer))),
                ContentEncoding::Brotli => {
                    Box::new(BrotliLayer(brotli::DecompressorWriter::new(writer, 4096)))
                }
            };
        }
        Self {
            writer,
            buf,
            overflow,
        }
    }

    fn write_chunk(&mut self, chunk: &[u8]) -> Result<(), DecodeError> {
        if self.writer.write_all(chunk).is_err() {
            if self.overflow.load(Ordering::Relaxed) {
                return Err(DecodeError::TooLarge);
            }
            return Err(DecodeError::Corrupt);
        }
        if self.overflow.load(Ordering::Relaxed) {
            return Err(DecodeError::TooLarge);
        }
        Ok(())
    }

    fn finish(self) -> Result<Vec<u8>, DecodeError> {
        if self.writer.finish_stream().is_err() {
            if self.overflow.load(Ordering::Relaxed) {
                return Err(DecodeError::TooLarge);
            }
            return Err(DecodeError::Corrupt);
        }
        if self.overflow.load(Ordering::Relaxed) {
            return Err(DecodeError::TooLarge);
        }
        let bytes = self
            .buf
            .lock()
            .map(|mut g| std::mem::take(&mut *g))
            .unwrap_or_default();
        Ok(bytes)
    }
}
