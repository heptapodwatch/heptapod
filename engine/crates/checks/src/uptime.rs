use std::borrow::Cow;
use std::collections::{BTreeMap, HashMap};
use std::net::IpAddr;
use std::sync::Arc;
use std::time::Duration as StdDuration;

use chrono::{DateTime, Duration, Utc};
use heptapod_core::{
    AvailabilityFailure, CheckContext, CheckError, CheckOutcome, Clock, FetchFailureKind,
    HeaderPair, RunErrorCode, RunResult, SecretRedactor, TlsFailureReason,
};
use heptapod_db::{AttemptControl, BoxFuture, DbError, DbHistoryReader, PageSample, RedisConfig};
use heptapod_http::{
    CertificateFetchResult, FetchRequest, FetchResult, GuardedHttpClient, GuardedTlsFetcher,
    HttpConfigError, RedirectPolicy, TlsFetchError, TransferTiming,
};
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value, json};
use sha2::{Digest, Sha256};
use sqlx::PgPool;
use thiserror::Error;
use url::Url;

use crate::automated_block::{AutomatedCheckBlock, AutomatedCheckBlockReason};
use crate::page_content::{self, PageContent};

pub const RETRY_DELAY_SECONDS: u64 = 5;
pub const RETRY_TIMEOUT_SECONDS: i64 = 10;
pub const RETRY_BUDGET_KEY: &str = "uptime:retry";
pub const RETRY_BUDGET_WINDOW_SECONDS: u64 = 60;
pub const ASSERTION_MAX_BODY_BYTES: usize = 2 * 1024 * 1024;
pub const DEFAULT_MAX_RESPONSE_BYTES: usize = 10_485_760;
/// Usual page size: the median of the first run in each of the last 28 six-hour slots, so seven days.
pub const PAGE_HISTORY_SLOTS: i32 = 28;
pub const PAGE_HISTORY_SLOT_SECONDS: i64 = 6 * 3600;
/// Slots with a run before a size is compared with the usual one: about two days.
pub const SMALLER_PAGE_MIN_SAMPLES: usize = 8;
/// A page below a fifth (20 %) of its usual size is much smaller.
pub const SMALLER_PAGE_DIVISOR: u64 = 5;
pub const SMALLER_PAGE_RUNS: u32 = 3;
/// A shorter usual response is no page: a script's JSON without a content type changes size with its data.
pub const SMALLER_PAGE_MIN_USUAL_BYTES: u64 = 2_048;

const CHECK_ERROR_ISSUES: &[&str] = &[
    "response_too_large",
    "assertion_body_too_large",
    "bot_protection",
    "monitor_outage",
];

#[derive(Debug, Error)]
pub enum UptimeError {
    #[error("invalid uptime configuration: {0}")]
    InvalidConfig(String),

    #[error("HTTP configuration error: {0}")]
    HttpConfig(#[from] HttpConfigError),

    #[error("HTTP summary requires a valid integer status.")]
    InvalidHttpStatus,

    #[error("check run cancelled or lease lost")]
    Cancelled,

    #[error("database error: {0}")]
    Db(#[from] DbError),
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum MonitorOutageMode {
    Dns,
    Network,
}

impl MonitorOutageMode {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::Dns => "dns",
            Self::Network => "network",
        }
    }
}

pub trait HttpFetcher: Send + Sync {
    fn fetch<'a>(
        &'a self,
        request: &'a FetchRequest,
        context: &'a CheckContext,
    ) -> BoxFuture<'a, Result<FetchResult, HttpConfigError>>;
}

impl HttpFetcher for GuardedHttpClient {
    fn fetch<'a>(
        &'a self,
        request: &'a FetchRequest,
        context: &'a CheckContext,
    ) -> BoxFuture<'a, Result<FetchResult, HttpConfigError>> {
        Box::pin(GuardedHttpClient::fetch(self, request, context))
    }
}

pub trait TlsDiagnosticFetcher: Send + Sync {
    fn fetch_certificate<'a>(
        &'a self,
        hostname: &'a str,
        port: u16,
        site_host: Option<&'a str>,
    ) -> BoxFuture<'a, Result<CertificateFetchResult, TlsFetchError>>;
}

impl TlsDiagnosticFetcher for GuardedTlsFetcher {
    fn fetch_certificate<'a>(
        &'a self,
        hostname: &'a str,
        port: u16,
        site_host: Option<&'a str>,
    ) -> BoxFuture<'a, Result<CertificateFetchResult, TlsFetchError>> {
        Box::pin(GuardedTlsFetcher::fetch(self, hostname, port, site_host))
    }
}

pub trait AttemptLiveness: Send + Sync {
    fn assert_active<'a>(&'a self) -> BoxFuture<'a, Result<(), DbError>>;
}

impl AttemptLiveness for AttemptControl {
    fn assert_active<'a>(&'a self) -> BoxFuture<'a, Result<(), DbError>> {
        Box::pin(AttemptControl::assert_active(self))
    }
}

#[derive(Debug, Default, Clone, Copy)]
pub struct AlwaysActiveLiveness;

impl AttemptLiveness for AlwaysActiveLiveness {
    fn assert_active<'a>(&'a self) -> BoxFuture<'a, Result<(), DbError>> {
        Box::pin(async { Ok(()) })
    }
}

pub trait RetrySleeper: Send + Sync {
    fn sleep_checked<'a>(
        &'a self,
        seconds: u64,
        liveness: &'a dyn AttemptLiveness,
    ) -> BoxFuture<'a, Result<(), DbError>>;
}

/// Sleeps in 1-second chunks and checks `AttemptControl::assert_active` between chunks.
#[derive(Debug, Default, Clone, Copy)]
pub struct TokioChunkedSleeper;

impl RetrySleeper for TokioChunkedSleeper {
    fn sleep_checked<'a>(
        &'a self,
        seconds: u64,
        liveness: &'a dyn AttemptLiveness,
    ) -> BoxFuture<'a, Result<(), DbError>> {
        Box::pin(async move {
            for _ in 0..seconds {
                tokio::time::sleep(StdDuration::from_secs(1)).await;
                liveness.assert_active().await?;
            }
            Ok(())
        })
    }
}

pub trait RetryBudget: Send + Sync {
    fn hit<'a>(&'a self, key: &'a str, window_seconds: u64) -> BoxFuture<'a, u64>;
}

#[derive(Debug, Clone)]
pub struct RedisRetryBudget {
    redis: RedisConfig,
}

impl RedisRetryBudget {
    pub fn new(redis: RedisConfig) -> Self {
        Self { redis }
    }

    async fn hit_inner(&self, key: &str, window_seconds: u64) -> Result<u64, redis::RedisError> {
        const SCRIPT: &str = r#"
            local c = redis.call('INCR', KEYS[1])
            if c == 1 then
                redis.call('EXPIRE', KEYS[1], tonumber(ARGV[1]))
            end
            return c
        "#;
        let mut conn = self.redis.connect_cache().await?;

        let full_key = self.redis.cache_key(key);
        let script = redis::Script::new(SCRIPT);
        let count: u64 = tokio::time::timeout(
            StdDuration::from_secs(2),
            script
                .key(full_key)
                .arg(window_seconds)
                .invoke_async(&mut conn),
        )
        .await
        .map_err(|_| redis::RedisError::from((redis::ErrorKind::Io, "redis eval timeout")))??;
        Ok(count)
    }
}

impl RetryBudget for RedisRetryBudget {
    fn hit<'a>(&'a self, key: &'a str, window_seconds: u64) -> BoxFuture<'a, u64> {
        Box::pin(async move {
            match self.hit_inner(key, window_seconds).await {
                Ok(count) => count,
                Err(err) => {
                    tracing::warn!(error = %err, key, "uptime retry budget redis failed; skipping retry");
                    u64::MAX
                }
            }
        })
    }
}

#[derive(Debug, Default, Clone, Copy)]
pub struct UnlimitedRetryBudget;

impl RetryBudget for UnlimitedRetryBudget {
    fn hit<'a>(&'a self, _key: &'a str, _window_seconds: u64) -> BoxFuture<'a, u64> {
        Box::pin(async { 1 })
    }
}

/// Recent runs of the check that the current page is compared with.
pub trait PageHistory: Send + Sync {
    fn recent<'a>(
        &'a self,
        check_id: i64,
        until: DateTime<Utc>,
    ) -> BoxFuture<'a, Result<Vec<PageSample>, DbError>>;
}

#[derive(Debug, Clone)]
pub struct PgPageHistory {
    pool: PgPool,
}

impl PgPageHistory {
    pub fn new(pool: PgPool) -> Self {
        Self { pool }
    }
}

impl PageHistory for PgPageHistory {
    fn recent<'a>(
        &'a self,
        check_id: i64,
        until: DateTime<Utc>,
    ) -> BoxFuture<'a, Result<Vec<PageSample>, DbError>> {
        Box::pin(DbHistoryReader::uptime_page_samples(
            &self.pool,
            check_id,
            until,
            PAGE_HISTORY_SLOTS,
            PAGE_HISTORY_SLOT_SECONDS,
        ))
    }
}

pub trait MonitorOutageGuard: Send + Sync {
    fn evaluate_failure<'a>(
        &'a self,
        check_id: i64,
        kind: FetchFailureKind,
        now: DateTime<Utc>,
    ) -> BoxFuture<'a, Option<MonitorOutageMode>>;
}

#[derive(Debug, Default, Clone, Copy)]
pub struct NoopMonitorOutageGuard;

impl MonitorOutageGuard for NoopMonitorOutageGuard {
    fn evaluate_failure<'a>(
        &'a self,
        _check_id: i64,
        _kind: FetchFailureKind,
        _now: DateTime<Utc>,
    ) -> BoxFuture<'a, Option<MonitorOutageMode>> {
        Box::pin(async { None })
    }
}

/// Monitor outage detection (burst ZSETs, cached verdict, and background control probes); PHP's
/// `MonitorOutageDetector` reads the same Redis keys for the System issue.
#[derive(Debug, Clone)]
pub struct RedisMonitorOutageGuard {
    redis: RedisConfig,
    configured: bool,
    dns_hosts: Vec<String>,
    ip_targets: Vec<String>,
    probe_timeout_seconds: u64,
}

impl RedisMonitorOutageGuard {
    pub const VERDICT_KEY: &'static str = "heptapod:monitor-outage:verdict";
    pub const PROBE_LOCK_KEY: &'static str = "heptapod:monitor-outage:probe-lock";
    pub const BURST_KEY: &'static str = "heptapod:monitor-outage:burst";
    pub const DNS_BURST_KEY: &'static str = "heptapod:monitor-outage:burst:dns";
    pub const BURST_MIN_CHECKS: i64 = 3;
    pub const WINDOW_SECONDS: i64 = 120;
    pub const VERDICT_SOFT_AGE_SECONDS: i64 = 60;
    pub const VERDICT_HARD_TTL_SECONDS: u64 = 180;

    pub fn new(redis: RedisConfig, configured: bool) -> Self {
        Self {
            redis,
            configured,
            dns_hosts: Vec::new(),
            ip_targets: Vec::new(),
            probe_timeout_seconds: 5,
        }
    }

    pub fn from_env(redis: RedisConfig) -> Self {
        let dns_raw = std::env::var("HEPTAPOD_CONTROL_PROBE_DNS_HOSTS")
            .unwrap_or_else(|_| "one.one.one.one,dns.google".to_owned());
        let ip_raw = std::env::var("HEPTAPOD_CONTROL_PROBE_IP_TARGETS")
            .unwrap_or_else(|_| "1.1.1.1:443,8.8.8.8:443".to_owned());
        let dns_hosts: Vec<String> = dns_raw
            .split(',')
            .map(str::trim)
            .filter(|s| !s.is_empty())
            .map(ToOwned::to_owned)
            .collect();
        let ip_targets: Vec<String> = ip_raw
            .split(',')
            .map(str::trim)
            .filter(|s| !s.is_empty())
            .map(ToOwned::to_owned)
            .collect();
        let probe_timeout_seconds = std::env::var("HEPTAPOD_CONTROL_PROBE_TIMEOUT_SECONDS")
            .ok()
            .and_then(|v| v.trim().parse::<u64>().ok())
            .filter(|&v| v > 0)
            .unwrap_or(5);
        let configured = !dns_hosts.is_empty() || !ip_targets.is_empty();
        Self {
            redis,
            configured,
            dns_hosts,
            ip_targets,
            probe_timeout_seconds,
        }
    }

    fn spawn_control_probe(&self) {
        if self.dns_hosts.is_empty() && self.ip_targets.is_empty() {
            return;
        }
        let guard = self.clone();
        tokio::spawn(async move {
            if let Err(err) = guard.run_control_probe().await {
                tracing::warn!(error = %err, "background control probe failed");
            }
        });
    }

    async fn run_control_probe(&self) -> Result<(), redis::RedisError> {
        let mut conn = self.redis.connect_cache().await?;

        let lock_key = format!("{}{}", self.redis.redis_prefix, Self::PROBE_LOCK_KEY);
        let acquired: Option<String> = redis::cmd("SET")
            .arg(&lock_key)
            .arg("1")
            .arg("NX")
            .arg("EX")
            .arg(30)
            .query_async(&mut conn)
            .await?;
        if acquired.is_none() {
            return Ok(());
        }

        let per_probe = StdDuration::from_secs(self.probe_timeout_seconds);
        let mut dns_passed: i64 = 0;
        for host in &self.dns_hosts {
            let ok = tokio::time::timeout(per_probe, tokio::net::lookup_host((host.as_str(), 443)))
                .await
                .is_ok_and(|res| res.is_ok_and(|mut iter| iter.next().is_some()));
            if ok {
                dns_passed += 1;
            }
        }
        let mut ip_passed: i64 = 0;
        for target in &self.ip_targets {
            let ok =
                tokio::time::timeout(per_probe, tokio::net::TcpStream::connect(target.as_str()))
                    .await
                    .is_ok_and(|res| res.is_ok());
            if ok {
                ip_passed += 1;
            }
        }

        let probed_at = Utc::now().to_rfc3339_opts(chrono::SecondsFormat::Secs, true);
        let serialized = format!(
            "a:5:{{s:10:\"dns_passed\";i:{};s:9:\"dns_total\";i:{};s:9:\"ip_passed\";i:{};s:8:\"ip_total\";i:{};s:9:\"probed_at\";s:{}:\"{}\";}}",
            dns_passed,
            self.dns_hosts.len() as i64,
            ip_passed,
            self.ip_targets.len() as i64,
            probed_at.len(),
            probed_at,
        );
        let verdict_key = self.redis.cache_key(Self::VERDICT_KEY);
        let _: () = redis::cmd("SETEX")
            .arg(&verdict_key)
            .arg(Self::VERDICT_HARD_TTL_SECONDS)
            .arg(&serialized)
            .query_async(&mut conn)
            .await?;
        Ok(())
    }

