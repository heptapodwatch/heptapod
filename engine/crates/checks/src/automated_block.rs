use std::collections::HashMap;
use std::sync::OnceLock;

use regex::Regex;
use serde::{Deserialize, Serialize};

pub const BODY_PREFIX_BYTES: usize = 16_384;

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum AutomatedCheckBlockReason {
    RateLimited,
    BotProtection,
}

impl AutomatedCheckBlockReason {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::RateLimited => "rate_limited",
            Self::BotProtection => "bot_protection",
        }
    }
}

struct BlockPatterns {
    cf_interstitial_title: Option<Regex>,
    cf_waf_title: Option<Regex>,
    akamai_reference: Option<Regex>,
    sucuri_title: Option<Regex>,
    sucuri_heading: Option<Regex>,
}

fn patterns() -> &'static BlockPatterns {
    static PATTERNS: OnceLock<BlockPatterns> = OnceLock::new();
    PATTERNS.get_or_init(|| BlockPatterns {
        cf_interstitial_title: Regex::new(r"<title[^>]*>\s*just a moment\.\.\.\s*</title>").ok(),
        cf_waf_title: Regex::new(
            r"<title[^>]*>\s*attention required!\s*\|\s*cloudflare\s*</title>",
        )
        .ok(),
        akamai_reference: Regex::new(r"reference\s*#\s*[^\s<>]+").ok(),
        sucuri_title: Regex::new(
            r"<title[^>]*>\s*access denied - sucuri website firewall\s*</title>",
        )
        .ok(),
        sucuri_heading: Regex::new(
            r"<h1[^>]*>\s*(?:access denied - )?sucuri website firewall\s*</h1>",
        )
        .ok(),
    })
}

fn matches_pattern(pattern: Option<&Regex>, text: &str) -> bool {
    pattern.is_some_and(|re| re.is_match(text))
}

/// Explicit vendor evidence only; a plain forbidden response remains a normal status failure.
pub struct AutomatedCheckBlock;

impl AutomatedCheckBlock {
    pub const BODY_PREFIX_BYTES: usize = BODY_PREFIX_BYTES;

    pub fn reason(
        status: Option<u16>,
        headers: &[(String, Vec<String>)],
        body: &[u8],
    ) -> Option<AutomatedCheckBlockReason> {
        let status = status?;
        if !(400..=599).contains(&status) {
            return None;
        }
        if status == 429 {
            return Some(AutomatedCheckBlockReason::RateLimited);
        }

        let mut normalized: HashMap<String, Vec<&str>> = HashMap::new();
        for (name, values) in headers {
            let entry = normalized.entry(name.to_ascii_lowercase()).or_default();
            for value in values {
                entry.push(value.as_str());
            }
        }
        let header_lower = |name: &str| -> String {
            normalized
                .get(name)
                .map(|vals| vals.join(", ").to_ascii_lowercase())
                .unwrap_or_default()
        };

        let prefix_len = body.len().min(Self::BODY_PREFIX_BYTES);
        let prefix = String::from_utf8_lossy(&body[..prefix_len]).to_ascii_lowercase();
        let server = header_lower("server");
        let cf_mitigated = header_lower("cf-mitigated");
        let re = patterns();

        // Cloudflare documents cf-mitigated: challenge; cf-chl is its challenge markup.
        if cf_mitigated == "challenge" || prefix.contains("cf-chl") {
            return Some(AutomatedCheckBlockReason::BotProtection);
        }

        // Cloudflare's interstitial title is evidence only together with its server header.
        if server.contains("cloudflare")
            && matches_pattern(re.cf_interstitial_title.as_ref(), &prefix)
        {
            return Some(AutomatedCheckBlockReason::BotProtection);
        }

        // Cloudflare WAF block pages can omit the cf-mitigated header.
        if status == 403
            && server.contains("cloudflare")
            && (matches_pattern(re.cf_waf_title.as_ref(), &prefix)
                || prefix.contains("cf-error-details"))
        {
            return Some(AutomatedCheckBlockReason::BotProtection);
        }

        // Akamai's 403 Access Denied page identifies the block with a Reference # and AkamaiGHost.
        if status == 403
            && server.contains("akamaighost")
            && prefix.contains("access denied")
            && matches_pattern(re.akamai_reference.as_ref(), &prefix)
        {
            return Some(AutomatedCheckBlockReason::BotProtection);
        }

        // Sucuri block pages, not proxy metadata.
        let sucuri_title = matches_pattern(re.sucuri_title.as_ref(), &prefix);
        let sucuri_heading = matches_pattern(re.sucuri_heading.as_ref(), &prefix)
            && prefix.contains("your support id is");
        if status == 403 && (sucuri_title || sucuri_heading) {
            return Some(AutomatedCheckBlockReason::BotProtection);
        }

        // Imperva's 403 block page reports an Incapsula incident ID.
        if status == 403 && prefix.contains("incapsula incident id") {
            return Some(AutomatedCheckBlockReason::BotProtection);
        }

        None
    }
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
    fn ignores_non_error_statuses_even_with_vendor_markers() {
        assert_eq!(
            AutomatedCheckBlock::reason(
                Some(200),
                &hdr(&[("cf-mitigated", "challenge"), ("Server", "cloudflare")]),
                b"<title>Just a moment...</title> cf-chl"
            ),
            None
        );
        assert_eq!(AutomatedCheckBlock::reason(None, &[], b"cf-chl"), None);
        assert_eq!(AutomatedCheckBlock::reason(Some(302), &[], b"cf-chl"), None);
    }

