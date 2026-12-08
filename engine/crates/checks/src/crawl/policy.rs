use std::sync::OnceLock;

use chrono::DateTime;
use heptapod_core::{ConnectionFailureReason, FetchFailure, FetchFailureKind, TlsFailureReason};
use regex::Regex;
use url::Url;

use crate::automated_block::AutomatedCheckBlock;

/// Maps a link check result to a stored result label and decides Broken / Not verifiable / Unchecked.
pub struct LinkClassificationPolicy;

impl LinkClassificationPolicy {
    /// 2 added the persistent failure labels; labels of version 1 mean the same under version 2.
    pub const VERSION: i32 = 2;

    /// External failures promoted from Not verifiable to Broken once lasting >= 72h across consecutive crawls.
    pub const PERSISTENT_FAILURES: &'static [(&'static str, &'static str)] = &[
        ("dns_unresolved", "dns_unresolved_persistent"),
        ("tls_handshake_failed", "tls_handshake_failed_persistent"),
    ];

    pub const PERSISTENT_AFTER_SECONDS: i64 = 72 * 3600;

    /// Never counted as broken: the link was not checked.
    pub const UNCHECKED: &'static [&'static str] = &[
        "unchecked (timeout)",
        "unchecked (connect)",
        "unchecked (connection reset)",
    ];

    /// Never counted as broken, internal or external.
    pub const NOT_VERIFIABLE: &'static [&'static str] =
        &["bot_protection", "rate_limited", "private_target"];

    /// Not verifiable on external links; the same cause on an internal link stays broken.
    pub const EXTERNAL_NOT_VERIFIABLE: &'static [&'static str] = &[
        "login_required",
        "access_refused",
        "dns_unresolved",
        "tls_untrusted",
        "tls_handshake_failed",
        "cause_not_recorded",
    ];

    /// Stored external statuses that policy v1 treats as refusals when the original response is no longer available.
    pub const LEGACY_REFUSAL_STATUSES: &'static [u16] = &[401, 403, 405, 406, 999];

    /// Not verifiable because the site refused the automated request.
    pub const REFUSALS: &'static [&'static str] = &[
        "bot_protection",
        "rate_limited",
        "login_required",
        "access_refused",
    ];

    /// A longer Retry-After is not waited for: the link is not asked again.
    pub const MAX_RETRY_AFTER_SECONDS: i64 = 60;

    pub fn response_label(
        internal: bool,
        status: u16,
        headers: &[(String, Vec<String>)],
        body_prefix: &[u8],
    ) -> Option<String> {
        if !internal && matches!(status, 404 | 410) {
            return Some("request_failed".to_owned());
        }
        if let Some(block) = AutomatedCheckBlock::reason(Some(status), headers, body_prefix) {
            return Some(block.as_str().to_owned());
        }
        if status < 400 {
            return None;
        }
        if internal {
            return Some("request_failed".to_owned());
        }
        if status < 500 && Self::external_challenge(headers, body_prefix) {
            return Some("bot_protection".to_owned());
        }
        let label = match status {
            401 => {
                if Self::authentication_challenge(headers) {
                    "login_required"
                } else {
                    "access_refused"
                }
            }
            403 | 405 | 406 | 999 => "access_refused",
            _ => "request_failed",
        };
        Some(label.to_owned())
    }

    pub fn failure_label(failure: &FetchFailure) -> String {
        let label = match failure.kind {
            FetchFailureKind::Timeout => "unchecked (timeout)",
            FetchFailureKind::Connect => {
                if failure.connection_reason == Some(ConnectionFailureReason::Reset) {
                    "unchecked (connection reset)"
                } else {
                    "unchecked (connect)"
                }
            }
            FetchFailureKind::PrivateTarget => "private_target",
            FetchFailureKind::Dns => "dns_unresolved",
            FetchFailureKind::TooManyRedirects => "too_many_redirects",
            FetchFailureKind::Tls => match failure.tls_reason {
                Some(TlsFailureReason::Expired | TlsFailureReason::DateInvalid) => "tls_expired",
                Some(TlsFailureReason::NotYetValid) => "tls_not_yet_valid",
                Some(TlsFailureReason::NameMismatch) => "tls_name_mismatch",
                Some(TlsFailureReason::SelfSigned | TlsFailureReason::IncompleteChain) => {
                    "tls_untrusted"
                }
                Some(TlsFailureReason::Handshake) | None => "tls_handshake_failed",
            },
            _ => "request_failed",
        };
        label.to_owned()
    }

    /// Continues an external DNS or TLS handshake failure from the previous accepted snapshot.
    /// Returns `(label, failing_since, failing_days)`.
    pub fn failure_streak(
        internal: bool,
        label: Option<&str>,
        previous: Option<(&str, &str)>,
        observed_at: &str,
    ) -> (Option<String>, Option<String>, Option<i32>) {
        let failure = if internal {
            None
        } else {
            Self::persistent_failure(label)
        };
        let Some((new_label, persistent_label)) = failure else {
            return (label.map(str::to_owned), None, None);
        };
        let since = match previous {
            Some((prev_label, prev_since))
                if Self::persistent_failure(Some(prev_label)).map(|(n, _)| n)
                    == Some(new_label) =>
            {
                prev_since
            }
            _ => observed_at,
        };
        let seconds = match (
            DateTime::parse_from_rfc3339(since),
            DateTime::parse_from_rfc3339(observed_at),
        ) {
            (Ok(start), Ok(end)) => (end.timestamp() - start.timestamp()).max(0),
            _ => 0,
        };
        if seconds >= Self::PERSISTENT_AFTER_SECONDS {
            let days = (seconds / 86_400).min(i64::from(u16::MAX)) as i32;
            (
                Some(persistent_label.to_owned()),
                Some(since.to_owned()),
                Some(days),
            )
        } else {
            (Some(new_label.to_owned()), Some(since.to_owned()), None)
        }
    }

    fn persistent_failure(label: Option<&str>) -> Option<(&'static str, &'static str)> {
        let label = label?;
        Self::PERSISTENT_FAILURES
            .iter()
            .copied()
            .find(|&(new_lbl, persistent_lbl)| label == new_lbl || label == persistent_lbl)
    }

    /// Relabels a finding from a snapshot stored before VERSION 1 under the current policy.
    pub fn legacy_label(
        status: Option<u16>,
        label: Option<&str>,
        internal: bool,
    ) -> Option<String> {
        if let Some(lbl) = label
            && lbl != "request_failed"
        {
            return Some(lbl.to_owned());
        }
        let Some(status) = status else {
            return label.map(|_| "cause_not_recorded".to_owned());
        };
        if !internal && Self::LEGACY_REFUSAL_STATUSES.contains(&status) {
            Some("access_refused".to_owned())
        } else {
            label.map(str::to_owned)
        }
    }

    pub fn transient(
        status: Option<u16>,
        label: Option<&str>,
        retry_after_seconds: Option<i64>,
    ) -> bool {
        if Self::unchecked(label) {
            return true;
        }
        if matches!(status, Some(429 | 503)) {
            return matches!(label, None | Some("request_failed" | "rate_limited"))
                && retry_after_seconds.is_some_and(|s| s <= Self::MAX_RETRY_AFTER_SECONDS);
        }
        status.is_some_and(|s| (500..=599).contains(&s))
            && matches!(label, None | Some("request_failed"))
    }

    pub fn conclusive_retry(
        status: Option<u16>,
        label: Option<&str>,
        internal: bool,
        failure: Option<&FetchFailure>,
    ) -> bool {
        if failure.is_some() {
            return false;
        }
        let Some(status) = status else {
            return false;
        };
        (200..300).contains(&status)
            || (matches!(status, 404 | 410) && Self::broken(Some(status), label, internal))
    }

    pub fn unchecked(label: Option<&str>) -> bool {
        label.is_some_and(|l| Self::UNCHECKED.contains(&l))
    }

    pub fn not_verifiable(label: Option<&str>, internal: bool) -> bool {
        let Some(l) = label else {
            return false;
        };
        Self::NOT_VERIFIABLE.contains(&l)
            || (!internal && Self::EXTERNAL_NOT_VERIFIABLE.contains(&l))
    }

    pub fn broken(status: Option<u16>, label: Option<&str>, internal: bool) -> bool {
        !Self::unchecked(label)
            && !Self::not_verifiable(label, internal)
            && (status.is_none() || status.is_some_and(|s| s >= 400))
    }

    pub fn is_refusal(label: Option<&str>) -> bool {
        label.is_some_and(|l| Self::REFUSALS.contains(&l))
    }

    fn external_challenge(headers: &[(String, Vec<String>)], body_prefix: &[u8]) -> bool {
        let mut has_datadome_hdr = false;
        let mut server = String::new();
        let mut amzn_waf = String::new();
        let mut vercel_mitigated = String::new();

        for (name, values) in headers {
            let lower_name = name.to_ascii_lowercase();
            let joined = values.join(", ").to_ascii_lowercase();
            match lower_name.as_str() {
                "x-datadome" => has_datadome_hdr = true,
                "server" => {
                    if !server.is_empty() {
                        server.push_str(", ");
                    }
                    server.push_str(&joined);
                }
                "x-amzn-waf-action" => amzn_waf = joined,
                "x-vercel-mitigated" => vercel_mitigated = joined,
                _ => {}
            }
        }

        let body = String::from_utf8_lossy(body_prefix).to_ascii_lowercase();
        ((has_datadome_hdr || server.contains("datadome")) && body.contains("captcha-delivery.com"))
            || matches!(amzn_waf.as_str(), "captcha" | "challenge")
            || vercel_mitigated == "challenge"
            || body.contains("px-captcha")
            || body.contains("incapsula incident id")
    }

    fn authentication_challenge(headers: &[(String, Vec<String>)]) -> bool {
        headers
            .iter()
            .any(|(name, _)| name.eq_ignore_ascii_case("www-authenticate"))
    }
}

