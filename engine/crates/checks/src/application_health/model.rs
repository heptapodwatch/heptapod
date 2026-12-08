use std::collections::HashSet;

use heptapod_core::SecretRedactor;
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};
use url::Url;

use crate::sitemap::{php_json_encode, sha256_hex};

/// Spatie security advisories v1.2 nests to depth 4; 8 accommodates structured metadata while
/// stopping deep nesting.
pub const MAX_META_DEPTH: usize = 8;

/// Total key/element entries across all components' metadata.
pub const MAX_META_ENTRIES: usize = 4000;

/// Per-component serialized metadata byte budget.
pub const MAX_META_BYTES: usize = 128 * 1024;

/// Aggregate serialized metadata byte budget across all components in one response.
pub const MAX_TOTAL_META_BYTES: usize = 128 * 1024;

/// Maximum JSON nesting depth matching PHP `json_validate($body, 64)`.
pub const MAX_JSON_DEPTH: usize = 64;

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct ApplicationHealthMetrics {
    pub succeeded: usize,
    pub warning: usize,
    pub failed: usize,
    pub finished_at: Option<i64>,
    pub response_time_in_seconds: Option<f64>,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct ApplicationHealthComponent {
    pub id: i64,
    pub name: String,
    pub label: String,
    pub status: String,
    #[serde(rename = "notificationMessage")]
    pub notification_message: String,
    #[serde(rename = "shortSummary")]
    pub short_summary: String,
    pub meta: Value,
    pub latest_result: String,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct ApplicationHealthEvidence {
    pub reason: Option<String>,
    pub http_status: Option<u16>,
    pub redirect_host: Option<String>,
    pub components: Vec<ApplicationHealthComponent>,
    pub failure_kind: Option<String>,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct StagedComponentSnapshot {
    pub id: i64,
    pub name: String,
    pub label: String,
    pub status: String,
    #[serde(rename = "notificationMessage")]
    pub notification_message: String,
    #[serde(rename = "shortSummary")]
    pub short_summary: String,
    pub meta: Value,
    pub latest_result: String,
    pub unresolved_result: Option<String>,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct StagedComponentRow {
    pub snapshot: StagedComponentSnapshot,
    pub change_identity: String,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct ComponentBaselineSnapshot {
    #[serde(default)]
    pub status: Option<String>,
    #[serde(default)]
    pub latest_result: Option<String>,
    #[serde(default)]
    pub unresolved_result: Option<String>,
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct ComponentBaseline {
    pub id: i64,
    pub change_identity: Option<String>,
    pub run_id: Option<i64>,
    pub snapshot: Option<ComponentBaselineSnapshot>,
}

#[derive(Debug, Clone, PartialEq)]
pub struct ValidatedCheckResultItem {
    pub name: String,
    pub label: String,
    pub status: String,
    pub notification_message: String,
    pub short_summary: String,
    pub meta: Value,
}

#[derive(Debug, Clone, PartialEq)]
pub struct ValidatedPayload {
    pub finished_at: i64,
    pub check_results: Vec<ValidatedCheckResultItem>,
}

/// Measures JSON nesting depth matching PHP `json_validate($body, 64)`.
pub fn json_nesting_depth(value: &Value) -> usize {
    match value {
        Value::Array(items) => {
            if items.is_empty() {
                2
            } else {
                1 + items.iter().map(json_nesting_depth).max().unwrap_or(1)
            }
        }
        Value::Object(map) => {
            if map.is_empty() {
                2
            } else {
                1 + map.values().map(json_nesting_depth).max().unwrap_or(1)
            }
        }
        _ => 1,
    }
}

/// Parses raw HTTP response bytes as UTF-8 JSON within `MAX_JSON_DEPTH`.
pub fn parse_bounded_json(body: &[u8]) -> Option<Value> {
    let text = std::str::from_utf8(body).ok()?;
    let value: Value = serde_json::from_str(text).ok()?;
    if json_nesting_depth(&value) > MAX_JSON_DEPTH {
        return None;
    }
    Some(value)
}

/// Validates a decoded Spatie/Oh Dear `CheckResults` payload, accepting both list and
/// numeric-keyed object shapes for `checkResults`.
pub fn validate_payload(root: &Value, max_components: usize) -> Option<ValidatedPayload> {
    let obj = root.as_object()?;

    let finished_at = obj
        .get("finishedAt")
        .and_then(Value::as_i64)
        .filter(|&ts| ts >= 1)?;

    let raw_results: Vec<&Value> = match obj.get("checkResults")? {
        Value::Array(items) => items.iter().collect(),
        Value::Object(map) => map.values().collect(),
        _ => return None,
    };

    if raw_results.len() > max_components {
        return None;
    }

    let mut seen_names: HashSet<&str> = HashSet::with_capacity(raw_results.len());
    let mut check_results = Vec::with_capacity(raw_results.len());

    for item in raw_results {
        let item_obj = item.as_object()?;
        for key in item_obj.keys() {
            if !matches!(
                key.as_str(),
                "name" | "label" | "status" | "notificationMessage" | "shortSummary" | "meta"
            ) {
                return None;
            }
        }

        let name = required_string(item_obj.get("name"), 255)?;
        if !seen_names.insert(name) {
            return None;
        }
        let status = required_string(item_obj.get("status"), 255)?;
        let label = optional_string(item_obj.get("label"), 255)?;
        let notification_message = optional_string(item_obj.get("notificationMessage"), 10_000)?;
        let short_summary = optional_string(item_obj.get("shortSummary"), 10_000)?;
        let meta = match item_obj.get("meta") {
            None => Value::Array(Vec::new()),
            Some(v @ (Value::Array(_) | Value::Object(_))) => v.clone(),
            Some(_) => return None,
        };

        check_results.push(ValidatedCheckResultItem {
            name: name.to_owned(),
            label: label.to_owned(),
            status: status.to_owned(),
            notification_message: notification_message.to_owned(),
            short_summary: short_summary.to_owned(),
            meta,
        });
    }

    Some(ValidatedPayload {
        finished_at,
        check_results,
    })
}

fn required_string(value: Option<&Value>, max_chars: usize) -> Option<&str> {
    let s = value?.as_str()?;
    if s.trim().is_empty() || s.chars().count() > max_chars {
        return None;
    }
    Some(s)
}

fn optional_string(value: Option<&Value>, max_chars: usize) -> Option<&str> {
    match value {
        None => Some(""),
        Some(Value::String(s)) if s.chars().count() <= max_chars => Some(s.as_str()),
        Some(_) => None,
    }
}

/// Checks per-component and aggregate metadata depth, entry count, and serialized byte bounds.
/// Returns `Some("invalid_payload")` on depth violation or `Some("response_too_large")` on entry
/// or byte budget violation.
pub fn check_meta_bounds(
    meta: &Value,
    total_entries: &mut usize,
    total_bytes: &mut usize,
) -> Option<&'static str> {
    if let Some(reason) = walk_meta_bounds(meta, 1, total_entries) {
        return Some(reason);
    }
    let bytes = php_json_encode(meta).len();
    *total_bytes = total_bytes.saturating_add(bytes);
    if bytes > MAX_META_BYTES || *total_bytes > MAX_TOTAL_META_BYTES {
        return Some("response_too_large");
    }
    None
}

fn walk_meta_bounds(
    value: &Value,
    depth: usize,
    total_entries: &mut usize,
) -> Option<&'static str> {
    if depth > MAX_META_DEPTH {
        return Some("invalid_payload");
    }
    match value {
        Value::Array(items) => {
            for item in items {
                *total_entries += 1;
                if *total_entries > MAX_META_ENTRIES {
                    return Some("response_too_large");
                }
                if matches!(item, Value::Array(_) | Value::Object(_))
                    && let Some(reason) = walk_meta_bounds(item, depth + 1, total_entries)
                {
                    return Some(reason);
                }
            }
        }
        Value::Object(map) => {
            for item in map.values() {
                *total_entries += 1;
                if *total_entries > MAX_META_ENTRIES {
                    return Some("response_too_large");
                }
                if matches!(item, Value::Array(_) | Value::Object(_))
                    && let Some(reason) = walk_meta_bounds(item, depth + 1, total_entries)
                {
                    return Some(reason);
                }
            }
        }
        _ => {}
    }
    None
}

pub fn component_change_identity(
    status: &str,
    notification_message: &str,
    short_summary: &str,
) -> String {
    let encoded = php_json_encode(&json!([status, notification_message, short_summary]));
    sha256_hex(encoded.as_bytes())
}

pub fn redact_text(text: &str, secrets: &[String], urls: &[String]) -> String {
    SecretRedactor::redact(text, secrets, urls)
        .chars()
        .take(255)
        .collect()
}

pub fn extract_redirect_host(
    headers: &[(String, Vec<String>)],
    result_url: &str,
) -> Option<String> {
    let location = headers
        .iter()
        .find(|(name, _)| name.eq_ignore_ascii_case("location"))
        .and_then(|(_, values)| values.first())
        .map(String::as_str)
        .unwrap_or("");

    let from_location = parse_url_host(location);
    from_location.or_else(|| parse_url_host(result_url))
}

fn parse_url_host(raw: &str) -> Option<String> {
    if raw.is_empty() {
        return None;
    }
    if raw.starts_with("//") {
        let with_scheme = format!("http:{raw}");
        return Url::parse(&with_scheme)
            .ok()
            .and_then(|u| u.host_str().map(ToOwned::to_owned));
    }
    Url::parse(raw)
        .ok()
        .and_then(|u| u.host_str().map(ToOwned::to_owned))
}
