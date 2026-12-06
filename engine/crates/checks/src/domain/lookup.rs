use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};

use heptapod_core::{CheckContext, FetchFailure, FetchFailureKind};
use heptapod_db::{BoxFuture, RedisConfig};
use heptapod_http::{
    BoundedWhoisClient, FetchRequest, FetchResult, GuardedHttpClient, HttpConfigError,
    RedirectPolicy, WhoisError,
};
use redis::AsyncCommands;
use serde_json::{Map, Value};

use crate::domain::model::{
    DomainLookupConfig, DomainRegistrationRaw, DomainRegistrationResult, DomainRegistrationSource,
    DomainStatuses, MAX_RDAP_RESPONSE_BYTES, RDAP_MAX_REDIRECTS, RDAP_TIMEOUT_SECONDS,
    WHOIS_TIMEOUT_SECONDS, WhoisServerSpec,
};
use crate::domain::parser::resolve_whois_server;

/// Distinct from Laravel's PHP-serialized `laravel-rdap-servers` key so PHP and Rust caches never collide.
const RUST_RDAP_CACHE_KEY: &str = "rust-rdap-servers";

#[derive(Debug, Clone, thiserror::Error)]
pub enum DomainLookupError {
    #[error("{0}")]
    HttpWhoisUnsupported(String),

    #[error("{}", .0.detail())]
    FetchFailure(Box<FetchFailure>),

    #[error("{0}")]
    Timeout(String),

    #[error("{0}")]
    Network(String),

    #[error("{0}")]
    InvalidArgument(String),
}

pub trait RdapHttpFetcher: Send + Sync {
    fn fetch<'a>(
        &'a self,
        request: &'a FetchRequest,
        context: &'a CheckContext,
    ) -> BoxFuture<'a, Result<FetchResult, HttpConfigError>>;
}

impl RdapHttpFetcher for GuardedHttpClient {
    fn fetch<'a>(
        &'a self,
        request: &'a FetchRequest,
        context: &'a CheckContext,
    ) -> BoxFuture<'a, Result<FetchResult, HttpConfigError>> {
        Box::pin(GuardedHttpClient::fetch(self, request, context))
    }
}

pub trait WhoisQuerier: Send + Sync {
    fn query<'a>(
        &'a self,
        server: &'a str,
        domain: &'a str,
        timeout: Duration,
        query_format: Option<&'a str>,
    ) -> BoxFuture<'a, Result<String, WhoisError>>;
}

impl WhoisQuerier for BoundedWhoisClient {
    fn query<'a>(
        &'a self,
        server: &'a str,
        domain: &'a str,
        timeout: Duration,
        query_format: Option<&'a str>,
    ) -> BoxFuture<'a, Result<String, WhoisError>> {
        Box::pin(BoundedWhoisClient::query(
            self,
            server,
            domain,
            timeout,
            query_format,
        ))
    }
}

pub trait DomainRegistrationLookup: Send + Sync {
    fn fetch<'a>(
        &'a self,
        domain: &'a str,
        context: &'a CheckContext,
    ) -> BoxFuture<'a, Result<DomainRegistrationResult, DomainLookupError>>;
}

type BootstrapServices = Vec<(Vec<String>, Vec<String>)>;

struct CachedBootstrap {
    services: BootstrapServices,
    expires_at: Instant,
}

enum RdapAttemptError {
    Fetch(Box<FetchFailure>),
    InvalidResponse,
}

pub struct RdapWhoisLookup {
    http: Arc<dyn RdapHttpFetcher>,
    whois: Arc<dyn WhoisQuerier>,
    config: DomainLookupConfig,
    redis_config: Option<RedisConfig>,
    memory_cache: Mutex<Option<CachedBootstrap>>,
}

impl RdapWhoisLookup {
    pub fn new(
        http: Arc<dyn RdapHttpFetcher>,
        whois: Arc<dyn WhoisQuerier>,
        config: DomainLookupConfig,
        redis_config: Option<RedisConfig>,
    ) -> Self {
        Self {
            http,
            whois,
            config,
            redis_config,
            memory_cache: Mutex::new(None),
        }
    }

