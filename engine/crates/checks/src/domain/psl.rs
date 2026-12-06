use std::collections::HashSet;
use std::net::IpAddr;
use std::sync::OnceLock;

const BUNDLED_PSL: &str = include_str!("../../../../../resources/public_suffix_list.dat");
const BEGIN_ICANN: &str = "// ===BEGIN ICANN DOMAINS===";
const END_ICANN: &str = "// ===END ICANN DOMAINS===";
const BEGIN_PRIVATE: &str = "// ===BEGIN PRIVATE DOMAINS===";
const END_PRIVATE: &str = "// ===END PRIVATE DOMAINS===";

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct ResolvedDomain {
    pub registrable: String,
    pub suffix: String,
    pub tld: String,
}

#[derive(Default)]
struct RuleSet {
    normal: HashSet<String>,
    wildcards: HashSet<String>,
    exceptions: HashSet<String>,
}

impl RuleSet {
    fn insert(&mut self, token: &str) {
        if let Some(rest) = token.strip_prefix('!') {
            if let Some(norm) = normalize_rule(rest) {
                self.exceptions.insert(norm);
            }
        } else if let Some(rest) = token.strip_prefix("*.") {
            if let Some(norm) = normalize_rule(rest) {
                self.wildcards.insert(norm);
            }
        } else if let Some(norm) = normalize_rule(token) {
            self.normal.insert(norm);
        }
    }

    fn match_suffix_len(&self, labels: &[&str]) -> Option<usize> {
        for start in 0..labels.len() {
            let candidate = labels[start..].join(".");
            if self.exceptions.contains(&candidate) {
                return if start + 1 < labels.len() {
                    Some(labels.len() - (start + 1))
                } else {
                    None
                };
            }
        }

        let mut best: Option<usize> = None;
        for start in 0..labels.len() {
            let candidate = labels[start..].join(".");
            let count = labels.len() - start;
            if self.normal.contains(&candidate) && best.is_none_or(|b| count > b) {
                best = Some(count);
            }
            if start > 0 && self.wildcards.contains(&candidate) {
                let wild_count = count + 1;
                if best.is_none_or(|b| wild_count > b) {
                    best = Some(wild_count);
                }
            }
        }
        best
    }
}

pub struct PublicSuffixList {
    icann: RuleSet,
    all: RuleSet,
}

impl PublicSuffixList {
    pub fn bundled() -> &'static Self {
        static LIST: OnceLock<PublicSuffixList> = OnceLock::new();
        LIST.get_or_init(|| Self::parse(BUNDLED_PSL))
    }

    pub fn parse(raw: &str) -> Self {
        #[derive(Clone, Copy, PartialEq, Eq)]
        enum Section {
            Unknown,
            Icann,
            Private,
        }

        let mut section = Section::Unknown;
        let mut icann = RuleSet::default();
        let mut all = RuleSet::default();

        for line in raw.lines() {
            let trimmed = line.trim();
            if trimmed == BEGIN_ICANN {
                section = Section::Icann;
                continue;
            }
            if trimmed == END_ICANN {
                section = Section::Unknown;
                continue;
            }
            if trimmed == BEGIN_PRIVATE {
                section = Section::Private;
                continue;
            }
            if trimmed == END_PRIVATE {
                section = Section::Unknown;
                continue;
            }
            if trimmed.is_empty() || trimmed.starts_with("//") {
                continue;
            }
            let Some(token) = trimmed.split_whitespace().next() else {
                continue;
            };
            all.insert(token);
            if section == Section::Icann {
                icann.insert(token);
            }
        }

        Self { icann, all }
    }

    /// Resolves against the ICANN section only (matching `Pdp\Rules::getICANNDomain()`).
    pub fn resolve_icann(&self, host: &str) -> Option<ResolvedDomain> {
        let ascii = normalize_host_ascii(host)?;
        let labels: Vec<&str> = ascii.split('.').collect();
        if labels.len() < 2 || labels.iter().any(|l| l.is_empty()) {
            return None;
        }
        let suffix_len = self.icann.match_suffix_len(&labels)?;
        build_resolved(&labels, suffix_len)
    }

    /// Resolves against all PSL rules (ICANN + PRIVATE) with the PSL implicit `*` fallback
    /// (matching `Pdp\Rules::resolve()`).
    pub fn resolve_full(&self, host: &str) -> Option<ResolvedDomain> {
        let ascii = normalize_host_ascii(host)?;
        let labels: Vec<&str> = ascii.split('.').collect();
        if labels.len() < 2 || labels.iter().any(|l| l.is_empty()) {
            return None;
        }
        let suffix_len = self.all.match_suffix_len(&labels).unwrap_or(1);
        build_resolved(&labels, suffix_len)
    }
}