/// Classifies a bounded HTTP response without fetching or storing its contents (mirrors `HtmlPage.php`).
pub struct HtmlPage;

impl HtmlPage {
    pub const MAX_HTML_BYTES: usize = 2_097_152;

    pub fn unavailable_reason(
        status: Option<u16>,
        content_type: &str,
        _body: &str,
        requested_url: &str,
        final_url: &str,
    ) -> Result<Option<&'static str>, String> {
        if matches!(status, Some(401 | 403)) {
            return Ok(Some("authentication_required"));
        }
        let Some(code) = status else {
            return Ok(Some("http_status"));
        };
        if !(200..300).contains(&code) {
            return Ok(Some("http_status"));
        }
        let mime = content_type
            .split(';')
            .next()
            .unwrap_or("")
            .trim()
            .to_ascii_lowercase();
        if !matches!(mime.as_str(), "text/html" | "application/xhtml+xml") {
            return Ok(Some("non_html"));
        }
        let parsed = Url::parse(final_url)
            .map_err(|_| "HTML classification requires a valid final URL.".to_owned())?;
        let path = parsed.path();
        if !login_path_regex().is_match(path) {
            return Ok(None);
        }
        if requested_url != final_url {
            Ok(Some("login_redirect"))
        } else {
            Ok(Some("login_page"))
        }
    }
}

