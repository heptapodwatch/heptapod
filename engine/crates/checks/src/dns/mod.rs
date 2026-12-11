pub mod model;
pub mod persistence;
pub mod resolver;

use std::collections::{BTreeMap, HashMap, HashSet};
use std::sync::Arc;

use chrono::Duration;
use heptapod_core::{AddonEvent, CheckContext, CheckError, CheckOutcome, Clock, RunResult};
use heptapod_db::{DbError, PersistenceFinalizer, RunOutcome};
use heptapod_http::{TargetAddressPolicy, TargetResolver};
use serde_json::{Value, json};
use sqlx::PgPool;
use thiserror::Error;
use url::Url;

use crate::domain::psl::PublicSuffixList;

pub use model::{
    CloudflareProxyRanges, DNS_TYPES, DnsConfig, DnsDiagnostic, DnsIssue, DnsLookupResult,
    DnsMetrics, DnsNormalizeError, DnsRecordKey, DnsRecordMap, DnsSnapshot, DnsTypeChange,
    IGNORED_RECORD_TYPE_ALLOWLIST, IpCidr, MAX_BOUNDED_ITEMS, MAX_BOUNDED_RAW_CHARS,
    MAX_BOUNDED_RECORDS, MAX_EVENT_CHANGE_RECORDS, MAX_EVENT_TXT_CHARS, MAX_LOOKUP_RAW_BYTES,
    MAX_LOOKUP_RECORDS, MAX_NAMESERVERS_PER_TARGET, MAX_NORMALIZE_RECORDS, MAX_QUERIES_PER_RUN,
    MAX_TOTAL_RAW_BYTES, MAX_TOTAL_RECORDS, bounded_changes_payload, comparison_identity,
    format_diff_summary, php_json_encode, validate_soa_serial,
};
pub use persistence::{
    DnsBaseline, DnsBaselineState, DnsPersistenceFinalizer, DnsStore, PgDnsStore,
    StagedDnsObservation,
};
pub use resolver::{
    ATTEMPT_TIMEOUT, DEFAULT_DNS_PORT, DnsResolveError, DnsResolver, HickoryDnsResolver,
    MAX_SINGLE_RESPONSE_RAW_BYTES, MAX_UDP_ATTEMPTS, SINGLE_QUERY_TIMEOUT, parse_dns_response,
    parse_resolv_conf_first, parse_resolver_endpoint,
};

const DEADLINE_MARGIN_SECONDS: i64 = 5;
const EXTERNAL_TIMEOUT_CLASS: &str = "Heptapod\\Contracts\\ExternalTimeoutException";
const EXTERNAL_NETWORK_CLASS: &str = "Heptapod\\Contracts\\ExternalNetworkException";
const DNS_RESOLVER_STATUS_CLASS: &str = "Heptapod\\Addons\\Dns\\DnsResolverStatusException";
const UNEXPECTED_VALUE_CLASS: &str = "UnexpectedValueException";
const VALIDATION_EXCEPTION_CLASS: &str = "Illuminate\\Validation\\ValidationException";
const INVALID_ARGUMENT_CLASS: &str = "InvalidArgumentException";

#[derive(Debug, Error)]
pub enum DnsError {
    #[error("invalid DNS configuration: {0}")]
    InvalidConfig(String),

