use std::borrow::Cow;
use std::collections::{BTreeMap, HashSet};
use std::io::Read;
use std::sync::OnceLock;

use encoding_rs::Encoding;
use flate2::read::GzDecoder;
use heptapod_core::SecretRedactor;
use quick_xml::NsReader;
use quick_xml::errors::{Error as XmlError, IllFormedError};
use quick_xml::escape::resolve_xml_entity;
use quick_xml::events::Event;
use quick_xml::name::ResolveResult;
use regex::bytes::Regex as BytesRegex;
use serde::{Deserialize, Serialize};
use serde_json::Value;
use url::Url;

/// Sitemaps.org maximum uncompressed size per sitemap file (50 MiB).
pub const MAX_SITEMAP_BYTES: usize = 52_428_800;

/// Sitemaps.org maximum URLs per sitemap file and sitemaps per index.
pub const MAX_SITEMAP_ENTRIES: usize = 50_000;

/// Location text kept per entry; anything longer is over 2,048 bytes either way.
pub const MAX_LOCATION_BYTES: usize = 8_192;

const SITEMAP_NAMESPACE: &str = "http://www.sitemaps.org/schemas/sitemap/0.9";

#[derive(Debug, Clone, Copy, PartialEq, Eq, Hash, Serialize, Deserialize)]
pub enum SitemapXmlReason {
    #[serde(rename = "empty_body")]
    EmptyBody,
    #[serde(rename = "html")]
    Html,
    #[serde(rename = "syntax")]
    Syntax,
    #[serde(rename = "unclosed_tag")]
    TagNotClosed,
    #[serde(rename = "mismatched_tag")]
    MismatchedTag,
    #[serde(rename = "invalid_encoding")]
    InvalidEncoding,
    #[serde(rename = "doctype")]
    DocumentType,
    #[serde(rename = "root")]
    Root,
    #[serde(rename = "namespace")]
    Namespace,
    #[serde(rename = "child")]
    Child,
    #[serde(rename = "missing_loc")]
    MissingLocation,
    #[serde(rename = "duplicate_loc")]
    DuplicateLocation,
    #[serde(rename = "invalid_loc")]
    InvalidLocation,
    #[serde(rename = "no_entries")]
    NoEntries,
    #[serde(rename = "gzip")]
    Gzip,
    #[serde(rename = "too_many_entries")]
    TooManyEntries,
}

impl SitemapXmlReason {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::EmptyBody => "empty_body",
            Self::Html => "html",
            Self::Syntax => "syntax",
            Self::TagNotClosed => "unclosed_tag",
            Self::MismatchedTag => "mismatched_tag",
            Self::InvalidEncoding => "invalid_encoding",
            Self::DocumentType => "doctype",
            Self::Root => "root",
            Self::Namespace => "namespace",
            Self::Child => "child",
            Self::MissingLocation => "missing_loc",
            Self::DuplicateLocation => "duplicate_loc",
            Self::InvalidLocation => "invalid_loc",
            Self::NoEntries => "no_entries",
            Self::Gzip => "gzip",
            Self::TooManyEntries => "too_many_entries",
        }
    }
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct SitemapXmlProblem {
    pub reason: SitemapXmlReason,
    pub line: usize,
    pub element: Option<String>,
}

impl SitemapXmlProblem {
    pub fn new(reason: SitemapXmlReason, line: usize, element: Option<String>) -> Self {
        Self {
            reason,
            line: line.max(1),
            element,
        }
    }

    pub fn redacted_element(&self, secrets: &[String]) -> Option<String> {
        let element = self.element.as_deref()?;
        let strip = |value: &str| -> String {
            value
                .bytes()
                .filter(|b| b.is_ascii_alphanumeric() || matches!(b, b':' | b'_' | b'-'))
                .map(char::from)
                .collect()
        };
        // Redact again after stripping so removed characters cannot rejoin a secret.
        let pass1 = strip(&SecretRedactor::redact(element, secrets, &[]));
        let pass2 = strip(&SecretRedactor::redact(&pass1, secrets, &[]));
        let truncated: String = pass2.chars().take(40).collect();
        Some(if truncated.is_empty() {
            "unknown".to_owned()
        } else {
            truncated
        })
    }

    pub fn params(&self, secrets: &[String]) -> BTreeMap<String, Value> {
        let mut map = BTreeMap::new();
        map.insert(
            "xml_reason".to_owned(),
            Value::String(self.reason.as_str().to_owned()),
        );
        map.insert("xml_line".to_owned(), Value::from(self.line.max(1) as u64));
        if let Some(el) = self.redacted_element(secrets) {
            map.insert("xml_element".to_owned(), Value::String(el));
        }
        map
    }
}

