use percent_encoding::{AsciiSet, NON_ALPHANUMERIC, percent_decode_str, utf8_percent_encode};
use regex::Regex;
use serde::Deserialize;
use serde_json::{Map, Value};
use std::collections::BTreeSet;
use std::sync::OnceLock;

const CREDENTIAL_PARAMS_JSON: &str = include_str!("../../../../config/credential-parameters.json");

// RFC 3986 unreserved set: ALPHA / DIGIT / "-" / "." / "_" / "~"
const RAW_URLENCODE_SET: &AsciiSet = &NON_ALPHANUMERIC
    .remove(b'-')
    .remove(b'.')
    .remove(b'_')
    .remove(b'~');

#[derive(Deserialize)]
struct CredentialPolicy {
    names: Vec<String>,
    #[serde(rename = "suffixPattern")]
    suffix_pattern: String,
}

struct CompiledCredentialPolicy {
    names: Vec<String>,
    suffix_re: Regex,
    url_query_re: Regex,
    query_param_re: Regex,
}

fn credential_policy() -> &'static CompiledCredentialPolicy {
    static POLICY: OnceLock<CompiledCredentialPolicy> = OnceLock::new();
    POLICY.get_or_init(|| {
        let parsed: CredentialPolicy = serde_json::from_str(CREDENTIAL_PARAMS_JSON)
            .expect("config/credential-parameters.json must be valid JSON");
        CompiledCredentialPolicy {
            names: parsed.names,
            suffix_re: Regex::new(&parsed.suffix_pattern)
                .expect("credential suffixPattern must be valid regex"),
            url_query_re: Regex::new(r#"(?i)(https?://[^\s?#"<>']*\?)([^\s#"<>']*)"#)
                .expect("url query regex"),
            query_param_re: Regex::new(r"(^|[&;])([^&;=]+)=([^&;]*)").expect("query param regex"),
        }
    })
}

#[derive(Debug, Clone, Default)]
pub struct RedactionContext {
    pub secrets: Vec<String>,
    pub urls: Vec<String>,
}

impl RedactionContext {
    pub fn new(secrets: Vec<String>, urls: Vec<String>) -> Self {
        Self { secrets, urls }
    }
}

pub struct SecretRedactor;

impl SecretRedactor {
    pub fn redact(text: &str, secrets: &[String], urls: &[String]) -> String {
        let after_secrets = Self::redact_secrets(text, secrets, urls);
        Self::mask_credential_parameters(&after_secrets)
    }

    pub fn redact_value(
        value: &Value,
        secrets: &[String],
        urls: &[String],
        redact_numeric: bool,
    ) -> Value {
        match value {
            Value::String(s) => Value::String(Self::redact(s, secrets, urls)),
            Value::Number(n) if redact_numeric => {
                let text = n.to_string();
                let redacted = Self::redact(&text, secrets, urls);
                if redacted != text {
                    Value::String(redacted)
                } else {
                    Value::Number(n.clone())
                }
            }
            Value::Array(items) => Value::Array(
                items
                    .iter()
                    .map(|item| Self::redact_value(item, secrets, urls, redact_numeric))
                    .collect(),
            ),
            Value::Object(map) => {
                let mut out = Map::with_capacity(map.len());
                for (k, v) in map {
                    let nk = Self::redact(k, secrets, urls);
                    out.insert(nk, Self::redact_value(v, secrets, urls, redact_numeric));
                }
                Value::Object(out)
            }
            other => other.clone(),
        }
    }

