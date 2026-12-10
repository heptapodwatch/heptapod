pub mod model;
pub mod persistence;

#[cfg(test)]
mod tests;

use std::collections::BTreeMap;
use std::sync::Arc;

use chrono::{DateTime, Duration, Utc};
use heptapod_core::{AddonEvent, CheckContext, CheckOutcome, Clock, FetchFailure, RunResult};
use heptapod_db::{BoxFuture, DbError, PersistenceFinalizer, RunOutcome};
use heptapod_http::{
    CertificateFetchResult, GuardedTlsFetcher, MAX_CERT_PEM_BYTES, MAX_CHAIN_CERTS,
    ParsedCertificate, TlsFetchError,
};
use serde_json::{Value, json};
use sqlx::PgPool;
use thiserror::Error;
use url::Url;

use crate::uptime::certificate_failure_summary;

pub use model::{
    CertificateBaseline, CertificateBaselineRecord, CertificateCheckItem, CertificateDetails,
    CertificateMetrics, CertificateSnapshot, ParsedDisplayCertificate,
    extract_signature_algorithm_from_der, format_iso8601_utc, oid_to_openssl_short_name,
    pem_to_der,
};
pub use persistence::{CertificatePersistenceFinalizer, CertificateStore, PgCertificateStore};

pub const DEFAULT_EXPIRES_SOON_THRESHOLD_DAYS: i64 = 14;

#[derive(Debug, Error)]
pub enum CertificateHealthError {
    #[error("invalid certificate health configuration: {0}")]
    InvalidConfig(String),

    #[error("invalid certificate check URL: {0}")]
    InvalidUrl(String),

    #[error(
        "TLS response endpoint differs from request (expected {expected_host}:{expected_port}, got {actual_host}:{actual_port})"
    )]
    EndpointMismatch {
        expected_host: String,
        expected_port: u16,
        actual_host: String,
        actual_port: u16,
    },

    #[error("TLS target refused by outbound policy: {}", .0.detail())]
    PolicyRefused(Box<FetchFailure>),

    #[error("TLS operation timed out: {0}")]
    Timeout(String),

    #[error("TLS connection failed: {0}")]
    Network(String),

    #[error("TLS configuration failed: {0}")]
    TlsConfig(String),

    #[error("database error: {0}")]
    Db(#[from] DbError),

    #[error("JSON serialization error: {0}")]
    Serialization(#[from] serde_json::Error),
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct CertificateHealthConfig {
    pub expires_soon_threshold_in_days: i64,
}

impl Default for CertificateHealthConfig {
    fn default() -> Self {
        Self {
            expires_soon_threshold_in_days: DEFAULT_EXPIRES_SOON_THRESHOLD_DAYS,
        }
    }
}

impl CertificateHealthConfig {
    pub fn from_value(value: &Value) -> Result<Self, CertificateHealthError> {
        let obj = match value {
            Value::Object(map) => Some(map),
            Value::Null => None,
            Value::Array(items) if items.is_empty() => None,
            _ => {
                return Err(CertificateHealthError::InvalidConfig(
                    "Certificate health config must be an object.".to_owned(),
                ));
            }
        };

        let threshold = match obj.and_then(|m| m.get("expires_soon_threshold_in_days")) {
            None | Some(Value::Null) => DEFAULT_EXPIRES_SOON_THRESHOLD_DAYS,
            Some(Value::Number(n)) => match n.as_i64() {
                Some(days) if days >= 0 => days,
                _ => {
                    return Err(CertificateHealthError::InvalidConfig(
                        "Certificate expiry threshold must be a nonnegative integer.".to_owned(),
                    ));
                }
            },
            Some(_) => {
                return Err(CertificateHealthError::InvalidConfig(
                    "Certificate expiry threshold must be a nonnegative integer.".to_owned(),
                ));
            }
        };

        Ok(Self {
            expires_soon_threshold_in_days: threshold,
        })
    }
}

pub trait CertificateTlsFetcher: Send + Sync {
    fn fetch<'a>(
        &'a self,
        hostname: &'a str,
        port: u16,
        site_host: Option<&'a str>,
    ) -> BoxFuture<'a, Result<CertificateFetchResult, TlsFetchError>>;
}

impl CertificateTlsFetcher for GuardedTlsFetcher {
    fn fetch<'a>(
        &'a self,
        hostname: &'a str,
        port: u16,
        site_host: Option<&'a str>,
    ) -> BoxFuture<'a, Result<CertificateFetchResult, TlsFetchError>> {
        Box::pin(GuardedTlsFetcher::fetch(self, hostname, port, site_host))
    }
}

