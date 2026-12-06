use std::collections::{BTreeMap, HashMap, HashSet};
use std::net::{IpAddr, Ipv4Addr, Ipv6Addr};
use std::sync::OnceLock;

use serde::{Deserialize, Serialize};
use serde_json::{Map, Value, json};

use crate::domain::psl::normalize_host_ascii;

pub const DNS_TYPES: &[&str] = &["A", "AAAA", "CNAME", "MX", "TXT", "NS", "CAA"];

pub const IGNORED_RECORD_TYPE_ALLOWLIST: &[&str] = &[
    "A", "AAAA", "CNAME", "NS", "SOA", "MX", "SRV", "TXT", "CAA", "NAPTR", "PTR",
];

/// Real DNS zones have 2-8 authoritative nameservers; 16 prevents NS fan-out amplification.
pub const MAX_NAMESERVERS_PER_TARGET: usize = 16;

/// Accommodates up to 22 targets across several authoritative nameservers while bounding resolver work.
pub const MAX_QUERIES_PER_RUN: usize = 1_000;

/// Aggregate DNS records accepted across all resolver lookups in one run before retaining replies.
pub const MAX_LOOKUP_RECORDS: usize = 10_000;

/// Aggregate raw DNS output bytes accepted across all resolver lookups in one run before retaining replies.
pub const MAX_LOOKUP_RAW_BYTES: usize = 1024 * 1024;

/// Aggregate DNS records retained in one persisted snapshot across all targets and types.
pub const MAX_TOTAL_RECORDS: usize = 5_000;

/// Aggregate raw DNS output bytes retained in one persisted snapshot across all targets and types.
pub const MAX_TOTAL_RAW_BYTES: usize = 512 * 1024;

/// Maximum changed DNS records embedded in one `dns.records_changed` event payload.
pub const MAX_EVENT_CHANGE_RECORDS: usize = 100;

/// Maximum records accepted in a single `DnsSnapshot::normalize` call.
pub const MAX_NORMALIZE_RECORDS: usize = 1_000;

/// Maximum characters retained in bounded `raw_dns_records` evidence.
pub const MAX_BOUNDED_RAW_CHARS: usize = 16_000;

/// Maximum records/issues/nameservers/diagnostics retained in bounded evidence.
pub const MAX_BOUNDED_RECORDS: usize = 200;
pub const MAX_BOUNDED_ITEMS: usize = 100;

/// Maximum characters for a TXT value embedded in a `dns.records_changed` event payload.
pub const MAX_EVENT_TXT_CHARS: usize = 255;

const CLOUDFLARE_PROXY_RANGES_JSON: &str =
    include_str!("../../../../../addons/dns/config/cloudflare-proxy-ranges.json");

#[derive(Debug, Clone, PartialEq, Eq, Default)]
pub struct DnsConfig {
    pub extra_cnames: Vec<String>,
    pub monitor_main_domain: bool,
    pub ignored_record_types: Vec<String>,
    pub check_nameservers_in_sync: bool,
    pub accept_changes_automatically: bool,
}

