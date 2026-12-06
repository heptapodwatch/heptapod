use std::collections::HashSet;
use std::sync::OnceLock;

use regex::Regex;
use scraper::{Html, Selector};
use spatie_robots_txt::{RobotsHeaders, RobotsMeta};
use url::Url;

use crate::crawl::types::{COMPARISON_LIMIT, MixedContentFinding, ResourceKind};
use crate::crawl::url_hygiene::BrowserUrl;

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct PageRobots {
    pub may_index: bool,
    pub may_follow: bool,
}

impl PageRobots {
    pub fn parse(headers: &[(String, Vec<String>)], html: &str, respect_robots: bool) -> Self {
        if !respect_robots {
            return Self {
                may_index: true,
                may_follow: true,
            };
        }
        let pairs: Vec<(&str, &str)> = headers
            .iter()
            .flat_map(|(name, vals)| vals.iter().map(move |v| (name.as_str(), v.as_str())))
            .collect();
        let hdrs = RobotsHeaders::from_pairs(pairs);
        let meta = RobotsMeta::create(html);
        Self {
            may_index: hdrs.may_index() && meta.may_index(),
            may_follow: hdrs.may_follow() && meta.may_follow(),
        }
    }
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct ExtractedLink {
    pub raw_url: String,
    pub link_text: Option<String>,
    pub resource_type: ResourceKind,
}

struct Selectors {
    base_href: Option<Selector>,
    a_href: Option<Selector>,
    area_href: Option<Selector>,
    img_src: Option<Selector>,
    script_src: Option<Selector>,
    link_href: Option<Selector>,
    meta_content: Option<Selector>,
    mixed_elements: Option<Selector>,
}

fn selectors() -> &'static Selectors {
    static SELECTORS: OnceLock<Selectors> = OnceLock::new();
    SELECTORS.get_or_init(|| Selectors {
        base_href: Selector::parse("base[href]").ok(),
        a_href: Selector::parse("a[href]").ok(),
        area_href: Selector::parse("area[href]").ok(),
        img_src: Selector::parse("img[src]").ok(),
        script_src: Selector::parse("script[src]").ok(),
        link_href: Selector::parse("link[href]").ok(),
        meta_content: Selector::parse("meta[content]").ok(),
        mixed_elements: Selector::parse(
            "img[src], img[srcset], script[src], link[href], iframe[src], source[src], source[srcset], video[src], video[poster], audio[src], object[data], embed[src]",
        )
        .ok(),
    })
}

pub fn has_non_http_scheme(raw: &str) -> bool {
    static SCHEME_RE: OnceLock<Regex> = OnceLock::new();
    let re = SCHEME_RE.get_or_init(|| {
        Regex::new(r"(?i)^[a-z][a-z0-9+.-]*:").unwrap_or_else(|_| unreachable!("static regex"))
    });
    if !re.is_match(raw) {
        return false;
    }
    !raw.as_bytes()
        .get(..5)
        .is_some_and(|b| b.eq_ignore_ascii_case(b"http:"))
        && !raw
            .as_bytes()
            .get(..6)
            .is_some_and(|b| b.eq_ignore_ascii_case(b"https:"))
}

