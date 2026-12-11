pub mod lookup;
pub mod model;
pub mod parser;
pub mod persistence;
pub mod psl;

use std::collections::BTreeMap;
use std::sync::Arc;

use chrono::{DateTime, Duration, NaiveDate, TimeZone, Utc};
use heptapod_core::{
    AddonEvent, CheckContext, CheckError, CheckOutcome, Clock, FetchFailure, FetchFailureKind,
    RunResult,
};
use heptapod_db::{DbError, PersistenceFinalizer, RedisConfig, RunOutcome};
use heptapod_http::{BoundedWhoisClient, GuardedHttpClient};
use serde_json::{Map, Value, json};
use sqlx::PgPool;
use thiserror::Error;
use url::Url;

pub use lookup::{
    DomainLookupError, DomainRegistrationLookup, RdapHttpFetcher, RdapWhoisLookup, WhoisQuerier,
    build_rdap_request, validate_bootstrap_services,
};
pub use model::{
    DANGEROUS_DOMAIN_STATUSES, DEFAULT_EXPIRES_SOON_THRESHOLD_DAYS, DEFAULT_IANA_BOOTSTRAP_URL,
    DEFAULT_RDAP_CACHE_TTL_SECONDS, DomainConfig, DomainLookupConfig, DomainMetrics,
    DomainRegistrationRaw, DomainRegistrationResult, DomainRegistrationSource, DomainSnapshot,
    DomainStatuses, MAX_DOMAIN_SNAPSHOT_BYTES, MAX_RDAP_RESPONSE_BYTES, RDAP_CACHE_KEY,
    RDAP_MAX_REDIRECTS, RDAP_TIMEOUT_SECONDS, WHOIS_TIMEOUT_SECONDS, WhoisServerSpec,
    assert_secret_free, assert_str_secret_free, format_iso8601_utc, php_json_encode, sha256_hex,
};
pub use parser::{
    ParsedDomainInfo, extract_rdap_event_date, parse_rdap, parse_rdap_timestamp, parse_whois,
    parse_whois_day, resolve_whois_server,
};
pub use persistence::{
    DomainBaseline, DomainPersistenceFinalizer, DomainStore, PgDomainStore,
    private_suffix_snapshot, validate_domain_snapshot,
};
pub use psl::{PublicSuffixList, ResolvedDomain};

const FETCH_EXCEPTION_CLASS: &str = "Heptapod\\Contracts\\Http\\FetchException";
const HTTP_WHOIS_UNSUPPORTED_CLASS: &str = "Heptapod\\Addons\\Domain\\HttpWhoisUnsupported";
const EXTERNAL_TIMEOUT_CLASS: &str = "Heptapod\\Contracts\\ExternalTimeoutException";
const EXTERNAL_NETWORK_CLASS: &str = "Heptapod\\Contracts\\ExternalNetworkException";
const UNEXPECTED_VALUE_CLASS: &str = "UnexpectedValueException";

#[derive(Debug, Error)]
pub enum DomainError {
    #[error("invalid domain configuration: {0}")]
    InvalidConfig(String),

