//! Slack Block Kit with a Mattermost-compatible fallback text (PHP `RenderedAlert::toSlack()` and its helpers).

use crate::rendered::{RenderError, RenderedAlert, bounded, cut};
use serde_json::{Map, Value, json};

// https://docs.slack.dev/reference/block-kit/blocks/header-block/
// https://docs.slack.dev/reference/block-kit/blocks/section-block/
const TITLE_LIMIT: usize = 150;
const BODY_LIMIT: usize = 3000;
const FIELD_LIMIT: usize = 2000;
const ELLIPSIS: &str = "…";

/// The `SlackMessage::toArray()` payload; the bot channel adds its `channel` first.
pub fn message(
    alert: &RenderedAlert,
    channel: Option<&str>,
) -> Result<Map<String, Value>, RenderError> {
    let narrative = alert
        .narrative
        .iter()
        .map(|line| escape(line))
        .collect::<Vec<_>>()
        .join("\n");
    let section_text = bounded_escaped(
        &narrative,
        BODY_LIMIT as i64,
        &escape(&alert.labels.truncated),
    )?;
    let (fields, overflow_site_section) = metadata_blocks(alert)?;

    let mut section = Map::new();
    section.insert("type".into(), "section".into());
    section.insert("text".into(), mrkdwn(&section_text));
    if !fields.is_empty() {
        section.insert(
            "fields".into(),
            fields.iter().map(|field| mrkdwn(field)).collect(),
        );
    }
    let mut blocks = vec![
        json!({"type": "header", "text": {"type": "plain_text", "text": alert.title(false, TITLE_LIMIT)?}}),
        Value::Object(section),
    ];
    if let Some(site) = overflow_site_section {
        blocks.push(json!({"type": "section", "text": mrkdwn(&site)}));
    }
    if let Some(url) = &alert.link {
        blocks.push(json!({"type": "section", "text": mrkdwn(&link(url, link_label(alert, url)))}));
    }
    if !super::php::is_blank(&alert.instance_name) {
        let instance = bounded(&alert.instance_name, BODY_LIMIT, ELLIPSIS)?;
        blocks.push(
            json!({"type": "context", "elements": [{"type": "plain_text", "text": instance}]}),
        );
    }

    let mut payload = Map::new();
    if let Some(channel) = channel {
        payload.insert("channel".into(), channel.into());
    }
    payload.insert("text".into(), fallback_text(alert)?.into());
    payload.insert("blocks".into(), blocks.into());
    payload.insert("unfurl_links".into(), false.into());
    payload.insert("unfurl_media".into(), false.into());
    Ok(payload)
}

/// Keep mrkdwn enabled so explicit `<url|label>` links work; `verbatim` stops auto-linking untrusted text.
fn mrkdwn(text: &str) -> Value {
    json!({"type": "mrkdwn", "text": text, "verbatim": true})
}

fn metadata_blocks(alert: &RenderedAlert) -> Result<(Vec<String>, Option<String>), RenderError> {
    if alert.system {
        return Ok((Vec::new(), None));
    }
    let labels = &alert.labels;
    let mut fields = Vec::new();
    let mut overflow_site_section = None;
    if alert.check_type.is_some() {
        fields.push(field(&labels.field_check, &escape(&alert.check_name))?);
    }
    let site_prefix = format!("*{}*\n", escape(&labels.field_site));
    if let Some(site_link) = site_link(alert, FIELD_LIMIT as i64 - site_prefix.len() as i64)? {
        fields.push(site_prefix + &site_link);
    } else {
        // Site URLs up to 2,048 bytes exceed the 2,000-byte field cap; keep them clickable in a 3,000-byte section.
        let section_budget = BODY_LIMIT as i64 - site_prefix.len() as i64;
        let site = match site_link(alert, section_budget)? {
            Some(site_link) => site_link,
            None => bounded_escaped(&escape(&alert.site_url()?), section_budget, ELLIPSIS)?,
        };
        overflow_site_section = Some(site_prefix + &site);
    }
    fields.push(field(&labels.field_since, &escape(&alert.since_text))?);
    if let Some(duration) = &alert.duration {
        fields.push(field(&labels.field_duration, &escape(duration))?);
    }
    Ok((fields, overflow_site_section))
}

