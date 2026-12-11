use std::collections::HashSet;
use std::env;

use heptapod_core::HeaderPair;
use hmac::{Hmac, KeyInit, Mac};
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value, json};
use sha2::Sha256;
use url::Url;

use crate::crawl::types::{HTML_SCAN_VERSION, ResourceKind, php_json_encode};
use crate::crawl::url_hygiene::CrawlWhitelist;

type HmacSha256 = Hmac<Sha256>;

pub const DEFAULT_INTERVAL_SECONDS: i64 = 86_400;
pub const DEFAULT_TIMEOUT_SECONDS: i64 = 1200;
pub const DEFAULT_LOCK_WAIT_SECONDS: i64 = 1200;
pub const DEFAULT_CONCURRENCY: usize = 5;
pub const DEFAULT_REQUEST_TIMEOUT_SECONDS: i64 = 10;
pub const DEFAULT_MAX_RESPONSE_BYTES: usize = 2_097_152;
pub const DEFAULT_MAX_STATUS_URLS: usize = 10_000;

pub const DEFAULT_MAX_DEPTH: usize = 5;
pub const DEFAULT_MAX_PAGES: usize = 2000;

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct CrawlRuntimeConfig {
    pub interval_seconds: i64,
    pub timeout_seconds: i64,
    pub lock_wait_seconds: i64,
    pub concurrency: usize,
    pub request_timeout_seconds: i64,
    pub max_response_bytes: usize,
    pub max_status_urls: usize,
    pub user_agent: String,
}

impl Default for CrawlRuntimeConfig {
    fn default() -> Self {
        Self {
            interval_seconds: DEFAULT_INTERVAL_SECONDS,
            timeout_seconds: DEFAULT_TIMEOUT_SECONDS,
            lock_wait_seconds: DEFAULT_LOCK_WAIT_SECONDS,
            concurrency: DEFAULT_CONCURRENCY,
            request_timeout_seconds: DEFAULT_REQUEST_TIMEOUT_SECONDS,
            max_response_bytes: DEFAULT_MAX_RESPONSE_BYTES,
            max_status_urls: DEFAULT_MAX_STATUS_URLS,
            user_agent: "HeptapodBot/0.1.0 (+https://heptapod.watch/bot)".to_owned(),
        }
    }
}

impl CrawlRuntimeConfig {
    pub fn from_env(heptapod_version: &str) -> Result<Self, String> {
        Self::from_lookup(|k| env::var(k).ok(), heptapod_version)
    }

    pub fn from_lookup<F>(lookup: F, heptapod_version: &str) -> Result<Self, String>
    where
        F: Fn(&str) -> Option<String>,
    {
        let timeout_seconds = match lookup("HEPTAPOD_CRAWL_TIMEOUT_SECONDS")
            .filter(|v| !v.trim().is_empty())
        {
            Some(raw) => {
                let parsed = raw.trim().parse::<i64>().map_err(|_| {
                    "HEPTAPOD_CRAWL_TIMEOUT_SECONDS must be between 1 and 1200 seconds.".to_owned()
                })?;
                if !(1..=1200).contains(&parsed) {
                    return Err(
                        "HEPTAPOD_CRAWL_TIMEOUT_SECONDS must be between 1 and 1200 seconds."
                            .to_owned(),
                    );
                }
                parsed
            }
            None => DEFAULT_TIMEOUT_SECONDS,
        };

        let max_status_urls = match lookup("HEPTAPOD_CRAWL_MAX_STATUS_URLS")
            .filter(|v| !v.trim().is_empty())
        {
            Some(raw) => {
                let parsed = raw.trim().parse::<usize>().map_err(|_| {
                    "HEPTAPOD_CRAWL_MAX_STATUS_URLS must be between 1 and 25000.".to_owned()
                })?;
                if !(1..=25_000).contains(&parsed) {
                    return Err(
                        "HEPTAPOD_CRAWL_MAX_STATUS_URLS must be between 1 and 25000.".to_owned(),
                    );
                }
                parsed
            }
            None => DEFAULT_MAX_STATUS_URLS,
        };

        Ok(Self {
            timeout_seconds,
            max_status_urls,
            user_agent: format!("HeptapodBot/{heptapod_version} (+https://heptapod.watch/bot)"),
            ..Self::default()
        })
    }