impl<T: CertificateTlsFetcher + ?Sized> CertificateTlsFetcher for Arc<T> {
    fn fetch<'a>(
        &'a self,
        hostname: &'a str,
        port: u16,
        site_host: Option<&'a str>,
    ) -> BoxFuture<'a, Result<CertificateFetchResult, TlsFetchError>> {
        (**self).fetch(hostname, port, site_host)
    }
}

#[derive(Debug, Default, Clone, Copy)]
pub struct CertificateHealthCheck;

impl CertificateHealthCheck {
    pub async fn execute(
        &self,
        tls: Arc<GuardedTlsFetcher>,
        pool: PgPool,
        context: &CheckContext,
        clock: &dyn Clock,
    ) -> Result<(RunOutcome, Box<dyn PersistenceFinalizer>), CertificateHealthError> {
        let store = PgCertificateStore::new(pool);
        let outcome = self
            .execute_with(tls.as_ref(), &store, context, clock)
            .await?;
        Ok((
            RunOutcome::Completed(Box::new(outcome)),
            Box::new(CertificatePersistenceFinalizer),
        ))
    }

    pub async fn execute_with<F, S>(
        &self,
        fetcher: &F,
        store: &S,
        context: &CheckContext,
        clock: &dyn Clock,
    ) -> Result<CheckOutcome, CertificateHealthError>
    where
        F: CertificateTlsFetcher + ?Sized,
        S: CertificateStore + ?Sized,
    {
        let parsed_url = Url::parse(&context.url).map_err(|_| {
            CertificateHealthError::InvalidUrl(
                "Certificate check requires a valid HTTP(S) URL.".to_owned(),
            )
        })?;
        let scheme = parsed_url.scheme();
        let Some(host) = parsed_url.host_str() else {
            return Err(CertificateHealthError::InvalidUrl(
                "Certificate check requires a valid HTTP(S) URL.".to_owned(),
            ));
        };
        if !matches!(scheme, "http" | "https") {
            return Err(CertificateHealthError::InvalidUrl(
                "Certificate check requires a valid HTTP(S) URL.".to_owned(),
            ));
        }

        if scheme != "https" {
            let snapshot = CertificateSnapshot {
                certificate_details: None,
                certificate_checks: vec![CertificateCheckItem {
                    check_type: "https".to_owned(),
                    passed: false,
                    label: "certificate_health.check.https".to_owned(),
                }],
                certificate_chain_issuers: Vec::new(),
            };
            return build_outcome(
                store,
                context,
                clock.now(),
                RunResult::Failed,
                "certificate_health.not_https",
                snapshot,
                false,
                BTreeMap::new(),
            )
            .await;
        }

        let port = parsed_url.port().unwrap_or(443);
        let fetched = fetcher
            .fetch(host, port, Some(host))
            .await
            .map_err(|err| match err {
                TlsFetchError::PolicyRefused(failure) => {
                    context.policy_refusals.record((*failure).clone());
                    CertificateHealthError::PolicyRefused(failure)
                }
                TlsFetchError::Timeout(msg) => CertificateHealthError::Timeout(msg),
                TlsFetchError::DnsFailed(msg) | TlsFetchError::ConnectFailed(msg) => {
                    CertificateHealthError::Network(msg)
                }
                TlsFetchError::InvalidEndpoint(msg) => CertificateHealthError::InvalidUrl(msg),
                TlsFetchError::Config(cfg) => CertificateHealthError::TlsConfig(cfg.to_string()),
            })?;

        if fetched.hostname != host || fetched.port != port {
            return Err(CertificateHealthError::EndpointMismatch {
                expected_host: host.to_owned(),
                expected_port: port,
                actual_host: fetched.hostname,
                actual_port: fetched.port,
            });
        }

        // A chain from the explaining connection only shapes the failure summary; it is never the
        // checked certificate stored, compared, or shown as detected.
        let mut chain: Vec<ParsedDisplayCertificate> = Vec::new();
        if !fetched.explains_only {
            for pem in fetched.chain_pem.iter().take(MAX_CHAIN_CERTS) {
                if pem.len() > MAX_CERT_PEM_BYTES {
                    break;
                }
                let Some(parsed) = ParsedDisplayCertificate::from_pem(pem) else {
                    break;
                };
                chain.push(parsed);
            }
        }

        let valid = fetched.verified;
        let leaf = chain.first();
        let details = leaf.map(|cert| cert.to_details(valid));
        let chain_issuers = chain.iter().map(|cert| cert.issuer.clone()).collect();
        let snapshot = CertificateSnapshot {
            certificate_details: details,
            certificate_checks: vec![CertificateCheckItem {
                check_type: "native_verification".to_owned(),
                passed: valid,
                label: "certificate_health.check.native_verification".to_owned(),
            }],
            certificate_chain_issuers: chain_issuers,
        };

        if !valid {
            let summary_input = ensure_parsed_leaf_for_summary(&fetched);
            let (summary_key, failure_params) = certificate_failure_summary(&summary_input, None);
            return build_outcome(
                store,
                context,
                clock.now(),
                RunResult::Failed,
                &summary_key,
                snapshot,
                valid,
                failure_params,
            )
            .await;
        }

        let config = CertificateHealthConfig::from_value(&context.config)?;
        let threshold_deadline = context
            .started_at
            .checked_add_signed(Duration::days(config.expires_soon_threshold_in_days))
            .ok_or_else(|| {
                CertificateHealthError::InvalidConfig(
                    "Certificate expiry threshold overflows timestamp range.".to_owned(),
                )
            })?;

        if let Some(leaf_cert) = leaf
            && leaf_cert.parsed.valid_to <= threshold_deadline
        {
            return build_outcome(
                store,
                context,
                clock.now(),
                RunResult::Warning,
                "causes.certificate_expiry",
                snapshot,
                valid,
                BTreeMap::new(),
            )
            .await;
        }

        let previous = store.latest_certificate(context.check_id).await?;
        if previous
            .as_ref()
            .is_some_and(|prev| issuer_changed(prev, snapshot.certificate_details.as_ref()))
        {
            return build_outcome(
                store,
                context,
                clock.now(),
                RunResult::Warning,
                "certificate_health.issuer_changed",
                snapshot,
                valid,
                BTreeMap::new(),
            )
            .await;
        }

        build_outcome(
            store,
            context,
            clock.now(),
            RunResult::Succeeded,
            "certificate_health.valid",
            snapshot,
            valid,
            BTreeMap::new(),
        )
        .await
    }
}