    fn mask_credential_parameters(text: &str) -> String {
        let policy = credential_policy();
        policy
            .url_query_re
            .replace_all(text, |caps: &regex::Captures<'_>| {
                let prefix = &caps[1];
                let query = &caps[2];
                let masked =
                    policy
                        .query_param_re
                        .replace_all(query, |pc: &regex::Captures<'_>| {
                            let sep = &pc[1];
                            let name = &pc[2];
                            let val = &pc[3];
                            if !val.is_empty() && Self::is_credential_name(name) {
                                format!("{sep}{name}=[redacted]")
                            } else {
                                format!("{sep}{name}={val}")
                            }
                        });
                format!("{prefix}{masked}")
            })
            .into_owned()
    }

    fn is_credential_name(name: &str) -> bool {
        let policy = credential_policy();
        let replaced = name.replace('+', " ");
        let decoded = percent_decode_str(&replaced).decode_utf8_lossy();
        let stripped = strip_trailing_array_brackets(&decoded).to_ascii_lowercase();
        policy.names.iter().any(|n| n == &stripped) || policy.suffix_re.is_match(&stripped)
    }

    fn redact_secrets(text: &str, secrets: &[String], urls: &[String]) -> String {
        let mut values: Vec<String> = secrets.to_vec();
        for url_str in urls {
            if !url_str.starts_with("http") {
                continue;
            }
            let Ok(parsed) = url::Url::parse(url_str) else {
                continue;
            };
            if secrets.iter().any(|s| s == url_str) {
                for segment in parsed.path().split('/') {
                    if !segment.is_empty() {
                        values.push(segment.to_owned());
                        values.push(percent_decode_str(segment).decode_utf8_lossy().into_owned());
                    }
                }
            }
            if !parsed.username().is_empty() {
                values.push(parsed.username().to_owned());
                values.push(
                    percent_decode_str(parsed.username())
                        .decode_utf8_lossy()
                        .into_owned(),
                );
            }
            if let Some(pass) = parsed.password() {
                values.push(pass.to_owned());
                values.push(percent_decode_str(pass).decode_utf8_lossy().into_owned());
            }
            if let Some(query) = parsed.query() {
                values.push(query.to_owned());
                values.push(percent_decode_str(query).decode_utf8_lossy().into_owned());
                for param in query.split('&') {
                    if let Some((_, val)) = param.split_once('=') {
                        values.push(val.to_owned());
                        let plus_decoded = val.replace('+', " ");
                        values.push(
                            percent_decode_str(&plus_decoded)
                                .decode_utf8_lossy()
                                .into_owned(),
                        );
                    }
                }
            }
        }

        let mut candidates = BTreeSet::new();
        for value in values {
            let raw_dec = percent_decode_str(&value).decode_utf8_lossy().into_owned();
            let form_dec = percent_decode_str(&value.replace('+', " "))
                .decode_utf8_lossy()
                .into_owned();
            for variant in [value, raw_dec, form_dec] {
                let filtered = strip_controls(&variant);
                candidates.insert(variant);
                candidates.insert(filtered);
            }
        }

        let mut redactions = BTreeSet::new();
        for secret in candidates {
            if secret.chars().count() >= 4 {
                if let Ok(json_encoded) = serde_json::to_string(&secret)
                    && json_encoded.len() >= 2
                {
                    let inner = &json_encoded[1..json_encoded.len() - 1];
                    redactions.insert(inner.replace('/', "\\/"));
                    redactions.insert(escape_json_unicode(inner));
                    redactions.insert(inner.to_owned());
                }
                let raw_enc = utf8_percent_encode(&secret, RAW_URLENCODE_SET).to_string();
                let form_enc = raw_enc.replace("%20", "+").replace('~', "%7E");
                redactions.insert(raw_enc);
                redactions.insert(form_enc);
                redactions.insert(secret);
            }
        }

        if redactions.is_empty() {
            return text.to_owned();
        }
        let mask = "[redacted]";
        redactions.insert(mask.to_owned());

        let (filtered, offsets) = filter_controls_with_offsets(text);
        let text_lower = text.to_ascii_lowercase();
        let filtered_lower = filtered.to_ascii_lowercase();

        let mut ranges: Vec<(usize, usize)> = Vec::new();
        for variant in &redactions {
            let v_lower = variant.to_ascii_lowercase();
            if v_lower.is_empty() {
                continue;
            }
            collect_matches(&text_lower, &v_lower, &[], &mut ranges);
            if !offsets.is_empty() {
                collect_matches(&filtered_lower, &v_lower, &offsets, &mut ranges);
            }
        }

        if ranges.is_empty() {
            return text.to_owned();
        }

        ranges.sort_unstable();
        let mut merged: Vec<(usize, usize)> = Vec::with_capacity(ranges.len());
        for (start, end) in ranges {
            if let Some(last) = merged.last_mut()
                && start <= last.1
            {
                last.1 = last.1.max(end);
            } else {
                merged.push((start, end));
            }
        }

        let mut out = String::with_capacity(text.len());
        let mut copied = 0usize;
        for (start, end) in merged {
            if start >= copied
                && end <= text.len()
                && text.is_char_boundary(start)
                && text.is_char_boundary(end)
            {
                out.push_str(&text[copied..start]);
                out.push_str(mask);
                copied = end;
            }
        }
        out.push_str(&text[copied..]);
        out
    }
}