    pub fn clear_memory_cache(&self) {
        if let Ok(mut guard) = self.memory_cache.lock() {
            *guard = None;
        }
    }

    async fn fetch_json(
        &self,
        url: &str,
        context: &CheckContext,
    ) -> Result<Map<String, Value>, RdapAttemptError> {
        let request = build_rdap_request(url);
        if request.validate().is_err() {
            let mut failure = FetchFailure::new(FetchFailureKind::InvalidRequest);
            failure.exception_class = Some("InvalidArgumentException".to_owned());
            return Err(RdapAttemptError::Fetch(Box::new(failure)));
        }

        let response = self.http.fetch(&request, context).await.map_err(|_| {
            let mut failure = FetchFailure::new(FetchFailureKind::InvalidRequest);
            failure.exception_class = Some("InvalidArgumentException".to_owned());
            RdapAttemptError::Fetch(Box::new(failure))
        })?;

        if let Some(failure) = response.failure {
            return Err(RdapAttemptError::Fetch(Box::new(failure)));
        }

        let parsed: Value = serde_json::from_slice(&response.body)
            .map_err(|_| RdapAttemptError::InvalidResponse)?;
        let Value::Object(map) = parsed else {
            return Err(RdapAttemptError::InvalidResponse);
        };
        if map.is_empty() {
            return Err(RdapAttemptError::InvalidResponse);
        }
        Ok(map)
    }

    async fn resolve_rdap_server(
        &self,
        top_level_domain: &str,
        context: &CheckContext,
    ) -> Result<Option<String>, RdapAttemptError> {
        if let Some(override_url) = self.config.rdap_overrides.get(top_level_domain) {
            return Ok(Some(override_url.clone()));
        }

        let services = self.load_bootstrap_services(context).await?;
        for (tlds, urls) in &services {
            if tlds.iter().any(|t| t == top_level_domain) {
                return Ok(urls.first().cloned());
            }
        }
        Ok(None)
    }

    async fn load_bootstrap_services(
        &self,
        context: &CheckContext,
    ) -> Result<BootstrapServices, RdapAttemptError> {
        if let Ok(guard) = self.memory_cache.lock()
            && let Some(ref cached) = *guard
            && Instant::now() < cached.expires_at
        {
            return Ok(cached.services.clone());
        }

        if let Some(ref redis_cfg) = self.redis_config
            && let Some(cached) = self.read_redis_bootstrap(redis_cfg).await
        {
            self.store_memory_bootstrap(cached.clone());
            return Ok(cached);
        }

        let raw = self
            .fetch_json(&self.config.iana_bootstrap_url, context)
            .await?;
        let services = validate_bootstrap_services(raw.get("services"))
            .map_err(|_| RdapAttemptError::InvalidResponse)?;

        self.store_memory_bootstrap(services.clone());
        if let Some(ref redis_cfg) = self.redis_config {
            self.write_redis_bootstrap(redis_cfg, &services).await;
        }

        Ok(services)
    }

    fn store_memory_bootstrap(&self, services: BootstrapServices) {
        if let Ok(mut guard) = self.memory_cache.lock() {
            *guard = Some(CachedBootstrap {
                services,
                expires_at: Instant::now()
                    + Duration::from_secs(self.config.rdap_cache_ttl_seconds.max(1)),
            });
        }
    }

    async fn read_redis_bootstrap(&self, cfg: &RedisConfig) -> Option<BootstrapServices> {
        let client = redis::Client::open(cfg.cache_connection_info()).ok()?;
        let mut conn = client.get_multiplexed_async_connection().await.ok()?;
        let key = cfg.cache_key(RUST_RDAP_CACHE_KEY);
        let raw: Option<String> = conn.get(&key).await.ok()?;
        let json_str = raw?;
        let val: Value = serde_json::from_str(&json_str).ok()?;
        validate_bootstrap_services(Some(&val)).ok()
    }