    #[error("database error: {0}")]
    Db(#[from] DbError),

    #[error("JSON serialization error: {0}")]
    Serialization(#[from] serde_json::Error),
}

#[derive(Default)]
struct RunBudget {
    queries: usize,
    records: usize,
    raw_bytes: usize,
}

enum ExecutionAbort {
    Overflow(String),
    Resolve(DnsResolveError),
    Validation(String),
    UnexpectedValue(String),
}

impl ExecutionAbort {
    fn into_outcome(self) -> CheckOutcome {
        match self {
            Self::Overflow(msg) => {
                let mut outcome = CheckOutcome::new(
                    RunResult::Errored,
                    "dns.response_limit_exceeded",
                    BTreeMap::new(),
                    None,
                );
                outcome.error = Some(CheckError::new(UNEXPECTED_VALUE_CLASS, msg));
                outcome
            }
            Self::Validation(msg) => {
                let mut outcome = CheckOutcome::new(
                    RunResult::Errored,
                    "causes.engine.result_invalid",
                    BTreeMap::new(),
                    None,
                );
                outcome.error = Some(CheckError::new(VALIDATION_EXCEPTION_CLASS, msg));
                outcome
            }
            Self::UnexpectedValue(msg) => {
                let mut outcome = CheckOutcome::new(
                    RunResult::Errored,
                    "checks.engine.errored",
                    BTreeMap::new(),
                    None,
                );
                outcome.error = Some(CheckError::new(UNEXPECTED_VALUE_CLASS, msg));
                outcome
            }
            Self::Resolve(err) => resolve_error_to_outcome(err),
        }
    }
}

fn resolve_error_to_outcome(err: DnsResolveError) -> CheckOutcome {
    match err {
        DnsResolveError::Timeout(msg) => {
            let summary = match msg.as_str() {
                "DNS check deadline exhausted." => "causes.engine.dns_deadline_exhausted",
                "DNS resolver did not respond." => "causes.engine.dns_resolver_no_response",
                "DNS query timed out." => "causes.engine.dns_query_timeout",
                _ => "causes.engine.dns_query_timeout",
            };
            let mut outcome = CheckOutcome::new(RunResult::Errored, summary, BTreeMap::new(), None);
            outcome.error = Some(CheckError::new(EXTERNAL_TIMEOUT_CLASS, msg));
            outcome
        }
        DnsResolveError::Status(status) => {
            let summary = match status.as_str() {
                "SERVFAIL" => "causes.engine.dns_resolver_servfail",
                "REFUSED" => "causes.engine.dns_resolver_refused",
                "FORMERR" => "causes.engine.dns_resolver_formerr",
                "NOTIMP" => "causes.engine.dns_resolver_notimp",
                _ => "causes.engine.dns_resolver_error_status",
            };
            let msg = format!("DNS resolver returned {status}.");
            let mut outcome = CheckOutcome::new(RunResult::Errored, summary, BTreeMap::new(), None);
            outcome.error = Some(CheckError::new(DNS_RESOLVER_STATUS_CLASS, msg));
            outcome
        }
        DnsResolveError::NameserverRefused(_) => {
            let msg = "DNS nameserver address is not public.";
            let mut outcome = CheckOutcome::new(
                RunResult::Errored,
                "causes.engine.dns_nameserver_not_public",
                BTreeMap::new(),
                None,
            );
            outcome.error = Some(CheckError::new(
                "Heptapod\\Addons\\Dns\\DnsNameserverRefusedException",
                msg,
            ));
            outcome
        }
        DnsResolveError::Network(msg) => {
            let summary = match msg.as_str() {
                "DNS resolver output exceeded 128 KiB." => "causes.engine.dns_output_too_large",
                "DNS query failed." => "causes.engine.dns_query_failed",
                "DNS response status is missing." => "causes.engine.dns_status_missing",
                "DNS response was truncated." => "causes.engine.dns_truncated",
                "DNS response is not authoritative." => "causes.engine.dns_not_authoritative",
                "Malformed DNS answer." => "causes.engine.dns_malformed_answer",
                "DNS authoritative nameservers could not be determined." => {
                    "causes.engine.dns_authority_unknown"
                }
                "Target DNS lookup failed." => "causes.engine.target_dns_failed",
                _ => "checks.engine.errored",
            };
            let mut outcome = CheckOutcome::new(RunResult::Errored, summary, BTreeMap::new(), None);
            outcome.error = Some(CheckError::new(EXTERNAL_NETWORK_CLASS, msg));
            outcome
        }
        DnsResolveError::InvalidArgument(msg) => {
            let mut outcome = CheckOutcome::new(
                RunResult::Errored,
                "checks.engine.errored",
                BTreeMap::new(),
                None,
            );
            outcome.error = Some(CheckError::new(INVALID_ARGUMENT_CLASS, msg));
            outcome
        }
    }
}

#[derive(Debug, Default, Clone, Copy)]
pub struct DnsCheck;

impl DnsCheck {
    pub const fn new() -> Self {
        Self
    }

    pub async fn execute_with<R, S>(
        &self,
        resolver: &R,
        store: &S,
        suffixes: &PublicSuffixList,
        context: &CheckContext,
        clock: &dyn Clock,
    ) -> Result<CheckOutcome, DnsError>
    where
        R: DnsResolver + ?Sized,
        S: DnsStore + ?Sized,
    {
        let config = DnsConfig::from_value(&context.config).map_err(DnsError::InvalidConfig)?;

        let parsed_url = Url::parse(&context.url).map_err(|_| {
            DnsError::InvalidConfig("DNS check requires a URL hostname.".to_owned())
        })?;
        let raw_host = parsed_url
            .host_str()
            .filter(|h| !h.is_empty())
            .ok_or_else(|| {
                DnsError::InvalidConfig("DNS check requires a URL hostname.".to_owned())
            })?;
        let host = DnsRecordKey::name(raw_host).map_err(DnsError::InvalidConfig)?;

        let mut targets = vec![host.clone()];
        if config.monitor_main_domain
            && let Some(resolved) = suffixes.resolve_full(&host)
            && !resolved.registrable.is_empty()
        {
            targets.push(resolved.registrable);
        }
        for extra in &config.extra_cnames {
            targets.push(DnsRecordKey::name(extra).map_err(DnsError::InvalidConfig)?);
        }
        targets.sort();
        targets.dedup();

        let active_types = config.active_types();
        let state = store.baseline_state(context.check_id).await?;
        let baseline_expected: HashSet<&str> = state
            .baseline
            .as_ref()
            .map(|b| b.expected.iter().map(String::as_str).collect())
            .unwrap_or_default();

        let mut groups: BTreeMap<String, Vec<DnsRecordMap>> = BTreeMap::new();
        let mut records: Vec<DnsRecordMap> = Vec::new();
        let mut raw: BTreeMap<String, Vec<String>> = BTreeMap::new();
        let mut raw_bytes: usize = 0;
        let mut budget = RunBudget::default();
        let mut issues: Vec<DnsIssue> = Vec::new();
        let mut diagnostics: Vec<DnsDiagnostic> = Vec::new();
        let mut authoritative: Vec<String> = Vec::new();
        let mut expected: Vec<String> = Vec::new();
        let mut publish_baseline = true;

        let query_types_liveness = unique_types(&active_types, &["A", "AAAA", "CNAME"]);
        let query_types_recursive = unique_types(&active_types, &["A", "AAAA", "CNAME", "NS"]);

        let collection = async {
            for target in &targets {
                let (zone, servers, mut resolver_failure) =
                    discover_authorities(resolver, context, clock, target, &mut budget).await?;
                authoritative.extend(servers.iter().cloned());

                let mut server_answers: Vec<(String, HashMap<&'static str, DnsLookupResult>)> =
                    Vec::new();
                let mut first_sync: Option<(u32, BTreeMap<&'static str, Vec<DnsRecordMap>>)> = None;
                let mut out_of_sync = false;
                let mut server_failures: Vec<(String, DnsResolveError)> = Vec::new();

                for server in &servers {
                    let mut source: HashMap<&'static str, DnsLookupResult> = HashMap::new();
                    let mut ns_failed: Option<DnsResolveError> = None;
                    let mut serial: Option<u32> = None;

                    for &ty in &query_types_liveness {
                        match lookup(
                            resolver,
                            context,
                            clock,
                            target,
                            ty,
                            &mut budget,
                            Some(server),
                        )
                        .await
                        {
                            Ok(res) => {
                                source.insert(ty, res);
                            }
                            Err(ExecutionAbort::Resolve(err)) => {
                                ensure_budget(context, clock)?;
                                if !err.is_nameserver_refused() && !err.is_recoverable() {
                                    return Err(ExecutionAbort::Resolve(err));
                                }
                                ns_failed = Some(err);
                                break;
                            }
                            Err(other) => return Err(other),
                        }
                    }

                    if ns_failed.is_none() && config.check_nameservers_in_sync {
                        match lookup_soa_serial(
                            resolver,
                            context,
                            clock,
                            &zone,
                            server,
                            &mut budget,
                        )
                        .await
                        {
                            Ok(s) => serial = Some(s),
                            Err(ExecutionAbort::Resolve(err)) => {
                                ensure_budget(context, clock)?;
                                if !err.is_nameserver_refused() && !err.is_recoverable() {
                                    return Err(ExecutionAbort::Resolve(err));
                                }
                                ns_failed = Some(err);
                            }
                            Err(other) => return Err(other),
                        }
                    }

                    if let Some(err) = ns_failed {
                        server_failures.push((server.clone(), err));
                        continue;
                    }

                    if config.check_nameservers_in_sync {
                        let mut stable: BTreeMap<&'static str, Vec<DnsRecordMap>> = BTreeMap::new();
                        // Geo/anycast addresses can differ while the zone's stable records agree.
                        for &ty in &active_types {
                            if ty == "A" || ty == "AAAA" {
                                continue;
                            }
                            if let Some(ans) = source.get(ty) {
                                let norm = DnsSnapshot::normalize(&ans.records)
                                    .map_err(normalize_err_to_abort)?;
                                stable.insert(ty, norm);
                            }
                        }
                        let current_set = (serial.unwrap_or(0), stable);
                        if let Some(ref first) = first_sync {
                            if first != &current_set {
                                out_of_sync = true;
                            }
                        } else {
                            first_sync = Some(current_set);
                        }
                    }

                    server_answers.push((server.clone(), source));
                }

                if servers.is_empty() {
                    issues.push(DnsIssue::simple(
                        "dns.issue.nameservers_unreachable",
                        target,
                        None,
                    ));
                }
                if out_of_sync {
                    issues.push(DnsIssue::simple(
                        "dns.issue.nameservers_out_of_sync",
                        target,
                        None,
                    ));
                }
                for (server, err) in &server_failures {
                    let issue_type = if server_answers.is_empty() {
                        "dns.issue.nameservers_unreachable"
                    } else {
                        "dns.issue.nameserver_unreachable"
                    };
                    let reason = if err.is_nameserver_refused() {
                        "private_target"
                    } else if err.is_timeout() {
                        "timeout"
                    } else {
                        "servfail"
                    };
                    issues.push(DnsIssue::nameserver_failure(
                        issue_type, target, server, reason,
                    ));
                }

                let complete = !server_answers.is_empty();
                publish_baseline = publish_baseline && complete && server_failures.is_empty();

                let mut observed: HashMap<&'static str, DnsLookupResult> = HashMap::new();
                let mut recursive_err: Option<DnsResolveError> = None;
                for &ty in &query_types_recursive {
                    match lookup(resolver, context, clock, target, ty, &mut budget, None).await {
                        Ok(res) => {
                            observed.insert(ty, res);
                        }
                        Err(ExecutionAbort::Resolve(err)) => {
                            ensure_budget(context, clock)?;
                            if !err.is_recoverable() || server_answers.is_empty() {
                                return Err(ExecutionAbort::Resolve(err));
                            }
                            recursive_err = Some(err);
                            break;
                        }
                        Err(other) => return Err(other),
                    }
                }

                if let Some(err) = recursive_err {
                    // Use one complete authoritative observation rather than mixing partial replies.
                    if let Some((_, first_auth)) = server_answers.first() {
                        observed = first_auth.clone();
                    }
                    resolver_failure = Some(if err.is_timeout() {
                        "timeout"
                    } else {
                        "servfail"
                    });
                }

                if let Some(reason) = resolver_failure
                    && !server_answers.is_empty()
                {
                    diagnostics.push(DnsDiagnostic {
                        diagnostic_type: "dns.resolver_unavailable".to_owned(),
                        host: target.clone(),
                        reason: reason.to_owned(),
                    });
                }

                let mut answers: HashMap<&'static str, Vec<DnsRecordMap>> = HashMap::new();
                for &ty in &query_types_liveness {
                    let answer = if (ty == "A" || ty == "AAAA") && !server_answers.is_empty() {
                        let mut addr_records = Vec::new();
                        let mut addr_raw = Vec::new();
                        for (_, src) in &server_answers {
                            if let Some(res) = src.get(ty) {
                                addr_records.extend(res.records.iter().cloned());
                                addr_raw.extend(res.raw_lines.iter().cloned());
                            }
                        }
                        DnsLookupResult {
                            records: addr_records,
                            raw_lines: addr_raw,
                            nameserver: None,
                        }
                    } else {
                        observed.get(ty).cloned().unwrap_or(DnsLookupResult {
                            records: Vec::new(),
                            raw_lines: Vec::new(),
                            nameserver: None,
                        })
                    };

                    let normalized =
                        DnsSnapshot::normalize(&answer.records).map_err(normalize_err_to_abort)?;
                    answers.insert(ty, normalized.clone());

                    if active_types.contains(&ty) {
                        let key = format!("{target}|{ty}");
                        groups.insert(key.clone(), normalized.clone());

                        if records.len().saturating_add(answer.records.len()) > MAX_TOTAL_RECORDS {
                            return Err(ExecutionAbort::Overflow(format!(
                                "DNS observation exceeds {MAX_TOTAL_RECORDS} records."
                            )));
                        }
                        records.extend(answer.records);

                        for line in &answer.raw_lines {
                            raw_bytes = raw_bytes.saturating_add(line.len());
                            if raw_bytes > MAX_TOTAL_RAW_BYTES {
                                return Err(ExecutionAbort::Overflow(format!(
                                    "DNS raw response exceeds {MAX_TOTAL_RAW_BYTES} bytes."
                                )));
                            }
                        }
                        raw.entry(ty.to_owned())
                            .or_default()
                            .extend(answer.raw_lines);

                        if complete
                            && (!normalized.is_empty() || baseline_expected.contains(key.as_str()))
                        {
                            expected.push(key);
                            if normalized.is_empty() {
                                issues.push(DnsIssue::simple(
                                    "dns.issue.records_missing",
                                    target,
                                    Some(ty),
                                ));
                            }
                        }
                    }
                }

                let a_empty = answers.get("A").is_none_or(Vec::is_empty);
                let aaaa_empty = answers.get("AAAA").is_none_or(Vec::is_empty);
                let cname_empty = answers.get("CNAME").is_none_or(Vec::is_empty);
                if a_empty && aaaa_empty && cname_empty {
                    if servers.is_empty() && resolver_failure.is_some() {
                        // Failed discovery cannot prove an outage from empty recursive replies.
                        return Err(ExecutionAbort::Resolve(DnsResolveError::Network(
                            "DNS authoritative nameservers could not be determined.".to_owned(),
                        )));
                    }
                    issues.push(DnsIssue::simple(
                        "dns.issue.resolves_to_nothing",
                        target,
                        None,
                    ));
                }
            }
            Ok::<(), ExecutionAbort>(())
        }
        .await;

        if let Err(abort) = collection {
            return Ok(abort.into_outcome());
        }

        authoritative.sort();
        authoritative.dedup();
        expected.sort();

        let snapshot = DnsSnapshot {
            dns_records: records,
            raw_dns_records: raw,
            normalized_records: groups,
            issues,
            authoritative_nameservers: authoritative,
            diagnostics,
        };

        let changes = match (&state.baseline, publish_baseline) {
            (Some(base), true) => snapshot.changes(&base.snapshot.normalized_records, true),
            _ => BTreeMap::new(),
        };
        let changed = !changes.is_empty();

        if publish_baseline {
            let staged = StagedDnsObservation {
                snapshot: snapshot.clone(),
                expected,
                baseline_generation: state.generation,
                auto_accept_changes: config.accept_changes_automatically,
            };
            store.stage(context, staged, clock.now()).await?;
        }

        let missing_types: HashSet<&str> = snapshot
            .issues
            .iter()
            .filter(|i| i.issue_type == "dns.issue.records_missing")
            .filter_map(|i| i.record_type.as_deref())
            .collect();

        let headline_types: Vec<&str> = changes
            .keys()
            .map(String::as_str)
            .filter(|ty| !missing_types.contains(ty))
            .collect();
        let headline_added: usize = changes
            .iter()
            .filter(|(ty, _)| !missing_types.contains(ty.as_str()))
            .map(|(_, ch)| ch.added.len())
            .sum();
        let headline_removed: usize = changes
            .iter()
            .filter(|(ty, _)| !missing_types.contains(ty.as_str()))
            .map(|(_, ch)| ch.removed.len())
            .sum();

        let events = if changed && state.warning_episode_run_id.is_none() {
            vec![AddonEvent {
                event_type: "dns.records_changed".to_owned(),
                dedupe_key: format!("dns:{}:{}", context.check_id, context.run_id),
                payload_version: 1,
                payload: bounded_changes_payload(&changes),
                subject: None,
                presentation_params: Some(json!({
                    "types": headline_types.join(", "),
                    "added": headline_added,
                    "removed": headline_removed,
                })),
            }]
        } else {
            Vec::new()
        };

        let failed = snapshot.issues.iter().any(|issue| {
            issue.issue_type != "dns.issue.nameserver_unreachable"
                && issue.issue_type != "dns.issue.nameservers_unreachable"
        });
        let result = if failed {
            RunResult::Failed
        } else if changed || !snapshot.issues.is_empty() {
            RunResult::Warning
        } else {
            RunResult::Succeeded
        };
        let summary = if failed {
            "dns.failed"
        } else if !snapshot.issues.is_empty() {
            "dns.nameservers_unreachable"
        } else if changed {
            "dns.changed"
        } else {
            "dns.succeeded"
        };

        let metrics = DnsMetrics {
            record_count: snapshot.dns_records.len(),
            issue_count: snapshot.issues.len(),
            changed,
        };

        let mut outcome = CheckOutcome::new(
            result,
            summary,
            BTreeMap::new(),
            Some(serde_json::to_value(&metrics)?),
        );
        outcome.evidence = Some(snapshot.bounded().to_evidence_value());
        outcome.events = events;
        Ok(outcome)
    }
}

/// Top-level production entrypoint for the `dns` check.
pub async fn execute_dns(
    pool: PgPool,
    target_resolver: Arc<dyn TargetResolver>,
    policy: Arc<TargetAddressPolicy>,
    context: &CheckContext,
    clock: &dyn Clock,
) -> Result<(RunOutcome, Box<dyn PersistenceFinalizer>), DnsError> {
    let resolver = HickoryDnsResolver::from_env(target_resolver, policy);
    let store = PgDnsStore::new(pool);
    let outcome = DnsCheck::new()
        .execute_with(
            &resolver,
            &store,
            PublicSuffixList::bundled(),
            context,
            clock,
        )
        .await?;
    Ok((
        RunOutcome::Completed(Box::new(outcome)),
        Box::new(DnsPersistenceFinalizer),
    ))
}

fn unique_types(active: &[&'static str], extra: &[&'static str]) -> Vec<&'static str> {
    let mut out = Vec::with_capacity(active.len() + extra.len());
    for &ty in active.iter().chain(extra.iter()) {
        if !out.contains(&ty) {
            out.push(ty);
        }
    }
    out
}

fn ensure_budget(context: &CheckContext, clock: &dyn Clock) -> Result<(), ExecutionAbort> {
    if clock.now() + Duration::seconds(DEADLINE_MARGIN_SECONDS) > context.deadline {
        return Err(ExecutionAbort::Resolve(DnsResolveError::Timeout(
            "DNS check deadline exhausted.".to_owned(),
        )));
    }
    Ok(())
}

fn normalize_err_to_abort(err: DnsNormalizeError) -> ExecutionAbort {
    match err {
        DnsNormalizeError::TooManyRecords(msg) => ExecutionAbort::UnexpectedValue(msg),
        DnsNormalizeError::Validation(msg) => ExecutionAbort::Validation(msg),
    }
}

async fn discover_authorities<R: DnsResolver + ?Sized>(
    resolver: &R,
    context: &CheckContext,
    clock: &dyn Clock,
    target: &str,
    budget: &mut RunBudget,
) -> Result<(String, Vec<String>, Option<&'static str>), ExecutionAbort> {
    // Cross-zone CNAME replies can contain NS records belonging to the target zone.
    let mut zone = target.to_owned();
    let mut failure: Option<&'static str> = None;
    let ns_records: Vec<DnsRecordMap>;

    loop {
        match lookup(resolver, context, clock, &zone, "NS", budget, None).await {
            Ok(answer) => {
                let normalized =
                    DnsSnapshot::normalize(&answer.records).map_err(normalize_err_to_abort)?;
                let zone_lower = zone.to_ascii_lowercase();
                let matching: Vec<DnsRecordMap> = normalized
                    .into_iter()
                    .filter(|rec| {
                        rec.get("host").and_then(Value::as_str) == Some(zone_lower.as_str())
                    })
                    .collect();
                if !matching.is_empty() || !zone.contains('.') {
                    ns_records = matching;
                    break;
                }
                if let Some((_, parent)) = zone.split_once('.') {
                    zone = parent.to_owned();
                } else {
                    ns_records = matching;
                    break;
                }
            }
            Err(ExecutionAbort::Resolve(err)) => {
                ensure_budget(context, clock)?;
                if !err.is_recoverable() || !zone.contains('.') {
                    return Err(ExecutionAbort::Resolve(err));
                }
                // A recursive query for a proxied hostname may fail while its enclosing zone works.
                failure = Some(if err.is_timeout() {
                    "timeout"
                } else {
                    "servfail"
                });
                if let Some((_, parent)) = zone.split_once('.') {
                    zone = parent.to_owned();
                } else {
                    return Err(ExecutionAbort::Resolve(err));
                }
            }
            Err(other) => return Err(other),
        }
    }

    let mut servers: Vec<String> = ns_records
        .iter()
        .filter_map(|rec| {
            rec.get("target")
                .and_then(Value::as_str)
                .map(ToOwned::to_owned)
        })
        .collect();
    servers.sort();
    servers.dedup();
    if servers.len() > MAX_NAMESERVERS_PER_TARGET {
        return Err(ExecutionAbort::Overflow(format!(
            "DNS authoritative nameservers exceed {MAX_NAMESERVERS_PER_TARGET}."
        )));
    }

    Ok((zone, servers, failure))
}

async fn lookup_soa_serial<R: DnsResolver + ?Sized>(
    resolver: &R,
    context: &CheckContext,
    clock: &dyn Clock,
    zone: &str,
    server: &str,
    budget: &mut RunBudget,
) -> Result<u32, ExecutionAbort> {
    let result = lookup(resolver, context, clock, zone, "SOA", budget, Some(server)).await?;
    validate_soa_serial(&result.records, zone).map_err(normalize_err_to_abort)
}

async fn lookup<R: DnsResolver + ?Sized>(
    resolver: &R,
    context: &CheckContext,
    clock: &dyn Clock,
    host: &str,
    record_type: &str,
    budget: &mut RunBudget,
    server: Option<&str>,
) -> Result<DnsLookupResult, ExecutionAbort> {
    ensure_budget(context, clock)?;
    budget.queries += 1;
    if budget.queries > MAX_QUERIES_PER_RUN {
        return Err(ExecutionAbort::Overflow(format!(
            "DNS queries exceeded {MAX_QUERIES_PER_RUN} per run."
        )));
    }

    let result = resolver
        .resolve(host, record_type, server)
        .await
        .map_err(ExecutionAbort::Resolve)?;

    if result.nameserver.as_deref() != server {
        return Err(ExecutionAbort::UnexpectedValue(
            "DNS response nameserver differs from request.".to_owned(),
        ));
    }

    // Charge every reply before retaining it in serverAnswers or normalizing it.
    budget.records = budget.records.saturating_add(result.records.len());
    if budget.records > MAX_LOOKUP_RECORDS {
        return Err(ExecutionAbort::Overflow(format!(
            "DNS lookup records exceeded {MAX_LOOKUP_RECORDS} per run."
        )));
    }
    for line in &result.raw_lines {
        budget.raw_bytes = budget.raw_bytes.saturating_add(line.len());
        if budget.raw_bytes > MAX_LOOKUP_RAW_BYTES {
            return Err(ExecutionAbort::Overflow(format!(
                "DNS lookup raw output exceeded {MAX_LOOKUP_RAW_BYTES} bytes per run."
            )));
        }
    }

    // Validate before a later transport failure discards this answer or address union replaces it.
    if record_type != "SOA" {
        DnsSnapshot::normalize(&result.records).map_err(normalize_err_to_abort)?;
    }

    Ok(result)
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::net::{Ipv4Addr, Ipv6Addr};
    use std::sync::Mutex;

    use chrono::{DateTime, TimeZone, Utc};
    use heptapod_core::{CheckKey, FrozenClock, PolicyRefusals};
    use heptapod_db::BoxFuture;
    use heptapod_http::{ResolveFuture, TargetResolution};
    use hickory_proto::op::{Message, OpCode, ResponseCode};
    use hickory_proto::rr::rdata::{A, AAAA, CAA, CNAME, MX, NS, SOA, TXT};
    use hickory_proto::rr::{Name, RData, Record, RecordType};
    use serde_json::Map;
    use tokio::net::UdpSocket;
    use uuid::Uuid;

    type ReplyKey = (String, String, Option<String>);

    #[derive(Default)]
    struct MockDnsResolver {
        replies: Mutex<HashMap<ReplyKey, Result<DnsLookupResult, DnsResolveError>>>,
    }

    impl MockDnsResolver {
        fn set(
            &self,
            host: &str,
            ty: &str,
            ns: Option<&str>,
            reply: Result<DnsLookupResult, DnsResolveError>,
        ) {
            self.replies.lock().unwrap().insert(
                (
                    host.to_ascii_lowercase(),
                    ty.to_owned(),
                    ns.map(ToOwned::to_owned),
                ),
                reply,
            );
        }

        fn set_zone_records(&self, host: &str, records: &[DnsRecordMap], ns: Option<&str>) {
            let server = ns.unwrap_or("ns.fixture.example");
            let mut zone = host.strip_prefix("www.").unwrap_or(host);
            for &ty in DNS_TYPES {
                let matching: Vec<DnsRecordMap> = records
                    .iter()
                    .filter(|r| r.get("type").and_then(Value::as_str) == Some(ty))
                    .cloned()
                    .collect();
                let raw = vec![format!("{host} {ty} fixture")];
                self.set(
                    host,
                    ty,
                    ns,
                    Ok(DnsLookupResult {
                        records: matching.clone(),
                        raw_lines: raw.clone(),
                        nameserver: ns.map(ToOwned::to_owned),
                    }),
                );
                if ns.is_none() {
                    self.set(
                        host,
                        ty,
                        Some(server),
                        Ok(DnsLookupResult {
                            records: matching,
                            raw_lines: raw,
                            nameserver: Some(server.to_owned()),
                        }),
                    );
                }
            }
            if ns.is_none() {
                let mut z = host;
                while let Some((_, parent)) = z.split_once('.') {
                    z = parent;
                    self.set(
                        z,
                        "NS",
                        None,
                        Ok(DnsLookupResult {
                            records: Vec::new(),
                            raw_lines: Vec::new(),
                            nameserver: None,
                        }),
                    );
                }
                zone = z;
                self.set(
                    zone,
                    "NS",
                    None,
                    Ok(DnsLookupResult {
                        records: vec![rec_ns(zone, server)],
                        raw_lines: Vec::new(),
                        nameserver: None,
                    }),
                );
            }
            self.set(
                zone,
                "SOA",
                Some(server),
                Ok(DnsLookupResult {
                    records: vec![rec_soa(zone, 1)],
                    raw_lines: Vec::new(),
                    nameserver: Some(server.to_owned()),
                }),
            );
        }
    }

    impl DnsResolver for MockDnsResolver {
        fn resolve<'a>(
            &'a self,
            hostname: &'a str,
            record_type: &'a str,
            nameserver: Option<&'a str>,
        ) -> BoxFuture<'a, Result<DnsLookupResult, DnsResolveError>> {
            let key = (
                hostname.to_ascii_lowercase(),
                record_type.to_owned(),
                nameserver.map(ToOwned::to_owned),
            );
            let res = self
                .replies
                .lock()
                .unwrap()
                .get(&key)
                .cloned()
                .unwrap_or_else(|| {
                    Ok(DnsLookupResult {
                        records: Vec::new(),
                        raw_lines: Vec::new(),
                        nameserver: nameserver.map(ToOwned::to_owned),
                    })
                });
            Box::pin(async move { res })
        }
    }

    #[derive(Default)]
    struct MockDnsStore {
        state: Mutex<DnsBaselineState>,
        staged: Mutex<Vec<StagedDnsObservation>>,
    }

    impl MockDnsStore {
        fn new() -> Self {
            Self {
                state: Mutex::new(DnsBaselineState {
                    generation: 0,
                    warning_episode_run_id: None,
                    baseline: None,
                }),
                staged: Mutex::new(Vec::new()),
            }
        }

        fn accept_latest(&self, run_id: i64, auto_accept: bool) {
            let staged = self.staged.lock().unwrap().last().cloned();
            let Some(obs) = staged else {
                return;
            };
            let mut st = self.state.lock().unwrap();
            if st.baseline.is_none() || auto_accept {
                st.baseline = Some(DnsBaseline {
                    run_id,
                    snapshot: obs.snapshot,
                    expected: obs.expected,
                });
                st.warning_episode_run_id = None;
            } else if let Some(ref base) = st.baseline {
                let changes = obs
                    .snapshot
                    .changes(&base.snapshot.normalized_records, true);
                if !changes.is_empty() {
                    if st.warning_episode_run_id.is_none() {
                        st.warning_episode_run_id = Some(run_id);
                    }
                } else if obs.snapshot.issues.is_empty() {
                    st.warning_episode_run_id = None;
                }
            }
        }
    }

    impl DnsStore for MockDnsStore {
        fn baseline_state(
            &self,
            _check_id: i64,
        ) -> BoxFuture<'_, Result<DnsBaselineState, DbError>> {
            let st = self.state.lock().unwrap().clone();
            Box::pin(async move { Ok(st) })
        }

        fn stage<'a>(
            &'a self,
            _context: &'a CheckContext,
            observation: StagedDnsObservation,
            _created_at: DateTime<Utc>,
        ) -> BoxFuture<'a, Result<(), DbError>> {
            self.staged.lock().unwrap().push(observation);
            Box::pin(async { Ok(()) })
        }
    }

    fn make_context(
        url: &str,
        config: Value,
        run_id: i64,
        now: DateTime<Utc>,
        deadline_secs: i64,
    ) -> CheckContext {
        CheckContext {
            site_id: 1,
            check_id: 10,
            check_type: CheckKey::Dns,
            run_id,
            claim_token: Uuid::new_v4(),
            url: url.to_owned(),
            started_at: now,
            deadline: now + Duration::seconds(deadline_secs),
            next_run_at: now + Duration::seconds(3600),
            interval_seconds: 3600,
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

    fn rec_a(host: &str, ip: &str, ttl: u32) -> DnsRecordMap {
        let mut m = Map::new();
        m.insert("host".into(), json!(host));
        m.insert("ttl".into(), json!(ttl));
        m.insert("class".into(), json!("IN"));
        m.insert("type".into(), json!("A"));
        m.insert("ip".into(), json!(ip));
        m
    }

    fn rec_aaaa(host: &str, ipv6: &str, ttl: u32) -> DnsRecordMap {
        let mut m = Map::new();
        m.insert("host".into(), json!(host));
        m.insert("ttl".into(), json!(ttl));
        m.insert("class".into(), json!("IN"));
        m.insert("type".into(), json!("AAAA"));
        m.insert("ipv6".into(), json!(ipv6));
        m
    }

    fn rec_ns(host: &str, target: &str) -> DnsRecordMap {
        let mut m = Map::new();
        m.insert("host".into(), json!(host));
        m.insert("ttl".into(), json!(300));
        m.insert("class".into(), json!("IN"));
        m.insert("type".into(), json!("NS"));
        m.insert("target".into(), json!(target));
        m
    }

    fn rec_txt(host: &str, txt: &str) -> DnsRecordMap {
        let mut m = Map::new();
        m.insert("host".into(), json!(host));
        m.insert("ttl".into(), json!(300));
        m.insert("class".into(), json!("IN"));
        m.insert("type".into(), json!("TXT"));
        m.insert("txt".into(), json!(txt));
        m
    }

    fn rec_mx(host: &str, pri: u16, target: &str) -> DnsRecordMap {
        let mut m = Map::new();
        m.insert("host".into(), json!(host));
        m.insert("ttl".into(), json!(300));
        m.insert("class".into(), json!("IN"));
        m.insert("type".into(), json!("MX"));
        m.insert("pri".into(), json!(pri));
        m.insert("target".into(), json!(target));
        m
    }

    fn rec_soa(host: &str, serial: u32) -> DnsRecordMap {
        let mut m = Map::new();
        m.insert("host".into(), json!(host));
        m.insert("ttl".into(), json!(300));
        m.insert("class".into(), json!("IN"));
        m.insert("type".into(), json!("SOA"));
        m.insert("serial".into(), json!(serial));
        m
    }

    #[test]
    fn config_validation_matches_php_schema() {
        assert!(DnsConfig::from_value(&json!({})).is_ok());
        assert!(
            DnsConfig::from_value(&json!({"ignored_record_types": ["soa", "srv", "ptr"]})).is_ok()
        );
        // A type only a newer release offers is skipped, as Schema::knownValues filters it in PHP.
        assert_eq!(
            DnsConfig::from_value(&json!({"ignored_record_types": ["HTTPS", "MX"]}))
                .unwrap()
                .ignored_record_types,
            vec!["MX".to_owned()]
        );
        assert!(DnsConfig::from_value(&json!({"ignored_record_types": ["SOA", "soa"]})).is_err());
        assert!(DnsConfig::from_value(&json!({"extra_cnames": ["https://example.com"]})).is_err());
        assert!(DnsConfig::from_value(&json!({"monitor_main_domain": "true"})).is_err());
        assert!(DnsConfig::from_value(&json!({"check_nameservers_in_sync": 1})).is_err());
        // A key only a newer release stores is ignored, as Schema::knownValues drops it in PHP.
        assert_eq!(
            DnsConfig::from_value(&json!({"newer_release_key": true, "monitor_main_domain": true})),
            DnsConfig::from_value(&json!({"monitor_main_domain": true}))
        );
    }

    #[tokio::test]
    async fn ignores_ttl_order_and_ipv6_spelling_and_emits_once_per_warning_episode() {
        let now = Utc.with_ymd_and_hms(2026, 10, 4, 0, 30, 0).unwrap();
        let clock = FrozenClock::new(now);
        let resolver = MockDnsResolver::default();
        let store = MockDnsStore::new();
        let psl = PublicSuffixList::bundled();

        // Run 1: establish baseline
        resolver.set_zone_records(
            "example.com",
            &[
                rec_a("example.com", "192.0.2.1", 300),
                rec_a("example.com", "192.0.2.2", 300),
                rec_aaaa("example.com", "2001:db8::1", 300),
            ],
            None,
        );
        let ctx1 = make_context("https://example.com", json!({}), 1, now, 120);
        let out1 = DnsCheck::new()
            .execute_with(&resolver, &store, psl, &ctx1, &clock)
            .await
            .unwrap();
        assert_eq!(out1.result, RunResult::Succeeded);
        assert_eq!(out1.summary, "dns.succeeded");
        assert!(out1.events.is_empty());
        store.accept_latest(1, false);

        // Run 2: reversed order, different TTL, uppercase host with trailing dot, expanded IPv6
        resolver.set_zone_records(
            "example.com",
            &[
                rec_a("EXAMPLE.COM.", "192.0.2.2", 1),
                rec_a("example.com", "192.0.2.1", 999),
                rec_aaaa("example.com", "2001:0DB8:0000:0000:0000:0000:0000:0001", 10),
            ],
            None,
        );
        let ctx2 = make_context("https://example.com", json!({}), 2, now, 120);
        let out2 = DnsCheck::new()
            .execute_with(&resolver, &store, psl, &ctx2, &clock)
            .await
            .unwrap();
        assert_eq!(out2.result, RunResult::Succeeded);
        assert!(out2.events.is_empty());
        store.accept_latest(2, false);

        // Run 3: real change -> warning + 1 event
        resolver.set_zone_records(
            "example.com",
            &[
                rec_a("example.com", "192.0.2.2", 300),
                rec_a("example.com", "192.0.2.3", 300),
                rec_aaaa("example.com", "2001:db8::1", 300),
            ],
            None,
        );
        let ctx3 = make_context("https://example.com", json!({}), 3, now, 120);
        let out3 = DnsCheck::new()
            .execute_with(&resolver, &store, psl, &ctx3, &clock)
            .await
            .unwrap();
        assert_eq!(out3.result, RunResult::Warning);
        assert_eq!(out3.summary, "dns.changed");
        assert_eq!(out3.events.len(), 1);
        assert_eq!(out3.events[0].event_type, "dns.records_changed");
        assert_eq!(out3.events[0].dedupe_key, "dns:10:3");
        assert_eq!(
            out3.events[0].presentation_params,
            Some(json!({"types": "A", "added": 1, "removed": 1}))
        );
        store.accept_latest(3, false);

        // Run 4: still warning in same episode -> no second event
        resolver.set_zone_records(
            "example.com",
            &[
                rec_a("example.com", "192.0.2.3", 300),
                rec_a("example.com", "192.0.2.4", 300),
                rec_aaaa("example.com", "2001:db8::1", 300),
            ],
            None,
        );
        let ctx4 = make_context("https://example.com", json!({}), 4, now, 120);
        let out4 = DnsCheck::new()
            .execute_with(&resolver, &store, psl, &ctx4, &clock)
            .await
            .unwrap();
        assert_eq!(out4.result, RunResult::Warning);
        assert!(out4.events.is_empty());
        store.accept_latest(4, false);

        // Run 5: back to baseline -> succeeds and clears episode
        resolver.set_zone_records(
            "example.com",
            &[
                rec_a("example.com", "192.0.2.1", 300),
                rec_a("example.com", "192.0.2.2", 300),
                rec_aaaa("example.com", "2001:db8::1", 300),
            ],
            None,
        );
        let ctx5 = make_context("https://example.com", json!({}), 5, now, 120);
        let out5 = DnsCheck::new()
            .execute_with(&resolver, &store, psl, &ctx5, &clock)
            .await
            .unwrap();
        assert_eq!(out5.result, RunResult::Succeeded);
        store.accept_latest(5, false);

        // Run 6: changes again -> new episode emits event again
        resolver.set_zone_records(
            "example.com",
            &[
                rec_a("example.com", "192.0.2.2", 300),
                rec_a("example.com", "192.0.2.3", 300),
                rec_aaaa("example.com", "2001:db8::1", 300),
            ],
            None,
        );
        let ctx6 = make_context("https://example.com", json!({}), 6, now, 120);
        let out6 = DnsCheck::new()
            .execute_with(&resolver, &store, psl, &ctx6, &clock)
            .await
            .unwrap();
        assert_eq!(out6.result, RunResult::Warning);
        assert_eq!(out6.events.len(), 1);
    }

    #[tokio::test]
    async fn cloudflare_proxy_rotation_is_suppressed_for_alerts_but_kept_for_history() {
        let now = Utc.with_ymd_and_hms(2026, 10, 4, 0, 30, 0).unwrap();
        let clock = FrozenClock::new(now);
        let resolver = MockDnsResolver::default();
        let store = MockDnsStore::new();
        let psl = PublicSuffixList::bundled();

        resolver.set_zone_records(
            "example.com",
            &[
                rec_a("example.com", "104.21.10.1", 300),
                rec_aaaa("example.com", "2606:4700:3031::ac43:1", 300),
            ],
            None,
        );
        let ctx1 = make_context("https://example.com", json!({}), 1, now, 120);
        let out1 = DnsCheck::new()
            .execute_with(&resolver, &store, psl, &ctx1, &clock)
            .await
            .unwrap();
        assert_eq!(out1.result, RunResult::Succeeded);
        store.accept_latest(1, false);

        // Rotate to another Cloudflare IPv4 + IPv6
        resolver.set_zone_records(
            "example.com",
            &[
                rec_a("example.com", "172.67.20.5", 300),
                rec_aaaa("example.com", "2606:4700:3032::6815:2", 300),
            ],
            None,
        );
        let ctx2 = make_context("https://example.com", json!({}), 2, now, 120);
        let out2 = DnsCheck::new()
            .execute_with(&resolver, &store, psl, &ctx2, &clock)
            .await
            .unwrap();
        assert_eq!(out2.result, RunResult::Succeeded);
        assert!(out2.events.is_empty());

        // Verify history diff (ignore_proxy_rotation = false) still sees the rotation
        let prev = store
            .state
            .lock()
            .unwrap()
            .baseline
            .as_ref()
            .unwrap()
            .snapshot
            .clone();
        let staged = store
            .staged
            .lock()
            .unwrap()
            .last()
            .unwrap()
            .snapshot
            .clone();
        let history_diff = staged.changes(&prev.normalized_records, false);
        assert!(history_diff.contains_key("A"));
        assert!(history_diff.contains_key("AAAA"));
        assert_eq!(
            format_diff_summary(&history_diff),
            "A: +1 \u{2212}1, AAAA: +1 \u{2212}1"
        );
    }

    #[tokio::test]
    async fn monitors_main_domain_extra_cnames_liveness_and_sync() {
        let now = Utc.with_ymd_and_hms(2026, 10, 4, 0, 30, 0).unwrap();
        let clock = FrozenClock::new(now);
        let resolver = MockDnsResolver::default();
        let store = MockDnsStore::new();
        let psl = PublicSuffixList::bundled();

        for host in ["www.example.co.uk", "example.co.uk", "other.example.co.uk"] {
            resolver.set_zone_records(host, &[rec_a(host, "192.0.2.1", 300)], None);
        }
        let ctx = make_context(
            "https://www.example.co.uk",
            json!({
                "monitor_main_domain": true,
                "extra_cnames": ["other.example.co.uk"]
            }),
            1,
            now,
            120,
        );
        let out = DnsCheck::new()
            .execute_with(&resolver, &store, psl, &ctx, &clock)
            .await
            .unwrap();
        assert_eq!(out.result, RunResult::Succeeded);
        assert_eq!(out.metrics.as_ref().unwrap()["record_count"], json!(3));

        // Liveness still fails when A, AAAA, CNAME are all ignored and host resolves to nothing
        let resolver2 = MockDnsResolver::default();
        resolver2.set_zone_records("dead.example.com", &[], None);
        let ctx2 = make_context(
            "https://dead.example.com",
            json!({"ignored_record_types": ["A", "AAAA", "CNAME"]}),
            2,
            now,
            120,
        );
        let out2 = DnsCheck::new()
            .execute_with(&resolver2, &MockDnsStore::new(), psl, &ctx2, &clock)
            .await
            .unwrap();
        assert_eq!(out2.result, RunResult::Failed);
        assert_eq!(out2.summary, "dns.failed");
    }

    #[tokio::test]
    async fn detects_nameservers_out_of_sync_and_fences_degraded_baseline() {
        let now = Utc.with_ymd_and_hms(2026, 10, 4, 0, 30, 0).unwrap();
        let clock = FrozenClock::new(now);
        let resolver = MockDnsResolver::default();
        let store = MockDnsStore::new();
        let psl = PublicSuffixList::bundled();

        resolver.set_zone_records(
            "www.example.com",
            &[rec_a("www.example.com", "192.0.2.1", 300)],
            None,
        );
        resolver.set(
            "example.com",
            "NS",
            None,
            Ok(DnsLookupResult {
                records: vec![
                    rec_ns("example.com", "ns1.example.com"),
                    rec_ns("example.com", "ns2.example.com"),
                ],
                raw_lines: Vec::new(),
                nameserver: None,
            }),
        );
        // Different A records (geo/anycast) but identical SOA + stable records -> in sync!
        resolver.set_zone_records(
            "www.example.com",
            &[rec_a("www.example.com", "192.0.2.1", 300)],
            Some("ns1.example.com"),
        );
        resolver.set_zone_records(
            "www.example.com",
            &[rec_a("www.example.com", "192.0.2.2", 300)],
            Some("ns2.example.com"),
        );

        let ctx1 = make_context(
            "https://www.example.com",
            json!({"check_nameservers_in_sync": true}),
            1,
            now,
            120,
        );
        let out1 = DnsCheck::new()
            .execute_with(&resolver, &store, psl, &ctx1, &clock)
            .await
            .unwrap();
        assert_eq!(out1.result, RunResult::Succeeded);
        store.accept_latest(1, false);

        // Now ns2 has extra MX record -> out of sync (Failed)
        resolver.set_zone_records(
            "www.example.com",
            &[
                rec_a("www.example.com", "192.0.2.2", 300),
                rec_mx("www.example.com", 10, "mail.example.com"),
            ],
            Some("ns2.example.com"),
        );
        let ctx2 = make_context(
            "https://www.example.com",
            json!({"check_nameservers_in_sync": true}),
            2,
            now,
            120,
        );
        let out2 = DnsCheck::new()
            .execute_with(&resolver, &store, psl, &ctx2, &clock)
            .await
            .unwrap();
        assert_eq!(out2.result, RunResult::Failed);

        // Now ns2 times out -> nameserver_unreachable Warning AND baseline is NOT staged!
        let staged_before = store.staged.lock().unwrap().len();
        resolver.set(
            "www.example.com",
            "AAAA",
            Some("ns2.example.com"),
            Err(DnsResolveError::Timeout(
                "DNS resolver did not respond.".to_owned(),
            )),
        );
        let ctx3 = make_context(
            "https://www.example.com",
            json!({"check_nameservers_in_sync": true}),
            3,
            now,
            120,
        );
        let out3 = DnsCheck::new()
            .execute_with(&resolver, &store, psl, &ctx3, &clock)
            .await
            .unwrap();
        assert_eq!(out3.result, RunResult::Warning);
        assert_eq!(out3.summary, "dns.nameservers_unreachable");
        assert_eq!(store.staged.lock().unwrap().len(), staged_before);
    }

    #[tokio::test]
    async fn enforces_deadline_and_truncates_txt_and_bounds_event_changes() {
        let now = Utc.with_ymd_and_hms(2026, 10, 4, 0, 30, 0).unwrap();
        let clock = FrozenClock::new(now);
        let resolver = MockDnsResolver::default();
        let store = MockDnsStore::new();
        let psl = PublicSuffixList::bundled();

        // Deadline only 4s away (< 5s safety margin)
        let ctx_tight = make_context("https://example.com", json!({}), 1, now, 4);
        let out_tight = DnsCheck::new()
            .execute_with(&resolver, &store, psl, &ctx_tight, &clock)
            .await
            .unwrap();
        assert_eq!(out_tight.result, RunResult::Errored);
        assert_eq!(out_tight.summary, "causes.engine.dns_deadline_exhausted");
        assert!(store.staged.lock().unwrap().is_empty());

        // TXT truncation > 255 chars in event payload
        resolver.set_zone_records(
            "example.com",
            &[
                rec_a("example.com", "192.0.2.1", 300),
                rec_txt("example.com", "v=spf1"),
            ],
            None,
        );
        let ctx1 = make_context("https://example.com", json!({}), 1, now, 120);
        DnsCheck::new()
            .execute_with(&resolver, &store, psl, &ctx1, &clock)
            .await
            .unwrap();
        store.accept_latest(1, false);

        let long_txt = "x".repeat(300);
        resolver.set_zone_records(
            "example.com",
            &[
                rec_a("example.com", "192.0.2.1", 300),
                rec_txt("example.com", &long_txt),
            ],
            None,
        );
        let ctx2 = make_context("https://example.com", json!({}), 2, now, 120);
        let out2 = DnsCheck::new()
            .execute_with(&resolver, &store, psl, &ctx2, &clock)
            .await
            .unwrap();
        let added_txt = out2.events[0].payload["changes"]["TXT"]["added"][0]["txt"]
            .as_str()
            .unwrap();
        assert_eq!(added_txt.chars().count(), 255);
        assert!(added_txt.ends_with("..."));
    }

    struct StaticTargetResolver(HashMap<String, Vec<std::net::IpAddr>>);
    impl TargetResolver for StaticTargetResolver {
        fn resolve<'a>(
            &'a self,
            host: &'a str,
            _deadline: Option<std::time::Instant>,
        ) -> ResolveFuture<'a> {
            let addrs = self.0.get(host).cloned();
            Box::pin(async move {
                match addrs {
                    Some(addresses) => Ok(TargetResolution {
                        addresses,
                        dns_seconds: 0.0,
                    }),
                    None => Err(heptapod_http::ResolveError::DnsFailed(
                        "not found".to_owned(),
                    )),
                }
            })
        }
    }

    #[tokio::test]
    async fn hickory_udp_resolver_parses_all_record_types_and_enforces_tc_aa_and_rcodes() {
        let server = UdpSocket::bind("127.0.0.1:0").await.unwrap();
        let server_addr = server.local_addr().unwrap();

        let task = tokio::spawn(async move {
            let mut buf = [0u8; 4096];
            for _ in 0..10 {
                let Ok((len, peer)) = server.recv_from(&mut buf).await else {
                    break;
                };
                let req = Message::from_vec(&buf[..len]).unwrap();
                let query = req.queries[0].clone();
                let qname = query.name().to_ascii();

                let mut resp = Message::response(req.id, OpCode::Query);
                resp.metadata.recursion_desired = true;
                resp.metadata.recursion_available = true;
                resp.add_query(query.clone());

                if qname == "truncated.example." {
                    resp.metadata.truncation = true;
                    resp.metadata.response_code = ResponseCode::ServFail;
                } else if qname == "servfail.example." {
                    resp.metadata.response_code = ResponseCode::ServFail;
                } else if qname == "nxdomain.example." {
                    resp.metadata.response_code = ResponseCode::NXDomain;
                } else {
                    resp.metadata.authoritative = true;
                    let name = Name::from_ascii(&qname).unwrap();
                    match query.query_type() {
                        RecordType::A => {
                            resp.add_answer(Record::from_rdata(
                                name,
                                300,
                                RData::A(A(Ipv4Addr::new(192, 0, 2, 10))),
                            ));
                        }
                        RecordType::AAAA => {
                            resp.add_answer(Record::from_rdata(
                                name,
                                300,
                                RData::AAAA(AAAA("2001:db8::1".parse::<Ipv6Addr>().unwrap())),
                            ));
                        }
                        RecordType::CNAME => {
                            resp.add_answer(Record::from_rdata(
                                name,
                                300,
                                RData::CNAME(CNAME(Name::from_ascii("target.example.").unwrap())),
                            ));
                        }
                        RecordType::MX => {
                            resp.add_answer(Record::from_rdata(
                                name,
                                300,
                                RData::MX(MX::new(10, Name::from_ascii("mail.example.").unwrap())),
                            ));
                        }
                        RecordType::TXT => {
                            resp.add_answer(Record::from_rdata(
                                name,
                                300,
                                RData::TXT(
                                    TXT::try_new(std::iter::once(b"v=spf1 -all".as_slice()))
                                        .unwrap(),
                                ),
                            ));
                        }
                        RecordType::NS => {
                            resp.add_answer(Record::from_rdata(
                                name,
                                300,
                                RData::NS(NS(Name::from_ascii("ns1.example.").unwrap())),
                            ));
                        }
                        RecordType::CAA => {
                            let mut caa = CAA::new_issue(
                                false,
                                Some(Name::from_ascii("letsencrypt.org").unwrap()),
                                Vec::new(),
                            );
                            if qname == "upper.example." {
                                caa.tag = "Issue".to_owned();
                            }
                            resp.add_answer(Record::from_rdata(name, 300, RData::CAA(caa)));
                        }
                        RecordType::SOA => {
                            resp.add_answer(Record::from_rdata(
                                name,
                                1800,
                                RData::SOA(SOA::new(
                                    Name::from_ascii("ns1.example.").unwrap(),
                                    Name::from_ascii("admin.example.").unwrap(),
                                    2026100201,
                                    3600,
                                    600,
                                    86400,
                                    300,
                                )),
                            ));
                        }
                        _ => {}
                    }
                }
                let wire = resp.to_vec().unwrap();
                let _ = server.send_to(&wire, peer).await;
            }
        });

        let policy = Arc::new(TargetAddressPolicy::from_embedded().unwrap());
        let mut map = HashMap::new();
        map.insert(
            "private.ns.example".to_owned(),
            vec![std::net::IpAddr::V4(Ipv4Addr::new(127, 0, 0, 1))],
        );
        let resolver = HickoryDnsResolver::new(
            Arc::new(StaticTargetResolver(map)),
            policy,
            Some(server_addr.to_string()),
        );

        // Private discovered NS is refused by TargetAddressPolicy
        let refused = resolver
            .resolve("example.com", "A", Some("private.ns.example"))
            .await
            .unwrap_err();
        assert!(refused.is_nameserver_refused());

        // Truncated SERVFAIL rejects as truncated (TC checked before rcode)
        let trunc = resolver
            .resolve("truncated.example", "A", None)
            .await
            .unwrap_err();
        assert_eq!(trunc.to_string(), "DNS response was truncated.");

        // SERVFAIL returns DnsResolveError::Status("SERVFAIL")
        let sf = resolver
            .resolve("servfail.example", "A", None)
            .await
            .unwrap_err();
        assert!(matches!(sf, DnsResolveError::Status(ref s) if s == "SERVFAIL"));

        // NXDOMAIN succeeds with empty records
        let nx = resolver
            .resolve("nxdomain.example", "A", None)
            .await
            .unwrap();
        assert!(nx.records.is_empty());

        // All 7 types + SOA decode into exact Spatie-compatible JSON fields
        let a = resolver.resolve("ok.example", "A", None).await.unwrap();
        assert_eq!(a.records[0]["ip"], json!("192.0.2.10"));
        let aaaa = resolver.resolve("ok.example", "AAAA", None).await.unwrap();
        assert_eq!(aaaa.records[0]["ipv6"], json!("2001:db8::1"));
        let mx = resolver.resolve("ok.example", "MX", None).await.unwrap();
        assert_eq!(mx.records[0]["pri"], json!(10));
        assert_eq!(mx.records[0]["target"], json!("mail.example"));
        let txt = resolver.resolve("ok.example", "TXT", None).await.unwrap();
        assert_eq!(txt.records[0]["txt"], json!("v=spf1 -all"));
        let caa = resolver.resolve("ok.example", "CAA", None).await.unwrap();
        assert_eq!(caa.records[0]["flags"], json!(0));
        assert_eq!(caa.records[0]["tag"], json!("issue"));
        // A known tag in another wire case is stored lowercase, as hickory 0.25 did.
        let upper = resolver
            .resolve("upper.example", "CAA", None)
            .await
            .unwrap();
        assert_eq!(upper.records[0]["tag"], json!("issue"));
        assert_eq!(caa.records[0]["value"], json!("letsencrypt.org"));
        let soa = resolver.resolve("ok.example", "SOA", None).await.unwrap();
        assert_eq!(
            validate_soa_serial(&soa.records, "ok.example").unwrap(),
            2026100201
        );

        task.abort();
    }

    #[tokio::test]
    async fn hickory_udp_tc_falls_back_to_tcp_and_returns_records() {
        use tokio::io::{AsyncReadExt, AsyncWriteExt};

        let tcp_listener = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap();
        let dual_addr = tcp_listener.local_addr().unwrap();
        let udp_socket = tokio::net::UdpSocket::bind(dual_addr).await.unwrap();

        let udp_task = tokio::spawn(async move {
            let mut buf = [0u8; 4096];
            if let Ok((n, peer)) = udp_socket.recv_from(&mut buf).await
                && let Ok(req) = Message::from_vec(&buf[..n])
            {
                let mut resp = Message::response(req.id, OpCode::Query);
                resp.metadata.truncation = true;
                resp.metadata.response_code = ResponseCode::NoError;
                for q in &req.queries {
                    resp.add_query(q.clone());
                }
                let wire = resp.to_vec().unwrap();
                let _ = udp_socket.send_to(&wire, peer).await;
            }
        });
        let tcp_task = tokio::spawn(async move {
            if let Ok((mut stream, _)) = tcp_listener.accept().await {
                let mut len_buf = [0u8; 2];
                if stream.read_exact(&mut len_buf).await.is_ok() {
                    let qlen = u16::from_be_bytes(len_buf) as usize;
                    let mut qbuf = vec![0u8; qlen];
                    if stream.read_exact(&mut qbuf).await.is_ok()
                        && let Ok(req) = Message::from_vec(&qbuf)
                    {
                        let mut resp = Message::response(req.id, OpCode::Query);
                        resp.metadata.authoritative = true;
                        resp.metadata.response_code = ResponseCode::NoError;
                        for q in &req.queries {
                            resp.add_query(q.clone());
                        }
                        resp.add_answer(Record::from_rdata(
                            Name::from_ascii("tcp-fallback.example.").unwrap(),
                            300,
                            RData::A(A(Ipv4Addr::new(192, 0, 2, 99))),
                        ));
                        let wire = resp.to_vec().unwrap();
                        let rlen = (wire.len() as u16).to_be_bytes();
                        let _ = stream.write_all(&rlen).await;
                        let _ = stream.write_all(&wire).await;
                    }
                }
            }
        });

        let resolver = HickoryDnsResolver::new(
            Arc::new(StaticTargetResolver(HashMap::new())),
            Arc::new(TargetAddressPolicy::from_embedded().unwrap()),
            Some(dual_addr.to_string()),
        );
        let res = resolver
            .resolve("tcp-fallback.example", "A", None)
            .await
            .expect("TC=1 UDP reply must fall back to TCP and succeed");
        assert_eq!(res.records[0]["ip"], json!("192.0.2.99"));
        udp_task.abort();
        tcp_task.abort();
    }

    #[tokio::test]
    async fn recursive_timeout_falls_back_to_authority_and_records_diagnostic() {
        let now = Utc.with_ymd_and_hms(2026, 10, 4, 0, 30, 0).unwrap();
        let clock = FrozenClock::new(now);
        let resolver = MockDnsResolver::default();
        let store = MockDnsStore::new();
        let psl = PublicSuffixList::bundled();

        resolver.set_zone_records("www.publisher.example", &[], None);
        resolver.set(
            "publisher.example",
            "NS",
            None,
            Ok(DnsLookupResult {
                records: vec![rec_ns("publisher.example", "ns1.publisher.example")],
                raw_lines: Vec::new(),
                nameserver: None,
            }),
        );
        resolver.set_zone_records(
            "www.publisher.example",
            &[rec_a("www.publisher.example", "192.0.2.1", 300)],
            Some("ns1.publisher.example"),
        );
        resolver.set(
            "publisher.example",
            "SOA",
            Some("ns1.publisher.example"),
            Ok(DnsLookupResult {
                records: vec![rec_soa("publisher.example", 2026100201)],
                raw_lines: Vec::new(),
                nameserver: Some("ns1.publisher.example".to_owned()),
            }),
        );
        resolver.set(
            "www.publisher.example",
            "MX",
            None,
            Err(DnsResolveError::Timeout(
                "DNS resolver did not respond.".to_owned(),
            )),
        );

        let ctx = make_context(
            "https://www.publisher.example",
            json!({"check_nameservers_in_sync": true}),
            1,
            now,
            120,
        );
        let out = DnsCheck::new()
            .execute_with(&resolver, &store, psl, &ctx, &clock)
            .await
            .unwrap();
        assert_eq!(out.result, RunResult::Succeeded);
        assert_eq!(
            out.evidence.as_ref().unwrap()["diagnostics"],
            json!([{"type": "dns.resolver_unavailable", "host": "www.publisher.example", "reason": "timeout"}])
        );
    }

    #[tokio::test]
    async fn keeps_refused_and_nameserver_cap_overflow_loud_and_bounds_event_changes() {
        let now = Utc.with_ymd_and_hms(2026, 10, 4, 0, 30, 0).unwrap();
        let clock = FrozenClock::new(now);
        let psl = PublicSuffixList::bundled();

        // REFUSED from one authority stays loud Errored even if another authority succeeds
        let resolver = MockDnsResolver::default();
        resolver.set_zone_records(
            "example.com",
            &[rec_a("example.com", "192.0.2.1", 300)],
            None,
        );
        resolver.set(
            "com",
            "NS",
            None,
            Ok(DnsLookupResult {
                records: vec![
                    rec_ns("com", "ns1.example.com"),
                    rec_ns("com", "ns2.example.com"),
                ],
                raw_lines: Vec::new(),
                nameserver: None,
            }),
        );
        resolver.set_zone_records(
            "example.com",
            &[rec_a("example.com", "192.0.2.1", 300)],
            Some("ns1.example.com"),
        );
        resolver.set_zone_records(
            "example.com",
            &[rec_a("example.com", "192.0.2.1", 300)],
            Some("ns2.example.com"),
        );
        resolver.set(
            "example.com",
            "A",
            Some("ns1.example.com"),
            Err(DnsResolveError::Status("REFUSED".to_owned())),
        );
        let ctx = make_context("https://example.com", json!({}), 1, now, 120);
        let out = DnsCheck::new()
            .execute_with(&resolver, &MockDnsStore::new(), psl, &ctx, &clock)
            .await
            .unwrap();
        assert_eq!(out.result, RunResult::Errored);
        assert_eq!(out.summary, "causes.engine.dns_resolver_refused");

        // > 16 nameservers triggers dns.response_limit_exceeded
        let resolver_cap = MockDnsResolver::default();
        let many_ns: Vec<DnsRecordMap> = (1..=17)
            .map(|i| rec_ns("example.com", &format!("ns{i}.example.com")))
            .collect();
        resolver_cap.set(
            "example.com",
            "NS",
            None,
            Ok(DnsLookupResult {
                records: many_ns,
                raw_lines: Vec::new(),
                nameserver: None,
            }),
        );
        let out_cap = DnsCheck::new()
            .execute_with(&resolver_cap, &MockDnsStore::new(), psl, &ctx, &clock)
            .await
            .unwrap();
        assert_eq!(out_cap.result, RunResult::Errored);
        assert_eq!(out_cap.summary, "dns.response_limit_exceeded");

        // bounded_changes_payload truncates at MAX_EVENT_CHANGE_RECORDS (100)
        let mut changes = BTreeMap::new();
        let added: Vec<DnsRecordMap> = (0..80)
            .map(|i| rec_txt("example.com", &format!("add-{i}")))
            .collect();
        let removed: Vec<DnsRecordMap> = (0..60)
            .map(|i| rec_txt("example.com", &format!("rem-{i}")))
            .collect();
        changes.insert("TXT".to_owned(), DnsTypeChange { added, removed });
        let payload = bounded_changes_payload(&changes);
        assert_eq!(payload["truncated"], json!(true));
        assert_eq!(
            payload["changes"]["TXT"]["removed"]
                .as_array()
                .unwrap()
                .len(),
            60
        );
        assert_eq!(
            payload["changes"]["TXT"]["added"].as_array().unwrap().len(),
            40
        );
        assert_eq!(payload["changes"]["TXT"]["removed_count"], json!(60));
        assert_eq!(payload["changes"]["TXT"]["added_count"], json!(80));
    }
}