    /// Runtime settings map included in `config_fingerprint` (matching `config/crawl.php` minus
    /// `defaults`, `interval_seconds`, `lock_wait_seconds`, preserving PHP key order).
    pub fn fingerprint_value(&self) -> Value {
        let mut map = Map::new();
        map.insert(
            "timeout_seconds".to_owned(),
            Value::from(self.timeout_seconds),
        );
        map.insert("concurrency".to_owned(), Value::from(self.concurrency));
        map.insert(
            "request_timeout_seconds".to_owned(),
            Value::from(self.request_timeout_seconds),
        );
        map.insert(
            "max_response_bytes".to_owned(),
            Value::from(self.max_response_bytes),
        );
        map.insert(
            "max_status_urls".to_owned(),
            Value::from(self.max_status_urls),
        );
        Value::Object(map)
    }
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct CrawlSettings {
    pub max_depth: usize,
    pub max_pages: usize,
    pub respect_robots: bool,
    pub check_include_external_links: bool,
    pub exclude_patterns: Vec<String>,
    pub do_not_crawl_urls: Vec<String>,
    pub force_crawl_urls: Vec<String>,
    pub whitelisted_urls: Vec<String>,
    pub types: Vec<String>,
    pub new_links_only: bool,
}

impl Default for CrawlSettings {
    fn default() -> Self {
        Self {
            max_depth: DEFAULT_MAX_DEPTH,
            max_pages: DEFAULT_MAX_PAGES,
            respect_robots: true,
            check_include_external_links: true,
            exclude_patterns: Vec::new(),
            do_not_crawl_urls: Vec::new(),
            force_crawl_urls: Vec::new(),
            whitelisted_urls: Vec::new(),
            types: vec![
                "link".to_owned(),
                "image".to_owned(),
                "script".to_owned(),
                "stylesheet".to_owned(),
                "og:image".to_owned(),
            ],
            new_links_only: false,
        }
    }
}

impl CrawlSettings {
    /// Merges stored JSON check config over `BrokenLinksCheck::configSchema()` defaults.
    pub fn from_config_value(raw: &Value) -> Result<Self, String> {
        let mut settings = Self::default();
        let Some(obj) = raw.as_object() else {
            return Ok(settings);
        };

        if let Some(v) = obj.get("max_depth") {
            let n = v
                .as_u64()
                .ok_or_else(|| "max_depth must be an integer between 0 and 20".to_owned())?;
            if n > 20 {
                return Err("max_depth must be between 0 and 20".to_owned());
            }
            settings.max_depth = n as usize;
        }
        if let Some(v) = obj.get("max_pages") {
            let n = v
                .as_u64()
                .ok_or_else(|| "max_pages must be an integer between 1 and 10000".to_owned())?;
            if !(1..=10_000).contains(&n) {
                return Err("max_pages must be between 1 and 10000".to_owned());
            }
            settings.max_pages = n as usize;
        }
        if let Some(v) = obj.get("respect_robots") {
            settings.respect_robots = v
                .as_bool()
                .ok_or_else(|| "respect_robots must be a boolean".to_owned())?;
        }
        if let Some(v) = obj.get("check_include_external_links") {
            settings.check_include_external_links = v
                .as_bool()
                .ok_or_else(|| "check_include_external_links must be a boolean".to_owned())?;
        }
        if let Some(v) = obj.get("exclude_patterns") {
            settings.exclude_patterns = parse_string_list(v, "exclude_patterns", 1000, true)?;
        }
        if let Some(v) = obj.get("do_not_crawl_urls") {
            settings.do_not_crawl_urls = parse_string_list(v, "do_not_crawl_urls", 2000, true)?;
        }
        if let Some(v) = obj.get("force_crawl_urls") {
            settings.force_crawl_urls = parse_string_list(v, "force_crawl_urls", 1000, true)?;
        }
        if let Some(v) = obj.get("whitelisted_urls") {
            settings.whitelisted_urls = parse_string_list(v, "whitelisted_urls", 1000, false)?;
        }
        if let Some(v) = obj.get("types") {
            let list = parse_string_list(v, "types", usize::MAX, false)?;
            if list.is_empty() {
                return Err("types must contain at least 1 resource kind".to_owned());
            }
            // Kinds only a newer release offers are skipped before the limit, and none left keeps the default, like
            // Schema::knownValues in PHP.
            let known: Vec<String> = list
                .into_iter()
                .filter(|item| ResourceKind::from_config_str(item).is_some())
                .collect();
            if known.len() > 5 {
                return Err("types exceeds maximum of 5 items".to_owned());
            }
            if !known.is_empty() {
                settings.types = known;
            }
        }
        if let Some(v) = obj.get("new_links_only") {
            settings.new_links_only = v
                .as_bool()
                .ok_or_else(|| "new_links_only must be a boolean".to_owned())?;
        }

        Ok(settings)
    }