fn login_path_regex() -> &'static Regex {
    static RE: OnceLock<Regex> = OnceLock::new();
    RE.get_or_init(|| {
        Regex::new(r"(?i)/(?:login|log-in|signin|sign-in|wp-login\.php)(?:/|$)")
            .unwrap_or_else(|_| unreachable!("static regex"))
    })
}

#[cfg(test)]
mod tests {
    use super::*;

    fn hdr(pairs: &[(&str, &str)]) -> Vec<(String, Vec<String>)> {
        pairs
            .iter()
            .map(|(k, v)| ((*k).to_owned(), vec![(*v).to_owned()]))
            .collect()
    }

    #[test]
    fn classifies_external_401_403_and_vendor_challenges() {
        assert_eq!(
            LinkClassificationPolicy::response_label(
                false,
                401,
                &hdr(&[("WWW-Authenticate", "Bearer")]),
                b""
            )
            .as_deref(),
            Some("login_required")
        );
        assert_eq!(
            LinkClassificationPolicy::response_label(false, 401, &[], b"").as_deref(),
            Some("access_refused")
        );
        for status in [403, 405, 406, 999] {
            assert_eq!(
                LinkClassificationPolicy::response_label(false, status, &[], b"").as_deref(),
                Some("access_refused")
            );
        }
        assert_eq!(
            LinkClassificationPolicy::response_label(
                false,
                403,
                &hdr(&[("X-DataDome", "protected")]),
                b"https://geo.captcha-delivery.com/captcha/"
            )
            .as_deref(),
            Some("bot_protection")
        );
        assert_eq!(
            LinkClassificationPolicy::response_label(
                false,
                403,
                &hdr(&[("x-amzn-waf-action", "challenge")]),
                b""
            )
            .as_deref(),
            Some("bot_protection")
        );
        assert_eq!(
            LinkClassificationPolicy::response_label(
                false,
                403,
                &hdr(&[("x-vercel-mitigated", "challenge")]),
                b""
            )
            .as_deref(),
            Some("bot_protection")
        );
        assert_eq!(
            LinkClassificationPolicy::response_label(false, 403, &[], b"<div id=\"px-captcha\">")
                .as_deref(),
            Some("bot_protection")
        );
        // External 404/410 stay broken (request_failed) even with vendor headers.
        assert_eq!(
            LinkClassificationPolicy::response_label(
                false,
                404,
                &hdr(&[("x-vercel-mitigated", "challenge")]),
                b""
            )
            .as_deref(),
            Some("request_failed")
        );
    }