fn strip_trailing_array_brackets(s: &str) -> &str {
    if let Some(open) = s.rfind('[')
        && s.ends_with(']')
        && s[open + 1..s.len() - 1].bytes().all(|b| b.is_ascii_digit())
    {
        return &s[..open];
    }
    s
}

fn is_control_char(c: char) -> bool {
    let cp = c as u32;
    cp <= 0x1F || (0x7F..=0x9F).contains(&cp)
}

fn strip_controls(s: &str) -> String {
    s.chars().filter(|c| !is_control_char(*c)).collect()
}

fn filter_controls_with_offsets(text: &str) -> (String, Vec<(usize, usize)>) {
    let mut filtered = String::with_capacity(text.len());
    let mut offsets = Vec::new();
    let mut removed = 0usize;
    let mut in_run = false;
    let mut run_filtered_pos = 0usize;

    for ch in text.chars() {
        if is_control_char(ch) {
            if !in_run {
                in_run = true;
                run_filtered_pos = filtered.len();
            }
            removed += ch.len_utf8();
        } else {
            if in_run {
                offsets.push((run_filtered_pos, removed));
                in_run = false;
            }
            filtered.push(ch);
        }
    }
    if in_run {
        offsets.push((run_filtered_pos, removed));
    }
    (filtered, offsets)
}

fn collect_matches(
    haystack: &str,
    needle: &str,
    offsets: &[(usize, usize)],
    out: &mut Vec<(usize, usize)>,
) {
    let nlen = needle.len();
    let mut searched = 0usize;
    while searched + nlen <= haystack.len() {
        let Some(rel) = haystack[searched..].find(needle) else {
            break;
        };
        let pos = searched + rel;
        let end = pos + nlen;
        if offsets.is_empty() {
            out.push((pos, end));
        } else {
            let mut start_shift = 0usize;
            let mut end_shift = 0usize;
            for &(fpos, cum_removed) in offsets {
                if fpos <= pos {
                    start_shift = cum_removed;
                }
                if fpos < end {
                    end_shift = cum_removed;
                } else {
                    break;
                }
            }
            out.push((pos + start_shift, end + end_shift));
        }
        searched = pos + 1;
        while searched < haystack.len() && !haystack.is_char_boundary(searched) {
            searched += 1;
        }
    }
}

fn escape_json_unicode(s: &str) -> String {
    let mut out = String::with_capacity(s.len());
    for ch in s.chars() {
        if ch == '/' {
            out.push_str("\\/");
        } else if ch.is_ascii() {
            out.push(ch);
        } else {
            let mut buf = [0u16; 2];
            for unit in ch.encode_utf16(&mut buf) {
                out.push_str(&format!("\\u{unit:04x}"));
            }
        }
    }
    out
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn masks_credential_query_parameters() {
        let input = "https://example.test/cb?foo=1&api_key=abc123&my_token=xyz&bar=2";
        let out = SecretRedactor::redact(input, &[], &[]);
        assert_eq!(
            out,
            "https://example.test/cb?foo=1&api_key=[redacted]&my_token=[redacted]&bar=2"
        );
    }

    #[test]
    fn redacts_literal_and_encoded_secrets() {
        let secrets = vec!["my-secret/val".to_owned()];
        let out = SecretRedactor::redact("echo my-secret/val and my-secret%2Fval", &secrets, &[]);
        assert_eq!(out, "echo [redacted] and [redacted]");
    }

    #[test]
    fn redacts_form_encoded_tilde_and_unicode_json_secrets() {
        let secrets = vec!["sec~ret val".to_owned(), "päss/wörd".to_owned()];
        let out = SecretRedactor::redact(
            "form=sec%7Eret+val json=p\\u00e4ss\\/w\\u00f6rd",
            &secrets,
            &[],
        );
        assert_eq!(out, "form=[redacted] json=[redacted]");
    }
}