    pub fn resource_kinds(&self) -> HashSet<ResourceKind> {
        self.types
            .iter()
            .filter_map(|t| ResourceKind::from_config_str(t))
            .collect()
    }

    /// Combines legacy `exclude_patterns` and `do_not_crawl_urls`, matching `QueueCrawler::scopePatterns`.
    pub fn combined_excluded(&self) -> Vec<String> {
        let mut combined =
            Vec::with_capacity(self.exclude_patterns.len() + self.do_not_crawl_urls.len());
        combined.extend(self.exclude_patterns.iter().cloned());
        combined.extend(self.do_not_crawl_urls.iter().cloned());
        combined
    }

    /// Full settings map in exact PHP `BrokenLinksCheck::configSchema()` key order.
    pub fn to_full_map(&self) -> Map<String, Value> {
        let mut map = Map::new();
        map.insert("max_depth".to_owned(), Value::from(self.max_depth));
        map.insert("max_pages".to_owned(), Value::from(self.max_pages));
        map.insert(
            "respect_robots".to_owned(),
            Value::from(self.respect_robots),
        );
        map.insert(
            "check_include_external_links".to_owned(),
            Value::from(self.check_include_external_links),
        );
        map.insert("exclude_patterns".to_owned(), json!(self.exclude_patterns));
        map.insert(
            "do_not_crawl_urls".to_owned(),
            json!(self.do_not_crawl_urls),
        );
        map.insert("force_crawl_urls".to_owned(), json!(self.force_crawl_urls));
        map.insert("whitelisted_urls".to_owned(), json!(self.whitelisted_urls));
        map.insert("types".to_owned(), json!(self.types));
        map.insert(
            "new_links_only".to_owned(),
            Value::from(self.new_links_only),
        );
        map
    }

