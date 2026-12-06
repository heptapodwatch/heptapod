use std::collections::BTreeMap;

use chrono::{DateTime, NaiveDate, NaiveDateTime, Utc};
use serde_json::{Map, Value};

use crate::domain::model::{DomainStatuses, WhoisServerSpec, format_iso8601_utc};
use crate::domain::psl::normalize_host_ascii;

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct ParsedDomainInfo {
    pub name: String,
    pub registrar: Option<String>,
    pub expires_at: Option<String>,
    pub registered_at: Option<String>,
    pub last_changed_at: Option<String>,
    pub last_updated_in_rdap_db_at: Option<String>,
    pub nameservers: Vec<String>,
    pub statuses: BTreeMap<String, bool>,
}

/// Parses an RDAP domain response JSON object into structured registration details
/// with `exact` UTC timestamps.
pub fn parse_rdap(raw: &Map<String, Value>) -> Result<Option<ParsedDomainInfo>, String> {
    let raw_name = raw
        .get("ldhName")
        .and_then(Value::as_str)
        .or_else(|| raw.get("unicodeName").and_then(Value::as_str));
    let Some(name_str) = raw_name.map(str::trim).filter(|s| !s.is_empty()) else {
        return Ok(None);
    };
    let name = normalize_host_ascii(name_str)
        .unwrap_or_else(|| name_str.trim_end_matches('.').to_ascii_lowercase());

    let statuses = DomainStatuses::normalize_value(raw.get("status"))?;

    let expires_at = extract_rdap_event_date(raw, "expiration")?;
    let registered_at = extract_rdap_event_date(raw, "registration")?;
    let last_changed_at = extract_rdap_event_date(raw, "last changed")?;
    let last_updated_in_rdap_db_at = extract_rdap_event_date(raw, "last update of RDAP database")?;

    let registrar = extract_rdap_registrar(raw);
    let nameservers = extract_rdap_nameservers(raw);

    Ok(Some(ParsedDomainInfo {
        name,
        registrar,
        expires_at,
        registered_at,
        last_changed_at,
        last_updated_in_rdap_db_at,
        nameservers,
        statuses,
    }))
}

pub fn extract_rdap_event_date(
    raw: &Map<String, Value>,
    action: &str,
) -> Result<Option<String>, String> {
    let Some(events_val) = raw.get("events") else {
        return Ok(None);
    };
    if events_val.is_null() {
        return Ok(None);
    }
    let Some(events) = events_val.as_array() else {
        return Err("RDAP events must be an array.".to_owned());
    };
    for event in events {
        let Some(obj) = event.as_object() else {
            return Err("RDAP event must be an object.".to_owned());
        };
        if obj.get("eventAction").and_then(Value::as_str) == Some(action) {
            let Some(date_str) = obj
                .get("eventDate")
                .and_then(Value::as_str)
                .filter(|s| !s.is_empty())
            else {
                return Err("RDAP event must carry a date.".to_owned());
            };
            let parsed = parse_rdap_timestamp(date_str)?;
            return Ok(Some(format_iso8601_utc(parsed)));
        }
    }
    Ok(None)
}

pub fn parse_rdap_timestamp(raw: &str) -> Result<DateTime<Utc>, String> {
    let trimmed = raw.trim();
    if let Ok(dt) = DateTime::parse_from_rfc3339(trimmed) {
        return Ok(dt.with_timezone(&Utc));
    }
    // Some registries emit space instead of T or omit colon in offset (+0000).
    let normalized = trimmed.replace(' ', "T");
    if let Ok(dt) = DateTime::parse_from_rfc3339(&normalized) {
        return Ok(dt.with_timezone(&Utc));
    }
    for fmt in [
        "%Y-%m-%dT%H:%M:%S%z",
        "%Y-%m-%dT%H:%M:%S%.f%z",
        "%Y-%m-%d %H:%M:%S%z",
    ] {
        if let Ok(dt) = DateTime::parse_from_str(trimmed, fmt) {
            return Ok(dt.with_timezone(&Utc));
        }
    }
    for fmt in [
        "%Y-%m-%dT%H:%M:%S",
        "%Y-%m-%dT%H:%M:%S%.f",
        "%Y-%m-%d %H:%M:%S",
    ] {
        if let Ok(ndt) = NaiveDateTime::parse_from_str(trimmed, fmt) {
            return Ok(ndt.and_utc());
        }
    }
    if let Ok(date) = NaiveDate::parse_from_str(trimmed, "%Y-%m-%d")
        && let Some(ndt) = date.and_hms_opt(0, 0, 0)
    {
        return Ok(ndt.and_utc());
    }
    Err(format!("Invalid RDAP event date: {trimmed}"))
}