/// Parsed sitemap document with distinct entry locations in document order.
/// `None` marks a location longer than `MAX_LOCATION_BYTES`, whose text was dropped.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct SitemapDocument {
    pub index: bool,
    pub locations: Vec<Option<String>>,
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub enum DecodeResult {
    Xml(Vec<u8>),
    Problem(SitemapXmlProblem),
    TooLarge,
}

#[derive(Debug, Default, Clone, Copy)]
pub struct SitemapDocumentReader;

impl SitemapDocumentReader {
    pub const MAX_BYTES: usize = MAX_SITEMAP_BYTES;
    pub const MAX_ENTRIES: usize = MAX_SITEMAP_ENTRIES;
    pub const MAX_LOCATION_BYTES: usize = MAX_LOCATION_BYTES;

    /// Decodes a fetched sitemap body; bare `.xml.gz` files are stream-decompressed up to 50 MiB.
    pub fn decode(&self, body: &[u8]) -> DecodeResult {
        if body.len() > Self::MAX_BYTES {
            return DecodeResult::TooLarge;
        }
        if !body.starts_with(&[0x1f, 0x8b]) {
            return DecodeResult::Xml(body.to_vec());
        }

        let mut decoder = GzDecoder::new(body);
        let mut out = Vec::new();
        let mut chunk = [0u8; 8_192];
        loop {
            match decoder.read(&mut chunk) {
                Ok(0) => break,
                Ok(n) => {
                    if out.len().saturating_add(n) > Self::MAX_BYTES {
                        return DecodeResult::TooLarge;
                    }
                    out.extend_from_slice(&chunk[..n]);
                }
                Err(_) => {
                    return DecodeResult::Problem(SitemapXmlProblem::new(
                        SitemapXmlReason::Gzip,
                        1,
                        None,
                    ));
                }
            }
        }

        DecodeResult::Xml(out)
    }