    /// Crawl-only settings excluding `whitelisted_urls` and `new_links_only`, preserving key order.
    pub fn to_crawl_fingerprint_value(&self) -> Value {
        let mut map = self.to_full_map();
        map.remove("whitelisted_urls");
        map.remove("new_links_only");
        Value::Object(map)
    }
}

fn parse_string_list(
    val: &Value,
    field: &str,
    max_items: usize,
    trim: bool,
) -> Result<Vec<String>, String> {
    let arr = val
        .as_array()
        .ok_or_else(|| format!("{field} must be a list of strings"))?;
    if arr.len() > max_items {
        return Err(format!("{field} exceeds maximum of {max_items} items"));
    }
    let mut out = Vec::with_capacity(arr.len());
    for item in arr {
        let s = item
            .as_str()
            .ok_or_else(|| format!("{field} items must be strings"))?;
        let candidate = if trim { s.trim() } else { s };
        if candidate.len() > 1024 {
            return Err(format!("{field} item exceeds 1024 bytes"));
        }
        out.push(candidate.to_owned());
    }
    Ok(out)
}

/// Computes `CrawlCollector`'s `config_fingerprint` HMAC-SHA256 using the primary app key.
pub fn compute_config_fingerprint(
    primary_key: &[u8; 32],
    settings: &CrawlSettings,
    crawler_headers: &[HeaderPair],
    runtime: &CrawlRuntimeConfig,
) -> Result<String, String> {
    let headers_val: Vec<Value> = crawler_headers
        .iter()
        .map(|h| {
            let mut obj = Map::new();
            obj.insert("name".to_owned(), Value::String(h.name.clone()));
            obj.insert("value".to_owned(), Value::String(h.value.clone()));
            Value::Object(obj)
        })
        .collect();
    let payload = Value::Array(vec![
        Value::from(HTML_SCAN_VERSION),
        settings.to_crawl_fingerprint_value(),
        Value::Array(headers_val),
        runtime.fingerprint_value(),
    ]);
    let encoded = php_json_encode(&payload)
        .map_err(|e| format!("failed to encode crawl config fingerprint: {e}"))?;
    hmac_sha256_hex(primary_key, encoded.as_bytes())
}

/// Computes `CrawlCollector::targetFingerprint` HMAC-SHA256 over the WHATWG ASCII URL.
pub fn compute_target_fingerprint(primary_key: &[u8; 32], url: &str) -> Result<String, String> {
    let parsed = Url::parse(url).map_err(|e| format!("invalid site URL for fingerprint: {e}"))?;
    hmac_sha256_hex(primary_key, parsed.as_str().as_bytes())
}

pub fn hmac_sha256_hex(key: &[u8; 32], message: &[u8]) -> Result<String, String> {
    let mut mac =
        HmacSha256::new_from_slice(key).map_err(|e| format!("HMAC initialization failed: {e}"))?;
    mac.update(message);
    Ok(hex::encode(mac.finalize().into_bytes()))
}

pub fn validate_whitelist_entries(entries: &[String]) -> bool {
    entries.iter().all(|e| CrawlWhitelist::valid(e, false))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn computes_deterministic_fingerprints_ignoring_whitelist_and_new_links_only() {
        let key = [0x41u8; 32];
        let runtime = CrawlRuntimeConfig::default();
        let a = CrawlSettings::default();
        let b = CrawlSettings {
            whitelisted_urls: vec!["https://example.com/ignored".to_owned()],
            new_links_only: true,
            ..Default::default()
        };

        let fp_a = compute_config_fingerprint(&key, &a, &[], &runtime).unwrap();
        let fp_b = compute_config_fingerprint(&key, &b, &[], &runtime).unwrap();
        assert_eq!(fp_a, fp_b);
        assert_eq!(fp_a.len(), 64);

        let c = CrawlSettings {
            max_depth: 3,
            ..Default::default()
        };
        let fp_c = compute_config_fingerprint(&key, &c, &[], &runtime).unwrap();
        assert_ne!(fp_a, fp_c);

        let tfp = compute_target_fingerprint(&key, "https://example.com").unwrap();
        let tfp_slash = compute_target_fingerprint(&key, "https://example.com/").unwrap();
        assert_eq!(tfp, tfp_slash);
        assert_eq!(tfp.len(), 64);
    }

    #[test]
    fn skips_resource_kinds_only_a_newer_release_offers() {
        let defaults = CrawlSettings::default();
        let mixed =
            CrawlSettings::from_config_value(&json!({ "types": ["newer_kind", "link"] })).unwrap();
        assert_eq!(mixed.types, vec!["link".to_owned()]);
        let unknown_only =
            CrawlSettings::from_config_value(&json!({ "types": ["newer_kind"] })).unwrap();
        assert_eq!(unknown_only.types, defaults.types);
        assert!(CrawlSettings::from_config_value(&json!({ "types": [] })).is_err());
        // The five-kind limit counts known kinds only, as PHP validates after Schema::knownValues.
        let all_known = ["link", "image", "script", "stylesheet", "og:image"];
        let six = CrawlSettings::from_config_value(
            &json!({ "types": ["link", "image", "script", "stylesheet", "og:image", "newer_kind"] }),
        )
        .unwrap();
        assert_eq!(six.types, all_known.map(str::to_owned).to_vec());
    }

    #[test]
    fn validates_runtime_env_bounds() {
        assert!(
            CrawlRuntimeConfig::from_lookup(
                |k| (k == "HEPTAPOD_CRAWL_TIMEOUT_SECONDS").then(|| "0".to_owned()),
                "1.0.0"
            )
            .is_err()
        );
        assert!(
            CrawlRuntimeConfig::from_lookup(
                |k| (k == "HEPTAPOD_CRAWL_MAX_STATUS_URLS").then(|| "25001".to_owned()),
                "1.0.0"
            )
            .is_err()
        );
        let ok = CrawlRuntimeConfig::from_lookup(
            |k| match k {
                "HEPTAPOD_CRAWL_TIMEOUT_SECONDS" => Some("600".to_owned()),
                "HEPTAPOD_CRAWL_MAX_STATUS_URLS" => Some("5000".to_owned()),
                _ => None,
            },
            "1.2.3",
        )
        .unwrap();
        assert_eq!(ok.timeout_seconds, 600);
        assert_eq!(ok.max_status_urls, 5000);
        assert!(ok.user_agent.contains("HeptapodBot/1.2.3"));
    }
}