fn extract_rdap_registrar(raw: &Map<String, Value>) -> Option<String> {
    let entities = raw.get("entities")?.as_array()?;
    for entity in entities {
        let Some(obj) = entity.as_object() else {
            continue;
        };
        let is_registrar = obj
            .get("roles")
            .and_then(Value::as_array)
            .is_some_and(|roles| roles.iter().any(|r| r.as_str() == Some("registrar")));
        if !is_registrar {
            continue;
        }
        if let Some(name) = extract_vcard_field(obj.get("vcardArray"), "fn")
            .or_else(|| extract_vcard_field(obj.get("vcardArray"), "org"))
        {
            return Some(name);
        }
    }
    None
}

fn extract_vcard_field(vcard_array: Option<&Value>, prop: &str) -> Option<String> {
    let arr = vcard_array?.as_array()?;
    let entries = arr.get(1)?.as_array()?;
    for entry in entries {
        let Some(fields) = entry.as_array() else {
            continue;
        };
        if fields.first().and_then(Value::as_str) != Some(prop) {
            continue;
        }
        if let Some(val) = fields.get(3) {
            if let Some(s) = val.as_str().map(str::trim).filter(|s| !s.is_empty()) {
                return Some(s.to_owned());
            }
            if let Some(parts) = val.as_array() {
                let joined: Vec<&str> = parts
                    .iter()
                    .filter_map(|p| p.as_str().map(str::trim).filter(|s| !s.is_empty()))
                    .collect();
                if !joined.is_empty() {
                    return Some(joined.join(" "));
                }
            }
        }
    }
    None
}

fn extract_rdap_nameservers(raw: &Map<String, Value>) -> Vec<String> {
    let mut out = Vec::new();
    if let Some(items) = raw.get("nameservers").and_then(Value::as_array) {
        for item in items {
            if let Some(host) = item
                .as_object()
                .and_then(|o| o.get("ldhName").or_else(|| o.get("unicodeName")))
                .and_then(Value::as_str)
            {
                let norm = host.trim().trim_end_matches('.').to_ascii_lowercase();
                if !norm.is_empty() {
                    out.push(norm);
                }
            }
        }
    }
    out.sort();
    out.dedup();
    out
}