fn field(label: &str, escaped_value: &str) -> Result<String, RenderError> {
    let prefix = format!("*{}*\n", escape(label));
    let value = bounded_escaped(
        escaped_value,
        FIELD_LIMIT as i64 - prefix.len() as i64,
        ELLIPSIS,
    )?;
    Ok(prefix + &value)
}

fn fallback_text(alert: &RenderedAlert) -> Result<String, RenderError> {
    let link = match &alert.link {
        Some(url) => format!("\n{}", link(url, link_label(alert, url))),
        None => String::new(),
    };
    let body_limit = BODY_LIMIT as i64 - link.len() as i64;
    let truncated = escape(&alert.labels.truncated);
    if body_limit < truncated.len() as i64 {
        return Err(RenderError::NoRoomForContent);
    }
    let mut title = escape(&alert.title(false, TITLE_LIMIT)?);
    let narrative = alert
        .narrative
        .iter()
        .map(|line| escape(line))
        .collect::<Vec<_>>();
    if alert.system {
        let body = [title]
            .into_iter()
            .chain(narrative)
            .collect::<Vec<_>>()
            .join("\n");
        return Ok(bounded_escaped(&body, body_limit, &truncated)? + &link);
    }
    let before_site = alert
        .check_line
        .iter()
        .map(|line| escape(line))
        .collect::<Vec<_>>();
    let mut after_site = vec![escape(&alert.since_line)];
    if let Some(duration_line) = &alert.duration_line {
        after_site.push(escape(duration_line));
    }
    let other_meta_bytes = [before_site.as_slice(), after_site.as_slice()]
        .concat()
        .join("\n")
        .len() as i64
        + 2;
    let site_prefix = format!("{}: ", escape(&alert.labels.field_site));
    let site_budget =
        (body_limit - site_prefix.len() as i64 - other_meta_bytes - truncated.len() as i64 - 32)
            .max(0);
    let site = match site_link(alert, site_budget)? {
        Some(site_link) => site_link,
        None => bounded_escaped(
            &escape(&alert.site_url()?),
            site_budget.max(ELLIPSIS.len() as i64),
            ELLIPSIS,
        )?,
    };
    let meta_lines = [before_site, vec![site_prefix + &site], after_site].concat();
    let meta = format!("\n{}", meta_lines.join("\n"));
    let narrative = narrative.join("\n");
    let mut narrative_budget = body_limit - title.len() as i64 - 1 - meta.len() as i64;
    if narrative_budget < truncated.len() as i64 {
        let title_budget = body_limit - meta.len() as i64 - 1 - truncated.len() as i64;
        if title_budget >= ELLIPSIS.len() as i64 {
            title = bounded_escaped(&title, title_budget, ELLIPSIS)?;
            narrative_budget = body_limit - title.len() as i64 - 1 - meta.len() as i64;
        }
    }
    if narrative_budget >= truncated.len() as i64 {
        let narrative = bounded_escaped(&narrative, narrative_budget, &truncated)?;
        return Ok(format!("{title}\n{narrative}{meta}{link}"));
    }
    Ok(bounded_escaped(
        &format!("{title}\n{narrative}{meta}"),
        body_limit,
        &truncated,
    )? + &link)
}

fn site_link(alert: &RenderedAlert, max_bytes: i64) -> Result<Option<String>, RenderError> {
    let url = alert.site_url()?;
    let Some(without_scheme) = strip_http_scheme(&url) else {
        return Ok(None);
    };
    // PCRE `\S+\z` without the u flag: at least one byte, none of them ASCII whitespace (VT included).
    if without_scheme.is_empty()
        || without_scheme
            .bytes()
            .any(|byte| matches!(byte, b' ' | b'\t' | b'\n' | b'\x0B' | b'\x0C' | b'\r'))
    {
        return Ok(None);
    }
    let display = without_scheme
        .find(['?', '#'])
        .map_or(without_scheme, |end| &without_scheme[..end]);
    let display = display.trim_end_matches('/');
    let display = if display.is_empty() {
        url.as_str()
    } else {
        display
    };
    for label in [
        bounded(display, 120, ELLIPSIS)?,
        alert.labels.open_site.clone(),
    ] {
        let linked = link(&url, &label);
        if linked.len() as i64 <= max_bytes {
            return Ok(Some(linked));
        }
    }
    Ok(None)
}