/// A CA rotates between its intermediates (Let's Encrypt R10/R11, E5/E6, YE1/YE2), so with an issuing
/// organization on both sides only that organization counts; without one the issuer name decides. The
/// intermediate change stays visible through certificate_changed and the timeline.
fn issuer_changed(previous: &CertificateBaseline, details: Option<&CertificateDetails>) -> bool {
    if let (Some(old), Some(new)) = (
        previous.issuer_organization.as_deref(),
        details.and_then(|d| d.issuer_organization.as_deref()),
    ) {
        return old != new;
    }
    Some(previous.certificate.issuer.as_str()) != details.map(|d| d.issuer.as_str())
}

pub async fn execute_certificate_health(
    tls: Arc<GuardedTlsFetcher>,
    pool: PgPool,
    context: &CheckContext,
    clock: &dyn Clock,
) -> Result<(RunOutcome, Box<dyn PersistenceFinalizer>), CertificateHealthError> {
    CertificateHealthCheck
        .execute(tls, pool, context, clock)
        .await
}

#[expect(
    clippy::too_many_arguments,
    reason = "mirrors PHP CertificateHealthCheck::outcome parameters"
)]
async fn build_outcome<S: CertificateStore + ?Sized>(
    store: &S,
    context: &CheckContext,
    now: DateTime<Utc>,
    result: RunResult,
    summary: &str,
    snapshot: CertificateSnapshot,
    verified: bool,
    failure_params: BTreeMap<String, Value>,
) -> Result<CheckOutcome, CertificateHealthError> {
    store.stage(context, &snapshot, now).await?;

    let previous = store.latest_certificate(context.check_id).await?;
    let mut events = Vec::new();
    if let (Some(details), Some(prev)) = (&snapshot.certificate_details, &previous)
        && details.fingerprint != prev.certificate.fingerprint
    {
        events.push(AddonEvent {
            event_type: "certificate_health.certificate_changed".to_owned(),
            dedupe_key: format!(
                "certificate_health:{}:{}:{}",
                context.check_id, prev.run_id, details.fingerprint
            ),
            payload_version: 1,
            payload: json!({
                "old": {
                    "fingerprint": prev.certificate.fingerprint,
                    "issuer": prev.certificate.issuer,
                    "valid_to": prev.certificate.valid_to,
                },
                "new": {
                    "fingerprint": details.fingerprint,
                    "issuer": details.issuer,
                    "valid_to": details.valid_until,
                },
            }),
            subject: None,
            presentation_params: Some(Value::Array(Vec::new())),
        });
    }

    let summary_params = if summary == "causes.certificate_expiry"
        && let Some(details) = &snapshot.certificate_details
        && let Ok(valid_until) = DateTime::parse_from_rfc3339(&details.valid_until)
    {
        let days = (valid_until.with_timezone(&Utc) - context.started_at).num_days();
        let mut params = BTreeMap::new();
        params.insert("days".to_owned(), Value::from(days));
        params.insert(
            "presentation".to_owned(),
            Value::String("direct".to_owned()),
        );
        params
    } else {
        failure_params
    };

    let metrics = CertificateMetrics {
        issuer: snapshot
            .certificate_details
            .as_ref()
            .map(|d| d.issuer.clone()),
        fingerprint: snapshot
            .certificate_details
            .as_ref()
            .map(|d| d.fingerprint.clone()),
        is_valid: verified,
    };

    let mut outcome = CheckOutcome::new(
        result,
        summary,
        summary_params,
        Some(serde_json::to_value(&metrics)?),
    );
    outcome.evidence = Some(snapshot.to_evidence_value());
    outcome.events = events;
    Ok(outcome)
}

/// Ensures `parsed_chain` contains a parsed leaf when `chain_pem` was supplied directly (e.g. from
/// fakes/fixtures), matching PHP `CertificateFetchResult::failureSummary`.
fn ensure_parsed_leaf_for_summary(fetched: &CertificateFetchResult) -> CertificateFetchResult {
    if !fetched.parsed_chain.is_empty() {
        return fetched.clone();
    }
    let mut cloned = fetched.clone();
    if let Some(pem) = fetched.chain_pem.first()
        && pem.len() <= MAX_CERT_PEM_BYTES
        && let Some(der) = pem_to_der(pem)
        && let Some(parsed) = ParsedCertificate::from_der(&der)
    {
        cloned.parsed_chain.push(parsed);
    }
    cloned
}