/// Parses a plain-text WHOIS response into structured registration details
/// with day-precision (`YYYY-MM-DD`) dates matching `Klkvsk\Whoeasy\Parser\Whois\WhoisParser`.
pub fn parse_whois(raw: &str) -> Option<ParsedDomainInfo> {
    let mut domain_name: Option<String> = None;
    let mut registrar: Option<String> = None;
    let mut expires_at: Option<String> = None;
    let mut registered_at: Option<String> = None;
    let mut last_changed_at: Option<String> = None;
    let mut nameservers: Vec<String> = Vec::new();
    let mut raw_statuses: Vec<String> = Vec::new();

    #[derive(Clone, Copy, PartialEq, Eq)]
    enum Section {
        None,
        Registrar,
        Nameservers,
    }
    let mut section = Section::None;

    for raw_line in raw.lines() {
        let trimmed = raw_line.trim();
        if trimmed.is_empty() {
            section = Section::None;
            continue;
        }
        if trimmed.starts_with('%') || trimmed.starts_with('#') || trimmed.starts_with(">>>") {
            continue;
        }

        let is_indented = raw_line.starts_with(' ') || raw_line.starts_with('\t');

        if is_indented && section == Section::Nameservers && !trimmed.contains(':') {
            if let Some(host) = trimmed.split_whitespace().next() {
                let norm = host.trim_end_matches('.').to_ascii_lowercase();
                if norm.contains('.') {
                    nameservers.push(norm);
                }
            }
            continue;
        }

        let Some((raw_key, raw_val)) = trimmed.split_once(':') else {
            continue;
        };
        let key = raw_key.trim().to_ascii_lowercase();
        let val = raw_val.trim();

        if val.is_empty() {
            section = match key.as_str() {
                "registrar" | "sponsoring registrar" => Section::Registrar,
                "name servers" | "nameservers" | "name server" | "nserver" => Section::Nameservers,
                _ => Section::None,
            };
            continue;
        }

        if is_indented && section == Section::Registrar && key == "name" && registrar.is_none() {
            registrar = Some(val.to_owned());
            continue;
        }

        if !is_indented {
            section = Section::None;
        }

        match key.as_str() {
            "domain name" | "domain" => {
                if domain_name.is_none() {
                    let candidate = val.split_whitespace().next().unwrap_or("");
                    let norm = normalize_host_ascii(candidate)
                        .unwrap_or_else(|| candidate.trim_end_matches('.').to_ascii_lowercase());
                    if norm.contains('.') {
                        domain_name = Some(norm);
                    }
                }
            }
            "registrar" | "sponsoring registrar" | "registrar name" | "registrar organization" => {
                if registrar.is_none() && !val.eq_ignore_ascii_case("not disclosed") {
                    registrar = Some(val.to_owned());
                }
            }
            "registry expiry date"
            | "registrar registration expiration date"
            | "expiration date"
            | "expiry date"
            | "expires"
            | "expires on"
            | "expire"
            | "expire date"
            | "paid-till"
            | "renewal date"
            | "valid until"
            | "expiration time"
            | "registry expiry" => {
                if expires_at.is_none() {
                    expires_at = parse_whois_day(val);
                }
            }
            "creation date"
            | "created"
            | "created on"
            | "registered"
            | "registered on"
            | "registration date"
            | "domain registration date"
            | "registration time" => {
                if registered_at.is_none() {
                    registered_at = parse_whois_day(val);
                }
            }
            "updated date" | "last updated" | "last modified" | "modified" | "changed"
            | "last-modified" | "last-update" => {
                if last_changed_at.is_none() {
                    last_changed_at = parse_whois_day(val);
                }
            }
            "name server" | "nameserver" | "nserver" | "ns" | "dns" => {
                if let Some(host) = val.split_whitespace().next() {
                    let norm = host.trim_end_matches('.').to_ascii_lowercase();
                    if norm.contains('.') {
                        nameservers.push(norm);
                    }
                }
            }
            "domain status" | "status" | "state" => {
                raw_statuses.push(val.to_owned());
            }
            _ => {}
        }
    }

    let name = domain_name?;
    nameservers.sort();
    nameservers.dedup();
    let statuses = DomainStatuses::normalize_strings(&raw_statuses);

    Some(ParsedDomainInfo {
        name,
        registrar,
        expires_at,
        registered_at,
        last_changed_at,
        last_updated_in_rdap_db_at: None,
        nameservers,
        statuses,
    })
}