    #[test]
    fn detects_rate_limited_on_429() {
        assert_eq!(
            AutomatedCheckBlock::reason(Some(429), &[], b"Too Many Requests"),
            Some(AutomatedCheckBlockReason::RateLimited)
        );
    }

    #[test]
    fn detects_cloudflare_challenge_and_waf_variants() {
        assert_eq!(
            AutomatedCheckBlock::reason(Some(403), &hdr(&[("CF-Mitigated", "Challenge")]), b""),
            Some(AutomatedCheckBlockReason::BotProtection)
        );
        assert_eq!(
            AutomatedCheckBlock::reason(
                Some(503),
                &[],
                b"<script src=\"/cdn-cgi/cf-chl\"></script>"
            ),
            Some(AutomatedCheckBlockReason::BotProtection)
        );
        assert_eq!(
            AutomatedCheckBlock::reason(
                Some(403),
                &hdr(&[("Server", "cloudflare")]),
                b"<html><head><title>Just a moment...</title></head></html>"
            ),
            Some(AutomatedCheckBlockReason::BotProtection)
        );
        assert_eq!(
            AutomatedCheckBlock::reason(
                Some(403),
                &hdr(&[("Server", "nginx")]),
                b"<html><head><title>Just a moment...</title></head></html>"
            ),
            None
        );
        assert_eq!(
            AutomatedCheckBlock::reason(
                Some(403),
                &hdr(&[("Server", "cloudflare")]),
                b"<title>Attention Required! | Cloudflare</title>"
            ),
            Some(AutomatedCheckBlockReason::BotProtection)
        );
        assert_eq!(
            AutomatedCheckBlock::reason(
                Some(403),
                &hdr(&[("Server", "cloudflare")]),
                b"<div id=\"cf-error-details\">blocked</div>"
            ),
            Some(AutomatedCheckBlockReason::BotProtection)
        );
    }

    #[test]
    fn detects_akamai_sucuri_and_imperva_403_blocks() {
        assert_eq!(
            AutomatedCheckBlock::reason(
                Some(403),
                &hdr(&[("Server", "AkamaiGHost")]),
                b"<H1>Access Denied</H1>Reference #18.abc123.1700000000.1a2b"
            ),
            Some(AutomatedCheckBlockReason::BotProtection)
        );
        assert_eq!(
            AutomatedCheckBlock::reason(
                Some(403),
                &[],
                b"<title>Access Denied - Sucuri Website Firewall</title>"
            ),
            Some(AutomatedCheckBlockReason::BotProtection)
        );
        assert_eq!(
            AutomatedCheckBlock::reason(
                Some(403),
                &[],
                b"<h1>Sucuri Website Firewall</h1><p>Your support ID is: 12345</p>"
            ),
            Some(AutomatedCheckBlockReason::BotProtection)
        );
        assert_eq!(
            AutomatedCheckBlock::reason(
                Some(403),
                &[],
                b"Request unsuccessful. Incapsula incident ID: 999000111"
            ),
            Some(AutomatedCheckBlockReason::BotProtection)
        );
        assert_eq!(
            AutomatedCheckBlock::reason(Some(403), &[], b"Plain 403 Forbidden"),
            None
        );
    }

    #[test]
    fn truncates_inspection_to_16384_byte_prefix() {
        let mut body = vec![b'a'; BODY_PREFIX_BYTES];
        body.extend_from_slice(b"cf-chl");
        assert_eq!(AutomatedCheckBlock::reason(Some(403), &[], &body), None);
    }
}