/// Extracts raw link/resource references from an HTML document, matching `Spatie\Crawler\UrlParsers\LinkUrlParser`.
pub fn extract_links(
    html: &str,
    base_url: &str,
    allowed_types: &HashSet<ResourceKind>,
) -> (String, Vec<ExtractedLink>) {
    let document = Html::parse_document(html);
    let sel = selectors();
    let effective_base = resolve_base_url(&document, base_url);
    let mut out = Vec::new();

    if allowed_types.contains(&ResourceKind::Link) {
        if let Some(ref s) = sel.a_href {
            for el in document.select(s) {
                let Some(href) = el.value().attr("href") else {
                    continue;
                };
                let raw = href.trim();
                if raw.is_empty() || raw.starts_with('#') {
                    continue;
                }
                let text: String = el.text().collect();
                let trimmed_text = text.trim();
                let link_text = if trimmed_text.is_empty() {
                    None
                } else {
                    Some(trimmed_text.to_owned())
                };
                out.push(ExtractedLink {
                    raw_url: raw.to_owned(),
                    link_text,
                    resource_type: ResourceKind::Link,
                });
            }
        }
        if let Some(ref s) = sel.area_href {
            for el in document.select(s) {
                let Some(href) = el.value().attr("href") else {
                    continue;
                };
                let raw = href.trim();
                if raw.is_empty() || raw.starts_with('#') {
                    continue;
                }
                let link_text = el
                    .value()
                    .attr("alt")
                    .map(str::trim)
                    .filter(|s| !s.is_empty())
                    .map(str::to_owned);
                out.push(ExtractedLink {
                    raw_url: raw.to_owned(),
                    link_text,
                    resource_type: ResourceKind::Link,
                });
            }
        }
    }

    if allowed_types.contains(&ResourceKind::Image)
        && let Some(ref s) = sel.img_src
    {
        for el in document.select(s) {
            let Some(src) = el.value().attr("src") else {
                continue;
            };
            let raw = src.trim();
            if raw.is_empty() {
                continue;
            }
            let link_text = el
                .value()
                .attr("alt")
                .map(str::trim)
                .filter(|s| !s.is_empty())
                .map(str::to_owned);
            out.push(ExtractedLink {
                raw_url: raw.to_owned(),
                link_text,
                resource_type: ResourceKind::Image,
            });
        }
    }

    if allowed_types.contains(&ResourceKind::Script)
        && let Some(ref s) = sel.script_src
    {
        for el in document.select(s) {
            let Some(src) = el.value().attr("src") else {
                continue;
            };
            let raw = src.trim();
            if raw.is_empty() {
                continue;
            }
            out.push(ExtractedLink {
                raw_url: raw.to_owned(),
                link_text: None,
                resource_type: ResourceKind::Script,
            });
        }
    }

    if allowed_types.contains(&ResourceKind::Stylesheet)
        && let Some(ref s) = sel.link_href
    {
        for el in document.select(s) {
            let rel = el.value().attr("rel").unwrap_or("");
            let is_stylesheet = rel
                .split([' ', '\t', '\n', '\r', '\x0C'])
                .any(|tok| tok.eq_ignore_ascii_case("stylesheet"));
            if !is_stylesheet {
                continue;
            }
            let Some(href) = el.value().attr("href") else {
                continue;
            };
            let raw = href.trim();
            if raw.is_empty() {
                continue;
            }
            out.push(ExtractedLink {
                raw_url: raw.to_owned(),
                link_text: None,
                resource_type: ResourceKind::Stylesheet,
            });
        }
    }

    if allowed_types.contains(&ResourceKind::OpenGraphImage)
        && let Some(ref s) = sel.meta_content
    {
        for el in document.select(s) {
            let is_og = el
                .value()
                .attr("property")
                .is_some_and(|p| p.eq_ignore_ascii_case("og:image"));
            if !is_og {
                continue;
            }
            let Some(content) = el.value().attr("content") else {
                continue;
            };
            let raw = content.trim();
            if raw.is_empty() {
                continue;
            }
            out.push(ExtractedLink {
                raw_url: raw.to_owned(),
                link_text: None,
                resource_type: ResourceKind::OpenGraphImage,
            });
        }
    }

    (effective_base, out)
}

/// Static DOM mixed-content scanner matching `CrawlObserver::scanMixedContent`.
/// Returns `true` if scan finished cleanly, `false` if `COMPARISON_LIMIT` was hit.
pub fn scan_mixed_content(
    source_url: &str,
    page_url: &str,
    html: &str,
    out: &mut Vec<MixedContentFinding>,
) -> bool {
    scan_mixed_content_with_limit(source_url, page_url, html, out, COMPARISON_LIMIT)
}

