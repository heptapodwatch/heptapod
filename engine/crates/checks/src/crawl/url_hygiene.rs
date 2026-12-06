use std::collections::HashSet;

use heptapod_core::SecretRedactor;
use regex::Regex;
use url::Url;

use crate::crawl::psl::is_same_site_policy;
use crate::crawl::types::{MAX_LINK_TEXT_BYTES, MAX_URL_BYTES, sha256_hex};

pub struct BrowserUrl;

impl BrowserUrl {
    pub fn is_email_protection(url: &str, site_url: &str) -> bool {
        let Some(target) = Self::policy_url(url) else {
            return false;
        };
        if target.path() != "/cdn-cgi/l/email-protection" {
            return false;
        }
        Self::is_same_site(url, site_url)
    }

    pub fn is_same_site(url: &str, site_url: &str) -> bool {
        let Some(site) = Self::policy_url(site_url) else {
            return false;
        };
        let Some(candidate) = Self::policy_url(url) else {
            return false;
        };
        is_same_site_policy(site.as_str(), candidate.as_str())
    }

    pub fn is_same_origin(a: &str, b: &str) -> bool {
        let (Ok(ua), Ok(ub)) = (Url::parse(a), Url::parse(b)) else {
            return false;
        };
        if !matches!(ua.scheme(), "http" | "https") || !matches!(ub.scheme(), "http" | "https") {
            return false;
        }
        let port_a = ua.port_or_known_default();
        let port_b = ub.port_or_known_default();
        ua.scheme() == ub.scheme()
            && port_a == port_b
            && ua
                .host_str()
                .zip(ub.host_str())
                .is_some_and(|(ha, hb)| ha.eq_ignore_ascii_case(hb))
    }

    fn policy_url(raw: &str) -> Option<Url> {
        let mut parsed = Url::parse(raw).ok()?;
        if !matches!(parsed.scheme(), "http" | "https") {
            return None;
        }
        parsed.set_username("").ok()?;
        parsed.set_password(None).ok()?;
        parsed.set_query(None);
        parsed.set_fragment(None);
        let ascii = parsed.as_str();
        if !is_valid_rfc3986_ascii(ascii) {
            return None;
        }
        Some(parsed)
    }

    /// Only the comparison form is encoded; stored evidence keeps the redaction mask readable.
    pub fn comparable_redacted(url: &str) -> String {
        url.replace("[redacted]", "%5Bredacted%5D")
    }

    /// Bound remote URL evidence to 400 UTF-8 bytes plus a hash that distinguishes truncated values.
    pub fn bounded_evidence_url(url: &str) -> String {
        if url.len() <= 400 {
            return url.to_owned();
        }
        let cut = utf8_byte_cut(url, 400);
        format!("{cut}#{}", sha256_hex(url))
    }

    /// Bound URL to `MAX_URL_BYTES` (8 KiB) before storing in findings.
    pub fn bounded_url(url: &str) -> String {
        if url.len() <= MAX_URL_BYTES {
            url.to_owned()
        } else {
            Self::bounded_evidence_url(url)
        }
    }

    /// Bound link text to `MAX_LINK_TEXT_BYTES` (1000 UTF-8 bytes) without splitting code points.
    pub fn bound_link_text(text: Option<&str>) -> Option<String> {
        let text = text?;
        if text.len() <= MAX_LINK_TEXT_BYTES {
            return Some(text.to_owned());
        }
        Some(utf8_byte_cut(text, MAX_LINK_TEXT_BYTES).to_owned())
    }

    /// The host of a `normalize()`d URL is an IP literal or a name a resolver can look up;
    /// underscores occur in real host names.
    pub fn has_host_name(normalized: &str) -> bool {
        let Ok(parsed) = Url::parse(normalized) else {
            return false;
        };
        let Some(host) = parsed.host_str() else {
            return false;
        };
        if host.starts_with('[') && host.ends_with(']') {
            return true;
        }
        if host.is_empty() || host.len() > 254 {
            return false;
        }
        let host_no_trailing = host.strip_suffix('.').unwrap_or(host);
        if host_no_trailing.is_empty() {
            return false;
        }
        host_no_trailing.split('.').all(|label| {
            !label.is_empty()
                && label.len() <= 63
                && label
                    .bytes()
                    .all(|b| b.is_ascii_alphanumeric() || b == b'-' || b == b'_')
        })
    }

    pub fn normalize(raw: &str, base: Option<&str>) -> Option<String> {
        let mut parsed = match base {
            Some(base_str) => {
                let base_url = Url::parse(base_str).ok()?;
                base_url.join(raw).ok()?
            }
            None => Url::parse(raw).ok()?,
        };
        if !matches!(parsed.scheme(), "http" | "https") {
            return None;
        }
        parsed.host_str()?;
        parsed.set_fragment(None);
        let ascii = parsed.as_str();
        // Evidence uses RFC 3986 URIs; WHATWG alone accepts malformed percent escapes.
        if !is_valid_rfc3986_ascii(ascii) {
            return None;
        }
        Some(ascii.to_owned())
    }