    async fn evaluate_inner(
        &self,
        check_id: i64,
        kind: FetchFailureKind,
        now: DateTime<Utc>,
    ) -> Result<Option<MonitorOutageMode>, redis::RedisError> {
        const RECORD_BURST_SCRIPT: &str = r#"
            redis.call('ZREMRANGEBYSCORE', KEYS[1], '-inf', tonumber(ARGV[2]) - 1)
            redis.call('ZADD', KEYS[1], ARGV[1], ARGV[3])
            redis.call('EXPIRE', KEYS[1], ARGV[4])
            if #KEYS > 1 then
                redis.call('ZREMRANGEBYSCORE', KEYS[2], '-inf', tonumber(ARGV[2]) - 1)
                redis.call('ZADD', KEYS[2], ARGV[1], ARGV[3])
                redis.call('EXPIRE', KEYS[2], ARGV[4])
            end
            return redis.call('ZCOUNT', KEYS[1], ARGV[2], '+inf')
        "#;

        let mut conn = self.redis.connect_cache().await?;

        let ts = now.timestamp();
        let cutoff = ts - Self::WINDOW_SECONDS;
        let ttl = Self::WINDOW_SECONDS * 2;
        let burst_key = format!("{}{}", self.redis.redis_prefix, Self::BURST_KEY);
        let dns_burst_key = format!("{}{}", self.redis.redis_prefix, Self::DNS_BURST_KEY);

        let script = redis::Script::new(RECORD_BURST_SCRIPT);
        let mut inv = script.key(&burst_key);
        if kind == FetchFailureKind::Dns {
            inv.key(&dns_burst_key);
        }
        let burst_count: i64 = tokio::time::timeout(
            StdDuration::from_secs(2),
            inv.arg(ts)
                .arg(cutoff)
                .arg(check_id.to_string())
                .arg(ttl)
                .invoke_async(&mut conn),
        )
        .await
        .map_err(|_| {
            redis::RedisError::from((redis::ErrorKind::Io, "redis burst eval timeout"))
        })??;

        if burst_count < Self::BURST_MIN_CHECKS {
            return Ok(None);
        }

        let verdict_key = self.redis.cache_key(Self::VERDICT_KEY);
        let raw_verdict: Option<String> = tokio::time::timeout(
            StdDuration::from_secs(2),
            redis::cmd("GET").arg(&verdict_key).query_async(&mut conn),
        )
        .await
        .map_err(|_| {
            redis::RedisError::from((redis::ErrorKind::Io, "redis verdict read timeout"))
        })??;

        let Some(raw) = raw_verdict else {
            self.spawn_control_probe();
            return Ok(None);
        };
        let Some(verdict) = parse_control_probe_verdict(&raw) else {
            self.spawn_control_probe();
            return Ok(None);
        };
        let age_seconds = (now - verdict.probed_at).num_seconds();
        if age_seconds >= Self::VERDICT_HARD_TTL_SECONDS as i64 {
            self.spawn_control_probe();
            return Ok(None);
        }
        if age_seconds >= Self::VERDICT_SOFT_AGE_SECONDS {
            self.spawn_control_probe();
        }
        Ok(verdict.covers_mode(kind))
    }
}

impl MonitorOutageGuard for RedisMonitorOutageGuard {
    fn evaluate_failure<'a>(
        &'a self,
        check_id: i64,
        kind: FetchFailureKind,
        now: DateTime<Utc>,
    ) -> BoxFuture<'a, Option<MonitorOutageMode>> {
        Box::pin(async move {
            if !self.configured
                || !matches!(
                    kind,
                    FetchFailureKind::Dns | FetchFailureKind::Connect | FetchFailureKind::Timeout
                )
            {
                return None;
            }
            match self.evaluate_inner(check_id, kind, now).await {
                Ok(mode) => mode,
                Err(err) => {
                    tracing::warn!(error = %err, check_id, "monitor outage guard failed; keeping site uptime result");
                    None
                }
            }
        })
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
struct ControlProbeVerdict {
    dns_passed: i64,
    dns_total: i64,
    ip_passed: i64,
    ip_total: i64,
    probed_at: DateTime<Utc>,
}

impl ControlProbeVerdict {
    fn ip_failed(self) -> bool {
        self.ip_total > 0 && self.ip_passed == 0
    }

    fn dns_failed(self) -> bool {
        self.dns_total > 0 && self.dns_passed == 0
    }

    fn covers_mode(self, kind: FetchFailureKind) -> Option<MonitorOutageMode> {
        if self.ip_failed() {
            if matches!(
                kind,
                FetchFailureKind::Connect | FetchFailureKind::Timeout | FetchFailureKind::Dns
            ) {
                return Some(MonitorOutageMode::Network);
            }
            return None;
        }
        if self.dns_failed() && kind == FetchFailureKind::Dns {
            return Some(MonitorOutageMode::Dns);
        }
        None
    }
}

fn parse_control_probe_verdict(raw: &str) -> Option<ControlProbeVerdict> {
    if let Ok(Value::Object(map)) = serde_json::from_str::<Value>(raw) {
        let dns_passed = map.get("dns_passed")?.as_i64()?;
        let dns_total = map.get("dns_total")?.as_i64()?;
        let ip_passed = map.get("ip_passed")?.as_i64()?;
        let ip_total = map.get("ip_total")?.as_i64()?;
        let probed_raw = map.get("probed_at")?.as_str()?;
        let probed_at = DateTime::parse_from_rfc3339(probed_raw)
            .ok()?
            .with_timezone(&Utc);
        return Some(ControlProbeVerdict {
            dns_passed,
            dns_total,
            ip_passed,
            ip_total,
            probed_at,
        });
    }

    // Laravel Cache::store('redis') stores arrays using PHP serialize().
    parse_php_serialized_verdict(raw)
}

