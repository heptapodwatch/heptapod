use std::collections::BTreeMap;

use chrono::{DateTime, Utc};
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value};
use sha2::{Digest, Sha256};

pub const DEFAULT_EXPIRES_SOON_THRESHOLD_DAYS: i64 = 30;
pub const MAX_DOMAIN_SNAPSHOT_BYTES: usize = 270_336;
pub const DEFAULT_IANA_BOOTSTRAP_URL: &str = "https://data.iana.org/rdap/dns.json";
pub const DEFAULT_RDAP_CACHE_TTL_SECONDS: u64 = 86_400;
pub const RDAP_CACHE_KEY: &str = "laravel-rdap-servers";
pub const MAX_RDAP_RESPONSE_BYTES: usize = 262_144;
pub const RDAP_MAX_REDIRECTS: usize = 3;
pub const RDAP_TIMEOUT_SECONDS: f64 = 10.0;
pub const WHOIS_TIMEOUT_SECONDS: u64 = 10;

pub const DANGEROUS_DOMAIN_STATUSES: &[&str] = &[
    "pending_delete",
    "redemption_period",
    "client_hold",
    "server_hold",
];

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct DomainConfig {
    pub expires_soon_threshold_in_days: i64,
}

impl Default for DomainConfig {
    fn default() -> Self {
        Self {
            expires_soon_threshold_in_days: DEFAULT_EXPIRES_SOON_THRESHOLD_DAYS,
        }
    }
}