    pub fn strip_fragment(raw: &str) -> Option<String> {
        let mut parsed = Url::parse(raw).ok()?;
        parsed.set_fragment(None);
        Some(parsed.as_str().to_owned())
    }

    /// Strips userinfo and fragment from an already-normalized URL.
    pub fn safe_url(raw: &str) -> String {
        let Ok(mut parsed) = Url::parse(raw) else {
            return raw.to_owned();
        };
        let _ = parsed.set_username("");
        let _ = parsed.set_password(None);
        parsed.set_fragment(None);
        parsed.as_str().to_owned()
    }

    /// Returns whether the URL contains username or password credentials.
    pub fn has_userinfo(raw: &str) -> bool {
        Url::parse(raw)
            .is_ok_and(|parsed| !parsed.username().is_empty() || parsed.password().is_some())
    }

    /// Returns RFC 3986 `path[?query]` matching PHP `CrawlObserver::relative()`.
    pub fn relative(raw: &str) -> String {
        let Ok(parsed) = Url::parse(raw) else {
            return raw.to_owned();
        };
        match parsed.query() {
            Some(q) => format!("{}?{q}", parsed.path()),
            None => parsed.path().to_owned(),
        }
    }

    /// Returns authority (`host[:port]`) for retry-pass host grouping.
    pub fn authority(raw: &str) -> String {
        let Ok(parsed) = Url::parse(raw) else {
            return String::new();
        };
        let host = parsed.host_str().unwrap_or("");
        match parsed.port() {
            Some(port) => format!("{host}:{port}"),
            None => host.to_owned(),
        }
    }

    /// An origin's empty path is `/`; other paths keep their trailing slash.
    pub fn page_key(raw: &str) -> String {
        let lower_prefix_end = if raw
            .as_bytes()
            .get(..8)
            .is_some_and(|p| p.eq_ignore_ascii_case(b"https://"))
        {
            8
        } else if raw
            .as_bytes()
            .get(..7)
            .is_some_and(|p| p.eq_ignore_ascii_case(b"http://"))
        {
            7
        } else {
            return raw.to_owned();
        };
        let rest = &raw[lower_prefix_end..];
        let sep = rest.find(['/', '?', '#']);
        match sep {
            None => format!("{raw}/"),
            Some(idx) if rest.as_bytes()[idx] == b'/' => raw.to_owned(),
            Some(idx) => {
                let split_at = lower_prefix_end + idx;
                format!("{}/{}", &raw[..split_at], &raw[split_at..])
            }
        }
    }
}

/// UTF-8 safe byte truncation matching PHP `mb_strcut($s, 0, $max, 'UTF-8')`.
pub fn utf8_byte_cut(s: &str, max_bytes: usize) -> &str {
    if s.len() <= max_bytes {
        return s;
    }
    let mut end = max_bytes;
    while end > 0 && !s.is_char_boundary(end) {
        end -= 1;
    }
    &s[..end]
}

fn is_valid_rfc3986_ascii(s: &str) -> bool {
    let bytes = s.as_bytes();
    let mut i = 0;
    while i < bytes.len() {
        let b = bytes[i];
        if b <= 0x20 || b >= 0x7F {
            return false;
        }
        if b == b'%' {
            if i + 2 >= bytes.len()
                || !bytes[i + 1].is_ascii_hexdigit()
                || !bytes[i + 2].is_ascii_hexdigit()
            {
                return false;
            }
            i += 3;
            continue;
        }
        if matches!(
            b,
            b'<' | b'>' | b'"' | b'{' | b'}' | b'|' | b'\\' | b'^' | b'`'
        ) {
            return false;
        }
        i += 1;
    }
    true
}

#[derive(Debug, Clone)]
pub struct CrawlWhitelist {
    exact: HashSet<String>,
    patterns: Vec<Regex>,
    pub ignored_invalid: bool,
}

impl CrawlWhitelist {
    pub fn new(entries: &[String]) -> Self {
        let mut exact = HashSet::new();
        let mut patterns = Vec::new();
        let mut ignored_invalid = false;

        for entry in entries {
            if !Self::valid(entry, false) {
                ignored_invalid = true;
                continue;
            }
            if entry.contains('*') {
                let normalized = normalize_pattern(entry);
                let regex_src = format!(
                    "(?s)\\A{}\\z",
                    regex::escape(&normalized).replace("\\*", ".*")
                );
                if let Ok(re) = Regex::new(&regex_src) {
                    patterns.push(re);
                } else {
                    ignored_invalid = true;
                }
            } else if let Some(canonical) = Self::canonical(entry) {
                exact.insert(canonical);
            }
        }

        Self {
            exact,
            patterns,
            ignored_invalid,
        }
    }

    pub fn redact(entries: &[String], secrets: &[String], site_url: &str) -> Vec<String> {
        let urls = [site_url.to_owned()];
        entries
            .iter()
            .map(|url| {
                BrowserUrl::comparable_redacted(&SecretRedactor::redact(url, secrets, &urls))
            })
            .collect()
    }