fn parse_php_serialized_verdict(raw: &str) -> Option<ControlProbeVerdict> {
    let extract_int = |key: &str| -> Option<i64> {
        let needle = format!("s:{}:\"{key}\";i:", key.len());
        let start = raw.find(&needle)? + needle.len();
        let rest = &raw[start..];
        let end = rest.find(';')?;
        rest[..end].parse::<i64>().ok()
    };
    let probed_needle = "s:9:\"probed_at\";s:";
    let p_start = raw.find(probed_needle)? + probed_needle.len();
    let p_rest = &raw[p_start..];
    let colon_quote = p_rest.find(":\"")?;
    let p_len: usize = p_rest[..colon_quote].parse().ok()?;
    let val_start = colon_quote + 2;
    let probed_str = p_rest.get(val_start..val_start + p_len)?;
    let probed_at = DateTime::parse_from_rfc3339(probed_str)
        .ok()?
        .with_timezone(&Utc);
    Some(ControlProbeVerdict {
        dns_passed: extract_int("dns_passed")?,
        dns_total: extract_int("dns_total")?,
        ip_passed: extract_int("ip_passed")?,
        ip_total: extract_int("ip_total")?,
        probed_at,
    })
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct ExpectedResponseHeader {
    pub name: String,
    pub condition: String,
    pub value: String,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct BodyAssertion {
    pub path: String,
    pub operator: String,
    #[serde(default)]
    pub value: Option<String>,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct PayloadPair {
    pub name: String,
    pub value: String,
}

#[derive(Debug, Clone)]
pub struct UptimeConfig {
    pub http_verb: String,
    pub look_for_string: Option<String>,
    pub absent_string: Option<String>,
    pub expected_response_headers: Vec<ExpectedResponseHeader>,
    pub response_body_assertions: Vec<BodyAssertion>,
    pub payload: Vec<PayloadPair>,
    pub raw_payload: Option<String>,
    pub timeout: i64,
    pub valid_status_codes: Vec<String>,
    pub max_redirect_count: usize,
    pub expected_final_redirect_url: Option<String>,
    pub http_client_headers: Vec<HeaderPair>,
    pub detect_broken_pages: bool,
}

impl Default for UptimeConfig {
    fn default() -> Self {
        Self {
            http_verb: "GET".to_owned(),
            look_for_string: None,
            absent_string: None,
            expected_response_headers: Vec::new(),
            response_body_assertions: Vec::new(),
            payload: Vec::new(),
            raw_payload: None,
            timeout: 30,
            valid_status_codes: vec!["2*".to_owned()],
            max_redirect_count: 5,
            expected_final_redirect_url: None,
            http_client_headers: Vec::new(),
            detect_broken_pages: true,
        }
    }
}

impl UptimeConfig {
    pub fn from_value(value: &Value) -> Result<Self, UptimeError> {
        let mut cfg = Self::default();
        let Some(map) = value.as_object() else {
            return Ok(cfg);
        };

        if let Some(v) = map.get("http_verb")
            && !v.is_null()
        {
            let verb = v
                .as_str()
                .ok_or_else(|| UptimeError::InvalidConfig("http_verb must be a string".to_owned()))?
                .to_ascii_uppercase();
            if !matches!(
                verb.as_str(),
                "GET" | "HEAD" | "POST" | "PUT" | "PATCH" | "DELETE" | "OPTIONS"
            ) {
                return Err(UptimeError::InvalidConfig(format!(
                    "unsupported http_verb: {verb}"
                )));
            }
            cfg.http_verb = verb;
        }

        if let Some(v) = map.get("look_for_string") {
            cfg.look_for_string = match v {
                Value::Null => None,
                Value::String(s) => Some(s.clone()),
                _ => {
                    return Err(UptimeError::InvalidConfig(
                        "look_for_string must be string or null".to_owned(),
                    ));
                }
            };
        }

        if let Some(v) = map.get("absent_string") {
            cfg.absent_string = match v {
                Value::Null => None,
                Value::String(s) => Some(s.clone()),
                _ => {
                    return Err(UptimeError::InvalidConfig(
                        "absent_string must be string or null".to_owned(),
                    ));
                }
            };
        }

        if let Some(v) = map.get("expected_response_headers")
            && !v.is_null()
        {
            let headers: Vec<ExpectedResponseHeader> = serde_json::from_value(v.clone())
                .map_err(|e| UptimeError::InvalidConfig(e.to_string()))?;
            for h in &headers {
                if !matches!(
                    h.condition.as_str(),
                    "equals" | "not equals" | "contains" | "not contains"
                ) {
                    return Err(UptimeError::InvalidConfig(format!(
                        "invalid header condition: {}",
                        h.condition
                    )));
                }
            }
            cfg.expected_response_headers = headers;
        }

        if let Some(v) = map.get("response_body_assertions")
            && !v.is_null()
        {
            let assertions: Vec<BodyAssertion> = serde_json::from_value(v.clone())
                .map_err(|e| UptimeError::InvalidConfig(e.to_string()))?;
            if assertions.len() > 10 {
                return Err(UptimeError::InvalidConfig(
                    "response_body_assertions supports at most 10 rules".to_owned(),
                ));
            }
            for a in &assertions {
                if !matches!(
                    a.operator.as_str(),
                    "equals"
                        | "not equals"
                        | "contains"
                        | "greater than"
                        | "less than"
                        | "exists"
                        | "does not exist"
                ) {
                    return Err(UptimeError::InvalidConfig(format!(
                        "invalid body assertion operator: {}",
                        a.operator
                    )));
                }
            }
            cfg.response_body_assertions = assertions;
        }

        if let Some(v) = map.get("payload")
            && !v.is_null()
        {
            cfg.payload = serde_json::from_value(v.clone())
                .map_err(|e| UptimeError::InvalidConfig(e.to_string()))?;
        }

        if let Some(v) = map.get("raw_payload") {
            cfg.raw_payload = match v {
                Value::Null => None,
                Value::String(s) => {
                    serde_json::from_str::<Value>(s).map_err(|_| {
                        UptimeError::InvalidConfig("raw_payload must be valid JSON".to_owned())
                    })?;
                    Some(s.clone())
                }
                _ => {
                    return Err(UptimeError::InvalidConfig(
                        "raw_payload must be string or null".to_owned(),
                    ));
                }
            };
        }

        if let Some(v) = map.get("timeout")
            && !v.is_null()
        {
            let timeout = v
                .as_i64()
                .ok_or_else(|| UptimeError::InvalidConfig("timeout must be integer".to_owned()))?;
            if timeout < 1 {
                return Err(UptimeError::InvalidConfig(
                    "timeout must be at least 1".to_owned(),
                ));
            }
            cfg.timeout = timeout;
        }

        if let Some(v) = map.get("valid_status_codes")
            && !v.is_null()
        {
            let codes: Vec<String> = serde_json::from_value(v.clone())
                .map_err(|e| UptimeError::InvalidConfig(e.to_string()))?;
            if codes.is_empty() {
                return Err(UptimeError::InvalidConfig(
                    "valid_status_codes must not be empty".to_owned(),
                ));
            }
            cfg.valid_status_codes = codes;
        }

        if let Some(v) = map.get("max_redirect_count")
            && !v.is_null()
        {
            let max_r = v.as_i64().ok_or_else(|| {
                UptimeError::InvalidConfig("max_redirect_count must be integer".to_owned())
            })?;
            if max_r < 0 {
                return Err(UptimeError::InvalidConfig(
                    "max_redirect_count must be non-negative".to_owned(),
                ));
            }
            cfg.max_redirect_count = usize::try_from(max_r).map_err(|_| {
                UptimeError::InvalidConfig("max_redirect_count overflow".to_owned())
            })?;
        }

        if let Some(v) = map.get("expected_final_redirect_url") {
            cfg.expected_final_redirect_url = match v {
                Value::Null => None,
                Value::String(s) => Some(s.clone()),
                _ => {
                    return Err(UptimeError::InvalidConfig(
                        "expected_final_redirect_url must be string or null".to_owned(),
                    ));
                }
            };
        }

        if let Some(v) = map.get("http_client_headers")
            && !v.is_null()
        {
            cfg.http_client_headers = serde_json::from_value(v.clone())
                .map_err(|e| UptimeError::InvalidConfig(e.to_string()))?;
        }

        if let Some(v) = map.get("detect_broken_pages")
            && !v.is_null()
        {
            cfg.detect_broken_pages = v.as_bool().ok_or_else(|| {
                UptimeError::InvalidConfig("detect_broken_pages must be a boolean".to_owned())
            })?;
        }

        Ok(cfg)
    }
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct FirstAttemptEvidence {
    pub status_code: Option<u16>,
    pub issues: Vec<String>,
    pub failure_kind: Option<String>,
}

/// What a run saw of an HTML page, kept so that later runs can compare with it.
#[derive(Debug, Clone, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(default)]
pub struct PageEvidence {
    /// Fingerprint of the requested URL: pages of an earlier site URL are no history of this one.
    pub url: String,
    pub blank: bool,
    /// Set when the page is empty or much smaller than usual.
    pub usual_size_in_bytes: Option<u64>,
    /// Consecutive runs with a much smaller page; a failed run keeps the count of a warning.
    pub smaller_runs: u32,
    pub error_page: Option<String>,
}

impl PageEvidence {
    fn is_smaller(&self) -> bool {
        self.smaller_runs >= SMALLER_PAGE_RUNS
    }
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct UptimeEvidence {
    pub status_code: Option<u16>,
    pub issues: Vec<String>,
    pub failure_kind: Option<String>,
    pub timeout_seconds: Option<i64>,
    pub effective_url: Option<String>,
    pub expected_url: Option<String>,
    pub required_string: Option<String>,
    pub absent_string: Option<String>,
    pub first_attempt: Option<FirstAttemptEvidence>,
    pub page: Option<PageEvidence>,
}

impl UptimeEvidence {
    pub fn redacted_evidence(&self, secrets: &[String], urls: &[String]) -> Value {
        let redact = |value: Option<&str>| -> Value {
            match value {
                None => Value::Null,
                Some(s) => Value::String(SecretRedactor::redact(s, secrets, urls)),
            }
        };

        let mut map = Map::new();
        map.insert("status_code".to_owned(), json!(self.status_code));
        map.insert("issues".to_owned(), json!(self.issues));
        map.insert("failure_kind".to_owned(), json!(self.failure_kind));
        map.insert("timeout_seconds".to_owned(), json!(self.timeout_seconds));
        map.insert(
            "effective_url".to_owned(),
            redact(self.effective_url.as_deref()),
        );
        map.insert(
            "expected_url".to_owned(),
            redact(self.expected_url.as_deref()),
        );
        map.insert(
            "required_string".to_owned(),
            redact(self.required_string.as_deref()),
        );
        map.insert(
            "absent_string".to_owned(),
            redact(self.absent_string.as_deref()),
        );
        map.insert("first_attempt".to_owned(), json!(self.first_attempt));
        map.insert("page".to_owned(), json!(self.page));
        Value::Object(map)
    }
}

#[derive(Debug, Clone, Copy, Default)]
pub struct TransferStats {
    pub namelookup_time: Option<f64>,
    pub connect_time: Option<f64>,
    pub appconnect_time: Option<f64>,
    pub starttransfer_time: Option<f64>,
    pub pretransfer_time: Option<f64>,
    pub redirect_time: Option<f64>,
    pub total_time: Option<f64>,
    pub header_size: Option<u64>,
    pub size_download: Option<u64>,
    pub speed_download: Option<u64>,
}

impl From<&TransferTiming> for TransferStats {
    fn from(t: &TransferTiming) -> Self {
        Self {
            namelookup_time: Some(t.namelookup_time),
            connect_time: Some(t.connect_time),
            appconnect_time: Some(t.appconnect_time),
            starttransfer_time: Some(t.starttransfer_time),
            pretransfer_time: Some(t.pretransfer_time),
            redirect_time: Some(t.redirect_time),
            total_time: Some(t.total_time),
            header_size: Some(t.header_size),
            size_download: Some(t.size_download),
            speed_download: Some(t.speed_download.max(0.0) as u64),
        }
    }
}

#[derive(Debug, Clone, PartialEq)]
pub struct UptimeMetrics {
    pub dns_time_in_seconds: Option<f64>,
    pub tcp_time_in_seconds: Option<f64>,
    pub ssl_handshake_time_in_seconds: Option<f64>,
    pub remote_server_processing_time_in_seconds: Option<f64>,
    pub download_time_in_seconds: Option<f64>,
    pub total_time_in_seconds: Option<f64>,
    /// Decoded body length. `curl.size_download` counts wire bytes, which change when a server switches compression.
    pub body_size_in_bytes: Option<u64>,
    pub curl: Map<String, Value>,
    pub date: String,
}

impl UptimeMetrics {
    pub fn from_transfers(
        transfers: &[TransferStats],
        body_size_in_bytes: Option<u64>,
        started_at: DateTime<Utc>,
    ) -> Self {
        let last = transfers.last().copied().unwrap_or_default();
        let mut curl = Map::new();
        curl.insert(
            "namelookup_time".to_owned(),
            opt_json_f64(last.namelookup_time),
        );
        curl.insert("connect_time".to_owned(), opt_json_f64(last.connect_time));
        curl.insert(
            "appconnect_time".to_owned(),
            opt_json_f64(last.appconnect_time),
        );
        curl.insert(
            "starttransfer_time".to_owned(),
            opt_json_f64(last.starttransfer_time),
        );
        curl.insert(
            "pretransfer_time".to_owned(),
            opt_json_f64(last.pretransfer_time),
        );
        curl.insert("redirect_time".to_owned(), opt_json_f64(last.redirect_time));
        curl.insert("total_time".to_owned(), opt_json_f64(last.total_time));
        curl.insert("header_size".to_owned(), json!(last.header_size));
        curl.insert("size_download".to_owned(), json!(last.size_download));
        curl.insert("speed_download".to_owned(), json!(last.speed_download));

        Self {
            dns_time_in_seconds: compute_phase(transfers, |t| t.namelookup_time, None, false),
            tcp_time_in_seconds: compute_phase(
                transfers,
                |t| t.connect_time,
                Some(|t: &TransferStats| t.namelookup_time),
                false,
            ),
            ssl_handshake_time_in_seconds: compute_phase(
                transfers,
                |t| t.appconnect_time,
                Some(|t: &TransferStats| t.connect_time),
                true,
            ),
            remote_server_processing_time_in_seconds: compute_phase(
                transfers,
                |t| t.starttransfer_time,
                Some(|t: &TransferStats| t.pretransfer_time),
                false,
            ),
            download_time_in_seconds: compute_phase(
                transfers,
                |t| t.total_time,
                Some(|t: &TransferStats| t.starttransfer_time),
                false,
            ),
            total_time_in_seconds: compute_phase(transfers, |t| t.total_time, None, false),
            body_size_in_bytes,
            curl,
            date: started_at.format("%Y-%m-%dT%H:%M:%S+00:00").to_string(),
        }
    }

    pub fn to_value(&self) -> Value {
        let mut map = Map::new();
        map.insert(
            "dns_time_in_seconds".to_owned(),
            opt_json_f64(self.dns_time_in_seconds),
        );
        map.insert(
            "tcp_time_in_seconds".to_owned(),
            opt_json_f64(self.tcp_time_in_seconds),
        );
        map.insert(
            "ssl_handshake_time_in_seconds".to_owned(),
            opt_json_f64(self.ssl_handshake_time_in_seconds),
        );
        map.insert(
            "remote_server_processing_time_in_seconds".to_owned(),
            opt_json_f64(self.remote_server_processing_time_in_seconds),
        );
        map.insert(
            "download_time_in_seconds".to_owned(),
            opt_json_f64(self.download_time_in_seconds),
        );
        map.insert(
            "total_time_in_seconds".to_owned(),
            opt_json_f64(self.total_time_in_seconds),
        );
        map.insert(
            "body_size_in_bytes".to_owned(),
            json!(self.body_size_in_bytes),
        );
        map.insert("curl".to_owned(), Value::Object(self.curl.clone()));
        map.insert("date".to_owned(), Value::String(self.date.clone()));
        Value::Object(map)
    }
}

fn opt_json_f64(val: Option<f64>) -> Value {
    match val {
        None => Value::Null,
        Some(v) => {
            let v = if v == 0.0 { 0.0 } else { v };
            if v.fract() == 0.0 && v >= i64::MIN as f64 && v <= i64::MAX as f64 {
                Value::from(v as i64)
            } else {
                Value::from(v)
            }
        }
    }
}

fn compute_phase(
    transfers: &[TransferStats],
    end: fn(&TransferStats) -> Option<f64>,
    start: Option<fn(&TransferStats) -> Option<f64>>,
    tls: bool,
) -> Option<f64> {
    if transfers.is_empty() {
        return None;
    }
    let mut sum = 0.0;
    for stats in transfers {
        let until = end(stats)?;
        let from = match start {
            None => 0.0,
            Some(f) => f(stats)?,
        };
        if tls && until == 0.0 {
            continue;
        }
        sum += (until - from).max(0.0);
    }
    Some(sum)
}

pub struct UptimeSummary;

impl UptimeSummary {
    pub fn present(
        summary: &str,
        params: BTreeMap<String, Value>,
    ) -> Result<(String, BTreeMap<String, Value>), UptimeError> {
        if !matches!(
            summary,
            "causes.http" | "causes.http_timing" | "uptime.http_reason"
        ) {
            return Ok((summary.to_owned(), params));
        }

        let status = params
            .get("status")
            .and_then(Value::as_i64)
            .ok_or(UptimeError::InvalidHttpStatus)?;
        if !(100..=999).contains(&status) {
            return Err(UptimeError::InvalidHttpStatus);
        }
        let status_u16 = u16::try_from(status).map_err(|_| UptimeError::InvalidHttpStatus)?;

        let mut out_params = BTreeMap::new();
        out_params.insert("status".to_owned(), Value::from(status));
        if let Some(reason) = symfony_http_status_text(status_u16) {
            out_params.insert("reason".to_owned(), Value::String(reason.to_owned()));
            Ok(("uptime.http_reason".to_owned(), out_params))
        } else {
            Ok(("causes.http".to_owned(), out_params))
        }
    }
}

/// Exact table matching `Symfony\Component\HttpFoundation\Response::$statusTexts`.
pub const fn symfony_http_status_text(status: u16) -> Option<&'static str> {
    match status {
        100 => Some("Continue"),
        101 => Some("Switching Protocols"),
        102 => Some("Processing"),
        103 => Some("Early Hints"),
        200 => Some("OK"),
        201 => Some("Created"),
        202 => Some("Accepted"),
        203 => Some("Non-Authoritative Information"),
        204 => Some("No Content"),
        205 => Some("Reset Content"),
        206 => Some("Partial Content"),
        207 => Some("Multi-Status"),
        208 => Some("Already Reported"),
        226 => Some("IM Used"),
        300 => Some("Multiple Choices"),
        301 => Some("Moved Permanently"),
        302 => Some("Found"),
        303 => Some("See Other"),
        304 => Some("Not Modified"),
        305 => Some("Use Proxy"),
        307 => Some("Temporary Redirect"),
        308 => Some("Permanent Redirect"),
        400 => Some("Bad Request"),
        401 => Some("Unauthorized"),
        402 => Some("Payment Required"),
        403 => Some("Forbidden"),
        404 => Some("Not Found"),
        405 => Some("Method Not Allowed"),
        406 => Some("Not Acceptable"),
        407 => Some("Proxy Authentication Required"),
        408 => Some("Request Timeout"),
        409 => Some("Conflict"),
        410 => Some("Gone"),
        411 => Some("Length Required"),
        412 => Some("Precondition Failed"),
        413 => Some("Content Too Large"),
        414 => Some("URI Too Long"),
        415 => Some("Unsupported Media Type"),
        416 => Some("Range Not Satisfiable"),
        417 => Some("Expectation Failed"),
        418 => Some("I'm a teapot"),
        421 => Some("Misdirected Request"),
        422 => Some("Unprocessable Content"),
        423 => Some("Locked"),
        424 => Some("Failed Dependency"),
        425 => Some("Too Early"),
        426 => Some("Upgrade Required"),
        428 => Some("Precondition Required"),
        429 => Some("Too Many Requests"),
        431 => Some("Request Header Fields Too Large"),
        451 => Some("Unavailable For Legal Reasons"),
        500 => Some("Internal Server Error"),
        501 => Some("Not Implemented"),
        502 => Some("Bad Gateway"),
        503 => Some("Service Unavailable"),
        504 => Some("Gateway Timeout"),
        505 => Some("HTTP Version Not Supported"),
        506 => Some("Variant Also Negotiates"),
        507 => Some("Insufficient Storage"),
        508 => Some("Loop Detected"),
        510 => Some("Not Extended"),
        511 => Some("Network Authentication Required"),
        _ => None,
    }
}

#[derive(Debug, Clone, Default)]
struct UptimeObservation {
    transfers: Vec<TransferStats>,
    status: Option<u16>,
    issues: Vec<String>,
    failure: Option<FetchFailureKind>,
    effective_url: Option<String>,
    tls_reason: Option<TlsFailureReason>,
    tls_target: Option<String>,
    body_size: Option<u64>,
    page: Option<PageEvidence>,
}

pub struct UptimeCheck {
    http: Arc<dyn HttpFetcher>,
    tls: Option<Arc<dyn TlsDiagnosticFetcher>>,
    sleeper: Arc<dyn RetrySleeper>,
    retry_budget: Arc<dyn RetryBudget>,
    outage_guard: Arc<dyn MonitorOutageGuard>,
    pages: Arc<dyn PageHistory>,
    clock: Arc<dyn Clock>,
    max_response_bytes: usize,
    retry_budget_cap: u64,
}

impl UptimeCheck {
    #[expect(
        clippy::too_many_arguments,
        reason = "explicit dependency injection for HTTP, TLS, sleeper, budget, outage guard, page history, clock and limits"
    )]
    pub fn new(
        http: Arc<dyn HttpFetcher>,
        tls: Option<Arc<dyn TlsDiagnosticFetcher>>,
        sleeper: Arc<dyn RetrySleeper>,
        retry_budget: Arc<dyn RetryBudget>,
        outage_guard: Arc<dyn MonitorOutageGuard>,
        pages: Arc<dyn PageHistory>,
        clock: Arc<dyn Clock>,
        max_response_bytes: usize,
        retry_budget_cap: u64,
    ) -> Self {
        Self {
            http,
            tls,
            sleeper,
            retry_budget,
            outage_guard,
            pages,
            clock,
            max_response_bytes: max_response_bytes.max(1),
            retry_budget_cap,
        }
    }

    pub async fn execute(
        &self,
        context: &CheckContext,
        liveness: &dyn AttemptLiveness,
    ) -> Result<CheckOutcome, UptimeError> {
        let config = UptimeConfig::from_value(&context.config)?;
        let request = build_fetch_request(&context.url, &config, self.max_response_bytes);

        let first_response = self.http.fetch(&request, context).await?;
        let observation = self.observe(context, &config, &first_response).await?;

        if !is_down(context, &observation) {
            return self
                .build_outcome(context, &config, observation, None, None, None)
                .await;
        }

        // The retry ends by the attempt deadline and before the next scheduled run, whichever comes first.
        let end_ms = context
            .deadline
            .timestamp_millis()
            .min(context.next_run_at.timestamp_millis());
        let seconds_left = || -> i64 { (end_ms - self.clock.now().timestamp_millis()) / 1000 };

        if seconds_left() - (RETRY_DELAY_SECONDS as i64) < 1
            || self
                .retry_budget
                .hit(RETRY_BUDGET_KEY, RETRY_BUDGET_WINDOW_SECONDS)
                .await
                > self.retry_budget_cap
        {
            return self
                .guarded_outcome(context, &config, observation, None, None)
                .await;
        }

        self.sleeper
            .sleep_checked(RETRY_DELAY_SECONDS, liveness)
            .await
            .map_err(|err| match err {
                DbError::Cancelled => UptimeError::Cancelled,
                other => UptimeError::Db(other),
            })?;

        // A run cancelled or replaced during the pause must not send its retry.
        liveness.assert_active().await.map_err(|err| match err {
            DbError::Cancelled => UptimeError::Cancelled,
            other => UptimeError::Db(other),
        })?;

        let retry_seconds = RETRY_TIMEOUT_SECONDS
            .min(config.timeout)
            .min(seconds_left());
        if retry_seconds < 1 {
            return self
                .guarded_outcome(context, &config, observation, None, None)
                .await;
        }

        let mut retry_ctx = context.clone();
        retry_ctx.deadline = self.clock.now() + Duration::seconds(retry_seconds);

        let retry_response = self.http.fetch(&request, &retry_ctx).await?;
        let retry_observation = self.observe(&retry_ctx, &config, &retry_response).await?;
        let first_attempt = FirstAttemptEvidence {
            status_code: observation.status,
            issues: observation.issues,
            failure_kind: observation.failure.map(|k| k.as_str().to_owned()),
        };

        self.guarded_outcome(
            context,
            &config,
            retry_observation,
            Some(first_attempt),
            Some(retry_seconds),
        )
        .await
    }

    async fn observe(
        &self,
        context: &CheckContext,
        config: &UptimeConfig,
        response: &FetchResult,
    ) -> Result<UptimeObservation, UptimeError> {
        let mut observation = observe_response(context, config, response);
        if !config.detect_broken_pages {
            return Ok(observation);
        }
        let mut page = PageEvidence {
            url: url_fingerprint(&context.url),
            ..PageEvidence::default()
        };
        let smaller_runs = context
            .previous
            .as_ref()
            .and_then(|previous| previous.evidence.get("page"))
            .and_then(|value| PageEvidence::deserialize(value).ok())
            .filter(|previous| previous.url == page.url)
            .map_or(0, |previous| previous.smaller_runs);
        // A failed run in between neither ends a warning nor confirms a new one.
        let warned_runs = if smaller_runs >= SMALLER_PAGE_RUNS {
            smaller_runs
        } else {
            0
        };
        if observation.issues.is_empty() && !is_html_page(config, response) {
            return Ok(observation);
        }
        if !observation.issues.is_empty() {
            if warned_runs > 0 {
                page.smaller_runs = warned_runs;
                observation.page = Some(page);
            }
            return Ok(observation);
        }

        let content = page_content::inspect(&response.body);
        page.blank = content == PageContent::Blank;
        // A required text that is there already proves the page is the expected one.
        let judged = config.look_for_string.is_none();
        if let PageContent::Error(error_page) = content
            && judged
        {
            observation.issues.push("error_page".to_owned());
            page.error_page = Some(error_page.as_str().to_owned());
            page.smaller_runs = warned_runs;
            observation.page = Some(page);
            return Ok(observation);
        }

        let samples = self
            .pages
            .recent(context.check_id, context.started_at)
            .await?;
        let mut sizes: Vec<u64> = samples
            .iter()
            .filter_map(|sample| usual_size_of(sample, &page.url))
            .collect();
        sizes.sort_unstable();
        // The lower of two middle values: with a doubt about what is usual, the smaller size counts.
        let usual = sizes
            .get(sizes.len().saturating_sub(1) / 2)
            .copied()
            .unwrap_or(0);
        let size = response.body.len() as u64;
        if page.blank && judged && usual > 0 {
            observation.issues.push("empty_page".to_owned());
            page.usual_size_in_bytes = Some(usual);
            page.smaller_runs = warned_runs;
        } else if sizes.len() >= SMALLER_PAGE_MIN_SAMPLES
            && usual >= SMALLER_PAGE_MIN_USUAL_BYTES
            && size.saturating_mul(SMALLER_PAGE_DIVISOR) < usual
        {
            page.usual_size_in_bytes = Some(usual);
            page.smaller_runs = smaller_runs.saturating_add(1);
        }
        observation.page = Some(page);
        Ok(observation)
    }

    async fn guarded_outcome(
        &self,
        context: &CheckContext,
        config: &UptimeConfig,
        observation: UptimeObservation,
        first_attempt: Option<FirstAttemptEvidence>,
        retry_seconds: Option<i64>,
    ) -> Result<CheckOutcome, UptimeError> {
        let monitor_outage = match observation.failure {
            Some(kind) => {
                self.outage_guard
                    .evaluate_failure(context.check_id, kind, self.clock.now())
                    .await
            }
            None => None,
        };
        if let Some(mode) = monitor_outage {
            let outage_obs = UptimeObservation {
                transfers: observation.transfers,
                status: observation.status,
                issues: vec!["monitor_outage".to_owned()],
                failure: observation.failure,
                effective_url: observation.effective_url,
                page: observation.page,
                ..UptimeObservation::default()
            };
            return self
                .build_outcome(context, config, outage_obs, Some(mode), first_attempt, None)
                .await;
        }
        self.build_outcome(
            context,
            config,
            observation,
            None,
            first_attempt,
            retry_seconds,
        )
        .await
    }

    async fn build_outcome(
        &self,
        context: &CheckContext,
        config: &UptimeConfig,
        observation: UptimeObservation,
        monitor_outage: Option<MonitorOutageMode>,
        first_attempt: Option<FirstAttemptEvidence>,
        retry_seconds: Option<i64>,
    ) -> Result<CheckOutcome, UptimeError> {
        let metrics = UptimeMetrics::from_transfers(
            &observation.transfers,
            observation.body_size,
            context.started_at,
        );
        let page = observation.page.as_ref();
        let smaller_page = page.is_some_and(PageEvidence::is_smaller);
        let issues = &observation.issues;
        let issue_refs: Vec<&str> = issues.iter().map(String::as_str).collect();

        let mut summary: String = match issue_refs.as_slice() {
            [] if smaller_page => "uptime.page_smaller".to_owned(),
            [] => "uptime.succeeded".to_owned(),
            ["empty_page"] => "uptime.page_empty".to_owned(),
            ["error_page"] => format!(
                "uptime.error_page.{}",
                page.and_then(|p| p.error_page.as_deref())
                    .unwrap_or_default()
            ),
            ["response_too_large"] => "uptime.response_too_large".to_owned(),
            ["assertion_body_too_large"] => "uptime.assertion_body_too_large".to_owned(),
            ["bot_protection"] => "uptime.bot_protection".to_owned(),
            ["monitor_outage"] => {
                if monitor_outage == Some(MonitorOutageMode::Dns) {
                    "uptime.monitor_dns_outage".to_owned()
                } else {
                    "uptime.monitor_network_outage".to_owned()
                }
            }
            ["redirect_blocked"] => "checks.engine.redirect_blocked".to_owned(),
            ["private_target"] => "checks.engine.private_target".to_owned(),
            ["redirect_limit"] => "uptime.redirect_limit".to_owned(),
            ["status"] => "uptime.status".to_owned(),
            _ => "uptime.failed".to_owned(),
        };

        let mut summary_params: BTreeMap<String, Value> = BTreeMap::new();
        if issue_refs == ["response_too_large"] {
            summary_params.insert(
                "limit".to_owned(),
                Value::String(format_mib_limit(self.max_response_bytes)),
            );
        }
        if let Some(usual) = page.and_then(|p| p.usual_size_in_bytes)
            && (issue_refs == ["empty_page"] || (issue_refs.is_empty() && smaller_page))
        {
            summary_params.insert("usual_size_in_bytes".to_owned(), Value::from(usual));
            if smaller_page && issue_refs.is_empty() {
                summary_params.insert("size_in_bytes".to_owned(), json!(observation.body_size));
            }
        }

        if monitor_outage.is_some() {
            // Monitor outage guard already chose the monitor-side Check error summary.
        } else if observation.failure == Some(FetchFailureKind::Timeout) {
            summary = "causes.timeout".to_owned();
            summary_params.clear();
            summary_params.insert(
                "seconds".to_owned(),
                Value::from(retry_seconds.unwrap_or(config.timeout)),
            );
        } else if observation.failure == Some(FetchFailureKind::Tls) {
            let (tls_key, tls_params) = self
                .resolve_tls_summary(
                    context,
                    observation.tls_reason,
                    observation.tls_target.as_deref(),
                )
                .await;
            summary = tls_key;
            summary_params = tls_params;
        } else if issues.iter().any(|i| i == "status")
            && let Some(status) = observation.status
        {
            summary = "causes.http".to_owned();
            summary_params.clear();
            summary_params.insert("status".to_owned(), Value::from(status));
        } else if issues.iter().any(|i| i == "required_string") {
            summary = "causes.keyword_missing".to_owned();
            summary_params.clear();
            summary_params.insert(
                "keyword".to_owned(),
                Value::String(config.look_for_string.clone().unwrap_or_default()),
            );
        } else if issues.iter().any(|i| i == "absent_string") {
            summary = "causes.keyword_present".to_owned();
            summary_params.clear();
            summary_params.insert(
                "keyword".to_owned(),
                Value::String(config.absent_string.clone().unwrap_or_default()),
            );
        } else if issues.iter().any(|i| i == "redirect_url")
            && let Some(effective) = &observation.effective_url
        {
            summary = "causes.redirect".to_owned();
            summary_params.clear();
            summary_params.insert("actual".to_owned(), Value::String(effective.clone()));
            summary_params.insert(
                "expected".to_owned(),
                Value::String(
                    config
                        .expected_final_redirect_url
                        .clone()
                        .unwrap_or_default(),
                ),
            );
        } else if !issues.is_empty() && summary == "uptime.failed" {
            summary = match issues[0].as_str() {
                "connection" => "causes.connection".to_owned(),
                "header" => "causes.header".to_owned(),
                "body_assertion" => "causes.body_assertion".to_owned(),
                "body_not_json" => "uptime.body_not_json".to_owned(),
                "redirect_url" => "causes.redirect_unexpected".to_owned(),
                _ => summary,
            };
        }

        let (presented_key, presented_params) = UptimeSummary::present(&summary, summary_params)?;

        let all_check_errors = !issues.is_empty()
            && issues
                .iter()
                .all(|i| CHECK_ERROR_ISSUES.contains(&i.as_str()));
        let check_error = if all_check_errors {
            let msg = match issues[0].as_str() {
                "bot_protection" => "Monitored URL served a bot protection challenge.",
                "monitor_outage" => {
                    if monitor_outage == Some(MonitorOutageMode::Dns) {
                        "Monitor DNS control probes failed."
                    } else {
                        "Monitor network control probes failed."
                    }
                }
                _ => "Response exceeded the uptime inspection limit.",
            };
            Some(CheckError::new(RunErrorCode::ReclassifiedCheckError, msg))
        } else {
            None
        };

        let run_result = if issues.is_empty() && smaller_page {
            RunResult::Warning
        } else if issues.is_empty() {
            RunResult::Succeeded
        } else if check_error.is_some() {
            RunResult::Errored
        } else {
            RunResult::Failed
        };

        let availability_failure = if monitor_outage.is_some() {
            None
        } else if observation.failure == Some(FetchFailureKind::Tls) {
            Some(AvailabilityFailure::Tls)
        } else if issues.iter().any(|i| i == "status") {
            AvailabilityFailure::from_status(observation.status)
        } else {
            None
        };

        let evidence = UptimeEvidence {
            status_code: observation.status,
            issues: observation.issues,
            failure_kind: observation.failure.map(|k| k.as_str().to_owned()),
            timeout_seconds: Some(config.timeout),
            effective_url: observation.effective_url,
            expected_url: config.expected_final_redirect_url.clone(),
            required_string: config.look_for_string.clone(),
            absent_string: config.absent_string.clone(),
            first_attempt,
            page: observation.page,
        };

        let mut redaction_urls = vec![context.url.clone()];
        if let Some(u) = &evidence.effective_url {
            redaction_urls.push(u.clone());
        }
        if let Some(u) = &evidence.expected_url {
            redaction_urls.push(u.clone());
        }

        let mut outcome = CheckOutcome::new(
            run_result,
            presented_key,
            presented_params,
            Some(metrics.to_value()),
        );
        outcome.evidence = Some(evidence.redacted_evidence(&context.secrets, &redaction_urls));
        outcome.error = check_error;
        outcome.availability_failure = availability_failure;
        outcome.monitor_outage = monitor_outage.is_some();

        Ok(outcome)
    }

    async fn resolve_tls_summary(
        &self,
        context: &CheckContext,
        tls_reason: Option<TlsFailureReason>,
        tls_target: Option<&str>,
    ) -> (String, BTreeMap<String, Value>) {
        let diagnostic_url = tls_target.unwrap_or(&context.url);
        let parsed_diag = Url::parse(diagnostic_url).ok();
        let host = parsed_diag
            .as_ref()
            .and_then(|u| u.host_str())
            .unwrap_or("")
            .to_owned();
        let port = parsed_diag
            .as_ref()
            .and_then(|u| u.port_or_known_default())
            .unwrap_or(443);
        let site_host = Url::parse(&context.url)
            .ok()
            .and_then(|u| u.host_str().map(ToOwned::to_owned));

        let native_reason = tls_reason.unwrap_or(TlsFailureReason::Handshake);
        let fallback = tls_reason_summary(native_reason, &host, None, None, None);

        let Some(fetcher) = &self.tls else {
            tracing::info!(
                check_id = context.check_id,
                run_id = context.run_id,
                native_reason = native_reason.as_str(),
                "certificate diagnostics unavailable; native TLS reason retained"
            );
            return fallback;
        };

        let remaining_ms =
            context.deadline.timestamp_millis() - self.clock.now().timestamp_millis();
        if remaining_ms < 10_000 || host.is_empty() {
            return fallback;
        }

        match fetcher
            .fetch_certificate(&host, port, site_host.as_deref())
            .await
        {
            Ok(cert_result) => certificate_failure_summary(&cert_result, tls_reason),
            Err(err) => {
                tracing::info!(
                    check_id = context.check_id,
                    run_id = context.run_id,
                    error = %err,
                    "certificate diagnostics failed; native TLS reason retained"
                );
                fallback
            }
        }
    }
}

pub fn build_fetch_request(
    url: &str,
    config: &UptimeConfig,
    max_response_bytes: usize,
) -> FetchRequest {
    let mut headers: Vec<(String, Vec<String>)> = Vec::new();
    for header in &config.http_client_headers {
        let lower = header.name.to_ascii_lowercase();
        if let Some((_, values)) = headers.iter_mut().find(|(k, _)| k == &lower) {
            values.push(header.value.clone());
        } else {
            headers.push((lower, vec![header.value.clone()]));
        }
    }

    let mut body: Option<Vec<u8>> = None;
    if let Some(raw) = &config.raw_payload {
        body = Some(raw.as_bytes().to_vec());
        set_header(&mut headers, "content-type", "application/json");
    } else if !config.payload.is_empty() {
        let encoded = encode_form_urlencoded(&config.payload);
        body = Some(encoded.into_bytes());
        set_header(
            &mut headers,
            "content-type",
            "application/x-www-form-urlencoded",
        );
    }

    let mut req = FetchRequest::new(url)
        .method(config.http_verb.clone())
        .max_wire_bytes(max_response_bytes)
        .max_decoded_bytes(max_response_bytes)
        .redirects(RedirectPolicy::Operator)
        .max_redirects(config.max_redirect_count)
        .timeout_seconds(config.timeout as f64)
        .accepted_statuses((100..=599).collect())
        .strict_redirects(false);

    req.headers = headers;
    if let Some(b) = body {
        req = req.body(b);
    }
    req
}

fn set_header(headers: &mut Vec<(String, Vec<String>)>, name: &str, value: &str) {
    if let Some((_, values)) = headers.iter_mut().find(|(k, _)| k == name) {
        *values = vec![value.to_owned()];
    } else {
        headers.push((name.to_owned(), vec![value.to_owned()]));
    }
}

/// Encodes ordered form pairs identically to PHP `urlencode($name).'='.urlencode($value)`.
pub fn encode_form_urlencoded(pairs: &[PayloadPair]) -> String {
    pairs
        .iter()
        .map(|p| format!("{}={}", php_urlencode(&p.name), php_urlencode(&p.value)))
        .collect::<Vec<_>>()
        .join("&")
}

fn php_urlencode(input: &str) -> String {
    let mut out = String::with_capacity(input.len());
    for &b in input.as_bytes() {
        match b {
            b'A'..=b'Z' | b'a'..=b'z' | b'0'..=b'9' | b'-' | b'_' | b'.' => {
                out.push(b as char);
            }
            b' ' => out.push('+'),
            _ => {
                const HEX: &[u8; 16] = b"0123456789ABCDEF";
                out.push('%');
                out.push(HEX[(b >> 4) as usize] as char);
                out.push(HEX[(b & 0x0F) as usize] as char);
            }
        }
    }
    out
}

fn is_down(context: &CheckContext, observation: &UptimeObservation) -> bool {
    let has_non_check_error = observation
        .issues
        .iter()
        .any(|i| !CHECK_ERROR_ISSUES.contains(&i.as_str()));
    has_non_check_error && context.policy_refusals.first().is_none()
}

fn observe_response(
    context: &CheckContext,
    config: &UptimeConfig,
    response: &FetchResult,
) -> UptimeObservation {
    let transfers: Vec<TransferStats> =
        response.transfers.iter().map(TransferStats::from).collect();
    if let Some(failure) = &response.failure {
        let issue = match failure.kind {
            FetchFailureKind::TooManyRedirects => "redirect_limit",
            FetchFailureKind::RedirectBlocked => "redirect_blocked",
            FetchFailureKind::PrivateTarget => "private_target",
            FetchFailureKind::TooLarge => "response_too_large",
            FetchFailureKind::HttpStatus => "status",
            FetchFailureKind::Timeout
            | FetchFailureKind::Tls
            | FetchFailureKind::Dns
            | FetchFailureKind::Connect
            | FetchFailureKind::InvalidRequest => "connection",
        };
        return UptimeObservation {
            transfers,
            status: response.status,
            issues: vec![issue.to_owned()],
            failure: Some(failure.kind),
            effective_url: response.effective_url.clone(),
            tls_reason: failure.tls_reason,
            tls_target: failure.tls_target.clone(),
            ..UptimeObservation::default()
        };
    }
    let body_size = (config.http_verb != "HEAD").then_some(response.body.len() as u64);

    let mut issues: Vec<String> = Vec::new();
    let status_str = response.status.map(|s| s.to_string()).unwrap_or_default();
    if !matches_any_wildcard(&config.valid_status_codes, &status_str) {
        if AutomatedCheckBlock::reason(response.status, &response.headers, &response.body)
            == Some(AutomatedCheckBlockReason::BotProtection)
        {
            return UptimeObservation {
                transfers,
                status: response.status,
                issues: vec!["bot_protection".to_owned()],
                effective_url: Some(
                    response
                        .effective_url
                        .clone()
                        .unwrap_or_else(|| context.url.clone()),
                ),
                body_size,
                ..UptimeObservation::default()
            };
        }
        issues.push("status".to_owned());
    }

    if let Some(required) = &config.look_for_string
        && !bytes_contains(&response.body, required.as_bytes())
    {
        issues.push("required_string".to_owned());
    }

    if let Some(absent) = &config.absent_string
        && bytes_contains(&response.body, absent.as_bytes())
    {
        issues.push("absent_string".to_owned());
    }

    let mut response_headers: HashMap<String, Vec<&str>> = HashMap::new();
    for (name, values) in &response.headers {
        let entry = response_headers
            .entry(name.to_ascii_lowercase())
            .or_default();
        for v in values {
            entry.push(v.as_str());
        }
    }
    for expected in &config.expected_response_headers {
        let lower = expected.name.to_ascii_lowercase();
        let matched = response_headers.get(&lower).is_some_and(|vals| {
            let joined = Value::String(vals.join(", "));
            compare_assertion(&joined, &expected.condition, Some(&expected.value))
        });
        if !matched {
            issues.push("header".to_owned());
            break;
        }
    }

    let effective_url = response
        .effective_url
        .clone()
        .unwrap_or_else(|| context.url.clone());
    if let Some(expected_url) = &config.expected_final_redirect_url
        && &effective_url != expected_url
    {
        issues.push("redirect_url".to_owned());
    }

    if let Some(assertion_issue) =
        evaluate_body_assertions(&response.body, &config.response_body_assertions)
    {
        issues.push(assertion_issue.to_owned());
    }

    UptimeObservation {
        transfers,
        status: response.status,
        issues,
        effective_url: Some(effective_url),
        body_size,
        ..UptimeObservation::default()
    }
}

/// A GET answered with a 2xx page: HTML, or a body without a content type. 204 and 205 have no body by definition, and
/// hosts answer 202 with a bot challenge that visitors do not see.
fn is_html_page(config: &UptimeConfig, response: &FetchResult) -> bool {
    let html = response
        .headers
        .iter()
        .find(|(name, _)| name.eq_ignore_ascii_case("content-type"))
        .and_then(|(_, values)| values.first())
        .and_then(|value| value.split(';').next())
        .map(|value| value.trim().to_ascii_lowercase())
        .is_none_or(|value| matches!(value.as_str(), "" | "text/html" | "application/xhtml+xml"));
    config.http_verb == "GET"
        && response.status.is_some_and(|status| {
            (200..=299).contains(&status) && !matches!(status, 202 | 204 | 205)
        })
        && html
}

/// What a past run says about the usual page size; `None` when it saw no page of this URL.
fn usual_size_of(sample: &PageSample, url: &str) -> Option<u64> {
    let page = PageEvidence::deserialize(sample.page.as_ref()?).ok()?;
    if page.url != url {
        return None;
    }
    match sample.result {
        // Judged empty: it stands for the size it was compared with, so a long outage does not become the usual page.
        RunResult::Failed if page.blank => page.usual_size_in_bytes,
        RunResult::Succeeded | RunResult::Warning if page.blank => Some(0),
        RunResult::Succeeded | RunResult::Warning => sample.body_size,
        RunResult::Failed | RunResult::Errored => None,
    }
}

fn url_fingerprint(url: &str) -> String {
    hex::encode(&Sha256::digest(url.as_bytes())[..8])
}

fn bytes_contains(haystack: &[u8], needle: &[u8]) -> bool {
    if needle.is_empty() {
        return true;
    }
    haystack.windows(needle.len()).any(|w| w == needle)
}

/// Wildcard matching compatible with Laravel `Str::is($patterns, $value)`.
pub fn matches_any_wildcard(patterns: &[String], value: &str) -> bool {
    patterns.iter().any(|p| wildcard_match(p, value))
}

fn wildcard_match(pattern: &str, value: &str) -> bool {
    if pattern == value {
        return true;
    }
    let p: Vec<char> = pattern.chars().collect();
    let v: Vec<char> = value.chars().collect();
    let (mut pi, mut vi) = (0usize, 0usize);
    let mut star_idx: Option<usize> = None;
    let mut match_idx = 0usize;

    while vi < v.len() {
        if pi < p.len() && p[pi] == v[vi] {
            pi += 1;
            vi += 1;
        } else if pi < p.len() && p[pi] == '*' {
            star_idx = Some(pi);
            match_idx = vi;
            pi += 1;
        } else if let Some(star) = star_idx {
            pi = star + 1;
            match_idx += 1;
            vi = match_idx;
        } else {
            return false;
        }
    }
    while pi < p.len() && p[pi] == '*' {
        pi += 1;
    }
    pi == p.len()
}

pub fn evaluate_body_assertions(body: &[u8], assertions: &[BodyAssertion]) -> Option<&'static str> {
    if assertions.is_empty() {
        return None;
    }
    if body.len() >= ASSERTION_MAX_BODY_BYTES {
        return Some("assertion_body_too_large");
    }
    let root = match parse_json_php_compat(body) {
        Some(v) => v,
        None => return Some("body_not_json"),
    };

    for assertion in assertions {
        let mut values: Vec<Option<&Value>> = vec![Some(&root)];
        for segment in assertion.path.split('.') {
            let mut next: Vec<Option<&Value>> = Vec::new();
            for value in values {
                if segment == "*" {
                    match value {
                        Some(Value::Array(arr)) if !arr.is_empty() => {
                            next.extend(arr.iter().map(Some));
                        }
                        Some(Value::Object(map)) if !map.is_empty() => {
                            next.extend(map.values().map(Some));
                        }
                        _ => next.push(None),
                    }
                } else {
                    match value {
                        Some(Value::Object(map)) => next.push(map.get(segment)),
                        Some(Value::Array(arr)) => {
                            let elem = parse_array_index(segment).and_then(|idx| arr.get(idx));
                            next.push(elem);
                        }
                        _ => next.push(None),
                    }
                }
            }
            values = next;
        }

        for actual in values {
            let pass = match assertion.operator.as_str() {
                "exists" => actual.is_some(),
                "does not exist" => actual.is_none(),
                op => actual.is_some_and(|v| compare_assertion(v, op, assertion.value.as_deref())),
            };
            if !pass {
                return Some("body_assertion");
            }
        }
    }
    None
}

fn json_raw_nesting_within(body: &[u8], max_container_depth: usize) -> bool {
    let mut depth: usize = 0;
    let mut in_string = false;
    let mut escaped = false;
    for &b in body {
        if in_string {
            if escaped {
                escaped = false;
            } else if b == b'\\' {
                escaped = true;
            } else if b == b'"' {
                in_string = false;
            }
            continue;
        }
        match b {
            b'"' => in_string = true,
            b'[' | b'{' => {
                depth += 1;
                if depth > max_container_depth {
                    return false;
                }
            }
            b']' | b'}' => {
                depth = depth.saturating_sub(1);
            }
            _ => {}
        }
    }
    true
}

fn parse_json_php_compat(body: &[u8]) -> Option<Value> {
    // Enforce PHP's 512 depth limit (at most 511 nested containers around a leaf) iteratively
    // BEFORE invoking serde_json with `disable_recursion_limit`, preventing stack overflow DoS.
    if !json_raw_nesting_within(body, 511) {
        return None;
    }
    let mut de = serde_json::Deserializer::from_slice(body);
    de.disable_recursion_limit();
    let val = Value::deserialize(&mut de).ok()?;
    de.end().ok()?;
    if json_depth(&val) > 512 {
        return None;
    }
    Some(normalize_php_assoc(val))
}

fn json_depth(v: &Value) -> usize {
    match v {
        Value::Array(arr) => 1 + arr.iter().map(json_depth).max().unwrap_or(0),
        Value::Object(map) => 1 + map.values().map(json_depth).max().unwrap_or(0),
        _ => 1,
    }
}

fn normalize_php_assoc(v: Value) -> Value {
    match v {
        Value::Array(arr) => Value::Array(arr.into_iter().map(normalize_php_assoc).collect()),
        Value::Object(map) => {
            let mut normalized = serde_json::Map::with_capacity(map.len());
            for (k, val) in map {
                normalized.insert(k, normalize_php_assoc(val));
            }
            // PHP `json_decode($json, true)` + `json_encode()` encodes a PHP array as a JSON
            // list only when its keys are 0..len-1 in exact insertion order (or empty).
            let is_sequential_list = normalized.is_empty()
                || normalized
                    .keys()
                    .enumerate()
                    .all(|(i, k)| k.parse::<usize>().ok() == Some(i) && k == &i.to_string());
            if is_sequential_list {
                Value::Array(normalized.into_values().collect())
            } else {
                Value::Object(normalized)
            }
        }
        other => other,
    }
}

fn php_json_encode(v: &Value) -> String {
    let mut out = String::new();
    write_php_json(v, &mut out);
    out
}

fn write_php_json(v: &Value, out: &mut String) {
    match v {
        Value::Null => out.push_str("null"),
        Value::Bool(b) => out.push_str(if *b { "true" } else { "false" }),
        Value::Number(n) => {
            if let Some(i) = n.as_i64() {
                out.push_str(&i.to_string());
            } else if let Some(u) = n.as_u64() {
                out.push_str(&u.to_string());
            } else if let Some(f) = n.as_f64() {
                if f.fract() == 0.0 && f.abs() < 1e15 {
                    out.push_str(&(f as i64).to_string());
                } else {
                    out.push_str(&n.to_string());
                }
            } else {
                out.push_str(&n.to_string());
            }
        }
        Value::String(s) => write_php_json_string(s, out),
        Value::Array(arr) => {
            out.push('[');
            for (i, item) in arr.iter().enumerate() {
                if i > 0 {
                    out.push(',');
                }
                write_php_json(item, out);
            }
            out.push(']');
        }
        Value::Object(map) => {
            out.push('{');
            for (i, (k, val)) in map.iter().enumerate() {
                if i > 0 {
                    out.push(',');
                }
                write_php_json_string(k, out);
                out.push(':');
                write_php_json(val, out);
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
            c if (c as u32) < 0x20 => out.push_str(&format!("\\u{:04x}", c as u32)),
            c if c.is_ascii() => out.push(c),
            c => {
                let mut buf = [0u16; 2];
                for unit in c.encode_utf16(&mut buf) {
                    out.push_str(&format!("\\u{unit:04x}"));
                }
            }
        }
    }
    out.push('"');
}

fn parse_array_index(segment: &str) -> Option<usize> {
    if segment == "0" {
        return Some(0);
    }
    if segment.is_empty()
        || segment.starts_with('0')
        || !segment.bytes().all(|b| b.is_ascii_digit())
    {
        return None;
    }
    segment.parse::<usize>().ok()
}

pub fn compare_assertion(actual: &Value, operator: &str, expected: Option<&str>) -> bool {
    let text: Cow<'_, str> = match actual {
        Value::String(s) => Cow::Borrowed(s.as_str()),
        other => Cow::Owned(php_json_encode(other)),
    };

    match operator {
        "equals" => text.as_ref() == expected.unwrap_or("null"),
        "not equals" => text.as_ref() != expected.unwrap_or("null"),
        "contains" => match actual {
            Value::Array(arr) => arr
                .iter()
                .any(|item| strict_string_or_null_eq(item, expected)),
            Value::Object(map) => map
                .values()
                .any(|item| strict_string_or_null_eq(item, expected)),
            _ => text.contains(expected.unwrap_or("")),
        },
        "not contains" => !text.contains(expected.unwrap_or("")),
        "greater than" => php_numeric_value(actual)
            .zip(expected.and_then(parse_php_numeric))
            .is_some_and(|(a, e)| a > e),
        "less than" => php_numeric_value(actual)
            .zip(expected.and_then(parse_php_numeric))
            .is_some_and(|(a, e)| a < e),
        _ => false,
    }
}

fn strict_string_or_null_eq(item: &Value, expected: Option<&str>) -> bool {
    match (item, expected) {
        (Value::String(s), Some(e)) => s == e,
        (Value::Null, None) => true,
        _ => false,
    }
}

fn php_numeric_value(value: &Value) -> Option<f64> {
    match value {
        Value::Number(n) => n.as_f64().filter(|v| v.is_finite()),
        Value::String(s) => parse_php_numeric(s),
        _ => None,
    }
}

fn parse_php_numeric(s: &str) -> Option<f64> {
    let trimmed = s.trim();
    if trimmed.is_empty() {
        return None;
    }
    let parsed = trimmed.parse::<f64>().ok()?;
    if parsed.is_finite() {
        Some(parsed)
    } else {
        None
    }
}

pub fn format_mib_limit(bytes: usize) -> String {
    let mib = bytes as f64 / 1_048_576.0;
    let formatted = format!("{mib:.9}");
    let trimmed = formatted.trim_end_matches('0').trim_end_matches('.');
    format!("{trimmed} MiB")
}

pub fn certificate_failure_summary(
    cert_result: &CertificateFetchResult,
    native_reason: Option<TlsFailureReason>,
) -> (String, BTreeMap<String, Value>) {
    let reason = cert_result
        .failure_reason
        .or(native_reason)
        .unwrap_or(TlsFailureReason::Handshake);

    let Some(leaf) = cert_result.parsed_chain.first() else {
        return tls_reason_summary(reason, &cert_result.hostname, None, None, None);
    };
    if cert_result.verified {
        return tls_reason_summary(reason, &cert_result.hostname, None, None, None);
    }

    // DNS SANs only when SAN exists, else CN.
    let hosts: Vec<&str> = if !leaf.subject_alt_names.is_empty() {
        leaf.subject_alt_names
            .iter()
            .map(String::as_str)
            .filter(|name| is_dns_san(name))
            .collect()
    } else if let Some(cn) = leaf.subject_cn.as_deref() {
        vec![cn]
    } else {
        Vec::new()
    };

    let subject: Option<String> = if hosts.is_empty() {
        None
    } else {
        let joined = hosts.iter().take(3).copied().collect::<Vec<_>>().join(", ");
        Some(joined.chars().take(2048).collect())
    };
    let valid_from = leaf
        .valid_from
        .format("%Y-%m-%dT%H:%M:%S+00:00")
        .to_string();
    let valid_to = leaf.valid_to.format("%Y-%m-%dT%H:%M:%S+00:00").to_string();

    let (mut key, mut params) = tls_reason_summary(
        reason,
        &cert_result.hostname,
        subject.as_deref(),
        Some(&valid_from),
        Some(&valid_to),
    );
    if reason == TlsFailureReason::NameMismatch && hosts.len() > 3 {
        key.push_str("_more");
        params.insert(
            "more".to_owned(),
            Value::String((hosts.len() - 3).to_string()),
        );
    }
    (key, params)
}

fn is_dns_san(entry: &str) -> bool {
    !entry.is_empty()
        && entry.parse::<IpAddr>().is_err()
        && !entry.contains("://")
        && !entry.contains('@')
}

pub fn tls_reason_summary(
    reason: TlsFailureReason,
    host: &str,
    subject: Option<&str>,
    valid_from: Option<&str>,
    valid_until: Option<&str>,
) -> (String, BTreeMap<String, Value>) {
    let mut params = BTreeMap::new();
    let mut suffix = reason.as_str().to_owned();
    if reason == TlsFailureReason::NameMismatch
        && let Some(subj) = subject
    {
        suffix.push_str("_subject");
        params.insert("subject".to_owned(), Value::String(subj.to_owned()));
        params.insert("host".to_owned(), Value::String(host.to_owned()));
    } else if reason == TlsFailureReason::Expired
        && let Some(until) = valid_until
    {
        suffix.push_str("_date");
        params.insert("date".to_owned(), Value::String(until.to_owned()));
    } else if reason == TlsFailureReason::NotYetValid
        && let Some(from) = valid_from
    {
        suffix.push_str("_date");
        params.insert("date".to_owned(), Value::String(from.to_owned()));
    }
    (format!("causes.tls.{suffix}"), params)
}

#[cfg(test)]
mod tests {
    use super::*;
    use heptapod_core::{CheckKey, FetchFailure, FrozenClock, PolicyRefusals};
    use heptapod_http::ParsedCertificate;
    use std::collections::VecDeque;
    use std::sync::Mutex;
    use std::sync::atomic::{AtomicU64, Ordering};
    use uuid::Uuid;

    struct QueueHttpFetcher {
        responses: Mutex<VecDeque<FetchResult>>,
        recorded: Mutex<Vec<(FetchRequest, DateTime<Utc>)>>,
    }

    impl QueueHttpFetcher {
        fn new(responses: Vec<FetchResult>) -> Self {
            Self {
                responses: Mutex::new(responses.into()),
                recorded: Mutex::new(Vec::new()),
            }
        }

        fn recorded_count(&self) -> usize {
            self.recorded.lock().unwrap().len()
        }

        fn first_request(&self) -> FetchRequest {
            self.recorded.lock().unwrap()[0].0.clone()
        }
    }

    impl HttpFetcher for QueueHttpFetcher {
        fn fetch<'a>(
            &'a self,
            request: &'a FetchRequest,
            context: &'a CheckContext,
        ) -> BoxFuture<'a, Result<FetchResult, HttpConfigError>> {
            let req = request.clone();
            let dl = context.deadline;
            Box::pin(async move {
                self.recorded.lock().unwrap().push((req, dl));
                let next = self
                    .responses
                    .lock()
                    .unwrap()
                    .pop_front()
                    .expect("unexpected extra uptime request");
                Ok(next)
            })
        }
    }

    struct AdvancingSleeper {
        clock: Arc<FrozenClock>,
        advance_seconds: i64,
        slept: Mutex<Vec<u64>>,
    }

    impl RetrySleeper for AdvancingSleeper {
        fn sleep_checked<'a>(
            &'a self,
            seconds: u64,
            liveness: &'a dyn AttemptLiveness,
        ) -> BoxFuture<'a, Result<(), DbError>> {
            Box::pin(async move {
                self.slept.lock().unwrap().push(seconds);
                self.clock.advance(Duration::seconds(self.advance_seconds));
                liveness.assert_active().await
            })
        }
    }

    struct CountingBudget(AtomicU64);

    impl RetryBudget for CountingBudget {
        fn hit<'a>(&'a self, _key: &'a str, _window_seconds: u64) -> BoxFuture<'a, u64> {
            Box::pin(async { self.0.fetch_add(1, Ordering::SeqCst) + 1 })
        }
    }

    #[derive(Default)]
    struct StaticPages(Vec<PageSample>);

    impl PageHistory for StaticPages {
        fn recent<'a>(
            &'a self,
            _check_id: i64,
            _until: DateTime<Utc>,
        ) -> BoxFuture<'a, Result<Vec<PageSample>, DbError>> {
            Box::pin(async { Ok(self.0.clone()) })
        }
    }

    struct StaticTlsFetcher(CertificateFetchResult);

    impl TlsDiagnosticFetcher for StaticTlsFetcher {
        fn fetch_certificate<'a>(
            &'a self,
            _hostname: &'a str,
            _port: u16,
            _site_host: Option<&'a str>,
        ) -> BoxFuture<'a, Result<CertificateFetchResult, TlsFetchError>> {
            let res = self.0.clone();
            Box::pin(async move { Ok(res) })
        }
    }

    fn base_context(now: DateTime<Utc>, config: Value) -> CheckContext {
        CheckContext {
            site_id: 1,
            check_id: 10,
            check_type: CheckKey::Uptime,
            run_id: 100,
            claim_token: Uuid::new_v4(),
            url: "https://probe.test/start".to_owned(),
            started_at: now,
            deadline: now + Duration::seconds(60),
            next_run_at: now + Duration::seconds(60),
            interval_seconds: 60,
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

    fn ok_result(status: u16, body: &str) -> FetchResult {
        FetchResult {
            status: Some(status),
            body: body.as_bytes().to_vec(),
            headers: Vec::new(),
            failure: None,
            transfers: Vec::new(),
            effective_url: Some("https://probe.test/start".to_owned()),
            certificate: None,
            certificate_unavailable_reason: None,
        }
    }

    #[test]
    fn wildcard_status_matching_matches_laravel_str_is() {
        assert!(matches_any_wildcard(&["2*".to_owned()], "200"));
        assert!(matches_any_wildcard(&["2*".to_owned()], "204"));
        assert!(!matches_any_wildcard(&["2*".to_owned()], "302"));
        assert!(matches_any_wildcard(
            &["2*".to_owned(), "304".to_owned()],
            "304"
        ));
        assert!(matches_any_wildcard(&["5*3".to_owned()], "503"));
        assert!(!matches_any_wildcard(&["200".to_owned()], "2000"));
    }

    #[test]
    fn json_body_assertions_support_wildcards_and_all_operators() {
        let eval = |path: &str, op: &str, val: Option<&str>, body: &str| {
            evaluate_body_assertions(
                body.as_bytes(),
                &[BodyAssertion {
                    path: path.to_owned(),
                    operator: op.to_owned(),
                    value: val.map(ToOwned::to_owned),
                }],
            )
        };

        assert_eq!(
            eval("ready", "equals", Some("true"), r#"{"ready":true}"#),
            None
        );
        assert_eq!(
            eval("ready", "not equals", Some("false"), r#"{"ready":true}"#),
            None
        );
        assert_eq!(
            eval("count", "greater than", Some("2"), r#"{"count":3}"#),
            None
        );
        assert_eq!(
            eval("count", "less than", Some("2"), r#"{"count":3}"#),
            Some("body_assertion")
        );
        assert_eq!(
            eval(
                "message",
                "contains",
                Some("ready"),
                r#"{"message":"is ready"}"#
            ),
            None
        );
        assert_eq!(
            eval("tags", "contains", Some("ok"), r#"{"tags":["ok","fine"]}"#),
            None
        );
        assert_eq!(
            eval("optional", "exists", None, r#"{"optional":null}"#),
            None
        );
        assert_eq!(eval("missing", "does not exist", None, "{}"), None);
        assert_eq!(
            eval("missing", "not equals", Some("wrong"), "{}"),
            Some("body_assertion")
        );
        assert_eq!(
            eval(
                "items.*.id",
                "greater than",
                Some("0"),
                r#"{"items":[{"id":1},{"id":0}]}"#
            ),
            Some("body_assertion")
        );
        assert_eq!(
            eval("items.*.id", "exists", None, r#"{"items":[{"id":1},{}]}"#),
            Some("body_assertion")
        );
        assert_eq!(
            eval("items.*.id", "exists", None, r#"{"items":[]}"#),
            Some("body_assertion")
        );
        assert_eq!(
            eval("ready", "equals", Some("true"), "not JSON"),
            Some("body_not_json")
        );

        let huge = format!(
            r#"{{"ready":true,"pad":"{}"}}"#,
            "A".repeat(ASSERTION_MAX_BODY_BYTES)
        );
        assert_eq!(
            eval("ready", "equals", Some("true"), &huge),
            Some("assertion_body_too_large")
        );
    }

    #[test]
    fn phase_timings_aggregate_across_redirects_and_preserve_missing_nulls() {
        let now = DateTime::parse_from_rfc3339("2026-10-05T12:00:00Z")
            .unwrap()
            .with_timezone(&Utc);
        let hop = TransferStats {
            namelookup_time: Some(0.1),
            connect_time: Some(0.3),
            appconnect_time: Some(0.6),
            pretransfer_time: Some(0.7),
            starttransfer_time: Some(1.5),
            redirect_time: Some(0.0),
            total_time: Some(3.0),
            header_size: Some(10),
            size_download: Some(20),
            speed_download: Some(30),
        };
        let metrics = UptimeMetrics::from_transfers(&[hop, hop], None, now);
        assert!((metrics.dns_time_in_seconds.unwrap() - 0.2).abs() < 1e-9);
        assert!((metrics.tcp_time_in_seconds.unwrap() - 0.4).abs() < 1e-9);
        assert!((metrics.ssl_handshake_time_in_seconds.unwrap() - 0.6).abs() < 1e-9);
        assert!((metrics.remote_server_processing_time_in_seconds.unwrap() - 1.6).abs() < 1e-9);
        assert!((metrics.download_time_in_seconds.unwrap() - 3.0).abs() < 1e-9);
        assert!((metrics.total_time_in_seconds.unwrap() - 6.0).abs() < 1e-9);
        assert_eq!(metrics.curl["size_download"], json!(20));
        assert_eq!(metrics.date, "2026-10-05T12:00:00+00:00");

        let partial = TransferStats {
            connect_time: Some(0.3),
            appconnect_time: Some(0.0),
            total_time: Some(1.0),
            ..TransferStats::default()
        };
        let p = UptimeMetrics::from_transfers(&[partial], None, now);
        assert_eq!(p.dns_time_in_seconds, None);
        assert_eq!(p.tcp_time_in_seconds, None);
        assert_eq!(p.ssl_handshake_time_in_seconds, Some(0.0));
        assert_eq!(p.remote_server_processing_time_in_seconds, None);
        assert_eq!(p.curl["namelookup_time"], Value::Null);
    }

    #[test]
    fn uptime_summary_maps_standard_and_non_standard_http_statuses() {
        let mut p503 = BTreeMap::new();
        p503.insert("status".to_owned(), json!(503));
        let (key, params) = UptimeSummary::present("causes.http", p503).unwrap();
        assert_eq!(key, "uptime.http_reason");
        assert_eq!(params["status"], json!(503));
        assert_eq!(params["reason"], json!("Service Unavailable"));

        let mut p422 = BTreeMap::new();
        p422.insert("status".to_owned(), json!(422));
        let (key, params) = UptimeSummary::present("causes.http", p422).unwrap();
        assert_eq!(key, "uptime.http_reason");
        assert_eq!(params["reason"], json!("Unprocessable Content"));

        let mut p599 = BTreeMap::new();
        p599.insert("status".to_owned(), json!(599));
        let (key, params) = UptimeSummary::present("causes.http", p599).unwrap();
        assert_eq!(key, "causes.http");
        assert_eq!(params.len(), 1);
        assert_eq!(params["status"], json!(599));

        let mut p99 = BTreeMap::new();
        p99.insert("status".to_owned(), json!(99));
        assert!(matches!(
            UptimeSummary::present("causes.http", p99),
            Err(UptimeError::InvalidHttpStatus)
        ));
    }

    #[test]
    fn encodes_ordered_duplicate_form_payload_and_prefers_raw_payload() {
        let cfg = UptimeConfig::from_value(&json!({
            "http_verb": "PUT",
            "payload": [
                {"name": "tag", "value": "one"},
                {"name": "tag", "value": "two words"}
            ]
        }))
        .unwrap();
        let req = build_fetch_request("https://probe.test/start", &cfg, DEFAULT_MAX_RESPONSE_BYTES);
        assert_eq!(
            req.body.as_deref(),
            Some(b"tag=one&tag=two+words".as_slice())
        );
        assert_eq!(
            req.headers,
            vec![(
                "content-type".to_owned(),
                vec!["application/x-www-form-urlencoded".to_owned()]
            )]
        );

        let raw_cfg = UptimeConfig::from_value(&json!({
            "http_verb": "POST",
            "payload": [{"name": "ignored", "value": "x"}],
            "raw_payload": "{\"ok\":true}"
        }))
        .unwrap();
        let raw_req = build_fetch_request(
            "https://probe.test/start",
            &raw_cfg,
            DEFAULT_MAX_RESPONSE_BYTES,
        );
        assert_eq!(raw_req.body.as_deref(), Some(b"{\"ok\":true}".as_slice()));
        assert_eq!(
            raw_req.headers,
            vec![(
                "content-type".to_owned(),
                vec!["application/json".to_owned()]
            )]
        );
    }

    #[tokio::test]
    async fn retries_on_down_and_records_first_attempt_when_retry_passes() {
        let now = DateTime::parse_from_rfc3339("2026-10-05T12:00:00Z")
            .unwrap()
            .with_timezone(&Utc);
        let clock = Arc::new(FrozenClock::new(now));
        let http = Arc::new(QueueHttpFetcher::new(vec![
            FetchResult::from_failure(FetchFailure::new(FetchFailureKind::Connect), vec![]),
            ok_result(200, "ready"),
        ]));
        let sleeper = Arc::new(AdvancingSleeper {
            clock: clock.clone(),
            advance_seconds: 5,
            slept: Mutex::new(Vec::new()),
        });
        let check = UptimeCheck::new(
            http.clone(),
            None,
            sleeper.clone(),
            Arc::new(CountingBudget(AtomicU64::new(0))),
            Arc::new(NoopMonitorOutageGuard),
            Arc::new(StaticPages::default()),
            clock,
            DEFAULT_MAX_RESPONSE_BYTES,
            2,
        );

        let ctx = base_context(now, json!({}));
        let outcome = check.execute(&ctx, &AlwaysActiveLiveness).await.unwrap();

        assert_eq!(outcome.result, RunResult::Succeeded);
        assert_eq!(outcome.summary, "uptime.succeeded");
        assert_eq!(http.recorded_count(), 2);
        assert_eq!(*sleeper.slept.lock().unwrap(), vec![5]);
        let ev = outcome.evidence.unwrap();
        assert_eq!(ev["status_code"], json!(200));
        assert_eq!(
            ev["first_attempt"],
            json!({
                "status_code": null,
                "issues": ["connection"],
                "failure_kind": "connect"
            })
        );
    }

    #[tokio::test]
    async fn never_retries_bot_protection_and_records_errored() {
        let now = DateTime::parse_from_rfc3339("2026-10-05T12:00:00Z")
            .unwrap()
            .with_timezone(&Utc);
        let clock = Arc::new(FrozenClock::new(now));
        let mut resp = ok_result(403, "challenge");
        resp.headers = vec![("cf-mitigated".to_owned(), vec!["challenge".to_owned()])];
        let http = Arc::new(QueueHttpFetcher::new(vec![resp]));
        let sleeper = Arc::new(AdvancingSleeper {
            clock: clock.clone(),
            advance_seconds: 5,
            slept: Mutex::new(Vec::new()),
        });
        let check = UptimeCheck::new(
            http.clone(),
            None,
            sleeper.clone(),
            Arc::new(UnlimitedRetryBudget),
            Arc::new(NoopMonitorOutageGuard),
            Arc::new(StaticPages::default()),
            clock,
            DEFAULT_MAX_RESPONSE_BYTES,
            2,
        );

        let ctx = base_context(now, json!({}));
        let outcome = check.execute(&ctx, &AlwaysActiveLiveness).await.unwrap();

        assert_eq!(outcome.result, RunResult::Errored);
        assert_eq!(outcome.summary, "uptime.bot_protection");
        assert!(outcome.error.is_some());
        assert_eq!(http.recorded_count(), 1);
        assert!(sleeper.slept.lock().unwrap().is_empty());
        assert_eq!(outcome.evidence.unwrap()["first_attempt"], Value::Null);
    }

    #[tokio::test]
    async fn enriches_tls_failure_with_certificate_diagnostics() {
        let now = DateTime::parse_from_rfc3339("2026-10-05T12:00:00Z")
            .unwrap()
            .with_timezone(&Utc);
        let clock = Arc::new(FrozenClock::new(now));
        let mut fail = FetchFailure::new(FetchFailureKind::Tls);
        fail.tls_reason = Some(TlsFailureReason::NameMismatch);
        fail.tls_target = Some("https://wrong.probe.test".to_owned());

        let http = Arc::new(QueueHttpFetcher::new(vec![
            FetchResult::from_failure(fail.clone(), vec![]),
            FetchResult::from_failure(fail, vec![]),
        ]));
        let cert_res = CertificateFetchResult {
            chain_pem: vec![],
            parsed_chain: vec![ParsedCertificate {
                pem: String::new(),
                subject_cn: Some("other.test".to_owned()),
                issuer_cn: Some("CA".to_owned()),
                issuer_organization: None,
                subject_raw: String::new(),
                issuer_raw: String::new(),
                subject_alt_names: vec![
                    "a.test".to_owned(),
                    "b.test".to_owned(),
                    "c.test".to_owned(),
                    "d.test".to_owned(),
                    "10.0.0.1".to_owned(),
                ],
                valid_from: now - Duration::days(30),
                valid_to: now + Duration::days(30),
                serial_number: "01".to_owned(),
                sha256_fingerprint: "00".to_owned(),
                is_self_signed: false,
            }],
            hostname: "wrong.probe.test".to_owned(),
            port: 443,
            verified: false,
            failure_reason: Some(TlsFailureReason::NameMismatch),
            explains_only: true,
        };
        let sleeper = Arc::new(AdvancingSleeper {
            clock: clock.clone(),
            advance_seconds: 5,
            slept: Mutex::new(Vec::new()),
        });
        let check = UptimeCheck::new(
            http.clone(),
            Some(Arc::new(StaticTlsFetcher(cert_res))),
            sleeper,
            Arc::new(UnlimitedRetryBudget),
            Arc::new(NoopMonitorOutageGuard),
            Arc::new(StaticPages::default()),
            clock,
            DEFAULT_MAX_RESPONSE_BYTES,
            2,
        );

        let ctx = base_context(now, json!({}));
        let outcome = check.execute(&ctx, &AlwaysActiveLiveness).await.unwrap();

        assert_eq!(outcome.result, RunResult::Failed);
        assert_eq!(outcome.summary, "causes.tls.name_mismatch_subject_more");
        assert_eq!(
            outcome.summary_params["subject"],
            json!("a.test, b.test, c.test")
        );
        assert_eq!(outcome.summary_params["host"], json!("wrong.probe.test"));
        assert_eq!(outcome.summary_params["more"], json!("1"));
        assert_eq!(outcome.availability_failure, Some(AvailabilityFailure::Tls));
        assert_eq!(http.first_request().method, "GET");
    }

    #[test]
    fn parses_php_serialized_control_probe_verdict() {
        let php_serialized = r#"a:5:{s:10:"dns_passed";i:0;s:9:"dns_total";i:2;s:9:"ip_passed";i:2;s:8:"ip_total";i:2;s:9:"probed_at";s:25:"2026-10-05T12:00:00+00:00";}"#;
        let verdict = parse_control_probe_verdict(php_serialized).unwrap();
        assert_eq!(
            verdict.covers_mode(FetchFailureKind::Dns),
            Some(MonitorOutageMode::Dns)
        );
        assert_eq!(verdict.covers_mode(FetchFailureKind::Connect), None);
    }

    struct CancellingLiveness;

    impl AttemptLiveness for CancellingLiveness {
        fn assert_active<'a>(&'a self) -> BoxFuture<'a, Result<(), DbError>> {
            Box::pin(async { Err(DbError::Cancelled) })
        }
    }

    struct StaticOutageGuard(Option<MonitorOutageMode>);

    impl MonitorOutageGuard for StaticOutageGuard {
        fn evaluate_failure<'a>(
            &'a self,
            _check_id: i64,
            _kind: FetchFailureKind,
            _now: DateTime<Utc>,
        ) -> BoxFuture<'a, Option<MonitorOutageMode>> {
            let mode = self.0;
            Box::pin(async move { mode })
        }
    }

    #[tokio::test]
    async fn evaluates_headers_keywords_redirect_url_and_evidence_redaction() {
        let now = DateTime::parse_from_rfc3339("2026-10-05T12:00:00Z")
            .unwrap()
            .with_timezone(&Utc);
        let clock = Arc::new(FrozenClock::new(now));
        let mut resp = ok_result(200, "contains forbidden-secret");
        resp.headers = vec![("X-Ready".to_owned(), vec!["yes".to_owned()])];
        resp.effective_url = Some("https://probe.test/other?token=url-secret-123".to_owned());

        let http = Arc::new(QueueHttpFetcher::new(vec![resp.clone(), resp]));
        let sleeper = Arc::new(AdvancingSleeper {
            clock: clock.clone(),
            advance_seconds: 5,
            slept: Mutex::new(Vec::new()),
        });
        let check = UptimeCheck::new(
            http,
            None,
            sleeper,
            Arc::new(UnlimitedRetryBudget),
            Arc::new(NoopMonitorOutageGuard),
            Arc::new(StaticPages::default()),
            clock,
            DEFAULT_MAX_RESPONSE_BYTES,
            2,
        );

        let mut ctx = base_context(
            now,
            json!({
                "look_for_string": "missing-secret",
                "absent_string": "forbidden-secret",
                "expected_final_redirect_url": "https://probe.test/expected?key=exp-secret-99",
                "expected_response_headers": [
                    {"name": "x-ready", "condition": "equals", "value": "yes"},
                    {"name": "X-Missing", "condition": "not equals", "value": "no"}
                ]
            }),
        );
        ctx.secrets = vec![
            "missing-secret".to_owned(),
            "forbidden-secret".to_owned(),
            "url-secret-123".to_owned(),
            "exp-secret-99".to_owned(),
        ];

        let outcome = check.execute(&ctx, &AlwaysActiveLiveness).await.unwrap();
        assert_eq!(outcome.result, RunResult::Failed);
        assert_eq!(outcome.summary, "causes.keyword_missing");
        let ev = outcome.evidence.unwrap();
        assert_eq!(
            ev["issues"],
            json!(["required_string", "absent_string", "header", "redirect_url"])
        );
        let serialized = ev.to_string();
        assert!(!serialized.contains("missing-secret"));
        assert!(!serialized.contains("forbidden-secret"));
        assert!(!serialized.contains("url-secret-123"));
        assert!(!serialized.contains("exp-secret-99"));
        assert_eq!(ev["status_code"], json!(200));
        assert_eq!(ev["timeout_seconds"], json!(30));
    }

    #[tokio::test]
    async fn enforces_retry_budget_deadline_cap_and_cancellation() {
        let now = DateTime::parse_from_rfc3339("2026-10-05T12:00:00Z")
            .unwrap()
            .with_timezone(&Utc);
        let clock = Arc::new(FrozenClock::new(now));

        // Exhausted budget skips retry immediately.
        let http = Arc::new(QueueHttpFetcher::new(vec![ok_result(503, "")]));
        let budget = Arc::new(CountingBudget(AtomicU64::new(2)));
        let sleeper = Arc::new(AdvancingSleeper {
            clock: clock.clone(),
            advance_seconds: 5,
            slept: Mutex::new(Vec::new()),
        });
        let check = UptimeCheck::new(
            http.clone(),
            None,
            sleeper.clone(),
            budget,
            Arc::new(NoopMonitorOutageGuard),
            Arc::new(StaticPages::default()),
            clock.clone(),
            DEFAULT_MAX_RESPONSE_BYTES,
            2,
        );
        let ctx = base_context(now, json!({}));
        let outcome = check.execute(&ctx, &AlwaysActiveLiveness).await.unwrap();
        assert_eq!(outcome.result, RunResult::Failed);
        assert_eq!(
            outcome.availability_failure,
            Some(AvailabilityFailure::Http5xx)
        );
        assert_eq!(http.recorded_count(), 1);
        assert!(sleeper.slept.lock().unwrap().is_empty());
        assert_eq!(outcome.evidence.unwrap()["first_attempt"], Value::Null);

        // Next run due in 12s -> retry gets 7s after 5s sleep; timeout summary reports 7s.
        let clock2 = Arc::new(FrozenClock::new(now));
        let http2 = Arc::new(QueueHttpFetcher::new(vec![
            FetchResult::from_failure(FetchFailure::new(FetchFailureKind::Timeout), vec![]),
            FetchResult::from_failure(FetchFailure::new(FetchFailureKind::Timeout), vec![]),
        ]));
        let sleeper2 = Arc::new(AdvancingSleeper {
            clock: clock2.clone(),
            advance_seconds: 5,
            slept: Mutex::new(Vec::new()),
        });
        let check2 = UptimeCheck::new(
            http2.clone(),
            None,
            sleeper2,
            Arc::new(UnlimitedRetryBudget),
            Arc::new(NoopMonitorOutageGuard),
            Arc::new(StaticPages::default()),
            clock2,
            DEFAULT_MAX_RESPONSE_BYTES,
            2,
        );
        let mut ctx2 = base_context(now, json!({}));
        ctx2.next_run_at = now + Duration::seconds(12);
        let outcome2 = check2.execute(&ctx2, &AlwaysActiveLiveness).await.unwrap();
        assert_eq!(outcome2.summary, "causes.timeout");
        assert_eq!(outcome2.summary_params["seconds"], json!(7));
        assert_eq!(http2.recorded_count(), 2);

        // Cancellation during sleep aborts before sending retry.
        let clock3 = Arc::new(FrozenClock::new(now));
        let http3 = Arc::new(QueueHttpFetcher::new(vec![ok_result(503, "")]));
        let sleeper3 = Arc::new(AdvancingSleeper {
            clock: clock3.clone(),
            advance_seconds: 5,
            slept: Mutex::new(Vec::new()),
        });
        let check3 = UptimeCheck::new(
            http3.clone(),
            None,
            sleeper3,
            Arc::new(UnlimitedRetryBudget),
            Arc::new(NoopMonitorOutageGuard),
            Arc::new(StaticPages::default()),
            clock3,
            DEFAULT_MAX_RESPONSE_BYTES,
            2,
        );
        let err = check3
            .execute(&base_context(now, json!({})), &CancellingLiveness)
            .await
            .unwrap_err();
        assert!(matches!(err, UptimeError::Cancelled));
        assert_eq!(http3.recorded_count(), 1);
    }

    #[tokio::test]
    async fn reclassifies_response_too_large_and_monitor_outage_as_errored() {
        let now = DateTime::parse_from_rfc3339("2026-10-05T12:00:00Z")
            .unwrap()
            .with_timezone(&Utc);
        let clock = Arc::new(FrozenClock::new(now));

        let http_large = Arc::new(QueueHttpFetcher::new(vec![FetchResult::from_failure(
            FetchFailure::new(FetchFailureKind::TooLarge),
            vec![],
        )]));
        let check_large = UptimeCheck::new(
            http_large,
            None,
            Arc::new(AdvancingSleeper {
                clock: clock.clone(),
                advance_seconds: 5,
                slept: Mutex::new(Vec::new()),
            }),
            Arc::new(UnlimitedRetryBudget),
            Arc::new(NoopMonitorOutageGuard),
            Arc::new(StaticPages::default()),
            clock.clone(),
            2_621_440,
            2,
        );
        let large_out = check_large
            .execute(&base_context(now, json!({})), &AlwaysActiveLiveness)
            .await
            .unwrap();
        assert_eq!(large_out.result, RunResult::Errored);
        assert_eq!(large_out.summary, "uptime.response_too_large");
        assert_eq!(large_out.summary_params["limit"], json!("2.5 MiB"));
        assert!(large_out.error.is_some());

        let http_dns = Arc::new(QueueHttpFetcher::new(vec![
            FetchResult::from_failure(FetchFailure::new(FetchFailureKind::Dns), vec![]),
            FetchResult::from_failure(FetchFailure::new(FetchFailureKind::Dns), vec![]),
        ]));
        let check_dns = UptimeCheck::new(
            http_dns,
            None,
            Arc::new(AdvancingSleeper {
                clock: clock.clone(),
                advance_seconds: 5,
                slept: Mutex::new(Vec::new()),
            }),
            Arc::new(UnlimitedRetryBudget),
            Arc::new(StaticOutageGuard(Some(MonitorOutageMode::Dns))),
            Arc::new(StaticPages::default()),
            clock,
            DEFAULT_MAX_RESPONSE_BYTES,
            2,
        );
        let dns_out = check_dns
            .execute(&base_context(now, json!({})), &AlwaysActiveLiveness)
            .await
            .unwrap();
        assert_eq!(dns_out.result, RunResult::Errored);
        assert_eq!(dns_out.summary, "uptime.monitor_dns_outage");
        assert!(dns_out.monitor_outage);
        assert_eq!(dns_out.availability_failure, None);
    }

    #[test]
    fn php_json_body_comparison_matches_associative_arrays_slashes_and_unicode() {
        let parsed = parse_json_php_compat(
            r#"{"items":{"0":"a/b","1":"ü"},"unordered":{"1":"b","0":"a"},"empty":{}}"#.as_bytes(),
        )
        .expect("valid JSON");
        let items = parsed.get("items").expect("items present");
        assert!(compare_assertion(
            items,
            "equals",
            Some(r#"["a\/b","\u00fc"]"#)
        ));
        let unordered = parsed.get("unordered").expect("unordered present");
        assert!(compare_assertion(
            unordered,
            "equals",
            Some(r#"{"1":"b","0":"a"}"#)
        ));
        let empty = parsed.get("empty").expect("empty present");
        assert!(compare_assertion(empty, "equals", Some("[]")));

        // PHP json_decode accepts nesting depth > 128 (up to 511 nested containers around a leaf).
        let deep_ok = format!("{}\"ok\"{}", "[".repeat(150), "]".repeat(150));
        assert!(parse_json_php_compat(deep_ok.as_bytes()).is_some());
        let max_ok = format!("{}\"ok\"{}", "[".repeat(511), "]".repeat(511));
        assert!(parse_json_php_compat(max_ok.as_bytes()).is_some());
        let too_deep = format!("{}\"ok\"{}", "[".repeat(512), "]".repeat(512));
        assert!(parse_json_php_compat(too_deep.as_bytes()).is_none());
        // Pathological 100,000-level nesting must be rejected iteratively before recursion.
        let bomb = format!("{}0{}", "[".repeat(100_000), "]".repeat(100_000));
        assert!(parse_json_php_compat(bomb.as_bytes()).is_none());
    }

    const START_URL: &str = "https://probe.test/start";
    const EMPTY_SHELL: &str = "<html><head><title>Shop</title></head><body></body></html>";

    fn page_sample(result: RunResult, body_size: u64, page: Value) -> PageSample {
        let mut evidence = json!({"url": url_fingerprint(START_URL)});
        if let (Value::Object(map), Value::Object(extra)) = (&mut evidence, page) {
            map.extend(extra);
        }
        PageSample {
            result,
            body_size: Some(body_size),
            page: Some(evidence),
        }
    }

    fn usual_pages(count: usize, body_size: u64) -> Vec<PageSample> {
        vec![page_sample(RunResult::Succeeded, body_size, json!({})); count]
    }

    fn html(body: &str) -> FetchResult {
        let mut response = ok_result(200, body);
        response.headers = vec![(
            "Content-Type".to_owned(),
            vec!["text/html; charset=UTF-8".to_owned()],
        )];
        response
    }

    /// One run whose first request and retry both get `response`.
    async fn page_run(
        response: FetchResult,
        pages: Vec<PageSample>,
        config: Value,
        previous_page: Option<Value>,
    ) -> CheckOutcome {
        let now = DateTime::parse_from_rfc3339("2026-10-05T12:00:00Z")
            .unwrap()
            .with_timezone(&Utc);
        let clock = Arc::new(FrozenClock::new(now));
        let check = UptimeCheck::new(
            Arc::new(QueueHttpFetcher::new(vec![response.clone(), response])),
            None,
            Arc::new(AdvancingSleeper {
                clock: clock.clone(),
                advance_seconds: 5,
                slept: Mutex::new(Vec::new()),
            }),
            Arc::new(UnlimitedRetryBudget),
            Arc::new(NoopMonitorOutageGuard),
            Arc::new(StaticPages(pages)),
            clock,
            DEFAULT_MAX_RESPONSE_BYTES,
            2,
        );
        let mut context = base_context(now, config);
        context.previous = previous_page.map(|page| heptapod_core::PreviousResult {
            result: heptapod_core::CheckResult::Succeeded,
            run_id: Some(99),
            ended_at: Some(now),
            metrics: None,
            evidence: json!({"page": page}),
            summary: None,
        });
        check
            .execute(&context, &AlwaysActiveLiveness)
            .await
            .unwrap()
    }

    #[tokio::test]
    async fn an_empty_page_fails_only_when_the_url_returned_content_before() {
        for body in ["", "\n", EMPTY_SHELL] {
            let empty = page_run(html(body), usual_pages(1, 94_208), json!({}), None).await;
            assert_eq!(empty.result, RunResult::Failed, "{body}");
            assert_eq!(empty.summary, "uptime.page_empty");
            assert_eq!(
                empty.summary_params,
                BTreeMap::from([("usual_size_in_bytes".to_owned(), json!(94_208))])
            );
            assert_eq!(empty.availability_failure, None);
            assert_eq!(
                empty.metrics.unwrap()["body_size_in_bytes"],
                json!(body.len())
            );
            let evidence = empty.evidence.unwrap();
            assert_eq!(evidence["issues"], json!(["empty_page"]));
            assert_eq!(evidence["first_attempt"]["issues"], json!(["empty_page"]));
        }

        // No history, and a URL that has always been empty.
        let always_empty = vec![page_sample(RunResult::Succeeded, 0, json!({"blank": true})); 28];
        let mut previous_url = usual_pages(28, 94_208);
        for sample in &mut previous_url {
            sample.page = Some(json!({"url": url_fingerprint("https://old.test/")}));
        }
        for pages in [Vec::new(), always_empty, previous_url] {
            let outcome = page_run(html(""), pages, json!({}), None).await;
            assert_eq!(outcome.result, RunResult::Succeeded);
            assert_eq!(outcome.evidence.unwrap()["page"]["blank"], json!(true));
        }

        // Down for longer than the history window: the failed runs keep the size they were compared with.
        let long_outage = vec![
            page_sample(
                RunResult::Failed,
                0,
                json!({"blank": true, "usual_size_in_bytes": 94_208}),
            );
            28
        ];
        let still_empty = page_run(html(""), long_outage, json!({}), None).await;
        assert_eq!(still_empty.result, RunResult::Failed);
        assert_eq!(
            still_empty.summary_params["usual_size_in_bytes"],
            json!(94_208)
        );
    }

    #[tokio::test]
    async fn healthy_small_and_script_rendered_pages_stay_up() {
        for (body, usual) in [
            (
                "<html><body><h1>Hi there.</h1></body></html>".to_owned(),
                44,
            ),
            (
                format!(
                    "<html><body><div id=\"app\"></div><script>{}</script></body></html>",
                    "x".repeat(208_000)
                ),
                208_060,
            ),
            (
                format!(
                    "<title>Guide</title><h1>Error establishing a database connection</h1><p>{}</p>",
                    "What it means. ".repeat(900)
                ),
                13_600,
            ),
        ] {
            let outcome = page_run(html(&body), usual_pages(28, usual), json!({}), None).await;
            assert_eq!(outcome.result, RunResult::Succeeded);
            assert_eq!(outcome.summary, "uptime.succeeded");
        }

        // The wire size changes tenfold when a server stops compressing; the decoded size does not.
        let mut recompressed = html(&"a".repeat(113_000));
        recompressed.transfers = vec![TransferTiming {
            size_download: 10_000,
            ..TransferTiming::default()
        }];
        let outcome = page_run(
            recompressed,
            usual_pages(28, 113_000),
            json!({}),
            Some(json!({"url": url_fingerprint(START_URL), "smaller_runs": 2})),
        )
        .await;
        assert_eq!(outcome.result, RunResult::Succeeded);
        let metrics = outcome.metrics.unwrap();
        assert_eq!(metrics["body_size_in_bytes"], json!(113_000));
        assert_eq!(metrics["curl"]["size_download"], json!(10_000));
    }

    #[tokio::test]
    async fn a_known_error_page_fails_without_history() {
        let database =
            "<title>Database Error</title><h1>Error establishing a database connection</h1>";
        let outcome = page_run(html(database), Vec::new(), json!({}), None).await;
        assert_eq!(outcome.result, RunResult::Failed);
        assert_eq!(outcome.summary, "uptime.error_page.database");
        assert_eq!(outcome.evidence.unwrap()["issues"], json!(["error_page"]));

        // The user's own rule already proves the expected page, or names the failure itself.
        let expected = json!({"look_for_string": "Error establishing"});
        let outcome = page_run(html(database), Vec::new(), expected, None).await;
        assert_eq!(outcome.result, RunResult::Succeeded);
        let missing = json!({"look_for_string": "Welcome"});
        let outcome = page_run(html(database), Vec::new(), missing, None).await;
        assert_eq!(outcome.summary, "causes.keyword_missing");
    }

    #[tokio::test]
    async fn only_html_answers_to_a_get_are_judged_and_one_switch_turns_it_off() {
        let with_type = |status: u16, content_type: &str| {
            let mut response = ok_result(status, "");
            response.headers = vec![("content-type".to_owned(), vec![content_type.to_owned()])];
            response
        };
        for (response, config) in [
            (with_type(200, "application/json"), json!({})),
            (with_type(200, "text/plain"), json!({})),
            (with_type(202, "text/html"), json!({})),
            (with_type(204, "text/html"), json!({})),
            (
                with_type(404, "text/html"),
                json!({"valid_status_codes": ["2*", "404"]}),
            ),
            (html(""), json!({"http_verb": "HEAD"})),
            (html(""), json!({"http_verb": "POST"})),
            (html(""), json!({"detect_broken_pages": false})),
        ] {
            // Also when the page before it was in a warning.
            let warned = json!({"url": url_fingerprint(START_URL), "smaller_runs": 5});
            let outcome = page_run(response, usual_pages(28, 94_208), config, Some(warned)).await;
            assert_eq!(outcome.result, RunResult::Succeeded);
            assert_eq!(outcome.evidence.unwrap()["page"], Value::Null);
        }
        // Without a content type the body is judged like HTML.
        let outcome = page_run(ok_result(200, ""), usual_pages(1, 94_208), json!({}), None).await;
        assert_eq!(outcome.summary, "uptime.page_empty");
    }

    #[tokio::test]
    async fn a_much_smaller_page_warns_after_three_runs_and_stops_when_the_usual_size_moved() {
        let small = format!("<p>{}</p>", "x".repeat(18_000));
        let after =
            |runs: u32| Some(json!({"url": url_fingerprint(START_URL), "smaller_runs": runs}));

        let second = page_run(html(&small), usual_pages(8, 94_208), json!({}), after(1)).await;
        assert_eq!(second.result, RunResult::Succeeded);
        assert_eq!(second.summary, "uptime.succeeded");
        assert_eq!(second.evidence.unwrap()["page"]["smaller_runs"], json!(2));

        let third = page_run(html(&small), usual_pages(8, 94_208), json!({}), after(2)).await;
        assert_eq!(third.result, RunResult::Warning);
        assert_eq!(third.summary, "uptime.page_smaller");
        assert_eq!(
            third.summary_params,
            BTreeMap::from([
                ("size_in_bytes".to_owned(), json!(18_007)),
                ("usual_size_in_bytes".to_owned(), json!(94_208)),
            ])
        );

        // A short response without a content type is data, not a page.
        let data = page_run(
            ok_result(200, "[]"),
            usual_pages(28, 300),
            json!({}),
            after(3),
        )
        .await;
        assert_eq!(data.result, RunResult::Succeeded);

        // An outage keeps a warning but not a count below it; a page of a usual size or too little history ends it.
        let blip = page_run(ok_result(503, ""), Vec::new(), json!({}), after(2)).await;
        assert_eq!(blip.evidence.unwrap()["page"], Value::Null);
        let outage = page_run(ok_result(503, ""), Vec::new(), json!({}), after(3)).await;
        assert_eq!(outage.evidence.unwrap()["page"]["smaller_runs"], json!(3));
        let back = format!("<p>{}</p>", "x".repeat(19_000));
        for (body, pages) in [
            (&back, usual_pages(28, 94_208)),
            (&small, usual_pages(7, 94_208)),
        ] {
            let outcome = page_run(html(body), pages, json!({}), after(3)).await;
            assert_eq!(outcome.result, RunResult::Succeeded);
            assert_eq!(outcome.evidence.unwrap()["page"]["smaller_runs"], json!(0));
        }

        // A redesign: once half of the slots hold the new size, it is the usual one.
        for (new_slots, expected) in [(13, RunResult::Warning), (14, RunResult::Succeeded)] {
            let mut pages = usual_pages(28 - new_slots, 94_208);
            pages.extend(vec![
                page_sample(RunResult::Warning, 18_007, json!({}));
                new_slots
            ]);
            let outcome = page_run(html(&small), pages, json!({}), after(3)).await;
            assert_eq!(outcome.result, expected, "{new_slots}");
        }
    }
}