/// Extracts the calendar date (`YYYY-MM-DD`) from common WHOIS date formats without shifting
/// across timezone offsets (matching Whoeasy's day-precision behavior).
pub fn parse_whois_day(raw: &str) -> Option<String> {
    let trimmed = raw.trim();
    if trimmed.len() < 8 {
        return None;
    }

    // Fast path for leading ISO date `YYYY-MM-DD` (covers ISO-8601 with/without offset or tz abbrev).
    if let Some(prefix) = trimmed.get(..10) {
        if let Ok(date) = NaiveDate::parse_from_str(prefix, "%Y-%m-%d") {
            return Some(date.format("%Y-%m-%d").to_string());
        }
        if let Ok(date) = NaiveDate::parse_from_str(prefix, "%Y.%m.%d") {
            return Some(date.format("%Y-%m-%d").to_string());
        }
        if let Ok(date) = NaiveDate::parse_from_str(prefix, "%Y/%m/%d") {
            return Some(date.format("%Y-%m-%d").to_string());
        }
        if let Ok(date) = NaiveDate::parse_from_str(prefix, "%d.%m.%Y") {
            return Some(date.format("%Y-%m-%d").to_string());
        }
        if let Ok(date) = NaiveDate::parse_from_str(prefix, "%d/%m/%Y") {
            return Some(date.format("%Y-%m-%d").to_string());
        }
        if let Ok(date) = NaiveDate::parse_from_str(prefix, "%d-%m-%Y") {
            return Some(date.format("%Y-%m-%d").to_string());
        }
    }

    // DD-Mon-YYYY (e.g. "13-Aug-2028", "01-Jan-2028 00:00:00 UTC")
    if let Some(prefix11) = trimmed.get(..11) {
        if let Ok(date) = NaiveDate::parse_from_str(prefix11, "%d-%b-%Y") {
            return Some(date.format("%Y-%m-%d").to_string());
        }
        if let Ok(date) = NaiveDate::parse_from_str(prefix11, "%d %b %Y") {
            return Some(date.format("%Y-%m-%d").to_string());
        }
    }

    // Compact YYYYMMDD (e.g. nic.at / some ccTLDs)
    if trimmed.len() >= 8
        && trimmed.as_bytes()[..8].iter().all(u8::is_ascii_digit)
        && let Ok(date) = NaiveDate::parse_from_str(&trimmed[..8], "%Y%m%d")
    {
        return Some(date.format("%Y-%m-%d").to_string());
    }

    // Fallback: try first whitespace token or strip trailing timezone abbreviation
    let parts: Vec<&str> = trimmed.split_whitespace().collect();
    if parts.len() >= 3 {
        let joined3 = format!("{} {} {}", parts[0], parts[1], parts[2]);
        for fmt in ["%b %d %Y", "%B %d %Y", "%d %b %Y", "%d %B %Y"] {
            if let Ok(date) = NaiveDate::parse_from_str(&joined3, fmt) {
                return Some(date.format("%Y-%m-%d").to_string());
            }
        }
    }

    None
}

/// Resolves the authoritative WHOIS server (or HTTP-only marker) for a registrable domain.
pub fn resolve_whois_server(
    domain: &str,
    overrides: &BTreeMap<String, WhoisServerSpec>,
) -> Option<WhoisServerSpec> {
    let lower = domain.trim_end_matches('.').to_ascii_lowercase();
    let labels: Vec<&str> = lower.split('.').collect();
    if labels.len() < 2 {
        return None;
    }

    // Check most specific suffix first in overrides (supports both "co.uk" and ".co.uk").
    for start in 1..labels.len() {
        let suffix = labels[start..].join(".");
        if let Some(spec) = overrides
            .get(&suffix)
            .or_else(|| overrides.get(&format!(".{suffix}")))
        {
            return Some(spec.clone());
        }
    }

    let tld = *labels.last()?;
    builtin_whois_server(tld)
}

fn tcp(server: &str, query_format: Option<&str>) -> WhoisServerSpec {
    WhoisServerSpec::Tcp {
        server: server.to_owned(),
        query_format: query_format.map(ToOwned::to_owned),
    }
}