    #[test]
    fn promotes_external_dns_and_tls_handshake_after_72h() {
        let t0 = "2026-12-01T00:00:00+00:00";
        let t2 = "2026-12-03T23:59:59+00:00";
        let t3 = "2026-12-04T00:00:00+00:00";

        let (lbl0, since0, days0) =
            LinkClassificationPolicy::failure_streak(false, Some("dns_unresolved"), None, t0);
        assert_eq!(lbl0.as_deref(), Some("dns_unresolved"));
        assert_eq!(since0.as_deref(), Some(t0));
        assert_eq!(days0, None);

        let (lbl2, since2, days2) = LinkClassificationPolicy::failure_streak(
            false,
            Some("dns_unresolved"),
            Some(("dns_unresolved", t0)),
            t2,
        );
        assert_eq!(lbl2.as_deref(), Some("dns_unresolved"));
        assert_eq!(since2.as_deref(), Some(t0));
        assert_eq!(days2, None);

        let (lbl3, since3, days3) = LinkClassificationPolicy::failure_streak(
            false,
            Some("dns_unresolved"),
            Some(("dns_unresolved", t0)),
            t3,
        );
        assert_eq!(lbl3.as_deref(), Some("dns_unresolved_persistent"));
        assert_eq!(since3.as_deref(), Some(t0));
        assert_eq!(days3, Some(3));

        // Internal DNS failures do not track streaks (they are immediately broken).
        let (int_lbl, int_since, int_days) =
            LinkClassificationPolicy::failure_streak(true, Some("dns_unresolved"), None, t3);
        assert_eq!(int_lbl.as_deref(), Some("dns_unresolved"));
        assert_eq!(int_since, None);
        assert_eq!(int_days, None);
    }

    #[test]
    fn transient_and_conclusive_retry_rules_match_php() {
        assert!(LinkClassificationPolicy::transient(
            None,
            Some("unchecked (timeout)"),
            None
        ));
        assert!(LinkClassificationPolicy::transient(Some(502), None, None));
        assert!(LinkClassificationPolicy::transient(
            Some(503),
            Some("request_failed"),
            Some(30)
        ));
        assert!(!LinkClassificationPolicy::transient(
            Some(503),
            Some("request_failed"),
            None
        ));
        assert!(!LinkClassificationPolicy::transient(
            Some(429),
            Some("rate_limited"),
            Some(61)
        ));
        assert!(LinkClassificationPolicy::transient(
            Some(429),
            Some("rate_limited"),
            Some(60)
        ));

        assert!(LinkClassificationPolicy::conclusive_retry(
            Some(200),
            None,
            true,
            None
        ));
        assert!(LinkClassificationPolicy::conclusive_retry(
            Some(404),
            Some("request_failed"),
            false,
            None
        ));
        assert!(!LinkClassificationPolicy::conclusive_retry(
            Some(301),
            None,
            true,
            None
        ));
        assert!(!LinkClassificationPolicy::conclusive_retry(
            Some(500),
            Some("request_failed"),
            true,
            None
        ));
    }

    #[test]
    fn html_page_unavailable_reason_detects_login_and_non_html() {
        assert_eq!(
            HtmlPage::unavailable_reason(
                Some(200),
                "application/json",
                "{}",
                "https://example.com/",
                "https://example.com/"
            )
            .unwrap(),
            Some("non_html")
        );
        assert_eq!(
            HtmlPage::unavailable_reason(
                Some(200),
                "text/html; charset=utf-8",
                "",
                "https://example.com/",
                "https://example.com/wp-login.php"
            )
            .unwrap(),
            Some("login_redirect")
        );
        assert_eq!(
            HtmlPage::unavailable_reason(
                Some(200),
                "text/html",
                "",
                "https://example.com/login",
                "https://example.com/login"
            )
            .unwrap(),
            Some("login_page")
        );
        assert_eq!(
            HtmlPage::unavailable_reason(
                Some(401),
                "text/html",
                "",
                "https://example.com/",
                "https://example.com/"
            )
            .unwrap(),
            Some("authentication_required")
        );
    }
}