/// The rest after a case-insensitive `http://` or `https://`.
fn strip_http_scheme(url: &str) -> Option<&str> {
    ["https://", "http://"].into_iter().find_map(|scheme| {
        url.get(..scheme.len())
            .filter(|prefix| prefix.eq_ignore_ascii_case(scheme))
            .map(|_| &url[scheme.len()..])
    })
}

fn link_label<'a>(alert: &'a RenderedAlert, url: &str) -> &'a str {
    if url_path(url).contains("/incidents/") {
        &alert.labels.open_incident
    } else {
        &alert.labels.view
    }
}

/// PHP `parse_url($url, PHP_URL_PATH)` for an absolute URL; empty when it has no path.
fn url_path(url: &str) -> &str {
    let rest = url.split_once("://").map_or(url, |(_, rest)| rest);
    let Some(start) = rest
        .find(['/', '?', '#'])
        .filter(|&start| rest[start..].starts_with('/'))
    else {
        return "";
    };
    let path = &rest[start..];
    path.find(['?', '#']).map_or(path, |end| &path[..end])
}

/// Percent-encode delimiters that break Slack `<url|label>` or Mattermost's `[label](url)` Markdown rewrite.
fn link(url: &str, label: &str) -> String {
    let mut safe_url = String::with_capacity(url.len());
    for character in url.chars() {
        match character {
            '&' => safe_url.push_str("&amp;"),
            '<' => safe_url.push_str("%3C"),
            '>' => safe_url.push_str("%3E"),
            '|' => safe_url.push_str("%7C"),
            ' ' => safe_url.push_str("%20"),
            '(' => safe_url.push_str("%28"),
            ')' => safe_url.push_str("%29"),
            '\\' => safe_url.push_str("%5C"),
            _ => safe_url.push(character),
        }
    }
    let mut safe_label = String::with_capacity(label.len());
    for character in escape(label).chars() {
        match character {
            '|' => safe_label.push_str("%7C"),
            '[' => safe_label.push_str("%5B"),
            ']' => safe_label.push_str("%5D"),
            '\\' => safe_label.push_str("%5C"),
            _ => safe_label.push(character),
        }
    }
    format!("<{safe_url}|{safe_label}>")
}

fn escape(text: &str) -> String {
    text.replace('&', "&amp;")
        .replace('<', "&lt;")
        .replace('>', "&gt;")
}

/// Bounds escaped text without leaving a partial `<…>` link or `&…;` entity at the cut.
fn bounded_escaped(escaped: &str, limit: i64, suffix: &str) -> Result<String, RenderError> {
    if limit < suffix.len() as i64 {
        return Err(RenderError::NoRoomForContent);
    }
    let limit = limit as usize;
    if escaped.len() <= limit {
        return Ok(escaped.to_owned());
    }
    let mut kept = cut(escaped, limit - suffix.len());
    if let Some(last_open) = kept.rfind('<')
        && kept
            .rfind('>')
            .is_none_or(|last_close| last_open > last_close)
    {
        kept = &kept[..last_open];
    }
    Ok(strip_partial_entity(kept) + suffix)
}

/// `preg_replace('/&[^;]{0,4}$/', '', $text)`: the leftmost `&` followed by at most four non-`;` bytes up to the
/// end, or up to a final newline, which `$` also matches before.
fn strip_partial_entity(text: &str) -> String {
    for (start, _) in text.match_indices('&') {
        let tail = &text[start + 1..];
        if tail.contains(';') {
            continue;
        }
        if tail.len() <= 4 {
            return text[..start].to_owned();
        }
        if tail.len() == 5 && tail.ends_with('\n') {
            return text[..start].to_owned() + "\n";
        }
    }
    text.to_owned()
}
