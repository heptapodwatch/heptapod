//! Byte-exact ports of the PHP encoders the channel requests went through.

use serde_json::Value;
use std::fmt::Write as _;

/// `json_encode($value)`, plus `JSON_UNESCAPED_UNICODE` when `unescaped_unicode` is set. Slashes stay escaped.
pub fn json_encode(value: &Value, unescaped_unicode: bool) -> String {
    let mut out = String::new();
    write_json(&mut out, value, unescaped_unicode);
    out
}

fn write_json(out: &mut String, value: &Value, unescaped_unicode: bool) {
    match value {
        Value::Null => out.push_str("null"),
        Value::Bool(flag) => out.push_str(if *flag { "true" } else { "false" }),
        // Channel payloads carry only integers; PHP's float formatting is not ported.
        Value::Number(number) => out.push_str(&number.to_string()),
        Value::String(text) => write_json_string(out, text, unescaped_unicode),
        Value::Array(items) => {
            out.push('[');
            for (index, item) in items.iter().enumerate() {
                if index > 0 {
                    out.push(',');
                }
                write_json(out, item, unescaped_unicode);
            }
            out.push(']');
        }
        Value::Object(map) => {
            out.push('{');
            for (index, (key, item)) in map.iter().enumerate() {
                if index > 0 {
                    out.push(',');
                }
                write_json_string(out, key, unescaped_unicode);
                out.push(':');
                write_json(out, item, unescaped_unicode);
            }
            out.push('}');
        }
    }
}

fn write_json_string(out: &mut String, text: &str, unescaped_unicode: bool) {
    out.push('"');
    for character in text.chars() {
        match character {
            '"' => out.push_str("\\\""),
            '\\' => out.push_str("\\\\"),
            '/' => out.push_str("\\/"),
            '\u{08}' => out.push_str("\\b"),
            '\u{0C}' => out.push_str("\\f"),
            '\n' => out.push_str("\\n"),
            '\r' => out.push_str("\\r"),
            '\t' => out.push_str("\\t"),
            // PHP keeps escaping the JavaScript line terminators under JSON_UNESCAPED_UNICODE.
            '\u{00}'..='\u{1F}' | '\u{2028}' | '\u{2029}' => push_unicode_escape(out, character),
            '\u{20}'..='\u{7F}' => out.push(character),
            _ if unescaped_unicode => out.push(character),
            _ => push_unicode_escape(out, character),
        }
    }
    out.push('"');
}

fn push_unicode_escape(out: &mut String, character: char) {
    let mut units = [0u16; 2];
    for unit in character.encode_utf16(&mut units) {
        let _ = write!(out, "\\u{unit:04x}");
    }
}

/// `http_build_query()` over string pairs: `urlencode()` with `+` for spaces.
pub fn form_encode(pairs: &[(&str, &str)]) -> String {
    pairs
        .iter()
        .map(|(name, value)| format!("{}={}", urlencode(name), urlencode(value)))
        .collect::<Vec<_>>()
        .join("&")
}

fn urlencode(text: &str) -> String {
    let mut out = String::with_capacity(text.len());
    for byte in text.bytes() {
        match byte {
            b'A'..=b'Z' | b'a'..=b'z' | b'0'..=b'9' | b'-' | b'_' | b'.' => {
                out.push(char::from(byte))
            }
            b' ' => out.push('+'),
            _ => {
                let _ = write!(out, "%{byte:02X}");
            }
        }
    }
    out
}

/// `htmlspecialchars($text)` with PHP 8.1+ defaults (`ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401`).
pub fn htmlspecialchars(text: &str) -> String {
    let mut out = String::with_capacity(text.len());
    for character in text.chars() {
        match character {
            '&' => out.push_str("&amp;"),
            '"' => out.push_str("&quot;"),
            '\'' => out.push_str("&#039;"),
            '<' => out.push_str("&lt;"),
            '>' => out.push_str("&gt;"),
            _ => out.push(character),
        }
    }
    out
}

/// `nl2br($text, false)`: `<br>` before every `\r\n`, `\n\r`, `\n` or `\r`.
pub fn nl2br(text: &str) -> String {
    let mut out = String::with_capacity(text.len());
    let mut characters = text.chars().peekable();
    while let Some(character) = characters.next() {
        if character != '\n' && character != '\r' {
            out.push(character);
            continue;
        }
        out.push_str("<br>");
        out.push(character);
        let pair = if character == '\n' { '\r' } else { '\n' };
        if characters.next_if_eq(&pair).is_some() {
            out.push(pair);
        }
    }
    out
}

/// PHP `trim()`'s default character set.
pub fn is_blank(text: &str) -> bool {
    text.trim_matches([' ', '\t', '\n', '\r', '\0', '\x0B'])
        .is_empty()
}