    #[error("database error: {0}")]
    Db(#[from] DbError),

    #[error("JSON serialization error: {0}")]
    Serialization(#[from] serde_json::Error),
}

#[derive(Debug, Default, Clone)]
pub struct DomainCheck {
    lookup_config: DomainLookupConfig,
}

impl DomainCheck {
    pub fn new(lookup_config: DomainLookupConfig) -> Self {
        Self { lookup_config }
    }

    pub fn from_env() -> Self {
        Self::new(DomainLookupConfig::from_env())
    }

    pub async fn execute_with<L, S>(
        &self,
        lookup: &L,
        store: &S,
        suffixes: &PublicSuffixList,
        context: &CheckContext,
        clock: &dyn Clock,
    ) -> Result<CheckOutcome, DomainError>
    where
        L: DomainRegistrationLookup + ?Sized,
        S: DomainStore + ?Sized,
    {
        let config =
            DomainConfig::from_value(&context.config).map_err(DomainError::InvalidConfig)?;

        let parsed_url = Url::parse(&context.url).map_err(|_| {
            DomainError::InvalidConfig("Domain check requires a URL hostname.".to_owned())
        })?;
        let raw_host = parsed_url
            .host_str()
            .filter(|h| !h.is_empty())
            .ok_or_else(|| {
                DomainError::InvalidConfig("Domain check requires a URL hostname.".to_owned())
            })?;

        let Some(resolved) = suffixes.resolve_icann(raw_host) else {
            let trimmed = raw_host.trim_matches(['[', ']']);
            let (class, msg) = match trimmed.parse::<std::net::IpAddr>() {
                Ok(std::net::IpAddr::V4(_)) => (
                    "Pdp\\SyntaxError",
                    format!("The domain `{trimmed}` is invalid: this is an IPv4 host."),
                ),
                Ok(std::net::IpAddr::V6(_)) => (
                    "Pdp\\SyntaxError",
                    format!("The domain `{trimmed}` is invalid: this is an IPv6 host."),
                ),
                Err(_) => (
                    "Pdp\\UnableToResolveDomain",
                    format!("The domain \"{raw_host}\" does not contain a \"ICANN\" TLD."),
                ),
            };
            let mut params = BTreeMap::new();
            params.insert("message".to_owned(), Value::String(msg.clone()));
            let mut outcome = CheckOutcome::new(RunResult::Errored, "causes.error", params, None);
            outcome.error = Some(CheckError::new(class, msg));
            return Ok(outcome);
        };
        let domain = resolved.registrable;
        let suffix = resolved.suffix;

        let secrets = collect_secrets(context);
        if let Some(private) = suffixes
            .resolve_full(raw_host)
            .filter(|full| full.registrable != domain)
        {
            if let Err(msg) = assert_str_secret_free(&private.registrable, &secrets) {
                return Ok(secret_leak_outcome(msg));
            }
            return private_suffix_outcome(store, context, &private, clock.now()).await;
        }
        if let Err(msg) = assert_str_secret_free(&domain, &secrets) {
            return Ok(secret_leak_outcome(msg));
        }

        let response = match lookup.fetch(&domain, context).await {
            Ok(resp) => resp,
            Err(DomainLookupError::HttpWhoisUnsupported(msg)) => {
                return Ok(unavailable_outcome(
                    &domain,
                    context,
                    "whois",
                    "",
                    None,
                    Some(CheckError::new(HTTP_WHOIS_UNSUPPORTED_CLASS, msg)),
                    None,
                    None,
                ));
            }
            Err(DomainLookupError::FetchFailure(failure)) => {
                let kind = failure.kind;
                let detail = failure.detail();
                return Ok(unavailable_outcome(
                    &domain,
                    context,
                    "rdap",
                    "",
                    None,
                    Some(CheckError::new(FETCH_EXCEPTION_CLASS, detail)),
                    Some(kind),
                    Some(&failure),
                ));
            }
            Err(DomainLookupError::Timeout(msg)) => {
                return Ok(engine_error_outcome(
                    "causes.engine.whois_timeout",
                    EXTERNAL_TIMEOUT_CLASS,
                    msg,
                ));
            }
            Err(DomainLookupError::Network(msg)) => {
                let summary = match msg.as_str() {
                    "WHOIS lookup returned no response." => "causes.engine.whois_no_response",
                    "WHOIS response exceeds 256 KiB." => "causes.engine.whois_response_too_large",
                    "WHOIS requires a valid TCP registry destination." => {
                        "causes.engine.whois_destination_invalid"
                    }
                    "WHOIS target resolution failed." => {
                        "causes.engine.whois_target_resolution_failed"
                    }
                    "WHOIS registry connection failed." => "causes.engine.whois_connection_failed",
                    _ => "causes.engine.whois_failed",
                };
                return Ok(engine_error_outcome(summary, EXTERNAL_NETWORK_CLASS, msg));
            }
            Err(DomainLookupError::InvalidArgument(msg)) => {
                return Err(DomainError::InvalidConfig(msg));
            }
        };

        if let Err(msg) = assert_str_secret_free(&response.server, &secrets) {
            return Ok(secret_leak_outcome(msg));
        }
        match &response.raw {
            DomainRegistrationRaw::Rdap(map) => {
                if let Err(msg) = assert_secret_free(&Value::Object(map.clone()), &secrets) {
                    return Ok(secret_leak_outcome(msg));
                }
            }
            DomainRegistrationRaw::Whois(text) => {
                if let Err(msg) = assert_str_secret_free(text, &secrets) {
                    return Ok(secret_leak_outcome(msg));
                }
            }
        }

        let parsed = match &response.raw {
            DomainRegistrationRaw::Rdap(map) => match parse_rdap(map) {
                Ok(info) => info,
                Err(msg) => {
                    return Ok(engine_error_outcome(
                        "checks.engine.errored",
                        UNEXPECTED_VALUE_CLASS,
                        msg,
                    ));
                }
            },
            DomainRegistrationRaw::Whois(text) => parse_whois(text),
        };

        let Some(info) =
            parsed.filter(|i| i.name.trim_end_matches('.').eq_ignore_ascii_case(&domain))
        else {
            return Ok(unavailable_outcome(
                &domain,
                context,
                response.source.as_str(),
                &response.server,
                None,
                None,
                None,
                None,
            ));
        };

        let reason: Option<String> = if info.expires_at.is_some() {
            None
        } else if self
            .lookup_config
            .registry_does_not_publish
            .iter()
            .any(|t| t == &suffix)
        {
            Some("registry_does_not_publish".to_owned())
        } else {
            Some("lookup_unavailable".to_owned())
        };

        let rdap_raw = match response.raw {
            DomainRegistrationRaw::Rdap(map) => Some(map),
            DomainRegistrationRaw::Whois(_) => None,
        };

        let snapshot = DomainSnapshot {
            domain: domain.clone(),
            registrar: info.registrar,
            expires_at: info.expires_at.clone(),
            registered_at: info.registered_at,
            last_changed_at: info.last_changed_at,
            last_updated_in_rdap_db_at: info.last_updated_in_rdap_db_at,
            created_at: format_iso8601_utc(context.started_at),
            nameservers: info.nameservers,
            domain_statuses: info.statuses,
            rdap_domain_response: rdap_raw,
            date_precision: response.source.date_precision().to_owned(),
            source: response.source.as_str().to_owned(),
            server: response.server.clone(),
            not_supported_reason: reason.clone(),
        };

        let danger = DomainStatuses::dangerous(&snapshot.domain_statuses);
        let snapshot_value = snapshot.to_persisted_snapshot_value();
        if let Err(msg) = assert_secret_free(&snapshot_value, &secrets) {
            return Ok(secret_leak_outcome(msg));
        }

        if !danger && reason.as_deref() == Some("lookup_unavailable") {
            let src = snapshot.source.clone();
            let srv = snapshot.server.clone();
            return Ok(unavailable_outcome(
                &domain,
                context,
                &src,
                &srv,
                Some(snapshot),
                None,
                None,
                None,
            ));
        }

        let expiry_dt = snapshot
            .expires_at
            .as_deref()
            .map(parse_snapshot_date)
            .transpose()
            .map_err(DomainError::InvalidConfig)?;

        let comparison_time = if snapshot.date_precision == "day" {
            start_of_day_utc(context.started_at)
        } else {
            context.started_at
        };

        let (result, summary) = if danger {
            (RunResult::Failed, "domain.registration_at_risk")
        } else if let Some(exp) = expiry_dt
            && exp <= comparison_time
        {
            (RunResult::Failed, "domain.expired")
        } else if let Some(exp) = expiry_dt
            && exp <= comparison_time + Duration::days(config.expires_soon_threshold_in_days)
        {
            (RunResult::Warning, "domain.expires_soon")
        } else if reason.as_deref() == Some("registry_does_not_publish") {
            (RunResult::Succeeded, "domain.registry_does_not_publish")
        } else {
            (RunResult::Succeeded, "domain.valid")
        };

        let previous = store.latest(context.check_id).await?;
        let mut events = Vec::new();
        if let Some(prev) = previous {
            if let Err(msg) = assert_secret_free(&prev.snapshot, &secrets) {
                return Ok(secret_leak_outcome(msg));
            }
            if let Some(ev) = build_expiry_changed_event(
                &domain,
                context.check_id,
                prev.run_id,
                &prev.snapshot,
                &snapshot_value,
            ) {
                events.push(ev);
            }
            if let Some(ev) = build_registration_changed_event(
                &domain,
                context.check_id,
                prev.run_id,
                &prev.snapshot,
                &snapshot_value,
            ) {
                events.push(ev);
            }
        }

        store
            .stage(context, &validate_domain_snapshot(&snapshot)?, clock.now())
            .await?;

        let metrics = DomainMetrics {
            expires_at: snapshot.expires_at.clone(),
            not_supported_reason: snapshot.not_supported_reason.clone(),
        };

        let mut outcome = CheckOutcome::new(
            result,
            summary,
            BTreeMap::new(),
            Some(serde_json::to_value(&metrics)?),
        );
        outcome.evidence = Some(snapshot.to_evidence_value());
        outcome.events = events;
        Ok(outcome)
    }
}

/// Top-level production entrypoint for the `domain` check.
pub async fn execute_domain(
    http: Arc<GuardedHttpClient>,
    pool: PgPool,
    redis_config: Option<RedisConfig>,
    context: &CheckContext,
    clock: &dyn Clock,
) -> Result<(RunOutcome, Box<dyn PersistenceFinalizer>), DomainError> {
    let lookup_config = DomainLookupConfig::from_env();
    let whois = Arc::new(BoundedWhoisClient::new(
        Arc::clone(http.resolver()),
        Arc::clone(http.policy()),
    ));
    let lookup = RdapWhoisLookup::new(http, whois, lookup_config.clone(), redis_config);
    let store = PgDomainStore::new(pool);
    let outcome = DomainCheck::new(lookup_config)
        .execute_with(&lookup, &store, PublicSuffixList::bundled(), context, clock)
        .await?;
    Ok((
        RunOutcome::Completed(Box::new(outcome)),
        Box::new(DomainPersistenceFinalizer),
    ))
}

/// The top-level registry holds the private-suffix operator's own domain (co.com for re.co.com), not
/// the site's; no lookup is made, so that registration is never shown as the site's. The staged empty row
/// replaces any earlier baseline, so Upcoming stops listing the operator's expiry.
async fn private_suffix_outcome<S: DomainStore + ?Sized>(
    store: &S,
    context: &CheckContext,
    private: &ResolvedDomain,
    now: DateTime<Utc>,
) -> Result<CheckOutcome, DomainError> {
    let snapshot = private_suffix_snapshot(
        &private.registrable,
        &format_iso8601_utc(context.started_at),
    );
    store.stage(context, &snapshot, now).await?;
    let mut params = BTreeMap::new();
    params.insert(
        "domain".to_owned(),
        Value::String(private.registrable.clone()),
    );
    params.insert("suffix".to_owned(), Value::String(private.suffix.clone()));
    // The reason stays out of the metrics: earlier releases validate metrics on read and would reject it.
    let metrics = DomainMetrics {
        expires_at: None,
        not_supported_reason: None,
    };
    Ok(CheckOutcome::new(
        RunResult::Succeeded,
        "domain.private_suffix",
        params,
        Some(serde_json::to_value(&metrics)?),
    ))
}

fn collect_secrets(context: &CheckContext) -> Vec<String> {
    let mut secrets = Vec::new();
    for s in &context.secrets {
        if !s.is_empty() {
            secrets.push(s.clone());
        }
    }
    for h in &context.crawler_headers {
        if !h.value.is_empty() {
            secrets.push(h.value.clone());
        }
    }
    secrets
}

fn start_of_day_utc(dt: DateTime<Utc>) -> DateTime<Utc> {
    let date = dt.date_naive();
    Utc.from_utc_datetime(&date.and_hms_opt(0, 0, 0).unwrap_or_default())
}

fn parse_snapshot_date(raw: &str) -> Result<DateTime<Utc>, String> {
    if let Ok(date) = NaiveDate::parse_from_str(raw, "%Y-%m-%d")
        && let Some(ndt) = date.and_hms_opt(0, 0, 0)
    {
        return Ok(ndt.and_utc());
    }
    parse_rdap_timestamp(raw)
}

fn build_expiry_changed_event(
    domain: &str,
    check_id: i64,
    prev_run_id: i64,
    prev_snapshot: &Value,
    cur_snapshot: &Value,
) -> Option<AddonEvent> {
    let old_exp = prev_snapshot.get("expires_at")?.as_str()?;
    let new_exp = cur_snapshot.get("expires_at")?.as_str()?;

    let old_day = parse_snapshot_date(old_exp).ok()?.date_naive();
    let new_day = parse_snapshot_date(new_exp).ok()?.date_naive();
    // WHOIS precision and source switches can move the date by one day without renewal.
    if (new_day - old_day).num_days().abs() <= 1 {
        return None;
    }

    let old = sorted_subset(prev_snapshot, &["date_precision", "expires_at", "source"]);
    let new = sorted_subset(cur_snapshot, &["date_precision", "expires_at", "source"]);
    if old == new {
        return None;
    }

    let hash = sha256_hex(&php_json_encode(&new));
    Some(AddonEvent {
        event_type: "domain.expiry_changed".to_owned(),
        dedupe_key: format!("domain:expiry_changed:{check_id}:{prev_run_id}:{hash}"),
        payload_version: 1,
        payload: json!({
            "domain": domain,
            "old": old,
            "new": new,
        }),
        subject: None,
        presentation_params: Some(Value::Array(Vec::new())),
    })
}

fn build_registration_changed_event(
    domain: &str,
    check_id: i64,
    prev_run_id: i64,
    prev_snapshot: &Value,
    cur_snapshot: &Value,
) -> Option<AddonEvent> {
    let old = sorted_registration_subset(prev_snapshot);
    let new = sorted_registration_subset(cur_snapshot);
    if old == new {
        return None;
    }

    let hash = sha256_hex(&php_json_encode(&new));
    Some(AddonEvent {
        event_type: "domain.registration_changed".to_owned(),
        dedupe_key: format!("domain:registration_changed:{check_id}:{prev_run_id}:{hash}"),
        payload_version: 1,
        payload: json!({
            "domain": domain,
            "old": old,
            "new": new,
        }),
        subject: None,
        presentation_params: Some(Value::Array(Vec::new())),
    })
}

fn sorted_subset(snapshot: &Value, sorted_keys: &[&str]) -> Value {
    let mut map = Map::new();
    if let Some(obj) = snapshot.as_object() {
        for &key in sorted_keys {
            if let Some(val) = obj.get(key) {
                map.insert(key.to_owned(), val.clone());
            }
        }
    }
    Value::Object(map)
}

fn sorted_registration_subset(snapshot: &Value) -> Value {
    let mut map = Map::new();
    if let Some(obj) = snapshot.as_object() {
        if let Some(statuses) = obj.get("domain_statuses") {
            let mut sorted_flags = Map::new();
            if let Some(smap) = statuses.as_object() {
                let mut btree: BTreeMap<&str, &Value> = BTreeMap::new();
                for (k, v) in smap {
                    btree.insert(k.as_str(), v);
                }
                for (k, v) in btree {
                    sorted_flags.insert(k.to_owned(), v.clone());
                }
            }
            if sorted_flags.is_empty() {
                map.insert("domain_statuses".to_owned(), Value::Array(Vec::new()));
            } else {
                map.insert("domain_statuses".to_owned(), Value::Object(sorted_flags));
            }
        }
        if let Some(registrar) = obj.get("registrar") {
            map.insert("registrar".to_owned(), registrar.clone());
        }
    }
    Value::Object(map)
}

#[expect(
    clippy::too_many_arguments,
    reason = "mirrors PHP DomainCheck::unavailable() fields cleanly"
)]
fn unavailable_outcome(
    domain: &str,
    context: &CheckContext,
    source: &str,
    server: &str,
    snapshot: Option<DomainSnapshot>,
    error: Option<CheckError>,
    failure_kind: Option<FetchFailureKind>,
    policy_failure: Option<&FetchFailure>,
) -> CheckOutcome {
    let snap = snapshot.unwrap_or_else(|| DomainSnapshot {
        domain: domain.to_owned(),
        registrar: None,
        expires_at: None,
        registered_at: None,
        last_changed_at: None,
        last_updated_in_rdap_db_at: None,
        created_at: format_iso8601_utc(context.started_at),
        nameservers: Vec::new(),
        domain_statuses: BTreeMap::new(),
        rdap_domain_response: None,
        date_precision: if source == "rdap" { "exact" } else { "day" }.to_owned(),
        source: source.to_owned(),
        server: server.to_owned(),
        not_supported_reason: Some("lookup_unavailable".to_owned()),
    });

    let (summary_key, summary_params) = if let Some(pf) = policy_failure
        && pf.is_policy_refusal()
    {
        pf.policy_summary()
    } else {
        let key = match failure_kind {
            Some(FetchFailureKind::PrivateTarget) => "checks.engine.private_target",
            Some(FetchFailureKind::RedirectBlocked) => "checks.engine.redirect_blocked",
            _ => "domain.lookup_unavailable",
        };
        (key.to_owned(), BTreeMap::new())
    };

    let mut outcome = CheckOutcome::new(RunResult::Errored, summary_key, summary_params, None);
    outcome.evidence = Some(snap.to_evidence_value());
    outcome.error = Some(error.unwrap_or_else(|| {
        CheckError::new(UNEXPECTED_VALUE_CLASS, "Domain expiry lookup unavailable.")
    }));
    outcome
}