    /// Streams through the XML document without building a DOM or expanding DTD entities.
    pub fn parse(&self, raw_xml: &[u8]) -> Result<SitemapDocument, SitemapXmlProblem> {
        if is_php_blank(raw_xml) {
            return Err(SitemapXmlProblem::new(SitemapXmlReason::EmptyBody, 1, None));
        }

        if looks_like_html_prefix(raw_xml) {
            return Err(SitemapXmlProblem::new(SitemapXmlReason::Html, 1, None));
        }

        let xml_cow = decode_xml_text(raw_xml)?;
        let xml = xml_cow.as_ref();

        let mut reader = NsReader::from_str(xml);
        let cfg = reader.config_mut();
        cfg.check_end_names = true;
        cfg.check_comments = true;

        let mut lines = LineTracker::new(xml);
        let mut depth: usize = 0;
        let mut root_seen = false;
        let mut root_closed = false;
        let mut root_namespace = String::new();
        let mut item_name: Option<&'static str> = None;
        let mut entry_count: usize = 0;
        let mut problem: Option<SitemapXmlProblem> = None;

        let mut locations: Vec<Option<String>> = Vec::new();
        let mut seen_locations: HashSet<String> = HashSet::new();

        let mut ext_skip_depth: Option<usize> = None;
        let mut entry_state: Option<EntryState> = None;

        loop {
            let event_start = reader.buffer_position() as usize;
            match reader.read_resolved_event() {
                Ok((ns, event)) => match event {
                    Event::Eof => {
                        if depth > 0 {
                            return Err(SitemapXmlProblem::new(
                                SitemapXmlReason::TagNotClosed,
                                line_at(xml, xml.len()),
                                None,
                            ));
                        }
                        break;
                    }
                    Event::DocType(_) => {
                        if problem.is_none() {
                            return Err(SitemapXmlProblem::new(
                                SitemapXmlReason::DocumentType,
                                line_of_case_insensitive(xml, "<!doctype"),
                                None,
                            ));
                        }
                    }
                    Event::Decl(decl) => {
                        if let Err(err) = decl.version() {
                            return Err(map_xml_error(&err, xml, event_start, root_closed));
                        }
                        if let Some(Err(err)) = decl.encoding() {
                            return Err(map_xml_error(
                                &XmlError::InvalidAttr(err),
                                xml,
                                event_start,
                                root_closed,
                            ));
                        }
                        if let Some(Err(err)) = decl.standalone() {
                            return Err(map_xml_error(
                                &XmlError::InvalidAttr(err),
                                xml,
                                event_start,
                                root_closed,
                            ));
                        }
                    }
                    Event::Comment(_) | Event::PI(_) => {}
                    Event::Text(text) => {
                        let content = text.xml10_content();
                        if depth == 0 {
                            if !is_xml_whitespace(&content) {
                                return Err(SitemapXmlProblem::new(
                                    SitemapXmlReason::Syntax,
                                    line_at(xml, first_non_ws_offset(xml, event_start)),
                                    None,
                                ));
                            }
                        } else if ext_skip_depth.is_none()
                            && problem.is_none()
                            && let Some(entry) = entry_state.as_mut()
                        {
                            entry.push_text(&content);
                        }
                    }
                    Event::CData(cdata) => {
                        if depth == 0 {
                            return Err(SitemapXmlProblem::new(
                                SitemapXmlReason::Syntax,
                                line_at(xml, event_start),
                                None,
                            ));
                        }
                        let content = cdata.xml10_content();
                        if ext_skip_depth.is_none()
                            && problem.is_none()
                            && let Some(entry) = entry_state.as_mut()
                        {
                            entry.push_text(&content);
                        }
                    }
                    Event::GeneralRef(bref) => {
                        if depth == 0 {
                            return Err(SitemapXmlProblem::new(
                                SitemapXmlReason::Syntax,
                                line_at(xml, event_start),
                                None,
                            ));
                        }
                        let resolved: Cow<'_, str> = match bref.resolve_char_ref() {
                            Ok(Some(ch)) => Cow::Owned(ch.to_string()),
                            Ok(None) => match resolve_xml_entity(bref.as_ref()) {
                                Some(s) => Cow::Borrowed(s),
                                None => {
                                    return Err(SitemapXmlProblem::new(
                                        SitemapXmlReason::Syntax,
                                        line_at(xml, event_start),
                                        None,
                                    ));
                                }
                            },
                            Err(_) => {
                                return Err(SitemapXmlProblem::new(
                                    SitemapXmlReason::Syntax,
                                    line_at(xml, event_start),
                                    None,
                                ));
                            }
                        };
                        if ext_skip_depth.is_none()
                            && problem.is_none()
                            && let Some(entry) = entry_state.as_mut()
                        {
                            entry.push_text(&resolved);
                        }
                    }
                    Event::Start(start) => {
                        if let Err(err) = validate_attributes(&start) {
                            return Err(map_xml_error(&err, xml, event_start, root_closed));
                        }
                        if root_closed {
                            return Err(SitemapXmlProblem::new(
                                SitemapXmlReason::Syntax,
                                line_at(xml, event_start),
                                None,
                            ));
                        }
                        let elem_line = lines.line_at(start_tag_offset(xml, event_start));
                        let ns_str = resolve_ns_str(ns)?;
                        let local = start.local_name().as_ref().to_owned();
                        let qname = start.name().as_ref().to_owned();

                        if depth == 0 {
                            root_seen = true;
                            root_namespace = ns_str;
                            if problem.is_none() {
                                if !matches!(local.as_str(), "urlset" | "sitemapindex") {
                                    problem = Some(if local == "html" {
                                        SitemapXmlProblem::new(
                                            SitemapXmlReason::Html,
                                            elem_line,
                                            None,
                                        )
                                    } else {
                                        SitemapXmlProblem::new(
                                            SitemapXmlReason::Root,
                                            elem_line,
                                            Some(qname),
                                        )
                                    });
                                } else if !root_namespace.is_empty()
                                    && root_namespace != SITEMAP_NAMESPACE
                                {
                                    problem = Some(SitemapXmlProblem::new(
                                        SitemapXmlReason::Namespace,
                                        elem_line,
                                        None,
                                    ));
                                }
                            }
                            item_name = Some(if local == "urlset" { "url" } else { "sitemap" });
                        } else if ext_skip_depth.is_none() && problem.is_none() {
                            if depth == 1 {
                                if ns_str != root_namespace {
                                    ext_skip_depth = Some(1);
                                } else if Some(local.as_str()) != item_name {
                                    problem = Some(SitemapXmlProblem::new(
                                        SitemapXmlReason::Child,
                                        elem_line,
                                        Some(qname),
                                    ));
                                } else {
                                    entry_count += 1;
                                    if entry_count > Self::MAX_ENTRIES {
                                        return Err(SitemapXmlProblem::new(
                                            SitemapXmlReason::TooManyEntries,
                                            elem_line,
                                            None,
                                        ));
                                    }
                                    entry_state = Some(EntryState::new(elem_line));
                                }
                            } else if let Some(entry) = entry_state.as_mut() {
                                if ns_str != root_namespace {
                                    ext_skip_depth = Some(depth);
                                } else {
                                    entry.on_start_element(&local, depth, elem_line, false);
                                }
                            }
                        }

                        depth += 1;
                    }
                    Event::Empty(empty) => {
                        if let Err(err) = validate_attributes(&empty) {
                            return Err(map_xml_error(&err, xml, event_start, root_closed));
                        }
                        if root_closed {
                            return Err(SitemapXmlProblem::new(
                                SitemapXmlReason::Syntax,
                                line_at(xml, event_start),
                                None,
                            ));
                        }
                        let elem_line = lines.line_at(start_tag_offset(xml, event_start));
                        let ns_str = resolve_ns_str(ns)?;
                        let local = empty.local_name().as_ref().to_owned();
                        let qname = empty.name().as_ref().to_owned();

                        if depth == 0 {
                            root_seen = true;
                            root_closed = true;
                            root_namespace = ns_str;
                            if problem.is_none() {
                                if !matches!(local.as_str(), "urlset" | "sitemapindex") {
                                    problem = Some(if local == "html" {
                                        SitemapXmlProblem::new(
                                            SitemapXmlReason::Html,
                                            elem_line,
                                            None,
                                        )
                                    } else {
                                        SitemapXmlProblem::new(
                                            SitemapXmlReason::Root,
                                            elem_line,
                                            Some(qname),
                                        )
                                    });
                                } else if !root_namespace.is_empty()
                                    && root_namespace != SITEMAP_NAMESPACE
                                {
                                    problem = Some(SitemapXmlProblem::new(
                                        SitemapXmlReason::Namespace,
                                        elem_line,
                                        None,
                                    ));
                                }
                            }
                            item_name = Some(if local == "urlset" { "url" } else { "sitemap" });
                        } else if ext_skip_depth.is_none() && problem.is_none() {
                            if depth == 1 {
                                if ns_str != root_namespace {
                                    // Self-closing extension element at depth 1.
                                } else if Some(local.as_str()) != item_name {
                                    problem = Some(SitemapXmlProblem::new(
                                        SitemapXmlReason::Child,
                                        elem_line,
                                        Some(qname),
                                    ));
                                } else {
                                    entry_count += 1;
                                    if entry_count > Self::MAX_ENTRIES {
                                        return Err(SitemapXmlProblem::new(
                                            SitemapXmlReason::TooManyEntries,
                                            elem_line,
                                            None,
                                        ));
                                    }
                                    problem = Some(SitemapXmlProblem::new(
                                        SitemapXmlReason::MissingLocation,
                                        elem_line,
                                        None,
                                    ));
                                }
                            } else if let Some(entry) = entry_state.as_mut()
                                && ns_str == root_namespace
                            {
                                entry.on_start_element(&local, depth, elem_line, true);
                            }
                        }
                    }
                    Event::End(_) => {
                        if depth == 0 {
                            return Err(SitemapXmlProblem::new(
                                SitemapXmlReason::Syntax,
                                line_at(xml, event_start),
                                None,
                            ));
                        }
                        depth -= 1;
                        if ext_skip_depth == Some(depth) {
                            ext_skip_depth = None;
                        }
                        if depth == 0 {
                            root_closed = true;
                        } else if depth == 1 {
                            if let Some(entry) = entry_state.take()
                                && problem.is_none()
                            {
                                match entry.finish() {
                                    EntryOutcome::Location(url) => {
                                        if seen_locations.insert(url.clone()) {
                                            locations.push(Some(url));
                                        }
                                    }
                                    EntryOutcome::LongLocation => {
                                        locations.push(None);
                                    }
                                    EntryOutcome::Problem(p) => {
                                        problem = Some(p);
                                    }
                                }
                            }
                        } else if let Some(entry) = entry_state.as_mut() {
                            entry.on_end_element(depth);
                        }
                    }
                },
                Err(err) => {
                    let err_pos = reader.error_position() as usize;
                    return Err(map_xml_error(&err, xml, err_pos, root_closed));
                }
            }
        }