pub fn scan_mixed_content_with_limit(
    source_url: &str,
    page_url: &str,
    html: &str,
    out: &mut Vec<MixedContentFinding>,
    limit: usize,
) -> bool {
    let Ok(parsed_page) = Url::parse(page_url) else {
        return true;
    };
    if parsed_page.scheme() != "https" || html.is_empty() {
        return true;
    }

    let document = Html::parse_document(html);
    let sel = selectors();
    let base_url_str = resolve_base_url(&document, page_url);
    let Ok(base_parsed) = Url::parse(&base_url_str) else {
        return true;
    };

    let Some(ref mixed_sel) = sel.mixed_elements else {
        return true;
    };

    for el in document.select(mixed_sel) {
        let tag_name = el.value().name();
        if tag_name == "link" {
            let rel = el.value().attr("rel").unwrap_or("");
            let matches_rel = rel.split([' ', '\t', '\n', '\r', '\x0C']).any(|tok| {
                tok.eq_ignore_ascii_case("stylesheet")
                    || tok.eq_ignore_ascii_case("preload")
                    || tok.eq_ignore_ascii_case("modulepreload")
                    || tok.eq_ignore_ascii_case("icon")
            });
            if !matches_rel {
                continue;
            }
        }

        let mut resources: Vec<&str> = Vec::new();
        for attr in ["src", "href", "poster", "data"] {
            if let Some(val) = el.value().attr(attr) {
                resources.push(val);
            }
        }
        if let Some(srcset) = el.value().attr("srcset") {
            for candidate in srcset.split(',') {
                if let Some(first_tok) = candidate.split_whitespace().next()
                    && !first_tok.is_empty()
                {
                    resources.push(first_tok);
                }
            }
        }

        for resource in resources {
            let resolved = resolve_mixed_resource(&base_parsed, resource);
            let Some(resolved_url) = resolved else {
                continue;
            };
            if resolved_url.scheme() == "http" {
                if out.len() >= limit {
                    return false;
                }
                out.push(MixedContentFinding {
                    element_name: tag_name.to_owned(),
                    mixed_content_url: BrowserUrl::bounded_url(&BrowserUrl::safe_url(
                        resolved_url.as_str(),
                    )),
                    found_on_url: BrowserUrl::bounded_url(&BrowserUrl::safe_url(page_url)),
                    source_url: BrowserUrl::bounded_url(&BrowserUrl::safe_url(source_url)),
                    carried_forward: None,
                });
            }
        }
    }

    true
}

fn resolve_base_url(document: &Html, page_url: &str) -> String {
    let Some(ref base_sel) = selectors().base_href else {
        return page_url.to_owned();
    };
    let Some(base_el) = document.select(base_sel).next() else {
        return page_url.to_owned();
    };
    let Some(href) = base_el.value().attr("href") else {
        return page_url.to_owned();
    };
    let Ok(page_parsed) = Url::parse(page_url) else {
        return page_url.to_owned();
    };
    match page_parsed.join(href.trim()) {
        Ok(resolved) if matches!(resolved.scheme(), "http" | "https") => resolved.to_string(),
        _ => page_url.to_owned(),
    }
}

fn resolve_mixed_resource(base: &Url, resource: &str) -> Option<Url> {
    let trimmed = resource.trim();
    if trimmed.is_empty() {
        return None;
    }
    if trimmed
        .as_bytes()
        .get(..7)
        .is_some_and(|b| b.eq_ignore_ascii_case(b"http://"))
        || trimmed
            .as_bytes()
            .get(..8)
            .is_some_and(|b| b.eq_ignore_ascii_case(b"https://"))
    {
        return Url::parse(trimmed).ok();
    }
    base.join(trimmed).ok()
}