impl DnsConfig {
    pub fn from_value(value: &Value) -> Result<Self, String> {
        let obj = match value {
            Value::Object(map) => Some(map),
            Value::Null => None,
            Value::Array(items) if items.is_empty() => None,
            _ => return Err("DNS config must be an object.".to_owned()),
        };

        if let Some(map) = obj {
            for key in map.keys() {
                if !matches!(
                    key.as_str(),
                    "extra_cnames"
                        | "monitor_main_domain"
                        | "ignored_record_types"
                        | "check_nameservers_in_sync"
                        | "accept_changes_automatically"
                ) {
                    return Err(format!("Unknown DNS configuration field: {key}."));
                }
            }
        }

        let extra_cnames = match obj.and_then(|m| m.get("extra_cnames")) {
            None => Vec::new(),
            Some(Value::Array(items)) => {
                if items.len() > 20 {
                    return Err("extra_cnames may not contain more than 20 hostnames.".to_owned());
                }
                let mut out = Vec::with_capacity(items.len());
                for item in items {
                    let Some(host) = item.as_str() else {
                        return Err("extra_cnames entries must be hostnames.".to_owned());
                    };
                    if !is_valid_extra_cname(host) {
                        return Err(format!("Invalid DNS hostname in extra_cnames: {host}."));
                    }
                    out.push(host.to_owned());
                }
                out
            }
            Some(_) => return Err("extra_cnames must be a list of hostnames.".to_owned()),
        };

        let monitor_main_domain = strict_bool(obj, "monitor_main_domain", false)?;
        let check_nameservers_in_sync = strict_bool(obj, "check_nameservers_in_sync", false)?;
        let accept_changes_automatically = strict_bool(obj, "accept_changes_automatically", false)?;

        let ignored_record_types = match obj.and_then(|m| m.get("ignored_record_types")) {
            None => Vec::new(),
            Some(Value::Array(items)) => {
                if items.len() > IGNORED_RECORD_TYPE_ALLOWLIST.len() {
                    return Err("Too many ignored_record_types entries.".to_owned());
                }
                let mut seen = HashSet::with_capacity(items.len());
                let mut out = Vec::with_capacity(items.len());
                for item in items {
                    let Some(raw) = item.as_str() else {
                        return Err("ignored_record_types entries must be strings.".to_owned());
                    };
                    let upper = raw.to_ascii_uppercase();
                    if !IGNORED_RECORD_TYPE_ALLOWLIST.contains(&upper.as_str()) {
                        return Err(format!("Unknown ignored DNS record type: {raw}."));
                    }
                    if !seen.insert(upper.clone()) {
                        return Err(format!("Duplicate ignored DNS record type: {upper}."));
                    }
                    out.push(upper);
                }
                out
            }
            Some(_) => return Err("ignored_record_types must be a list.".to_owned()),
        };

        Ok(Self {
            extra_cnames,
            monitor_main_domain,
            ignored_record_types,
            check_nameservers_in_sync,
            accept_changes_automatically,
        })
    }

    pub fn active_types(&self) -> Vec<&'static str> {
        DNS_TYPES
            .iter()
            .copied()
            .filter(|ty| !self.ignored_record_types.iter().any(|ign| ign == ty))
            .collect()
    }
}

fn strict_bool(
    obj: Option<&Map<String, Value>>,
    field: &str,
    default: bool,
) -> Result<bool, String> {
    match obj.and_then(|m| m.get(field)) {
        None => Ok(default),
        Some(Value::Bool(b)) => Ok(*b),
        Some(_) => Err(format!("{field} must be a boolean.")),
    }
}

fn is_valid_extra_cname(host: &str) -> bool {
    if host.is_empty() || host.len() > 253 {
        return false;
    }
    let stripped = host.strip_suffix('.').unwrap_or(host);
    if stripped.is_empty() || stripped.len() > 253 {
        return false;
    }
    let labels: Vec<&str> = stripped.split('.').collect();
    if labels.len() < 2 {
        return false;
    }
    labels.iter().all(|label| {
        !label.is_empty()
            && label.len() <= 63
            && !label.starts_with('-')
            && !label.ends_with('-')
            && label
                .bytes()
                .all(|b| b.is_ascii_alphanumeric() || b == b'-')
    })
}

/// Naming helpers matching `Heptapod\Addons\Dns\DnsRecordKey`.
pub struct DnsRecordKey;

impl DnsRecordKey {
    /// ASCII hostname without trailing root label, lowercase.
    pub fn name(host: &str) -> Result<String, String> {
        normalize_host_ascii(host).ok_or_else(|| format!("Invalid DNS hostname: {host}."))
    }