        if let Some(p) = problem {
            return Err(p);
        }
        if !root_seen {
            return Err(SitemapXmlProblem::new(SitemapXmlReason::Syntax, 1, None));
        }

        Ok(SitemapDocument {
            index: item_name == Some("sitemap"),
            locations,
        })
    }
}

struct EntryState {
    entry_line: usize,
    loc_count: usize,
    direct: bool,
    loc_line: usize,
    loc_depth: Option<usize>,
    url: String,
    truncated: bool,
}

enum EntryOutcome {
    Location(String),
    LongLocation,
    Problem(SitemapXmlProblem),
}

impl EntryState {
    fn new(entry_line: usize) -> Self {
        Self {
            entry_line,
            loc_count: 0,
            direct: false,
            loc_line: entry_line,
            loc_depth: None,
            url: String::new(),
            truncated: false,
        }
    }

    fn on_start_element(&mut self, local: &str, depth: usize, line: usize, is_empty: bool) {
        if let Some(ld) = self.loc_depth
            && depth <= ld
        {
            self.loc_depth = None;
        }
        if local == "loc" && self.loc_depth.is_none() {
            self.loc_count += 1;
            if self.loc_count == 1 {
                self.direct = depth == 2;
                self.loc_line = line;
                if !is_empty {
                    self.loc_depth = Some(depth);
                }
            }
        }
    }

    fn on_end_element(&mut self, new_depth: usize) {
        if let Some(ld) = self.loc_depth
            && new_depth <= ld
        {
            self.loc_depth = None;
        }
    }

