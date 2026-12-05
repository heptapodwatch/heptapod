use std::collections::HashSet;
use std::sync::OnceLock;

use heptapod_http::TargetHost;
use url::Url;

const PSL_DATA: &str = include_str!("../../../../../resources/public_suffix_list.dat");

#[derive(Default)]
struct PublicSuffixRules {
    normal: HashSet<String>,
    wildcards: HashSet<String>,
    exceptions: HashSet<String>,
}

impl PublicSuffixRules {
    fn parse(raw: &str) -> Self {
        let mut rules = Self::default();
        for line in raw.lines() {
            let trimmed = line.trim();
            if trimmed.is_empty() || trimmed.starts_with("//") {
                continue;
            }
            let Some(token) = trimmed.split_whitespace().next() else {
                continue;
            };
            if let Some(rest) = token.strip_prefix('!') {
                if let Some(norm) = normalize_rule(rest) {
                    rules.exceptions.insert(norm);
                }
            } else if let Some(rest) = token.strip_prefix("*.") {
                if let Some(norm) = normalize_rule(rest) {
                    rules.wildcards.insert(norm);
                }
            } else if let Some(norm) = normalize_rule(token) {
                rules.normal.insert(norm);
            }
        }
        rules
    }

    /// Returns the known public suffix and registrable domain for an ASCII/IDNA host.
    /// Returns `None` when no rule in the PSL matches (unknown TLD or IP literal).
    fn resolve_known(&self, host: &str) -> Option<(String, Option<String>)> {
        let trimmed = host.trim_end_matches('.').to_ascii_lowercase();
        if trimmed.is_empty()
            || trimmed.starts_with('[')
            || trimmed.parse::<std::net::IpAddr>().is_ok()
        {
            return None;
        }
        let labels: Vec<&str> = trimmed.split('.').collect();
        if labels.iter().any(|l| l.is_empty()) {
            return None;
        }

        // PSL precedence: exception rules win first, then longest matching normal or wildcard rule.
        for start in 0..labels.len() {
            let candidate = labels[start..].join(".");
            if self.exceptions.contains(&candidate) {
                if start + 1 < labels.len() {
                    let suffix = labels[start + 1..].join(".");
                    let registrable = labels[start..].join(".");
                    return Some((suffix, Some(registrable)));
                }
                return None;
            }
        }

        let mut best_suffix_labels: Option<usize> = None;

        for start in 0..labels.len() {
            let candidate = labels[start..].join(".");
            let count = labels.len() - start;
            if self.normal.contains(&candidate)
                && best_suffix_labels.is_none_or(|best| count > best)
            {
                best_suffix_labels = Some(count);
            }
            if start > 0 && self.wildcards.contains(&candidate) {
                let wild_count = count + 1;
                if best_suffix_labels.is_none_or(|best| wild_count > best) {
                    best_suffix_labels = Some(wild_count);
                }
            }
        }

        let suffix_len = best_suffix_labels?;
        let suffix_start = labels.len() - suffix_len;
        let suffix = labels[suffix_start..].join(".");
        let registrable = if suffix_start >= 1 {
            Some(labels[suffix_start - 1..].join("."))
        } else {
            None
        };
        Some((suffix, registrable))
    }
}

fn normalize_rule(rule: &str) -> Option<String> {
    let lower = rule.to_ascii_lowercase();
    if lower.is_ascii() {
        return Some(lower);
    }
    match url::Host::parse(&lower).ok()? {
        url::Host::Domain(ascii) => Some(ascii),
        _ => None,
    }
}

fn rules() -> &'static PublicSuffixRules {
    static RULES: OnceLock<PublicSuffixRules> = OnceLock::new();
    RULES.get_or_init(|| PublicSuffixRules::parse(PSL_DATA))
}

/// Crawl coverage allows a registrable apex and its `www.` alias, never arbitrary sibling subdomains.
pub fn is_same_site_policy(site_url: &str, candidate_url: &str) -> bool {
    let Ok(site) = Url::parse(site_url) else {
        return false;
    };
    let Ok(candidate) = Url::parse(candidate_url) else {
        return false;
    };
    let site_scheme = site.scheme();
    let candidate_scheme = candidate.scheme();
    if !matches!(site_scheme, "http" | "https") || !matches!(candidate_scheme, "http" | "https") {
        return false;
    }

    let site_port = site
        .port()
        .unwrap_or(if site_scheme == "https" { 443 } else { 80 });
    let candidate_port =
        candidate
            .port()
            .unwrap_or(if candidate_scheme == "https" { 443 } else { 80 });
    let same_transport = candidate_scheme == site_scheme && candidate_port == site_port;
    let upgrade = site_scheme == "http"
        && site_port == 80
        && candidate_scheme == "https"
        && candidate_port == 443;
    if !same_transport && !upgrade {
        return false;
    }

    let Ok(site_host) = TargetHost::from_url(site_url) else {
        return false;
    };
    let Ok(candidate_host) = TargetHost::from_url(candidate_url) else {
        return false;
    };
    if candidate_host == site_host {
        return true;
    }

    let apex = site_host.strip_prefix("www.").unwrap_or(&site_host);
    let www_apex = format!("www.{apex}");
    if candidate_host != apex && candidate_host != www_apex {
        return false;
    }

    matches!(
        rules().resolve_known(apex),
        Some((_, Some(registrable))) if registrable == apex
    )
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn allows_apex_and_www_for_known_registrable_domain() {
        assert!(is_same_site_policy(
            "https://example.com/",
            "https://www.example.com/about"
        ));
        assert!(is_same_site_policy(
            "https://www.example.com/",
            "https://example.com/about"
        ));
        assert!(is_same_site_policy(
            "http://example.com/",
            "https://www.example.com/"
        ));
        assert!(is_same_site_policy(
            "https://example.co.uk/",
            "https://www.example.co.uk/"
        ));
    }

    #[test]
    fn rejects_downgrade_port_change_siblings_and_unknown_tld_www() {
        assert!(!is_same_site_policy(
            "https://example.com/",
            "http://example.com/"
        ));
        assert!(!is_same_site_policy(
            "https://example.com:8443/",
            "https://example.com/"
        ));
        assert!(!is_same_site_policy(
            "https://example.com/",
            "https://blog.example.com/"
        ));
        assert!(!is_same_site_policy(
            "https://sub.example.com/",
            "https://www.sub.example.com/"
        ));
        assert!(!is_same_site_policy(
            "https://site.test/",
            "https://www.site.test/"
        ));
        assert!(is_same_site_policy(
            "https://site.test/",
            "https://site.test/page"
        ));
    }

    #[test]
    fn handles_psl_exception_and_wildcard_rules() {
        // *.ck is a wildcard suffix with !www.ck exception.
        assert!(is_same_site_policy("https://www.ck/", "https://www.ck/a"));
        assert!(!is_same_site_policy(
            "https://foo.ck/",
            "https://www.foo.ck/"
        ));
        assert!(is_same_site_policy(
            "https://bar.foo.ck/",
            "https://www.bar.foo.ck/"
        ));
    }
}