    async fn write_redis_bootstrap(&self, cfg: &RedisConfig, services: &BootstrapServices) {
        let Ok(client) = redis::Client::open(cfg.cache_connection_info()) else {
            return;
        };
        let Ok(mut conn) = client.get_multiplexed_async_connection().await else {
            return;
        };
        let Ok(encoded) = serde_json::to_string(services) else {
            return;
        };
        let key = cfg.cache_key(RUST_RDAP_CACHE_KEY);
        let ttl = self.config.rdap_cache_ttl_seconds.max(1);
        let _: Result<(), _> = conn.set_ex(&key, encoded, ttl).await;
    }

    async fn try_rdap(
        &self,
        domain: &str,
        top_level_domain: &str,
        context: &CheckContext,
    ) -> Result<Option<DomainRegistrationResult>, RdapAttemptError> {
        let Some(server) = self.resolve_rdap_server(top_level_domain, context).await? else {
            return Ok(None);
        };
        let url = format!("{}/domain/{domain}", server.trim_end_matches('/'));
        let raw = self.fetch_json(&url, context).await?;

        let ldh_name = raw.get("ldhName").and_then(Value::as_str);
        let statuses = DomainStatuses::normalize_value(raw.get("status"))
            .map_err(|_| RdapAttemptError::InvalidResponse)?;
        let danger = ldh_name.is_some_and(|n| {
            n.trim_end_matches('.').eq_ignore_ascii_case(domain)
                && DomainStatuses::dangerous(&statuses)
        });

        let has_expiry = match raw.get("events") {
            None | Some(Value::Null) => false,
            Some(Value::Array(events)) => events.iter().any(|ev| {
                ev.as_object().is_some_and(|obj| {
                    obj.get("eventAction").and_then(Value::as_str) == Some("expiration")
                        && obj
                            .get("eventDate")
                            .and_then(Value::as_str)
                            .is_some_and(|d| !d.is_empty())
                })
            }),
            Some(_) => return Err(RdapAttemptError::InvalidResponse),
        };

        let does_not_publish = self
            .config
            .registry_does_not_publish
            .iter()
            .any(|t| t == top_level_domain);

        if danger || has_expiry || does_not_publish {
            Ok(Some(DomainRegistrationResult {
                source: DomainRegistrationSource::Rdap,
                raw: DomainRegistrationRaw::Rdap(raw),
                server,
            }))
        } else {
            Ok(None)
        }
    }
}

impl DomainRegistrationLookup for RdapWhoisLookup {
    fn fetch<'a>(
        &'a self,
        domain: &'a str,
        context: &'a CheckContext,
    ) -> BoxFuture<'a, Result<DomainRegistrationResult, DomainLookupError>> {
        Box::pin(async move {
            let Some(top_level_domain) = domain.rsplit('.').next().filter(|s| !s.is_empty()) else {
                return Err(DomainLookupError::InvalidArgument(
                    "Domain lookup requires a top-level domain.".to_owned(),
                ));
            };

            let is_whois_only = self.config.whois_only.iter().any(|t| t == top_level_domain);

            if !is_whois_only {
                match self.try_rdap(domain, top_level_domain, context).await {
                    Ok(Some(result)) => return Ok(result),
                    Ok(None) => {}
                    Err(RdapAttemptError::InvalidResponse) => {
                        // Unpublished or malformed RDAP coverage can still have a usable WHOIS registration.
                    }
                    Err(RdapAttemptError::Fetch(failure)) => {
                        // WHOIS is the alternate protocol for registry HTTP availability failures, not policy failures.
                        if !matches!(
                            failure.kind,
                            FetchFailureKind::HttpStatus
                                | FetchFailureKind::Timeout
                                | FetchFailureKind::Tls
                                | FetchFailureKind::Dns
                                | FetchFailureKind::Connect
                        ) {
                            return Err(DomainLookupError::FetchFailure(failure));
                        }
                    }
                }
            }

            let spec =
                resolve_whois_server(domain, &self.config.whois_overrides).ok_or_else(|| {
                    DomainLookupError::Network("WHOIS lookup returned no response.".to_owned())
                })?;

            match spec {
                WhoisServerSpec::HttpOnly(_) => Err(DomainLookupError::HttpWhoisUnsupported(
                    "registry only offers HTTP WHOIS (unsupported)".to_owned(),
                )),
                WhoisServerSpec::Tcp {
                    server,
                    query_format,
                } => {
                    let raw = self
                        .whois
                        .query(
                            &server,
                            domain,
                            Duration::from_secs(WHOIS_TIMEOUT_SECONDS),
                            query_format.as_deref(),
                        )
                        .await
                        .map_err(|err| match err {
                            WhoisError::PolicyRefused(failure) => {
                                context.policy_refusals.record((*failure).clone());
                                DomainLookupError::FetchFailure(failure)
                            }
                            WhoisError::Timeout(_) => {
                                DomainLookupError::Timeout("WHOIS lookup timed out.".to_owned())
                            }
                            WhoisError::ResponseTooLarge => DomainLookupError::Network(
                                "WHOIS response exceeds 256 KiB.".to_owned(),
                            ),
                            WhoisError::InvalidDestination(_) => DomainLookupError::Network(
                                "WHOIS requires a valid TCP registry destination.".to_owned(),
                            ),
                            WhoisError::DnsFailed(_) => DomainLookupError::Network(
                                "WHOIS target resolution failed.".to_owned(),
                            ),
                            WhoisError::ConnectionFailed(_) => DomainLookupError::Network(
                                "WHOIS registry connection failed.".to_owned(),
                            ),
                            WhoisError::IoFailed(_) => {
                                DomainLookupError::Network("WHOIS lookup failed.".to_owned())
                            }
                        })?;

                    Ok(DomainRegistrationResult {
                        source: DomainRegistrationSource::Whois,
                        raw: DomainRegistrationRaw::Whois(raw),
                        server,
                    })
                }
            }
        })
    }
}