    /// Key of one queried host's answer of one record type: `<name>|<type>`.
    pub fn of(host: &str, record_type: &str) -> Result<String, String> {
        Ok(format!("{}|{record_type}", Self::name(host)?))
    }
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct DnsMetrics {
    pub record_count: usize,
    pub issue_count: usize,
    pub changed: bool,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct DnsIssue {
    #[serde(rename = "type")]
    pub issue_type: String,
    pub host: String,
    pub record_type: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub nameserver: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub reason: Option<String>,
}

impl DnsIssue {
    pub fn simple(issue_type: &str, host: &str, record_type: Option<&str>) -> Self {
        Self {
            issue_type: issue_type.to_owned(),
            host: host.to_owned(),
            record_type: record_type.map(ToOwned::to_owned),
            nameserver: None,
            reason: None,
        }
    }

    pub fn nameserver_failure(
        issue_type: &str,
        host: &str,
        nameserver: &str,
        reason: &str,
    ) -> Self {
        Self {
            issue_type: issue_type.to_owned(),
            host: host.to_owned(),
            record_type: None,
            nameserver: Some(nameserver.to_owned()),
            reason: Some(reason.to_owned()),
        }
    }
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct DnsDiagnostic {
    #[serde(rename = "type")]
    pub diagnostic_type: String,
    pub host: String,
    pub reason: String,
}

/// Structured DNS record represented as a JSON object preserving protocol fields.
pub type DnsRecordMap = Map<String, Value>;

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct DnsLookupResult {
    pub records: Vec<DnsRecordMap>,
    pub raw_lines: Vec<String>,
    pub nameserver: Option<String>,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct DnsTypeChange {
    pub added: Vec<DnsRecordMap>,
    pub removed: Vec<DnsRecordMap>,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct DnsSnapshot {
    pub dns_records: Vec<DnsRecordMap>,
    pub raw_dns_records: BTreeMap<String, Vec<String>>,
    pub normalized_records: BTreeMap<String, Vec<DnsRecordMap>>,
    pub issues: Vec<DnsIssue>,
    pub authoritative_nameservers: Vec<String>,
    #[serde(default)]
    pub diagnostics: Vec<DnsDiagnostic>,
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub enum DnsNormalizeError {
    TooManyRecords(String),
    Validation(String),
}

impl std::fmt::Display for DnsNormalizeError {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        match self {
            Self::TooManyRecords(msg) | Self::Validation(msg) => f.write_str(msg),
        }
    }
}

impl std::error::Error for DnsNormalizeError {}

impl DnsSnapshot {
    /// Normalizes raw DNS records, dropping TTL and answer ordering while validating every field.
    pub fn normalize(records: &[DnsRecordMap]) -> Result<Vec<DnsRecordMap>, DnsNormalizeError> {
        if records.len() > MAX_NORMALIZE_RECORDS {
            return Err(DnsNormalizeError::TooManyRecords(format!(
                "DNS answer exceeds {MAX_NORMALIZE_RECORDS} records."
            )));
        }
        let mut set: BTreeMap<String, DnsRecordMap> = BTreeMap::new();
        for record in records {
            let normalized = normalize_single_record(record)?;
            let encoded = php_json_encode(&Value::Object(normalized.clone()));
            set.insert(encoded, normalized);
        }
        Ok(set.into_values().collect())
    }

    /// Computes per-type added/removed record deltas against a previous normalized map.
    pub fn changes(
        &self,
        previous: &BTreeMap<String, Vec<DnsRecordMap>>,
        ignore_proxy_rotation: bool,
    ) -> BTreeMap<String, DnsTypeChange> {
        let mut changes: BTreeMap<String, DnsTypeChange> = BTreeMap::new();
        for (key, current) in &self.normalized_records {
            // A newly configured hostname/type establishes its own first baseline.
            let Some(old) = previous.get(key) else {
                continue;
            };
            let record_type = key.split('|').nth(1).unwrap_or("");
            let rotation_hosts = if ignore_proxy_rotation {
                cloudflare_rotation_hosts(old, current, record_type)
            } else {
                HashSet::new()
            };

            let old_ids: HashSet<String> = old
                .iter()
                .map(|r| comparison_identity(&Value::Object(r.clone())))
                .collect();
            let new_ids: HashSet<String> = current
                .iter()
                .map(|r| comparison_identity(&Value::Object(r.clone())))
                .collect();

            let added: Vec<DnsRecordMap> = current
                .iter()
                .filter(|r| {
                    let host = r.get("host").and_then(Value::as_str).unwrap_or("");
                    !rotation_hosts.contains(host)
                        && !old_ids.contains(&comparison_identity(&Value::Object((*r).clone())))
                })
                .map(event_record)
                .collect();

            let removed: Vec<DnsRecordMap> = old
                .iter()
                .filter(|r| {
                    let host = r.get("host").and_then(Value::as_str).unwrap_or("");
                    !rotation_hosts.contains(host)
                        && !new_ids.contains(&comparison_identity(&Value::Object((*r).clone())))
                })
                .map(event_record)
                .collect();

            if !added.is_empty() || !removed.is_empty() {
                let entry =
                    changes
                        .entry(record_type.to_owned())
                        .or_insert_with(|| DnsTypeChange {
                            added: Vec::new(),
                            removed: Vec::new(),
                        });
                entry.added.extend(added);
                entry.removed.extend(removed);
            }
        }
        changes
    }

    /// Produces the bounded snapshot used for `check_runs.evidence`.
    pub fn bounded(&self) -> Self {
        let mut raw: BTreeMap<String, Vec<String>> = BTreeMap::new();
        let mut remaining = MAX_BOUNDED_RAW_CHARS;
        'outer: for (ty, lines) in &self.raw_dns_records {
            for line in lines {
                if remaining == 0 {
                    break 'outer;
                }
                let clipped: String = line.chars().take(remaining).collect();
                let count = clipped.chars().count();
                raw.entry(ty.clone()).or_default().push(clipped);
                remaining = remaining.saturating_sub(count);
            }
        }

        Self {
            dns_records: self
                .dns_records
                .iter()
                .take(MAX_BOUNDED_RECORDS)
                .cloned()
                .collect(),
            raw_dns_records: raw,
            normalized_records: BTreeMap::new(),
            issues: self
                .issues
                .iter()
                .take(MAX_BOUNDED_ITEMS)
                .cloned()
                .collect(),
            authoritative_nameservers: self
                .authoritative_nameservers
                .iter()
                .take(MAX_BOUNDED_ITEMS)
                .cloned()
                .collect(),
            diagnostics: self
                .diagnostics
                .iter()
                .take(MAX_BOUNDED_ITEMS)
                .cloned()
                .collect(),
        }
    }

    /// Serializes bounded evidence JSON including the `check_type: "dns"` discriminator.
    pub fn to_evidence_value(&self) -> Value {
        let mut map = Map::new();
        map.insert("check_type".to_owned(), Value::String("dns".to_owned()));
        map.insert(
            "dns_records".to_owned(),
            Value::Array(
                self.dns_records
                    .iter()
                    .cloned()
                    .map(Value::Object)
                    .collect(),
            ),
        );
        let mut raw_map = Map::new();
        for (ty, lines) in &self.raw_dns_records {
            raw_map.insert(
                ty.clone(),
                Value::Array(lines.iter().cloned().map(Value::String).collect()),
            );
        }
        if raw_map.is_empty() {
            map.insert("raw_dns_records".to_owned(), Value::Array(Vec::new()));
        } else {
            map.insert("raw_dns_records".to_owned(), Value::Object(raw_map));
        }
        map.insert("normalized_records".to_owned(), Value::Array(Vec::new()));
        map.insert(
            "issues".to_owned(),
            serde_json::to_value(&self.issues).unwrap_or_else(|_| Value::Array(Vec::new())),
        );
        map.insert(
            "authoritative_nameservers".to_owned(),
            Value::Array(
                self.authoritative_nameservers
                    .iter()
                    .cloned()
                    .map(Value::String)
                    .collect(),
            ),
        );
        map.insert(
            "diagnostics".to_owned(),
            serde_json::to_value(&self.diagnostics).unwrap_or_else(|_| Value::Array(Vec::new())),
        );
        Value::Object(map)
    }

    /// Serializes the observation snapshot stored in `dns_observations` and `dns_baselines`
    /// (excluding `diagnostics` and `check_type`, matching `DnsPersistence::stage`).
    pub fn to_persisted_snapshot_value(&self) -> Value {
        let mut map = Map::new();
        map.insert(
            "dns_records".to_owned(),
            Value::Array(
                self.dns_records
                    .iter()
                    .cloned()
                    .map(Value::Object)
                    .collect(),
            ),
        );
        let mut raw_map = Map::new();
        for (ty, lines) in &self.raw_dns_records {
            raw_map.insert(
                ty.clone(),
                Value::Array(lines.iter().cloned().map(Value::String).collect()),
            );
        }
        if raw_map.is_empty() {
            map.insert("raw_dns_records".to_owned(), Value::Array(Vec::new()));
        } else {
            map.insert("raw_dns_records".to_owned(), Value::Object(raw_map));
        }
        let mut norm_map = Map::new();
        for (key, records) in &self.normalized_records {
            norm_map.insert(
                key.clone(),
                Value::Array(records.iter().cloned().map(Value::Object).collect()),
            );
        }
        map.insert("normalized_records".to_owned(), Value::Object(norm_map));
        map.insert(
            "issues".to_owned(),
            serde_json::to_value(&self.issues).unwrap_or_else(|_| Value::Array(Vec::new())),
        );
        map.insert(
            "authoritative_nameservers".to_owned(),
            Value::Array(
                self.authoritative_nameservers
                    .iter()
                    .cloned()
                    .map(Value::String)
                    .collect(),
            ),
        );
        Value::Object(map)
    }

    /// Deserializes a persisted snapshot JSONB value (tolerating PHP's `[]` for empty maps).
    pub fn from_persisted_value(value: &Value) -> Result<Self, String> {
        let obj = value
            .as_object()
            .ok_or_else(|| "Persisted DNS snapshot must be an object.".to_owned())?;

        let dns_records = match obj.get("dns_records") {
            Some(Value::Array(items)) => items
                .iter()
                .map(|v| {
                    v.as_object()
                        .cloned()
                        .ok_or_else(|| "DNS record entry must be an object.".to_owned())
                })
                .collect::<Result<Vec<_>, _>>()?,
            _ => Vec::new(),
        };

        let raw_dns_records = match obj.get("raw_dns_records") {
            Some(Value::Object(map)) => {
                let mut out = BTreeMap::new();
                for (k, v) in map {
                    let lines = v
                        .as_array()
                        .ok_or_else(|| "raw_dns_records entry must be an array.".to_owned())?
                        .iter()
                        .map(|s| {
                            s.as_str()
                                .map(ToOwned::to_owned)
                                .ok_or_else(|| "raw_dns_records line must be a string.".to_owned())
                        })
                        .collect::<Result<Vec<_>, _>>()?;
                    out.insert(k.clone(), lines);
                }
                out
            }
            Some(Value::Array(items)) if items.is_empty() => BTreeMap::new(),
            None => BTreeMap::new(),
            _ => return Err("raw_dns_records must be an object.".to_owned()),
        };

        let normalized_records = match obj.get("normalized_records") {
            Some(Value::Object(map)) => {
                let mut out = BTreeMap::new();
                for (k, v) in map {
                    let recs = v
                        .as_array()
                        .ok_or_else(|| "normalized_records entry must be an array.".to_owned())?
                        .iter()
                        .map(|r| {
                            r.as_object().cloned().ok_or_else(|| {
                                "normalized_records record must be an object.".to_owned()
                            })
                        })
                        .collect::<Result<Vec<_>, _>>()?;
                    out.insert(k.clone(), recs);
                }
                out
            }
            Some(Value::Array(items)) if items.is_empty() => BTreeMap::new(),
            None => BTreeMap::new(),
            _ => return Err("normalized_records must be an object.".to_owned()),
        };

        let issues: Vec<DnsIssue> = match obj.get("issues") {
            Some(v) => serde_json::from_value(v.clone())
                .map_err(|err| format!("Invalid persisted DNS issues: {err}"))?,
            None => Vec::new(),
        };

        let authoritative_nameservers = match obj.get("authoritative_nameservers") {
            Some(Value::Array(items)) => items
                .iter()
                .map(|s| {
                    s.as_str()
                        .map(ToOwned::to_owned)
                        .ok_or_else(|| "authoritative_nameservers entry must be string.".to_owned())
                })
                .collect::<Result<Vec<_>, _>>()?,
            None => Vec::new(),
            _ => return Err("authoritative_nameservers must be an array.".to_owned()),
        };

        let diagnostics: Vec<DnsDiagnostic> = match obj.get("diagnostics") {
            Some(v) => serde_json::from_value(v.clone())
                .map_err(|err| format!("Invalid persisted DNS diagnostics: {err}"))?,
            None => Vec::new(),
        };

        Ok(Self {
            dns_records,
            raw_dns_records,
            normalized_records,
            issues,
            authoritative_nameservers,
            diagnostics,
        })
    }
}

fn normalize_single_record(record: &DnsRecordMap) -> Result<DnsRecordMap, DnsNormalizeError> {
    let host = require_nonempty_string(record, "host", 253)?;
    let _ttl = require_u64_range(record, "ttl", 0, u64::MAX)?;
    let class = require_nonempty_string(record, "class", 16)?;
    if class != "IN" {
        return Err(DnsNormalizeError::Validation(
            "DNS record class must be IN.".to_owned(),
        ));
    }
    let record_type = require_nonempty_string(record, "type", 16)?;
    if !DNS_TYPES.contains(&record_type.as_str()) {
        return Err(DnsNormalizeError::Validation(format!(
            "Unsupported DNS record type: {record_type}."
        )));
    }

    let mut out = Map::new();
    out.insert(
        "host".to_owned(),
        Value::String(host.trim_end_matches('.').to_ascii_lowercase()),
    );
    out.insert("class".to_owned(), Value::String("IN".to_owned()));
    out.insert("type".to_owned(), Value::String(record_type.clone()));

    match record_type.as_str() {
        "A" => {
            let ip = require_nonempty_string(record, "ip", 64)?;
            if ip.parse::<Ipv4Addr>().is_err() {
                return Err(DnsNormalizeError::Validation(
                    "Invalid IPv4 DNS record.".to_owned(),
                ));
            }
            out.insert("ip".to_owned(), Value::String(ip));
        }
        "AAAA" => {
            let raw_ipv6 = require_nonempty_string(record, "ipv6", 128)?;
            let parsed = raw_ipv6.parse::<Ipv6Addr>().map_err(|_| {
                DnsNormalizeError::Validation("Invalid IPv6 DNS record.".to_owned())
            })?;
            out.insert(
                "ipv6".to_owned(),
                Value::String(parsed.to_string().to_ascii_lowercase()),
            );
        }
        "CNAME" | "NS" => {
            let target = require_nonempty_string(record, "target", 253)?;
            out.insert(
                "target".to_owned(),
                Value::String(target.trim_end_matches('.').to_ascii_lowercase()),
            );
        }
        "MX" => {
            let target = require_present_string(record, "target", 253)?;
            let pri = require_u64_range(record, "pri", 0, 65_535)?;
            out.insert(
                "target".to_owned(),
                Value::String(target.trim_end_matches('.').to_ascii_lowercase()),
            );
            out.insert("pri".to_owned(), Value::from(pri));
        }
        "TXT" => {
            let txt = require_present_string(record, "txt", 65_535)?;
            out.insert("txt".to_owned(), Value::String(txt));
        }
        "CAA" => {
            let flags = require_u64_range(record, "flags", 0, 255)?;
            let tag = require_nonempty_string(record, "tag", 255)?;
            let value = require_present_string(record, "value", 65_535)?;
            out.insert("flags".to_owned(), Value::from(flags));
            out.insert("tag".to_owned(), Value::String(tag));
            out.insert("value".to_owned(), Value::String(value));
        }
        _ => {
            return Err(DnsNormalizeError::Validation(
                "Unsupported DNS record.".to_owned(),
            ));
        }
    }

    Ok(out)
}

pub fn validate_soa_serial(records: &[DnsRecordMap], zone: &str) -> Result<u32, DnsNormalizeError> {
    if records.len() != 1 {
        return Err(DnsNormalizeError::Validation(
            "SOA answer must contain exactly one record.".to_owned(),
        ));
    }
    let rec = &records[0];
    let host = require_nonempty_string(rec, "host", 253)?;
    if !host.trim_end_matches('.').eq_ignore_ascii_case(zone) {
        return Err(DnsNormalizeError::Validation(
            "SOA record host does not match zone.".to_owned(),
        ));
    }
    let class = require_nonempty_string(rec, "class", 16)?;
    if class != "IN" {
        return Err(DnsNormalizeError::Validation(
            "SOA record class must be IN.".to_owned(),
        ));
    }
    let ty = require_nonempty_string(rec, "type", 16)?;
    if ty != "SOA" {
        return Err(DnsNormalizeError::Validation(
            "SOA record type must be SOA.".to_owned(),
        ));
    }
    let serial = require_u64_range(rec, "serial", 0, u64::from(u32::MAX))?;
    Ok(serial as u32)
}

fn require_nonempty_string(
    record: &DnsRecordMap,
    field: &str,
    max_chars: usize,
) -> Result<String, DnsNormalizeError> {
    let val = require_present_string(record, field, max_chars)?;
    if val.is_empty() {
        return Err(DnsNormalizeError::Validation(format!(
            "DNS record field '{field}' is required."
        )));
    }
    Ok(val)
}

fn require_present_string(
    record: &DnsRecordMap,
    field: &str,
    max_chars: usize,
) -> Result<String, DnsNormalizeError> {
    let Some(Value::String(s)) = record.get(field) else {
        return Err(DnsNormalizeError::Validation(format!(
            "DNS record field '{field}' must be a string."
        )));
    };
    if s.chars().count() > max_chars {
        return Err(DnsNormalizeError::Validation(format!(
            "DNS record field '{field}' exceeds {max_chars} characters."
        )));
    }
    Ok(s.clone())
}

fn require_u64_range(
    record: &DnsRecordMap,
    field: &str,
    min: u64,
    max: u64,
) -> Result<u64, DnsNormalizeError> {
    let Some(val) = record.get(field) else {
        return Err(DnsNormalizeError::Validation(format!(
            "DNS record field '{field}' is required."
        )));
    };
    let Some(n) = val.as_u64() else {
        return Err(DnsNormalizeError::Validation(format!(
            "DNS record field '{field}' must be a non-negative integer."
        )));
    };
    if n < min || n > max {
        return Err(DnsNormalizeError::Validation(format!(
            "DNS record field '{field}' is out of range [{min}, {max}]."
        )));
    }
    Ok(n)
}

fn event_record(record: &DnsRecordMap) -> DnsRecordMap {
    let mut cloned = record.clone();
    if let Some(Value::String(txt)) = cloned.get("txt")
        && txt.chars().count() > MAX_EVENT_TXT_CHARS
    {
        let prefix: String = txt.chars().take(MAX_EVENT_TXT_CHARS - 3).collect();
        cloned.insert("txt".to_owned(), Value::String(format!("{prefix}...")));
    }
    cloned
}

/// Bounds `dns.records_changed` event payload to `MAX_EVENT_CHANGE_RECORDS` records,
/// matching `DnsCheck::boundedChangesPayload`.
pub fn bounded_changes_payload(changes: &BTreeMap<String, DnsTypeChange>) -> Value {
    let total: usize = changes
        .values()
        .map(|c| c.added.len() + c.removed.len())
        .sum();
    if total <= MAX_EVENT_CHANGE_RECORDS {
        let mut map = Map::new();
        for (ty, change) in changes {
            map.insert(
                ty.clone(),
                json!({
                    "added": change.added,
                    "removed": change.removed,
                }),
            );
        }
        return json!({ "changes": Value::Object(map) });
    }

    let mut remaining = MAX_EVENT_CHANGE_RECORDS;
    let mut bounded = Map::new();
    for (ty, change) in changes {
        let removed_take = change.removed.len().min(remaining);
        let removed = change.removed[..removed_take].to_vec();
        remaining = remaining.saturating_sub(removed.len());

        let added_take = change.added.len().min(remaining);
        let added = change.added[..added_take].to_vec();
        remaining = remaining.saturating_sub(added.len());

        bounded.insert(
            ty.clone(),
            json!({
                "added": added,
                "removed": removed,
                "added_count": change.added.len(),
                "removed_count": change.removed.len(),
            }),
        );
    }
    json!({
        "changes": Value::Object(bounded),
        "truncated": true,
    })
}

/// Order-independent JSON object comparison identity matching `DnsSnapshot::comparisonIdentity`.
pub fn comparison_identity(value: &Value) -> String {
    match value {
        Value::Object(map) => {
            let mut sorted = BTreeMap::new();
            for (k, v) in map {
                sorted.insert(k.as_str(), canonical_child(v));
            }
            serde_json::to_string(&sorted).unwrap_or_default()
        }
        Value::Array(items) => {
            let mapped: Vec<Value> = items.iter().map(canonical_child).collect();
            serde_json::to_string(&mapped).unwrap_or_default()
        }
        other => serde_json::to_string(other).unwrap_or_default(),
    }
}

fn canonical_child(value: &Value) -> Value {
    match value {
        Value::Object(_) | Value::Array(_) => Value::String(comparison_identity(value)),
        other => other.clone(),
    }
}

/// Encodes JSON escaping `/` as `\/` (matching PHP's default `json_encode` without `JSON_UNESCAPED_SLASHES`).
pub fn php_json_encode(value: &Value) -> String {
    serde_json::to_string(value)
        .unwrap_or_default()
        .replace('/', "\\/")
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum IpCidr {
    V4 { network: u32, prefix: u8 },
    V6 { network: u128, prefix: u8 },
}

impl IpCidr {
    pub fn parse(raw: &str) -> Result<Self, String> {
        let Some((ip_str, prefix_str)) = raw.split_once('/') else {
            return Err(format!("Invalid CIDR range: {raw}"));
        };
        let ip: IpAddr = ip_str
            .parse()
            .map_err(|_| format!("Invalid IP in CIDR range: {raw}"))?;
        let prefix: u8 = prefix_str
            .parse()
            .map_err(|_| format!("Invalid prefix in CIDR range: {raw}"))?;
        match ip {
            IpAddr::V4(v4) if prefix <= 32 => Ok(Self::V4 {
                network: u32::from(v4),
                prefix,
            }),
            IpAddr::V6(v6) if prefix <= 128 => Ok(Self::V6 {
                network: u128::from(v6),
                prefix,
            }),
            _ => Err(format!("Prefix length out of bounds in CIDR range: {raw}")),
        }
    }

    pub fn contains(self, ip: IpAddr) -> bool {
        match (self, ip) {
            (Self::V4 { network, prefix }, IpAddr::V4(v4)) => {
                if prefix == 0 {
                    return true;
                }
                let mask = !0u32 << (32 - prefix);
                (u32::from(v4) & mask) == (network & mask)
            }
            (Self::V6 { network, prefix }, IpAddr::V6(v6)) => {
                if prefix == 0 {
                    return true;
                }
                let mask = !0u128 << (128 - prefix);
                (u128::from(v6) & mask) == (network & mask)
            }
            _ => false,
        }
    }
}

pub struct CloudflareProxyRanges {
    cidrs: Vec<IpCidr>,
}

impl CloudflareProxyRanges {
    pub fn bundled() -> &'static Self {
        static RANGES: OnceLock<CloudflareProxyRanges> = OnceLock::new();
        RANGES.get_or_init(|| {
            let parsed: Vec<String> =
                serde_json::from_str(CLOUDFLARE_PROXY_RANGES_JSON).unwrap_or_default();
            let cidrs = parsed
                .iter()
                .filter_map(|raw| IpCidr::parse(raw).ok())
                .collect();
            Self { cidrs }
        })
    }

    pub fn contains_str(&self, address: &str) -> bool {
        let Ok(ip) = address.parse::<IpAddr>() else {
            return false;
        };
        self.cidrs.iter().any(|cidr| cidr.contains(ip))
    }
}

fn cloudflare_rotation_hosts(
    old: &[DnsRecordMap],
    current: &[DnsRecordMap],
    record_type: &str,
) -> HashSet<String> {
    let field = match record_type {
        "A" => "ip",
        "AAAA" => "ipv6",
        _ => return HashSet::new(),
    };
    if old.is_empty() || current.is_empty() {
        return HashSet::new();
    }

    let ranges = CloudflareProxyRanges::bundled();
    let mut old_hosts: HashMap<String, Vec<String>> = HashMap::new();
    let mut current_hosts: HashMap<String, Vec<String>> = HashMap::new();

    for rec in old {
        if let (Some(host), Some(addr)) = (
            rec.get("host").and_then(Value::as_str),
            rec.get(field).and_then(Value::as_str),
        ) {
            old_hosts
                .entry(host.to_owned())
                .or_default()
                .push(addr.to_owned());
        }
    }
    for rec in current {
        if let (Some(host), Some(addr)) = (
            rec.get("host").and_then(Value::as_str),
            rec.get(field).and_then(Value::as_str),
        ) {
            current_hosts
                .entry(host.to_owned())
                .or_default()
                .push(addr.to_owned());
        }
    }

    let mut rotations = HashSet::new();
    for (host, old_addrs) in &old_hosts {
        if let Some(cur_addrs) = current_hosts.get(host)
            && old_addrs
                .iter()
                .chain(cur_addrs.iter())
                .all(|addr| ranges.contains_str(addr))
        {
            rotations.insert(host.clone());
        }
    }
    rotations
}

pub fn format_diff_summary(diff: &BTreeMap<String, DnsTypeChange>) -> String {
    diff.iter()
        .map(|(ty, ch)| format!("{ty}: +{} \u{2212}{}", ch.added.len(), ch.removed.len()))
        .collect::<Vec<_>>()
        .join(", ")
}