pub fn sanitize_invalid_url(raw: &str) -> String {
    static CRED_RE: OnceLock<Regex> = OnceLock::new();
    let re = CRED_RE.get_or_init(|| {
        Regex::new(r"(?i)^(https?:)[\\/]*[^/\\?#]*@").unwrap_or_else(|_| unreachable!("static re"))
    });
    let without_credentials = re.replace(raw, "$1");
    let without_fragment = without_credentials
        .split('#')
        .next()
        .unwrap_or(&without_credentials);
    let sanitized_query = match without_fragment.split_once('?') {
        Some((path, _)) => format!("{path}?…"),
        None => without_fragment.to_owned(),
    };
    let clean: String = sanitized_query
        .chars()
        .filter(|&c| {
            let code = c as u32;
            !(code <= 0x1F || code == 0x7F)
        })
        .collect();
    BrowserUrl::bounded_evidence_url(&clean)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn scans_mixed_content_respecting_base_href_rel_and_srcset() {
        let html = r#"
            <html>
              <head>
                <base href="http://cdn.example.com/assets/">
                <link rel="stylesheet" href="app.css">
                <link rel="canonical" href="http://example.com/page">
                <link rel="icon" href="/favicon.ico">
              </head>
              <body>
                <img src="https://safe.example.com/ok.png" srcset="http://legacy.example.com/a.png 1x, https://safe.example.com/b.png 2x">
                <img src="http://bücher.example/image">
                <script src="http://insecure.example.com/app.js"></script>
                <video poster="http://insecure.example.com/poster.jpg"></video>
                <object data="http://insecure.example.com/movie.swf"></object>
              </body>
            </html>
        "#;
        let mut findings = Vec::new();
        let ok = scan_mixed_content(
            "https://example.com/",
            "https://example.com/page",
            html,
            &mut findings,
        );
        assert!(ok);
        let urls: Vec<(&str, &str)> = findings
            .iter()
            .map(|f| (f.element_name.as_str(), f.mixed_content_url.as_str()))
            .collect();
        assert_eq!(
            urls,
            vec![
                ("link", "http://cdn.example.com/assets/app.css"),
                ("link", "http://cdn.example.com/favicon.ico"),
                ("img", "http://legacy.example.com/a.png"),
                ("img", "http://xn--bcher-kva.example/image"),
                ("script", "http://insecure.example.com/app.js"),
                ("video", "http://insecure.example.com/poster.jpg"),
                ("object", "http://insecure.example.com/movie.swf"),
            ]
        );
    }

    #[test]
    fn skips_mixed_content_on_http_pages_and_enforces_cap() {
        let mut findings = Vec::new();
        assert!(scan_mixed_content(
            "http://example.com/",
            "http://example.com/",
            r#"<img src="http://example.com/a.png">"#,
            &mut findings,
        ));
        assert!(findings.is_empty());

        let html = r#"<img src="http://a.test/1"><img src="http://a.test/2">"#;
        assert!(!scan_mixed_content_with_limit(
            "https://example.com/",
            "https://example.com/",
            html,
            &mut findings,
            1,
        ));
        assert_eq!(findings.len(), 1);
    }

    #[test]
    fn extracts_all_five_resource_kinds() {
        let html = r#"
            <html>
              <head>
                <link rel="stylesheet" href="/style.css">
                <link rel="alternate" href="/feed.xml">
                <meta property="og:image" content="/og.png">
              </head>
              <body>
                <a href="/about">  About Us </a>
                <img src="/logo.png" alt="Logo">
                <script src="/app.js"></script>
              </body>
            </html>
        "#;
        let allowed: HashSet<ResourceKind> = ResourceKind::ALL_DEFAULT.iter().copied().collect();
        let (_base, links) = extract_links(html, "https://example.com/", &allowed);
        assert_eq!(links.len(), 5);
        assert_eq!(links[0].resource_type, ResourceKind::Link);
        assert_eq!(links[0].link_text.as_deref(), Some("About Us"));
        assert_eq!(links[1].resource_type, ResourceKind::Image);
        assert_eq!(links[2].resource_type, ResourceKind::Script);
        assert_eq!(links[3].resource_type, ResourceKind::Stylesheet);
        assert_eq!(links[4].resource_type, ResourceKind::OpenGraphImage);
    }

    #[test]
    fn parses_page_robots_headers_and_meta() {
        let headers = vec![("X-Robots-Tag".to_owned(), vec!["noindex".to_owned()])];
        let html = r#"<meta name="robots" content="nofollow">"#;
        let r = PageRobots::parse(&headers, html, true);
        assert!(!r.may_index);
        assert!(!r.may_follow);

        let ignored = PageRobots::parse(&headers, html, false);
        assert!(ignored.may_index);
        assert!(ignored.may_follow);
    }

    #[test]
    fn sanitizes_invalid_urls_without_credentials_or_query() {
        assert_eq!(
            sanitize_invalid_url("https://user:pass@example.test'/offer?secret=s3cret#frag"),
            "https:example.test'/offer?…"
        );
        assert_eq!(
            sanitize_invalid_url("https://example.test'/offer?secret=s3cret"),
            "https://example.test'/offer?…"
        );
    }

    #[test]
    fn mixed_content_scan_handles_multibyte_utf8_relative_urls_without_panicking() {
        let html = r#"<img src="pic-ää.png"><script src="äöü.js"></script><a href="über/uns.html">link</a>"#;
        let page = "https://example.test/page";
        let mut found = Vec::new();
        assert!(scan_mixed_content(page, page, html, &mut found));
        assert!(found.is_empty());
        let allowed = HashSet::from([
            ResourceKind::Image,
            ResourceKind::Script,
            ResourceKind::Link,
        ]);
        let (_base, links) = extract_links(html, page, &allowed);
        assert!(links.iter().any(|l| l.raw_url.contains("pic-ää.png")));
    }
}