pub fn build_rdap_request(url: &str) -> FetchRequest {
    // RFC 7480 4.2: ask for RDAP JSON explicitly; the shared request profile is HTML-first.
    // RDAP/IANA endpoints are always public third-party registries, never operator intranet hosts.
    FetchRequest::new(url)
        .header("Accept", "application/rdap+json")
        .max_wire_bytes(MAX_RDAP_RESPONSE_BYTES)
        .max_decoded_bytes(MAX_RDAP_RESPONSE_BYTES)
        .redirects(RedirectPolicy::Untrusted)
        .public_targets_only(true)
        .max_redirects(RDAP_MAX_REDIRECTS)
        .timeout_seconds(RDAP_TIMEOUT_SECONDS)
}

pub fn validate_bootstrap_services(services: Option<&Value>) -> Result<BootstrapServices, String> {
    let Some(Value::Array(entries)) = services else {
        return Err("IANA RDAP bootstrap services must be a non-empty array.".to_owned());
    };
    if entries.is_empty() {
        return Err("IANA RDAP bootstrap services must be a non-empty array.".to_owned());
    }
    let mut out = Vec::with_capacity(entries.len());
    for entry in entries {
        let Some(pair) = entry.as_array() else {
            return Err("IANA RDAP bootstrap entry must be a 2-element array.".to_owned());
        };
        if pair.len() != 2 {
            return Err("IANA RDAP bootstrap entry must be a 2-element array.".to_owned());
        }
        let tlds = parse_nonempty_string_list(&pair[0])?;
        let urls = parse_nonempty_string_list(&pair[1])?;
        out.push((tlds, urls));
    }
    Ok(out)
}

fn parse_nonempty_string_list(val: &Value) -> Result<Vec<String>, String> {
    let Some(items) = val.as_array() else {
        return Err("IANA RDAP bootstrap list must contain non-empty strings.".to_owned());
    };
    if items.is_empty() {
        return Err("IANA RDAP bootstrap list must contain non-empty strings.".to_owned());
    }
    let mut out = Vec::with_capacity(items.len());
    for item in items {
        let Some(s) = item.as_str().filter(|s| !s.is_empty()) else {
            return Err("IANA RDAP bootstrap list must contain non-empty strings.".to_owned());
        };
        out.push(s.to_owned());
    }
    Ok(out)
}