impl DomainConfig {
    pub fn from_value(value: &Value) -> Result<Self, String> {
        let obj = match value {
            Value::Object(map) => Some(map),
            Value::Null => None,
            Value::Array(items) if items.is_empty() => None,
            _ => return Err("Domain config must be an object.".to_owned()),
        };

        if let Some(map) = obj {
            for key in map.keys() {
                if key != "expires_soon_threshold_in_days" {
                    return Err(format!("Unknown domain configuration field: {key}."));
                }
            }
        }

        let threshold = match obj.and_then(|m| m.get("expires_soon_threshold_in_days")) {
            None => DEFAULT_EXPIRES_SOON_THRESHOLD_DAYS,
            Some(Value::Number(n)) => {
                let Some(days) = n.as_i64() else {
                    return Err("Domain expiry threshold must be a nonnegative integer.".to_owned());
                };
                if days < 0 {
                    return Err("Domain expiry threshold must be a nonnegative integer.".to_owned());
                }
                days
            }
            Some(_) => {
                return Err("Domain expiry threshold must be a nonnegative integer.".to_owned());
            }
        };

        Ok(Self {
            expires_soon_threshold_in_days: threshold,
        })
    }
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub enum WhoisServerSpec {
    Tcp {
        server: String,
        query_format: Option<String>,
    },
    HttpOnly(String),
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct DomainLookupConfig {
    pub rdap_overrides: BTreeMap<String, String>,
    pub whois_only: Vec<String>,
    pub registry_does_not_publish: Vec<String>,
    pub iana_bootstrap_url: String,
    pub rdap_cache_ttl_seconds: u64,
    pub whois_overrides: BTreeMap<String, WhoisServerSpec>,
}

impl Default for DomainLookupConfig {
    fn default() -> Self {
        let mut rdap_overrides = BTreeMap::new();
        rdap_overrides.insert("de".to_owned(), "https://rdap.denic.de/".to_owned());
        rdap_overrides.insert("ch".to_owned(), "https://rdap.nic.ch/".to_owned());
        rdap_overrides.insert(
            "io".to_owned(),
            "https://rdap.identitydigital.services/rdap/".to_owned(),
        );
        rdap_overrides.insert("us".to_owned(), "https://rdap.nic.us/".to_owned());

        Self {
            rdap_overrides,
            whois_only: vec!["at".to_owned(), "eu".to_owned()],
            registry_does_not_publish: vec!["de".to_owned(), "ch".to_owned()],
            iana_bootstrap_url: DEFAULT_IANA_BOOTSTRAP_URL.to_owned(),
            rdap_cache_ttl_seconds: DEFAULT_RDAP_CACHE_TTL_SECONDS,
            whois_overrides: BTreeMap::new(),
        }
    }
}

impl DomainLookupConfig {
    pub fn from_env() -> Self {
        let mut config = Self::default();
        if let Ok(url) = std::env::var("HEPTAPOD_RDAP_BOOTSTRAP_URL") {
            let trimmed = url.trim();
            if !trimmed.is_empty() {
                config.iana_bootstrap_url = trimmed.to_owned();
            }
        }
        config
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum DomainRegistrationSource {
    Rdap,
    Whois,
}

impl DomainRegistrationSource {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::Rdap => "rdap",
            Self::Whois => "whois",
        }
    }

    pub const fn date_precision(self) -> &'static str {
        match self {
            Self::Rdap => "exact",
            Self::Whois => "day",
        }
    }
}

#[derive(Debug, Clone, PartialEq)]
pub enum DomainRegistrationRaw {
    Rdap(Map<String, Value>),
    Whois(String),
}

#[derive(Debug, Clone, PartialEq)]
pub struct DomainRegistrationResult {
    pub source: DomainRegistrationSource,
    pub raw: DomainRegistrationRaw,
    pub server: String,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct DomainMetrics {
    pub expires_at: Option<String>,
    pub not_supported_reason: Option<String>,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct DomainSnapshot {
    pub domain: String,
    pub registrar: Option<String>,
    pub expires_at: Option<String>,
    pub registered_at: Option<String>,
    pub last_changed_at: Option<String>,
    pub last_updated_in_rdap_db_at: Option<String>,
    pub created_at: String,
    pub nameservers: Vec<String>,
    pub domain_statuses: BTreeMap<String, bool>,
    pub rdap_domain_response: Option<Map<String, Value>>,
    pub date_precision: String,
    pub source: String,
    pub server: String,
    pub not_supported_reason: Option<String>,
}

impl DomainSnapshot {
    /// Serializes evidence JSON including the `check_type: "domain"` discriminator.
    pub fn to_evidence_value(&self) -> Value {
        let mut map = self.to_field_map();
        let mut out = Map::with_capacity(map.len() + 1);
        out.insert("check_type".to_owned(), Value::String("domain".to_owned()));
        out.append(&mut map);
        Value::Object(out)
    }

    /// Serializes the persisted `domain_snapshots.snapshot` JSON (without `check_type`).
    pub fn to_persisted_snapshot_value(&self) -> Value {
        Value::Object(self.to_field_map())
    }

    fn to_field_map(&self) -> Map<String, Value> {
        let mut map = Map::new();
        map.insert("domain".to_owned(), Value::String(self.domain.clone()));
        map.insert(
            "registrar".to_owned(),
            self.registrar
                .as_ref()
                .map_or(Value::Null, |s| Value::String(s.clone())),
        );
        map.insert(
            "expires_at".to_owned(),
            self.expires_at
                .as_ref()
                .map_or(Value::Null, |s| Value::String(s.clone())),
        );
        map.insert(
            "registered_at".to_owned(),
            self.registered_at
                .as_ref()
                .map_or(Value::Null, |s| Value::String(s.clone())),
        );
        map.insert(
            "last_changed_at".to_owned(),
            self.last_changed_at
                .as_ref()
                .map_or(Value::Null, |s| Value::String(s.clone())),
        );
        map.insert(
            "last_updated_in_rdap_db_at".to_owned(),
            self.last_updated_in_rdap_db_at
                .as_ref()
                .map_or(Value::Null, |s| Value::String(s.clone())),
        );
        map.insert(
            "created_at".to_owned(),
            Value::String(self.created_at.clone()),
        );
        map.insert(
            "nameservers".to_owned(),
            Value::Array(
                self.nameservers
                    .iter()
                    .cloned()
                    .map(Value::String)
                    .collect(),
            ),
        );
        let mut statuses = Map::new();
        for (k, &v) in &self.domain_statuses {
            statuses.insert(k.clone(), Value::Bool(v));
        }
        map.insert("domain_statuses".to_owned(), Value::Object(statuses));
        map.insert(
            "rdap_domain_response".to_owned(),
            self.rdap_domain_response
                .as_ref()
                .map_or(Value::Null, |m| Value::Object(m.clone())),
        );
        map.insert(
            "date_precision".to_owned(),
            Value::String(self.date_precision.clone()),
        );
        map.insert("source".to_owned(), Value::String(self.source.clone()));
        map.insert("server".to_owned(), Value::String(self.server.clone()));
        map.insert(
            "not_supported_reason".to_owned(),
            self.not_supported_reason
                .as_ref()
                .map_or(Value::Null, |s| Value::String(s.clone())),
        );
        map
    }
}

pub struct DomainStatuses;

impl DomainStatuses {
    pub fn normalize_value(raw: Option<&Value>) -> Result<BTreeMap<String, bool>, String> {
        let Some(val) = raw else {
            return Ok(BTreeMap::new());
        };
        let Some(items) = val.as_array() else {
            return Err("Domain registration statuses must be an array.".to_owned());
        };
        let mut strings = Vec::with_capacity(items.len());
        for item in items {
            let Some(s) = item.as_str() else {
                return Err("Domain registration statuses must be strings.".to_owned());
            };
            strings.push(s.to_owned());
        }
        Ok(Self::normalize_strings(&strings))
    }

    pub fn normalize_strings(statuses: &[String]) -> BTreeMap<String, bool> {
        let mut flags = BTreeMap::new();
        for status in statuses {
            let head = status.split(" https://").next().unwrap_or(status).trim();
            let underscored = head.replace(' ', "_");
            let snake = laravel_snake(&underscored);
            flags.insert(snake, true);
        }
        flags
    }

    pub fn dangerous(flags: &BTreeMap<String, bool>) -> bool {
        DANGEROUS_DOMAIN_STATUSES
            .iter()
            .any(|danger| flags.get(*danger).copied().unwrap_or(false))
    }
}

/// Matches Laravel `Str::snake($value, '_')`.
fn laravel_snake(value: &str) -> String {
    if value.chars().all(|c| !c.is_uppercase()) {
        return value.to_owned();
    }

    // Replicate `preg_replace('/\s+/u', '', ucwords($value))` then `preg_replace('/(.)(?=[A-Z])/u', '$1_', ...)`.
    let mut collapsed = String::with_capacity(value.len());
    let mut capitalize_next = true;
    for ch in value.chars() {
        if ch.is_whitespace() {
            capitalize_next = true;
            continue;
        }
        if capitalize_next {
            for up in ch.to_uppercase() {
                collapsed.push(up);
            }
            capitalize_next = false;
        } else {
            collapsed.push(ch);
        }
    }

    let mut out = String::with_capacity(collapsed.len() + 4);
    for (idx, ch) in collapsed.chars().enumerate() {
        if idx > 0 && ch.is_uppercase() {
            out.push('_');
        }
        for low in ch.to_lowercase() {
            out.push(low);
        }
    }
    out
}

/// Formats a UTC `DateTime` identically to PHP `CarbonImmutable::utc()->toIso8601String()` (`+00:00`).
pub fn format_iso8601_utc(dt: DateTime<Utc>) -> String {
    dt.format("%Y-%m-%dT%H:%M:%S+00:00").to_string()
}

/// Verifies that no configured secret appears in any key or scalar value (case-insensitive).
pub fn assert_secret_free(value: &Value, secrets: &[String]) -> Result<(), String> {
    if secrets.is_empty() {
        return Ok(());
    }
    let lowered: Vec<String> = secrets
        .iter()
        .filter(|s| !s.is_empty())
        .map(|s| s.to_lowercase())
        .collect();
    if lowered.is_empty() {
        return Ok(());
    }
    check_secret_recursive(value, &lowered)
}

pub fn assert_str_secret_free(text: &str, secrets: &[String]) -> Result<(), String> {
    if secrets.is_empty() {
        return Ok(());
    }
    let text_lower = text.to_lowercase();
    for secret in secrets {
        if !secret.is_empty() && text_lower.contains(&secret.to_lowercase()) {
            return Err("lookup response contained a configured secret value".to_owned());
        }
    }
    Ok(())
}

fn check_secret_recursive(value: &Value, lowered_secrets: &[String]) -> Result<(), String> {
    match value {
        Value::Object(map) => {
            for (k, v) in map {
                check_text_secret(k, lowered_secrets)?;
                check_secret_recursive(v, lowered_secrets)?;
            }
            Ok(())
        }
        Value::Array(items) => {
            for item in items {
                check_secret_recursive(item, lowered_secrets)?;
            }
            Ok(())
        }
        Value::String(s) => check_text_secret(s, lowered_secrets),
        Value::Number(n) => check_text_secret(&n.to_string(), lowered_secrets),
        Value::Bool(b) => {
            let text = if *b { "1" } else { "" };
            check_text_secret(text, lowered_secrets)
        }
        Value::Null => Ok(()),
    }
}

fn check_text_secret(text: &str, lowered_secrets: &[String]) -> Result<(), String> {
    let lower = text.to_lowercase();
    for secret in lowered_secrets {
        if lower.contains(secret.as_str()) {
            return Err("lookup response contained a configured secret value".to_owned());
        }
    }
    Ok(())
}

pub fn sha256_hex(input: &str) -> String {
    let mut hasher = Sha256::new();
    hasher.update(input.as_bytes());
    hex::encode(hasher.finalize())
}

pub fn php_json_encode(value: &Value) -> String {
    serde_json::to_string(value)
        .unwrap_or_default()
        .replace('/', "\\/")
}