    fn push_text(&mut self, chunk: &str) {
        if self.loc_depth.is_none() || self.loc_count != 1 || self.truncated {
            return;
        }
        let piece = if self.url.is_empty() {
            chunk.trim_start_matches(is_php_trim_char)
        } else {
            chunk
        };
        if self.url.len().saturating_add(piece.len()) > MAX_LOCATION_BYTES {
            self.truncated = true;
            self.url.clear();
        } else {
            self.url.push_str(piece);
        }
    }

    fn finish(self) -> EntryOutcome {
        if self.loc_count != 1 || !self.direct {
            let reason = if self.loc_count > 1 {
                SitemapXmlReason::DuplicateLocation
            } else {
                SitemapXmlReason::MissingLocation
            };
            return EntryOutcome::Problem(SitemapXmlProblem::new(reason, self.entry_line, None));
        }
        if self.truncated {
            return EntryOutcome::LongLocation;
        }
        let trimmed = self.url.trim_end_matches(is_php_trim_char);
        if !is_valid_http_url(trimmed) {
            return EntryOutcome::Problem(SitemapXmlProblem::new(
                SitemapXmlReason::InvalidLocation,
                self.loc_line,
                None,
            ));
        }
        EntryOutcome::Location(trimmed.to_owned())
    }
}

/// Validates an HTTP(S) URL matching PHP `filter_var($url, FILTER_VALIDATE_URL)` with scheme `http|https`.
pub fn is_valid_http_url(raw: &str) -> bool {
    if raw.is_empty() {
        return false;
    }
    if !(raw.starts_with("http://") || raw.starts_with("https://")) {
        return false;
    }
    for b in raw.bytes() {
        if !b.is_ascii()
            || b <= 0x20
            || b == 0x7F
            || matches!(
                b,
                b'<' | b'>' | b'"' | b'{' | b'}' | b'|' | b'\\' | b'^' | b'`'
            )
        {
            return false;
        }
    }
    let Ok(parsed) = Url::parse(raw) else {
        return false;
    };
    if !matches!(parsed.scheme(), "http" | "https") {
        return false;
    }
    let Some(host) = parsed.host_str() else {
        return false;
    };
    !host.is_empty()
}

fn is_php_trim_char(c: char) -> bool {
    matches!(c, ' ' | '\t' | '\n' | '\r' | '\0' | '\x0B')
}

fn is_php_blank(bytes: &[u8]) -> bool {
    bytes
        .iter()
        .all(|b| matches!(b, b' ' | b'\t' | b'\n' | b'\r' | 0x00 | 0x0B))
}

fn is_xml_whitespace(s: &str) -> bool {
    s.bytes().all(|b| matches!(b, b' ' | b'\t' | b'\n' | b'\r'))
}

fn looks_like_html_prefix(bytes: &[u8]) -> bool {
    static HTML_PREFIX_RE: OnceLock<Option<BytesRegex>> = OnceLock::new();
    let re = HTML_PREFIX_RE
        .get_or_init(|| {
            BytesRegex::new(
                r"(?is-u)^(?:\xEF\xBB\xBF)?[ \t\r\n]*(?:<\?xml[^>]*\?>[ \t\r\n]*)*(?:<!--.*?-->[ \t\r\n]*)*(?:<!doctype[ \t\r\n]+html\b|<html\b)",
            )
            .ok()
        })
        .as_ref();
    let probe = &bytes[..bytes.len().min(65_536)];
    re.is_some_and(|r| r.is_match(probe))
}

fn decode_xml_text(raw: &[u8]) -> Result<Cow<'_, str>, SitemapXmlProblem> {
    if let Some((enc, bom_len)) = Encoding::for_bom(raw)
        && enc != encoding_rs::UTF_8
    {
        let (decoded, _, had_errors) = enc.decode(&raw[bom_len..]);
        if had_errors {
            return Err(SitemapXmlProblem::new(
                SitemapXmlReason::InvalidEncoding,
                1,
                None,
            ));
        }
        return Ok(decoded);
    }

    // Strip UTF-8 BOM if present; detect declared encoding in leading XML declaration.
    let without_bom = raw.strip_prefix(&[0xEF, 0xBB, 0xBF]).unwrap_or(raw);

    if let Some((enc_label, decl_line)) = extract_declared_encoding(without_bom) {
        let Some(encoding) = Encoding::for_label(enc_label.as_bytes()) else {
            return Err(SitemapXmlProblem::new(
                SitemapXmlReason::InvalidEncoding,
                decl_line,
                None,
            ));
        };
        if encoding == encoding_rs::UTF_8 {
            return match std::str::from_utf8(without_bom) {
                Ok(s) => Ok(Cow::Borrowed(s)),
                Err(err) => Err(SitemapXmlProblem::new(
                    SitemapXmlReason::InvalidEncoding,
                    line_at_bytes(without_bom, err.valid_up_to()),
                    None,
                )),
            };
        }
        let (decoded, _, had_errors) = encoding.decode(without_bom);
        if had_errors {
            return Err(SitemapXmlProblem::new(
                SitemapXmlReason::InvalidEncoding,
                decl_line,
                None,
            ));
        }
        return Ok(decoded);
    }

    match std::str::from_utf8(without_bom) {
        Ok(s) => Ok(Cow::Borrowed(s)),
        Err(err) => Err(SitemapXmlProblem::new(
            SitemapXmlReason::InvalidEncoding,
            line_at_bytes(without_bom, err.valid_up_to()),
            None,
        )),
    }
}