fn build_resolved(labels: &[&str], suffix_len: usize) -> Option<ResolvedDomain> {
    if suffix_len == 0 || suffix_len >= labels.len() {
        return None;
    }
    let suffix_start = labels.len() - suffix_len;
    let suffix = labels[suffix_start..].join(".");
    let registrable = labels[suffix_start - 1..].join(".");
    let tld = (*labels.last()?).to_owned();
    Some(ResolvedDomain {
        registrable,
        suffix,
        tld,
    })
}

pub(crate) fn normalize_host_ascii(host: &str) -> Option<String> {
    let trimmed = host.trim().trim_end_matches('.');
    if trimmed.is_empty() || trimmed.starts_with('[') || trimmed.parse::<IpAddr>().is_ok() {
        return None;
    }
    let lower = trimmed.to_lowercase();
    let ascii = if lower.is_ascii() {
        lower
    } else {
        match url::Host::parse(&lower).ok()? {
            url::Host::Domain(domain) => domain,
            _ => return None,
        }
    };
    let ascii = ascii.trim_end_matches('.').to_ascii_lowercase();
    if ascii.is_empty() || ascii.parse::<IpAddr>().is_ok() {
        return None;
    }
    Some(ascii)
}

fn normalize_rule(rule: &str) -> Option<String> {
    let lower = rule.to_lowercase();
    if lower.is_ascii() {
        return Some(lower);
    }
    match url::Host::parse(&lower).ok()? {
        url::Host::Domain(ascii) => Some(ascii),
        _ => None,
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn resolves_icann_and_ignores_private_suffixes() {
        let psl = PublicSuffixList::bundled();

        let com = psl.resolve_icann("www.example.com.").expect("com");
        assert_eq!(com.registrable, "example.com");
        assert_eq!(com.suffix, "com");
        assert_eq!(com.tld, "com");

        let uk = psl.resolve_icann("shop.example.co.uk").expect("co.uk");
        assert_eq!(uk.registrable, "example.co.uk");
        assert_eq!(uk.suffix, "co.uk");
        assert_eq!(uk.tld, "uk");

        // github.io is in PRIVATE DOMAINS, so ICANN registrable domain is github.io.
        let gh = psl.resolve_icann("user.github.io").expect("github.io");
        assert_eq!(gh.registrable, "github.io");
        assert_eq!(gh.suffix, "io");
        assert_eq!(gh.tld, "io");

        // Private-aware full resolution keeps user.github.io as registrable.
        let gh_full = psl.resolve_full("sub.user.github.io").expect("full");
        assert_eq!(gh_full.registrable, "user.github.io");
        assert_eq!(gh_full.suffix, "github.io");

        // Unknown TLD is rejected by ICANN lookup but resolved via implicit `*` in full lookup.
        assert!(psl.resolve_icann("example.test").is_none());
        let test_full = psl.resolve_full("www.example.test").expect("test");
        assert_eq!(test_full.registrable, "example.test");
        assert_eq!(test_full.suffix, "test");

        // Bare suffix has no registrable domain.
        assert!(psl.resolve_icann("co.uk").is_none());
        assert!(psl.resolve_icann("127.0.0.1").is_none());
    }

    #[test]
    fn handles_idna_hosts() {
        let with_example =
            BUNDLED_PSL.replace(END_ICANN, &format!("example\nco.example\n{END_ICANN}"));
        let psl = PublicSuffixList::parse(&with_example);
        let resolved = psl.resolve_icann("shop.bücher.co.example").expect("idna");
        assert_eq!(resolved.registrable, "xn--bcher-kva.co.example");
        assert_eq!(resolved.suffix, "co.example");
        assert_eq!(resolved.tld, "example");
    }
}