fn engine_error_outcome(summary: &str, class: &str, message: String) -> CheckOutcome {
    let mut outcome = CheckOutcome::new(RunResult::Errored, summary, BTreeMap::new(), None);
    outcome.error = Some(CheckError::new(class, message));
    outcome
}

fn secret_leak_outcome(message: String) -> CheckOutcome {
    engine_error_outcome("checks.engine.errored", UNEXPECTED_VALUE_CLASS, message)
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::collections::HashMap;
    use std::sync::Mutex;

    use chrono::TimeZone;
    use heptapod_core::{CheckKey, FrozenClock, HeaderPair, PolicyRefusals};
    use heptapod_db::BoxFuture;
    use heptapod_http::{FetchRequest, FetchResult, HttpConfigError, WhoisError};
    use tokio::io::{AsyncBufReadExt, AsyncWriteExt, BufReader};
    use tokio::net::TcpListener;
    use uuid::Uuid;

    struct MockLookup {
        replies: Mutex<HashMap<String, Result<DomainRegistrationResult, DomainLookupError>>>,
    }

    impl MockLookup {
        fn new() -> Self {
            Self {
                replies: Mutex::new(HashMap::new()),
            }
        }

        fn respond(
            &self,
            domain: &str,
            reply: Result<DomainRegistrationResult, DomainLookupError>,
        ) {
            self.replies
                .lock()
                .unwrap()
                .insert(domain.to_owned(), reply);
        }
    }

    impl DomainRegistrationLookup for MockLookup {
        fn fetch<'a>(
            &'a self,
            domain: &'a str,
            _context: &'a CheckContext,
        ) -> BoxFuture<'a, Result<DomainRegistrationResult, DomainLookupError>> {
            let reply = self
                .replies
                .lock()
                .unwrap()
                .get(domain)
                .cloned()
                .unwrap_or_else(|| {
                    Err(DomainLookupError::Network(
                        "WHOIS lookup returned no response.".to_owned(),
                    ))
                });
            Box::pin(async move { reply })
        }
    }

    #[derive(Default)]
    struct MockDomainStore {
        latest: Mutex<Option<DomainBaseline>>,
        staged: Mutex<Vec<Value>>,
    }

    impl MockDomainStore {
        fn accept_latest(&self, run_id: i64) {
            if let Some(snapshot) = self.staged.lock().unwrap().last().cloned() {
                *self.latest.lock().unwrap() = Some(DomainBaseline { run_id, snapshot });
            }
        }
    }

    impl DomainStore for MockDomainStore {
        fn latest(&self, _check_id: i64) -> BoxFuture<'_, Result<Option<DomainBaseline>, DbError>> {
            let val = self.latest.lock().unwrap().clone();
            Box::pin(async move { Ok(val) })
        }

        fn stage<'a>(
            &'a self,
            _context: &'a CheckContext,
            snapshot_json: &'a Value,
            _created_at: DateTime<Utc>,
        ) -> BoxFuture<'a, Result<(), DbError>> {
            self.staged.lock().unwrap().push(snapshot_json.clone());
            Box::pin(async { Ok(()) })
        }
    }

    fn rdap_map(
        domain: &str,
        expiry: Option<&str>,
        statuses: &[&str],
        registrar: &str,
    ) -> Map<String, Value> {
        let events = match expiry {
            Some(exp) => json!([{"eventAction": "expiration", "eventDate": exp}]),
            None => json!([]),
        };
        json!({
            "objectClassName": "domain",
            "ldhName": domain,
            "status": statuses,
            "events": events,
            "nameservers": [{"ldhName": "NS1.EXAMPLE.COM"}],
            "entities": [{
                "roles": ["registrar"],
                "vcardArray": ["vcard", [["fn", {}, "text", registrar]]]
            }]
        })
        .as_object()
        .unwrap()
        .clone()
    }

    fn make_ctx(url: &str, config: Value, now: DateTime<Utc>, run_id: i64) -> CheckContext {
        CheckContext {
            site_id: 1,
            check_id: 20,
            check_type: CheckKey::Domain,
            run_id,
            claim_token: Uuid::new_v4(),
            url: url.to_owned(),
            started_at: now,
            deadline: now + Duration::seconds(120),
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

    #[test]
    fn domain_config_validation_rejects_invalid_values() {
        assert_eq!(
            DomainConfig::from_value(&json!({}))
                .unwrap()
                .expires_soon_threshold_in_days,
            30
        );
        assert_eq!(
            DomainConfig::from_value(&json!({"expires_soon_threshold_in_days": 0}))
                .unwrap()
                .expires_soon_threshold_in_days,
            0
        );
        assert!(DomainConfig::from_value(&json!({"expires_soon_threshold_in_days": -1})).is_err());
        assert!(
            DomainConfig::from_value(&json!({"expires_soon_threshold_in_days": "30"})).is_err()
        );
        assert!(DomainConfig::from_value(&json!({"expires_soon_threshold_in_days": 1.5})).is_err());
        // A key only a newer release stores is ignored, as Schema::knownValues drops it in PHP.
        assert_eq!(
            DomainConfig::from_value(
                &json!({"newer_release_key": true, "expires_soon_threshold_in_days": 7})
            )
            .unwrap()
            .expires_soon_threshold_in_days,
            7
        );
    }

    #[test]
    fn normalizes_statuses_and_detects_dangerous_flags() {
        let flags = DomainStatuses::normalize_strings(&[
            "pendingDelete".to_owned(),
            "clientTransferProhibited https://icann.org/epp#clientTransferProhibited".to_owned(),
            "server hold".to_owned(),
        ]);
        assert_eq!(flags.get("pending_delete"), Some(&true));
        assert_eq!(flags.get("client_transfer_prohibited"), Some(&true));
        assert_eq!(flags.get("server_hold"), Some(&true));
        assert!(DomainStatuses::dangerous(&flags));

        let safe = DomainStatuses::normalize_strings(&[
            "client transfer prohibited".to_owned(),
            "serverDeleteProhibited".to_owned(),
        ]);
        assert!(!DomainStatuses::dangerous(&safe));
    }

    #[tokio::test]
    async fn evaluates_expiry_boundaries_danger_denic_and_whois_day_precision() {
        let now = Utc.with_ymd_and_hms(2026, 10, 15, 12, 0, 0).unwrap();
        let clock = FrozenClock::new(now);
        let psl = PublicSuffixList::bundled();

        // Exact expiry boundaries: 0s -> Failed, +1s -> Warning, +30d -> Warning, +30d+1s -> Succeeded
        for (offset_secs, expected, summary) in [
            (0i64, RunResult::Failed, "domain.expired"),
            (1, RunResult::Warning, "domain.expires_soon"),
            (30 * 86_400, RunResult::Warning, "domain.expires_soon"),
            (30 * 86_400 + 1, RunResult::Succeeded, "domain.valid"),
        ] {
            let exp = format_iso8601_utc(now + Duration::seconds(offset_secs));
            let lookup = MockLookup::new();
            lookup.respond(
                "example.com",
                Ok(DomainRegistrationResult {
                    source: DomainRegistrationSource::Rdap,
                    raw: DomainRegistrationRaw::Rdap(rdap_map(
                        "example.com",
                        Some(&exp),
                        &["active"],
                        "Example Registrar",
                    )),
                    server: "https://rdap.example.com/".to_owned(),
                }),
            );
            let ctx = make_ctx("https://www.example.com", json!({}), now, 1);
            let out = DomainCheck::default()
                .execute_with(&lookup, &MockDomainStore::default(), psl, &ctx, &clock)
                .await
                .unwrap();
            assert_eq!(out.result, expected);
            assert_eq!(out.summary, summary);
        }

        // Exact RDAP offset preserved in UTC (+02:00 -> previous day 22:30:00+00:00)
        let lookup_tz = MockLookup::new();
        lookup_tz.respond(
            "example.com",
            Ok(DomainRegistrationResult {
                source: DomainRegistrationSource::Rdap,
                raw: DomainRegistrationRaw::Rdap(rdap_map(
                    "example.com",
                    Some("2028-01-01T00:30:00+02:00"),
                    &["active"],
                    "Example Registrar",
                )),
                server: "https://rdap.example.com/".to_owned(),
            }),
        );
        let out_tz = DomainCheck::default()
            .execute_with(
                &lookup_tz,
                &MockDomainStore::default(),
                psl,
                &make_ctx("https://example.com", json!({}), now, 2),
                &clock,
            )
            .await
            .unwrap();
        assert_eq!(
            out_tz.evidence.as_ref().unwrap()["expires_at"],
            json!("2027-12-31T22:30:00+00:00")
        );
        assert_eq!(
            out_tz.evidence.as_ref().unwrap()["date_precision"],
            json!("exact")
        );

        // WHOIS keeps calendar date at day precision without shifting offset
        let lookup_whois = MockLookup::new();
        lookup_whois.respond(
            "example.com",
            Ok(DomainRegistrationResult {
                source: DomainRegistrationSource::Whois,
                raw: DomainRegistrationRaw::Whois(
                    "Domain Name: EXAMPLE.COM\nRegistry Expiry Date: 2028-01-01T00:30:00+02:00\n"
                        .to_owned(),
                ),
                server: "whois.verisign-grs.com".to_owned(),
            }),
        );
        let out_whois = DomainCheck::default()
            .execute_with(
                &lookup_whois,
                &MockDomainStore::default(),
                psl,
                &make_ctx("https://example.com", json!({}), now, 3),
                &clock,
            )
            .await
            .unwrap();
        assert_eq!(out_whois.result, RunResult::Succeeded);
        assert_eq!(
            out_whois.evidence.as_ref().unwrap()["expires_at"],
            json!("2028-01-01")
        );
        assert_eq!(
            out_whois.evidence.as_ref().unwrap()["date_precision"],
            json!("day")
        );

        // DENIC (.de) without expiry -> Succeeded registry_does_not_publish; with pending delete -> Failed!
        let lookup_de = MockLookup::new();
        lookup_de.respond(
            "example.de",
            Ok(DomainRegistrationResult {
                source: DomainRegistrationSource::Rdap,
                raw: DomainRegistrationRaw::Rdap(rdap_map(
                    "example.de",
                    None,
                    &["active"],
                    "DENIC",
                )),
                server: "https://rdap.denic.de/".to_owned(),
            }),
        );
        let out_de = DomainCheck::default()
            .execute_with(
                &lookup_de,
                &MockDomainStore::default(),
                psl,
                &make_ctx("https://www.example.de", json!({}), now, 4),
                &clock,
            )
            .await
            .unwrap();
        assert_eq!(out_de.result, RunResult::Succeeded);
        assert_eq!(out_de.summary, "domain.registry_does_not_publish");

        lookup_de.respond(
            "example.de",
            Ok(DomainRegistrationResult {
                source: DomainRegistrationSource::Rdap,
                raw: DomainRegistrationRaw::Rdap(rdap_map(
                    "example.de",
                    None,
                    &["pending delete"],
                    "DENIC",
                )),
                server: "https://rdap.denic.de/".to_owned(),
            }),
        );
        let out_de_danger = DomainCheck::default()
            .execute_with(
                &lookup_de,
                &MockDomainStore::default(),
                psl,
                &make_ctx("https://www.example.de", json!({}), now, 5),
                &clock,
            )
            .await
            .unwrap();
        assert_eq!(out_de_danger.result, RunResult::Failed);
        assert_eq!(out_de_danger.summary, "domain.registration_at_risk");
    }

    #[tokio::test]
    async fn suppresses_one_day_jitter_and_emits_expiry_and_registration_changes() {
        let now = Utc.with_ymd_and_hms(2026, 10, 15, 12, 0, 0).unwrap();
        let clock = FrozenClock::new(now);
        let psl = PublicSuffixList::bundled();
        let store = MockDomainStore::default();
        let lookup = MockLookup::new();

        // Baseline: RDAP 2028-01-01T00:00:00Z
        lookup.respond(
            "example.com",
            Ok(DomainRegistrationResult {
                source: DomainRegistrationSource::Rdap,
                raw: DomainRegistrationRaw::Rdap(rdap_map(
                    "example.com",
                    Some("2028-01-01T00:00:00Z"),
                    &[],
                    "Example registrar",
                )),
                server: "https://rdap.example.com/".to_owned(),
            }),
        );
        let out1 = DomainCheck::default()
            .execute_with(
                &lookup,
                &store,
                psl,
                &make_ctx("https://example.com", json!({}), now, 1),
                &clock,
            )
            .await
            .unwrap();
        assert!(out1.events.is_empty());
        store.accept_latest(1);

        // Switch to WHOIS 2027-12-31 (1 day difference) -> suppressed!
        lookup.respond(
            "example.com",
            Ok(DomainRegistrationResult {
                source: DomainRegistrationSource::Whois,
                raw: DomainRegistrationRaw::Whois(
                    "Domain Name: EXAMPLE.COM\nRegistry Expiry Date: 2027-12-31\nRegistrar: Example registrar\n"
                        .to_owned(),
                ),
                server: "whois.verisign-grs.com".to_owned(),
            }),
        );
        let out2 = DomainCheck::default()
            .execute_with(
                &lookup,
                &store,
                psl,
                &make_ctx("https://example.com", json!({}), now, 2),
                &clock,
            )
            .await
            .unwrap();
        assert!(out2.events.is_empty());

        // Real renewal (2029-01-01) + registrar & status change -> both events emitted!
        lookup.respond(
            "example.com",
            Ok(DomainRegistrationResult {
                source: DomainRegistrationSource::Rdap,
                raw: DomainRegistrationRaw::Rdap(rdap_map(
                    "example.com",
                    Some("2029-08-13T04:00:00Z"),
                    &["active", "client transfer prohibited"],
                    "New registrar",
                )),
                server: "https://rdap.example.com/".to_owned(),
            }),
        );
        let out3 = DomainCheck::default()
            .execute_with(
                &lookup,
                &store,
                psl,
                &make_ctx("https://example.com", json!({}), now, 3),
                &clock,
            )
            .await
            .unwrap();
        assert_eq!(out3.events.len(), 2);
        assert_eq!(out3.events[0].event_type, "domain.expiry_changed");
        assert_eq!(out3.events[1].event_type, "domain.registration_changed");
        assert_eq!(
            out3.events[1].payload["new"]["domain_statuses"],
            json!({"active": true, "client_transfer_prohibited": true})
        );
    }

    #[tokio::test]
    async fn private_suffix_host_never_reports_the_suffix_operators_registration() {
        let now = Utc.with_ymd_and_hms(2026, 10, 15, 12, 0, 0).unwrap();
        let clock = FrozenClock::new(now);
        let psl = PublicSuffixList::bundled();
        let store = MockDomainStore::default();
        let lookup = MockLookup::new();
        // co.com is registered at Verisign by the operator of the private suffix co.com.
        lookup.respond(
            "co.com",
            Ok(DomainRegistrationResult {
                source: DomainRegistrationSource::Rdap,
                raw: DomainRegistrationRaw::Rdap(rdap_map(
                    "co.com",
                    Some("2029-01-01T00:00:00Z"),
                    &["active"],
                    "Operator registrar",
                )),
                server: "https://rdap.verisign.com/com/v1/".to_owned(),
            }),
        );
        let operator = DomainCheck::default()
            .execute_with(
                &lookup,
                &store,
                psl,
                &make_ctx("https://co.com", json!({}), now, 1),
                &clock,
            )
            .await
            .unwrap();
        assert_eq!(operator.summary, "domain.valid");
        store.accept_latest(1);

        let private = DomainCheck::default()
            .execute_with(
                &lookup,
                &store,
                psl,
                &make_ctx("https://www.re.co.com", json!({}), now, 2),
                &clock,
            )
            .await
            .unwrap();
        assert_eq!(private.result, RunResult::Succeeded);
        assert_eq!(private.summary, "domain.private_suffix");
        assert_eq!(
            json!(private.summary_params),
            json!({"domain": "re.co.com", "suffix": "co.com"})
        );
        assert_eq!(
            private.metrics,
            Some(json!({"expires_at": null, "not_supported_reason": null}))
        );
        assert!(private.evidence.is_none() && private.events.is_empty());
        let staged = store.staged.lock().unwrap().last().cloned().unwrap();
        assert_eq!(staged["domain"], "re.co.com");
        assert_eq!(staged["expires_at"], Value::Null);
        assert_eq!(staged["source"], Value::Null);
        assert_eq!(staged["not_supported_reason"], "private_suffix");
    }

    #[tokio::test]
    async fn rejects_secrets_in_rdap_keys_values_and_server() {
        let now = Utc.with_ymd_and_hms(2026, 10, 15, 12, 0, 0).unwrap();
        let clock = FrozenClock::new(now);
        let psl = PublicSuffixList::bundled();
        let lookup = MockLookup::new();
        let store = MockDomainStore::default();

        let mut raw = rdap_map(
            "example.com",
            Some("2028-08-13T04:00:00Z"),
            &["active"],
            "Registrar",
        );
        raw.insert("remarks".to_owned(), json!({"secretTOKEN": true}));
        lookup.respond(
            "example.com",
            Ok(DomainRegistrationResult {
                source: DomainRegistrationSource::Rdap,
                raw: DomainRegistrationRaw::Rdap(raw),
                server: "https://rdap.example.com/".to_owned(),
            }),
        );

        let mut ctx = make_ctx("https://example.com", json!({}), now, 1);
        ctx.crawler_headers.push(HeaderPair {
            name: "Authorization".to_owned(),
            value: "SeCrEtToken".to_owned(),
        });

        let out = DomainCheck::default()
            .execute_with(&lookup, &store, psl, &ctx, &clock)
            .await
            .unwrap();
        assert_eq!(out.result, RunResult::Errored);
        assert!(out.evidence.is_none());
        assert_eq!(
            out.error.as_ref().unwrap().message,
            "lookup response contained a configured secret value"
        );
        assert!(store.staged.lock().unwrap().is_empty());
    }

    struct MockRdapHttp {
        responses: Mutex<HashMap<String, FetchResult>>,
        seen_urls: Mutex<Vec<String>>,
    }

    impl MockRdapHttp {
        fn new() -> Self {
            Self {
                responses: Mutex::new(HashMap::new()),
                seen_urls: Mutex::new(Vec::new()),
            }
        }

        fn set(&self, url: &str, res: FetchResult) {
            self.responses.lock().unwrap().insert(url.to_owned(), res);
        }
    }

    impl RdapHttpFetcher for MockRdapHttp {
        fn fetch<'a>(
            &'a self,
            request: &'a FetchRequest,
            _context: &'a CheckContext,
        ) -> BoxFuture<'a, Result<FetchResult, HttpConfigError>> {
            assert!(request.public_targets_only);
            assert_eq!(request.max_wire_bytes, MAX_RDAP_RESPONSE_BYTES);
            assert_eq!(request.max_redirects, RDAP_MAX_REDIRECTS);
            self.seen_urls.lock().unwrap().push(request.url.clone());
            let res = self
                .responses
                .lock()
                .unwrap()
                .get(&request.url)
                .cloned()
                .unwrap_or_else(|| {
                    FetchResult::from_failure(
                        FetchFailure::new(FetchFailureKind::HttpStatus),
                        Vec::new(),
                    )
                });
            Box::pin(async move { Ok(res) })
        }
    }

    struct LocalTcpWhois;
    impl WhoisQuerier for LocalTcpWhois {
        fn query<'a>(
            &'a self,
            server: &'a str,
            domain: &'a str,
            _timeout: std::time::Duration,
            _query_format: Option<&'a str>,
        ) -> BoxFuture<'a, Result<String, WhoisError>> {
            let server = server.to_owned();
            let domain = domain.to_owned();
            Box::pin(async move {
                let mut stream = tokio::net::TcpStream::connect(&server)
                    .await
                    .map_err(|e| WhoisError::ConnectionFailed(e.to_string()))?;
                stream
                    .write_all(format!("{domain}\r\n").as_bytes())
                    .await
                    .map_err(|e| WhoisError::IoFailed(e.to_string()))?;
                let mut out = String::new();
                tokio::io::AsyncReadExt::read_to_string(&mut stream, &mut out)
                    .await
                    .map_err(|e| WhoisError::IoFailed(e.to_string()))?;
                Ok(out)
            })
        }
    }

    #[tokio::test]
    async fn rdap_lookup_uses_overrides_iana_bootstrap_whois_fallback_and_never_falls_back_on_policy_refusal()
     {
        let now = Utc.with_ymd_and_hms(2026, 10, 15, 12, 0, 0).unwrap();
        let ctx = make_ctx("https://www.example.com", json!({}), now, 1);

        // 1. IANA bootstrap -> RDAP query
        let http = Arc::new(MockRdapHttp::new());
        http.set(
            DEFAULT_IANA_BOOTSTRAP_URL,
            FetchResult {
                status: Some(200),
                body: serde_json::to_vec(&json!({
                    "services": [[["com", "net"], ["https://bootstrap.example/"]]]
                }))
                .unwrap(),
                headers: Vec::new(),
                failure: None,
                transfers: Vec::new(),
                effective_url: Some(DEFAULT_IANA_BOOTSTRAP_URL.to_owned()),
                certificate: None,
                certificate_unavailable_reason: None,
            },
        );
        http.set(
            "https://bootstrap.example/domain/example.com",
            FetchResult {
                status: Some(200),
                body: serde_json::to_vec(&Value::Object(rdap_map(
                    "example.com",
                    Some("2028-08-13T04:00:00Z"),
                    &["active"],
                    "Bootstrap Registrar",
                )))
                .unwrap(),
                headers: Vec::new(),
                failure: None,
                transfers: Vec::new(),
                effective_url: Some("https://bootstrap.example/domain/example.com".to_owned()),
                certificate: None,
                certificate_unavailable_reason: None,
            },
        );

        let lookup = RdapWhoisLookup::new(
            http.clone(),
            Arc::new(LocalTcpWhois),
            DomainLookupConfig::default(),
            None,
        );
        let res = lookup.fetch("example.com", &ctx).await.unwrap();
        assert_eq!(res.source, DomainRegistrationSource::Rdap);
        assert_eq!(res.server, "https://bootstrap.example/");
        assert_eq!(
            http.seen_urls.lock().unwrap().as_slice(),
            &[
                DEFAULT_IANA_BOOTSTRAP_URL.to_owned(),
                "https://bootstrap.example/domain/example.com".to_owned(),
            ]
        );

        // 2. Policy refusal (PrivateTarget) MUST NOT fall back to WHOIS
        let http_refused = Arc::new(MockRdapHttp::new());
        http_refused.set(
            "https://rdap.nic.ch/domain/example.ch",
            FetchResult::from_failure(
                FetchFailure::new(FetchFailureKind::PrivateTarget),
                Vec::new(),
            ),
        );
        let lookup_refused = RdapWhoisLookup::new(
            http_refused,
            Arc::new(LocalTcpWhois),
            DomainLookupConfig::default(),
            None,
        );
        let err = lookup_refused.fetch("example.ch", &ctx).await.unwrap_err();
        assert!(matches!(
            err,
            DomainLookupError::FetchFailure(ref f) if f.kind == FetchFailureKind::PrivateTarget
        ));

        // 3. HTTP-only WHOIS (.vn) rejected without calling HTTP
        let mut cfg_vn = DomainLookupConfig::default();
        cfg_vn.whois_only.push("vn".to_owned());
        let http_vn = Arc::new(MockRdapHttp::new());
        let lookup_vn =
            RdapWhoisLookup::new(http_vn.clone(), Arc::new(LocalTcpWhois), cfg_vn, None);
        let err_vn = lookup_vn.fetch("example.vn", &ctx).await.unwrap_err();
        assert!(matches!(err_vn, DomainLookupError::HttpWhoisUnsupported(_)));
        assert!(http_vn.seen_urls.lock().unwrap().is_empty());

        // 4. Direct WHOIS (.at) against a live local TCP server
        let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let addr = listener.local_addr().unwrap();
        let server_task = tokio::spawn(async move {
            let (socket, _) = listener.accept().await.unwrap();
            let (reader, mut writer) = socket.into_split();
            let mut line = String::new();
            let mut br = BufReader::new(reader);
            let _ = br.read_line(&mut line).await;
            let body = "Domain Name: EXAMPLE.AT\nRegistry Expiry Date: 2028-01-01T00:00:00Z\nRegistrar: Offline registrar\nName Server: NS1.EXAMPLE.COM\n";
            let _ = writer.write_all(body.as_bytes()).await;
        });

        let mut cfg_at = DomainLookupConfig::default();
        cfg_at.whois_overrides.insert(
            "at".to_owned(),
            WhoisServerSpec::Tcp {
                server: addr.to_string(),
                query_format: None,
            },
        );
        let http_at = Arc::new(MockRdapHttp::new());
        let lookup_at =
            RdapWhoisLookup::new(http_at.clone(), Arc::new(LocalTcpWhois), cfg_at, None);
        let res_at = lookup_at.fetch("example.at", &ctx).await.unwrap();
        server_task.await.unwrap();
        assert_eq!(res_at.source, DomainRegistrationSource::Whois);
        assert!(http_at.seen_urls.lock().unwrap().is_empty());
        let parsed = match res_at.raw {
            DomainRegistrationRaw::Whois(raw) => parse_whois(&raw).unwrap(),
            DomainRegistrationRaw::Rdap(_) => panic!("expected whois"),
        };
        assert_eq!(parsed.name, "example.at");
        assert_eq!(parsed.expires_at.as_deref(), Some("2028-01-01"));
    }

    #[test]
    fn parses_whois_date_formats_and_denial_responses() {
        assert_eq!(
            parse_whois_day("2028-01-01T00:30:00+02:00").as_deref(),
            Some("2028-01-01")
        );
        assert_eq!(
            parse_whois_day("2028-01-01 12:00:00 CET").as_deref(),
            Some("2028-01-01")
        );
        assert_eq!(
            parse_whois_day("13-Aug-2028").as_deref(),
            Some("2028-08-13")
        );
        assert_eq!(parse_whois_day("2028.08.13").as_deref(), Some("2028-08-13"));
        assert_eq!(parse_whois_day("13.08.2028").as_deref(), Some("2028-08-13"));
        assert_eq!(parse_whois_day("20280813").as_deref(), Some("2028-08-13"));

        // SWITCH denial has no domain line -> returns None
        assert!(parse_whois("Requests of this client are not permitted. Please use https://www.nic.ch/whois/ for queries.").is_none());

        // EURid multiline registrar + nameservers block
        let eurid = "Domain: example.eu\nRegistrar:\n\tName: EURid Registrar\nName servers:\n\tns2.example.eu\n\tns1.example.eu\n";
        let info = parse_whois(eurid).unwrap();
        assert_eq!(info.name, "example.eu");
        assert_eq!(info.registrar.as_deref(), Some("EURid Registrar"));
        assert_eq!(info.nameservers, vec!["ns1.example.eu", "ns2.example.eu"]);
        assert!(info.expires_at.is_none());
    }

    #[tokio::test]
    async fn malformed_bootstrap_endpoint_returns_terminal_invalid_request_without_whois_fallback()
    {
        let now = Utc.with_ymd_and_hms(2026, 10, 15, 12, 0, 0).unwrap();
        let clock = FrozenClock::new(now);
        let ctx = make_ctx("https://www.example.com", json!({}), now, 1);

        let http = Arc::new(MockRdapHttp::new());
        http.set(
            DEFAULT_IANA_BOOTSTRAP_URL,
            FetchResult {
                status: Some(200),
                body: serde_json::to_vec(&json!({
                    "services": [[["com"], ["ftp://registry.example/"]]]
                }))
                .unwrap(),
                headers: Vec::new(),
                failure: None,
                transfers: Vec::new(),
                effective_url: Some(DEFAULT_IANA_BOOTSTRAP_URL.to_owned()),
                certificate: None,
                certificate_unavailable_reason: None,
            },
        );

        let lookup = RdapWhoisLookup::new(
            http.clone(),
            Arc::new(LocalTcpWhois),
            DomainLookupConfig::default(),
            None,
        );
        let out = DomainCheck::default()
            .execute_with(
                &lookup,
                &MockDomainStore::default(),
                PublicSuffixList::bundled(),
                &ctx,
                &clock,
            )
            .await
            .unwrap();
        assert_eq!(out.result, RunResult::Errored);
        assert_eq!(out.summary, "domain.lookup_unavailable");
        assert_eq!(
            out.error.as_ref().unwrap().exception_class,
            FETCH_EXCEPTION_CLASS
        );
        assert_eq!(
            out.error.as_ref().unwrap().message,
            "Outbound HTTP failed: invalid_request."
        );
        assert_eq!(http.seen_urls.lock().unwrap().len(), 1);
    }
}