fn extract_declared_encoding(bytes: &[u8]) -> Option<(String, usize)> {
    let probe = &bytes[..bytes.len().min(512)];
    let trimmed_start = probe
        .iter()
        .position(|b| !matches!(b, b' ' | b'\t' | b'\n' | b'\r'))?;
    let rest = &probe[trimmed_start..];
    if !rest.starts_with(b"<?xml") {
        return None;
    }
    let end = rest.windows(2).position(|w| w == b"?>")?;
    let decl = std::str::from_utf8(&rest[..end]).ok()?;
    static ENC_RE: OnceLock<Option<regex::Regex>> = OnceLock::new();
    let re = ENC_RE
        .get_or_init(|| regex::Regex::new(r#"(?i)\bencoding\s*=\s*(?:"([^"]*)"|'([^']*)')"#).ok())
        .as_ref()?;
    let caps = re.captures(decl)?;
    let label = caps
        .get(1)
        .or_else(|| caps.get(2))
        .map(|m| m.as_str().to_owned())?;
    let line = line_at_bytes(bytes, trimmed_start);
    Some((label, line))
}

fn resolve_ns_str(ns: ResolveResult<'_>) -> Result<String, SitemapXmlProblem> {
    match ns {
        ResolveResult::Bound(ns) => Ok(ns.as_ref().to_owned()),
        ResolveResult::Unbound => Ok(String::new()),
        ResolveResult::Unknown(_) => Err(SitemapXmlProblem::new(SitemapXmlReason::Syntax, 1, None)),
    }
}

fn validate_attributes(start: &quick_xml::events::BytesStart<'_>) -> Result<(), XmlError> {
    let mut seen_names: HashSet<String> = HashSet::new();
    for attr in start.attributes() {
        let attr = attr.map_err(XmlError::InvalidAttr)?;
        if !seen_names.insert(attr.key.as_ref().to_owned()) {
            return Err(XmlError::InvalidAttr(
                quick_xml::events::attributes::AttrError::Duplicated(0, 0),
            ));
        }
        let _ = attr.normalized_value(quick_xml::XmlVersion::Implicit1_0)?;
    }
    Ok(())
}

fn map_xml_error(err: &XmlError, xml: &str, pos: usize, root_closed: bool) -> SitemapXmlProblem {
    let line = line_at(xml, pos.min(xml.len()));
    let reason = match err {
        XmlError::IllFormed(IllFormedError::MismatchedEndTag { .. })
        | XmlError::IllFormed(IllFormedError::UnmatchedEndTag(_)) => {
            SitemapXmlReason::MismatchedTag
        }
        XmlError::IllFormed(IllFormedError::MissingEndTag(_)) => SitemapXmlReason::TagNotClosed,
        XmlError::Syntax(quick_xml::errors::SyntaxError::UnclosedTag) if !root_closed => {
            SitemapXmlReason::TagNotClosed
        }
        XmlError::Encoding(_) => SitemapXmlReason::InvalidEncoding,
        _ => SitemapXmlReason::Syntax,
    };
    SitemapXmlProblem::new(reason, line, None)
}

struct LineTracker<'a> {
    bytes: &'a [u8],
    offset: usize,
    line: usize,
}

impl<'a> LineTracker<'a> {
    fn new(xml: &'a str) -> Self {
        Self {
            bytes: xml.as_bytes(),
            offset: 0,
            line: 1,
        }
    }

    fn line_at(&mut self, byte_offset: usize) -> usize {
        let target = byte_offset.min(self.bytes.len());
        if target >= self.offset {
            self.line += self.bytes[self.offset..target]
                .iter()
                .filter(|&&b| b == b'\n')
                .count();
            self.offset = target;
            self.line
        } else {
            line_at_bytes(self.bytes, target)
        }
    }
}

fn line_at(xml: &str, byte_offset: usize) -> usize {
    line_at_bytes(xml.as_bytes(), byte_offset)
}

fn line_at_bytes(bytes: &[u8], byte_offset: usize) -> usize {
    let end = byte_offset.min(bytes.len());
    bytes[..end].iter().filter(|&&b| b == b'\n').count() + 1
}

fn start_tag_offset(xml: &str, event_start: usize) -> usize {
    let slice = &xml.as_bytes()[event_start.min(xml.len())..];
    slice
        .iter()
        .position(|&b| b == b'<')
        .map_or(event_start, |rel| event_start + rel)
}

fn first_non_ws_offset(xml: &str, event_start: usize) -> usize {
    let slice = &xml.as_bytes()[event_start.min(xml.len())..];
    slice
        .iter()
        .position(|b| !matches!(b, b' ' | b'\t' | b'\n' | b'\r'))
        .map_or(event_start, |rel| event_start + rel)
}

fn line_of_case_insensitive(xml: &str, needle: &str) -> usize {
    let lower_xml = xml.to_ascii_lowercase();
    let lower_needle = needle.to_ascii_lowercase();
    lower_xml
        .find(&lower_needle)
        .map_or(1, |pos| line_at(xml, pos))
}

#[cfg(test)]
mod tests {
    use std::io::Write;

    use flate2::Compression;
    use flate2::write::GzEncoder;

    use super::*;

    fn gzip_bytes(input: &[u8]) -> Vec<u8> {
        let mut encoder = GzEncoder::new(Vec::new(), Compression::default());
        encoder.write_all(input).expect("write gzip");
        encoder.finish().expect("finish gzip")
    }

    #[test]
    fn parses_urlset_and_sitemapindex_with_extensions_and_entities() {
        let xml = br#"<?xml version="1.0" encoding="UTF-8"?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">
  <xhtml:link rel="alternate" href="https://example.test/de"/>
  <url>
    <loc>  https://example.test/a?x=1&amp;y=2  </loc>
    <xhtml:link rel="alternate" href="https://example.test/de/a"/>
  </url>
  <url>
    <loc><![CDATA[https://example.test/b]]></loc>
  </url>
  <url>
    <loc>https://example.test/a?x=1&amp;y=2</loc>
  </url>
</urlset>"#;

        let doc = SitemapDocumentReader.parse(xml).expect("valid urlset");
        assert!(!doc.index);
        assert_eq!(
            doc.locations,
            vec![
                Some("https://example.test/a?x=1&y=2".to_owned()),
                Some("https://example.test/b".to_owned()),
            ]
        );
    }

    #[test]
    fn reports_all_xml_rejection_reasons_with_expected_lines() {
        let reader = SitemapDocumentReader;

        let cases: Vec<(&[u8], SitemapXmlReason, usize, Option<&str>)> = vec![
            (b"", SitemapXmlReason::EmptyBody, 1, None),
            (b" \n ", SitemapXmlReason::EmptyBody, 1, None),
            (
                b"<!DOCTYPE html><html><title>Just a moment...</title></html>",
                SitemapXmlReason::Html,
                1,
                None,
            ),
            (
                b"<?xml version=\"1.0\"?>\n<!-- cache: miss -->\n<!DOCTYPE html><html><body>Error</body></html>",
                SitemapXmlReason::Html,
                1,
                None,
            ),
            (b"<html><body>Error", SitemapXmlReason::Html, 1, None),
            (b"not xml", SitemapXmlReason::Syntax, 1, None),
            (b"<urlset>\n<url>", SitemapXmlReason::TagNotClosed, 2, None),
            (
                b"<urlset>\n<url></urlset>",
                SitemapXmlReason::MismatchedTag,
                2,
                None,
            ),
            (
                b"<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\"><url><loc>https://fixtures.test/caf\xE9</loc></url></urlset>",
                SitemapXmlReason::InvalidEncoding,
                2,
                None,
            ),
            (
                b"<?xml version=\"1.0\" encoding=\"unknown\"?><urlset/>",
                SitemapXmlReason::InvalidEncoding,
                1,
                None,
            ),
            (
                b"<!DOCTYPE urlset [<!ENTITY xxe SYSTEM \"file:///etc/passwd\">]><urlset><url><loc>&xxe;</loc></url></urlset>",
                SitemapXmlReason::DocumentType,
                1,
                None,
            ),
            (b"<feed/>", SitemapXmlReason::Root, 1, Some("feed")),
            (
                b"<urlset xmlns=\"https://wrong.example\"/>",
                SitemapXmlReason::Namespace,
                1,
                None,
            ),
            (
                b"<urlset>\n<image/></urlset>",
                SitemapXmlReason::Child,
                2,
                Some("image"),
            ),
            (
                b"<urlset>\n<url/></urlset>",
                SitemapXmlReason::MissingLocation,
                2,
                None,
            ),
            (
                b"<urlset><url><x><loc>https://example.test/</loc></x></url></urlset>",
                SitemapXmlReason::MissingLocation,
                1,
                None,
            ),
            (
                b"<urlset><url><loc>https://example.test/a</loc><loc>https://example.test/b</loc></url></urlset>",
                SitemapXmlReason::DuplicateLocation,
                1,
                None,
            ),
            (
                b"<urlset><url>\n<loc>ftp://username:password@files.example.test/private</loc></url></urlset>",
                SitemapXmlReason::InvalidLocation,
                2,
                None,
            ),
        ];

        for (body, expected_reason, expected_line, expected_element) in cases {
            let err = reader.parse(body).expect_err("expected XML problem");
            assert_eq!(
                err.reason,
                expected_reason,
                "body: {:?}",
                String::from_utf8_lossy(body)
            );
            assert_eq!(err.line, expected_line, "reason: {:?}", expected_reason);
            assert_eq!(err.element.as_deref(), expected_element);
        }
    }

    #[test]
    fn decodes_valid_gzip_and_rejects_corrupt_truncated_and_oversized_gzip() {
        let reader = SitemapDocumentReader;
        let gz = gzip_bytes(b"<urlset><url><loc>https://example.test/</loc></url></urlset>");
        assert!(matches!(reader.decode(&gz), DecodeResult::Xml(_)));

        let truncated = &gz[..gz.len() - 4];
        assert_eq!(
            reader.decode(truncated),
            DecodeResult::Problem(SitemapXmlProblem::new(SitemapXmlReason::Gzip, 1, None))
        );

        assert_eq!(
            reader.decode(b"\x1f\x8bnot-gzip"),
            DecodeResult::Problem(SitemapXmlProblem::new(SitemapXmlReason::Gzip, 1, None))
        );
    }

    #[test]
    fn redacts_and_bounds_xml_element_hints() {
        let long_el = "a".repeat(60);
        let p = SitemapXmlProblem::new(SitemapXmlReason::Root, 1, Some(long_el));
        assert_eq!(
            p.redacted_element(&[]).as_deref(),
            Some("a".repeat(40).as_str())
        );

        let secret = "PrivateCrawlerToken42".to_owned();
        let p2 = SitemapXmlProblem::new(SitemapXmlReason::Root, 1, Some(secret.clone()));
        let redacted = p2
            .redacted_element(std::slice::from_ref(&secret))
            .expect("element");
        assert!(
            !redacted
                .to_ascii_lowercase()
                .contains(&secret.to_ascii_lowercase())
        );
    }

    #[test]
    fn drops_locations_exceeding_max_location_bytes() {
        let huge = format!(
            "<urlset><url><loc>https://example.test/{}</loc></url></urlset>",
            "a".repeat(MAX_LOCATION_BYTES + 10)
        );
        let doc = SitemapDocumentReader
            .parse(huge.as_bytes())
            .expect("long loc parses as None entry");
        assert_eq!(doc.locations, vec![None]);
    }

    #[test]
    fn rejects_more_than_50000_entries_with_too_many_entries() {
        let mut xml =
            String::from(r#"<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">"#);
        for i in 1..=(MAX_SITEMAP_ENTRIES + 1) {
            xml.push_str(&format!("<url><loc>https://fixtures.test/{i}</loc></url>"));
        }
        xml.push_str("</urlset>");
        let err = SitemapDocumentReader
            .parse(xml.as_bytes())
            .expect_err("50001 entries must fail");
        assert_eq!(err.reason, SitemapXmlReason::TooManyEntries);
        assert_eq!(err.line, 1);
    }

    #[test]
    fn syntax_error_takes_precedence_over_earlier_structural_problem() {
        let err = SitemapDocumentReader
            .parse(b"<feed>\n<unclosed>")
            .expect_err("must fail");
        assert_eq!(err.reason, SitemapXmlReason::TagNotClosed);
        assert_eq!(err.line, 2);
    }

    #[test]
    fn gzip_bomb_exceeding_50_mib_returns_too_large_without_oom() {
        let mut encoder = GzEncoder::new(Vec::new(), Compression::fast());
        let block = vec![b' '; 1024 * 1024];
        for _ in 0..51 {
            encoder.write_all(&block).expect("write block");
        }
        let bomb = encoder.finish().expect("finish bomb");
        assert_eq!(SitemapDocumentReader.decode(&bomb), DecodeResult::TooLarge);
    }

    #[test]
    fn utf16_bom_sitemap_decodes_and_parses_cleanly() {
        let xml = r#"<?xml version="1.0" encoding="UTF-16"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>https://example.test/page</loc></url></urlset>"#;
        let mut utf16le = vec![0xFFu8, 0xFEu8];
        for unit in xml.encode_utf16() {
            utf16le.extend_from_slice(&unit.to_le_bytes());
        }
        let parsed = SitemapDocumentReader
            .parse(&utf16le)
            .expect("UTF-16LE BOM sitemap must parse");
        assert_eq!(parsed.locations.len(), 1);
        assert_eq!(
            parsed.locations[0].as_deref(),
            Some("https://example.test/page")
        );
    }
}
