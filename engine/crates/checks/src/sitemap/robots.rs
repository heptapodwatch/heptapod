use std::collections::HashSet;
use std::sync::OnceLock;

use regex::Regex;

/// Extracts distinct `Sitemap:` directive targets from a `robots.txt` document,
/// preserving document order and capping at `limit` (matching PHP `SitemapLocations::fromRobots`).
pub fn sitemap_locations_from_robots(body: &str, limit: usize) -> Result<Vec<String>, String> {
    if limit < 1 {
        return Err("Sitemap discovery requires a positive limit.".to_owned());
    }

    static DIRECTIVE_RE: OnceLock<Option<Regex>> = OnceLock::new();
    let re = DIRECTIVE_RE
        .get_or_init(|| {
            Regex::new(r"(?mi)^[ \t\x0b\x0c]*Sitemap[ \t\x0b\x0c]*:[ \t\x0b\x0c]*([^\r\n#]+?)[ \t\x0b\x0c]*(?:#.*)?\r?$").ok()
        })
        .as_ref();

    let Some(re) = re else {
        return Ok(Vec::new());
    };

    let mut seen = HashSet::new();
    let mut locations = Vec::new();
    for caps in re.captures_iter(body) {
        let Some(m) = caps.get(1) else {
            continue;
        };
        let value = m.as_str().trim();
        if value.is_empty() {
            continue;
        }
        if seen.insert(value.to_owned()) {
            locations.push(value.to_owned());
            if locations.len() >= limit {
                break;
            }
        }
    }

    Ok(locations)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn extracts_deduplicated_sitemap_directives_and_strips_comments() {
        let robots = "\
User-agent: *
Disallow: /admin
Sitemap: https://example.test/sitemap.xml   # main
  sitemap : https://example.test/news.xml\r
SITEMAP: https://example.test/sitemap.xml
# Sitemap: https://example.test/commented.xml
Sitemap: https://example.test/extra.xml
";
        let urls = sitemap_locations_from_robots(robots, 2).expect("valid limit");
        assert_eq!(
            urls,
            vec![
                "https://example.test/sitemap.xml",
                "https://example.test/news.xml",
            ]
        );
    }

    #[test]
    fn rejects_zero_limit() {
        assert!(sitemap_locations_from_robots("Sitemap: https://example.test/a.xml", 0).is_err());
    }
}