/// Built-in ICANN/ccTLD WHOIS server map matching `Klkvsk\Whoeasy\Registry\ServerRegistry`.
fn builtin_whois_server(tld: &str) -> Option<WhoisServerSpec> {
    Some(match tld {
        // HTTP-only WHOIS registries (unsupported by direct TCP WHOIS)
        "vn" => WhoisServerSpec::HttpOnly("https://whois.net.vn".to_owned()),
        "gr" => WhoisServerSpec::HttpOnly("https://grweb.ics.forth.gr/public/whois".to_owned()),
        "cy" => WhoisServerSpec::HttpOnly("https://www.nic.cy/en/whois".to_owned()),
        "es" => WhoisServerSpec::HttpOnly("https://www.dominios.es/es".to_owned()),
        "ph" => WhoisServerSpec::HttpOnly("https://whois.dot.ph".to_owned()),

        // Common gTLDs & ccTLDs
        "com" | "net" => tcp("whois.verisign-grs.com", Some("domain %s")),
        "org" => tcp("whois.publicinterestregistry.org", None),
        "io" | "sh" | "ac" => tcp("whois.nic.io", None),
        "at" => tcp("whois.nic.at", None),
        "eu" => tcp("whois.eu", None),
        "de" => tcp("whois.denic.de", Some("-T dn,ace %s")),
        "ch" => tcp("whois.nic.ch", None),
        "li" => tcp("whois.nic.li", None),
        "us" => tcp("whois.nic.us", None),
        "uk" => tcp("whois.nic.uk", None),
        "nl" => tcp("whois.domain-registry.nl", None),
        "fr" => tcp("whois.nic.fr", None),
        "it" => tcp("whois.nic.it", None),
        "be" => tcp("whois.dns.be", None),
        "se" => tcp("whois.iis.se", None),
        "nu" => tcp("whois.iis.nu", None),
        "no" => tcp("whois.norid.no", None),
        "dk" => tcp("whois.punktum.dk", None),
        "fi" => tcp("whois.fi", None),
        "pl" => tcp("whois.dns.pl", None),
        "cz" => tcp("whois.nic.cz", None),
        "sk" => tcp("whois.sk-nic.sk", None),
        "hu" => tcp("whois.nic.hu", None),
        "ro" => tcp("whois.rotld.ro", None),
        "bg" => tcp("whois.register.bg", None),
        "hr" => tcp("whois.dns.hr", None),
        "si" => tcp("whois.register.si", None),
        "lt" => tcp("whois.domreg.lt", None),
        "lv" => tcp("whois.nic.lv", None),
        "ee" => tcp("whois.tld.ee", None),
        "ie" => tcp("whois.weare.ie", None),
        "pt" => tcp("whois.dns.pt", None),
        "lu" => tcp("whois.dns.lu", None),
        "is" => tcp("whois.isnic.is", None),
        "au" => tcp("whois.auda.org.au", None),
        "nz" => tcp("whois.irs.net.nz", None),
        "ca" => tcp("whois.cira.ca", None),
        "jp" => tcp("whois.jprs.jp", Some("%s/e")),
        "cn" => tcp("whois.cnnic.cn", None),
        "kr" => tcp("whois.kr", None),
        "tw" => tcp("whois.twnic.net.tw", None),
        "hk" => tcp("whois.hkirc.hk", None),
        "sg" => tcp("whois.sgnic.sg", None),
        "in" => tcp("whois.nixiregistry.in", None),
        "br" => tcp("whois.registro.br", None),
        "mx" => tcp("whois.mx", None),
        "cl" => tcp("whois.nic.cl", None),
        "ar" => tcp("whois.nic.ar", None),
        "za" => tcp("whois.registry.net.za", None),
        "il" => tcp("whois.isoc.org.il", None),
        "tr" => tcp("whois.trabis.gov.tr", None),
        "ru" => tcp("whois.tcinet.ru", None),
        "ua" => tcp("whois.ua", None),
        "me" => tcp("whois.nic.me", None),
        "co" => tcp("whois.registry.co", None),
        "tv" => tcp("whois.nic.tv", None),
        "cc" => tcp("ccwhois.verisign-grs.com", None),
        "biz" => tcp("whois.nic.biz", None),
        "xyz" => tcp("whois.nic.xyz", None),
        "app" | "dev" | "page" | "new" | "how" | "soy" => tcp("whois.nic.google", None),
        "ai" => tcp("whois.nic.ai", None),
        "gg" => tcp("whois.gg", None),
        "je" => tcp("whois.je", None),
        "cloud" => tcp("whois.nic.cloud", None),
        "online" | "site" | "store" | "tech" | "space" | "website" => tcp("whois.nic.online", None),
        "watch" => tcp("whois.nic.watch", None),
        _ => return None,
    })
}

#[cfg(test)]
mod parser_regression_tests {
    use super::*;

    #[test]
    fn non_ascii_date_strings_do_not_panic_and_rdap_null_events_are_accepted() {
        // Multi-byte UTF-8 characters crossing byte offsets 10 and 11 must never panic.
        assert!(parse_whois_day("2026-01-äöü").is_none());
        assert!(parse_whois_day("äöüäöüäöüäöü").is_none());

        let rdap = serde_json::json!({
            "ldhName": "example.test",
            "events": null,
            "status": ["active"],
        });
        let map = rdap.as_object().unwrap();
        let parsed = parse_rdap(map)
            .expect("events: null must not error")
            .expect("rdap record must parse");
        assert!(parsed.expires_at.is_none());
    }
}
