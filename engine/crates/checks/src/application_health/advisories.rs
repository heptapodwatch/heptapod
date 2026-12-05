use chrono::{DateTime, NaiveDateTime, Utc};
use serde::{Deserialize, Serialize};
use serde_json::Value;
use url::Url;

/// The default component name of `spatie/security-advisories-health-check`.
pub const SECURITY_ADVISORIES_COMPONENT: &str = "SecurityAdvisories";

pub const MAX_ADVISORIES: usize = 1000;

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct SecurityAdvisoryData {
    pub package: String,
    pub advisory_id: String,
    pub title: String,
    pub link: String,
    pub cve: Option<String>,
    pub severity: Option<String>,
    pub affected_versions: String,
    pub reported_at: String,
    #[serde(skip)]
    pub reported_at_utc: DateTime<Utc>,
}

impl SecurityAdvisoryData {
    /// Parses `spatie/security-advisories-health-check` metadata
    /// (`{"vendor/package": [{title, link, cve?, severity?, affectedVersions, reportedAt}]}`).
    /// Returns an empty list if any package, entry, or bound fails validation.
    pub fn parse_spatie_meta(meta: &Value) -> Vec<Self> {
        let Some(packages) = meta.as_object() else {
            return Vec::new();
        };

        let mut advisories = Vec::new();
        for (package, entries_val) in packages {
            if !is_valid_composer_package(package) {
                return Vec::new();
            }
            let Some(entries) = entries_val.as_array() else {
                return Vec::new();
            };

            for entry in entries {
                if advisories.len() == MAX_ADVISORIES {
                    return Vec::new();
                }
                let Some(parsed) = parse_advisory_entry(package, entry) else {
                    return Vec::new();
                };
                advisories.push(parsed);
            }
        }

        advisories
    }
}

fn is_valid_composer_package(package: &str) -> bool {
    if package.len() > 255 {
        return false;
    }
    let Some((vendor, name)) = package.split_once('/') else {
        return false;
    };
    if name.contains('/') {
        return false;
    }
    is_valid_package_segment(vendor) && is_valid_package_segment(name)
}

fn is_valid_package_segment(segment: &str) -> bool {
    let bytes = segment.as_bytes();
    let Some(&first) = bytes.first() else {
        return false;
    };
    if !(first.is_ascii_lowercase() || first.is_ascii_digit()) {
        return false;
    }
    bytes[1..]
        .iter()
        .all(|&b| b.is_ascii_lowercase() || b.is_ascii_digit() || matches!(b, b'_' | b'.' | b'-'))
}

fn parse_advisory_entry(package: &str, entry: &Value) -> Option<SecurityAdvisoryData> {
    let obj = entry.as_object()?;
    let title = required_trimmed_string(obj.get("title"), 1000)?;
    let link = required_trimmed_string(obj.get("link"), 2048)?;
    if !is_valid_http_url(link) {
        return None;
    }
    let cve = optional_bounded_string(obj.get("cve"), 64)?;
    let severity = optional_bounded_string(obj.get("severity"), 32)?;
    let affected_versions = required_trimmed_string(obj.get("affectedVersions"), 1000)?;
    let reported_raw = obj.get("reportedAt")?.as_str()?;
    if reported_raw.contains('\0') {
        return None;
    }
    let naive = NaiveDateTime::parse_from_str(reported_raw, "%Y-%m-%d %H:%M:%S").ok()?;
    if naive.format("%Y-%m-%d %H:%M:%S").to_string() != reported_raw {
        return None;
    }
    let reported_at_utc = naive.and_utc();
    let reported_at = reported_at_utc
        .format("%Y-%m-%dT%H:%M:%S+00:00")
        .to_string();
    let advisory_id = cve.clone().unwrap_or_else(|| link.to_owned());

    Some(SecurityAdvisoryData {
        package: package.to_owned(),
        advisory_id,
        title: title.to_owned(),
        link: link.to_owned(),
        cve,
        severity,
        affected_versions: affected_versions.to_owned(),
        reported_at,
        reported_at_utc,
    })
}

fn required_trimmed_string(value: Option<&Value>, max_chars: usize) -> Option<&str> {
    let s = value?.as_str()?;
    if s.trim().is_empty() || s.chars().count() > max_chars {
        return None;
    }
    Some(s)
}

fn optional_bounded_string(value: Option<&Value>, max_chars: usize) -> Option<Option<String>> {
    match value {
        None | Some(Value::Null) => Some(None),
        Some(Value::String(s)) => {
            if s.trim().is_empty() || s.chars().count() <= max_chars {
                Some(Some(s.clone()))
            } else {
                None
            }
        }
        Some(_) => None,
    }
}

fn is_valid_http_url(raw: &str) -> bool {
    let Ok(parsed) = Url::parse(raw) else {
        return false;
    };
    matches!(parsed.scheme(), "http" | "https") && parsed.host_str().is_some()
}