    pub fn valid(entry: &str, allow_legacy: bool) -> bool {
        if entry.is_empty()
            || entry != entry.trim()
            || entry.len() > 1024
            || entry.bytes().any(|b| b <= 0x1F || b == 0x7F)
        {
            return false;
        }
        if allow_legacy || entry.contains('*') {
            return true;
        }
        let Some(normalized) = BrowserUrl::normalize(entry, None) else {
            return false;
        };
        Url::parse(&normalized)
            .is_ok_and(|u| matches!(u.scheme(), "http" | "https") && u.host_str().is_some())
    }

    pub fn matches(&self, url: &str) -> bool {
        self.match_kind(url).is_some()
    }

    /// A pattern wins over an exact entry: removing the exact entry would not restore the finding.
    pub fn match_kind(&self, url: &str) -> Option<&'static str> {
        if self.exact.is_empty() && self.patterns.is_empty() {
            return None;
        }
        let normalized = BrowserUrl::normalize(&BrowserUrl::comparable_redacted(url), None)?;
        let canonical = trim_path(&normalized);
        for pattern in &self.patterns {
            if pattern.is_match(&normalized)
                || (normalized != canonical && pattern.is_match(&canonical))
            {
                return Some("pattern");
            }
        }
        if self.exact.contains(&canonical) {
            Some("exact")
        } else {
            None
        }
    }

    pub fn canonical(url: &str) -> Option<String> {
        let normalized = BrowserUrl::normalize(url, None)?;
        Some(trim_path(&normalized))
    }
}

fn normalize_pattern(pattern: &str) -> String {
    if let Some(normalized) = BrowserUrl::normalize(pattern, None) {
        return normalized;
    }
    // A leading wildcard need not be a URL, but its path and query still use URL encoding.
    let without_fragment = pattern.split('#').next().unwrap_or(pattern);
    if let Some(rest) = without_fragment.strip_prefix("*://") {
        let probe = format!("http://{rest}");
        if let Ok(parsed) = Url::parse(&probe)
            && let Some(stripped) = parsed.as_str().strip_prefix("http://")
        {
            return format!("*://{stripped}");
        }
    }
    without_fragment.replace(' ', "%20")
}

fn trim_path(normalized: &str) -> String {
    let Ok(mut parsed) = Url::parse(normalized) else {
        return normalized.to_owned();
    };
    let trimmed = parsed.path().trim_end_matches('/');
    let new_path = if trimmed.is_empty() { "/" } else { trimmed };
    if new_path != parsed.path() {
        let owned = new_path.to_owned();
        parsed.set_path(&owned);
    }
    parsed.as_str().to_owned()
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn normalizes_spaces_and_unicode_and_rejects_malformed_percent_escapes() {
        assert_eq!(
            BrowserUrl::normalize("/section/Some Title _ 1996/", Some("http://fixtures.test/"))
                .as_deref(),
            Some("http://fixtures.test/section/Some%20Title%20_%201996/")
        );
        assert_eq!(
            BrowserUrl::normalize("https://bücher.example/page#sec", None).as_deref(),
            Some("https://xn--bcher-kva.example/page")
        );
        assert_eq!(BrowserUrl::normalize("https://example.com/%ZZ", None), None);
        assert_eq!(
            BrowserUrl::normalize("mailto:user@example.com", Some("https://example.com/")),
            None
        );
    }

    #[test]
    fn whitelist_matches_exact_and_wildcard_and_prefers_pattern() {
        let wl = CrawlWhitelist::new(&[
            "http://fixtures.test/section/Missing Title/".to_owned(),
            "*://fixtures.test/archive/*/image.png?edition=1".to_owned(),
        ]);
        assert!(!wl.ignored_invalid);
        assert_eq!(
            wl.match_kind("http://fixtures.test/section/Missing%20Title/"),
            Some("exact")
        );
        assert_eq!(
            wl.match_kind("http://fixtures.test/section/Missing%20Title"),
            Some("exact")
        );
        assert_eq!(
            wl.match_kind("https://fixtures.test/archive/2026/11/image.png?edition=1"),
            Some("pattern")
        );
        // Retired single-character `?` and `[0-9]` are literal, not wildcards.
        let retired = CrawlWhitelist::new(&[
            "*/images/photo?.jpg".to_owned(),
            "*/images/photo[0-9].jpg".to_owned(),
        ]);
        assert!(!retired.matches("https://example.com/images/photo1.jpg"));
    }

    #[test]
    fn bounded_evidence_url_truncates_utf8_safely_with_hash() {
        let long = format!("https://example.com/{}", "ä".repeat(250));
        let bounded = BrowserUrl::bounded_evidence_url(&long);
        let (prefix, hash) = bounded.split_once('#').expect("hash suffix");
        assert!(prefix.len() <= 400);
        assert_eq!(hash.len(), 64);
    }

    #[test]
    fn email_protection_only_matches_same_site() {
        assert!(BrowserUrl::is_email_protection(
            "https://example.com/cdn-cgi/l/email-protection#abc",
            "https://example.com/"
        ));
        assert!(!BrowserUrl::is_email_protection(
            "https://other.com/cdn-cgi/l/email-protection",
            "https://example.com/"
        ));
    }
}
