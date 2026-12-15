//! Laravel's JSON translations as the app loads them, and the locale formatting the mail builders use.
//!
//! The app merges the addon catalogs (`addons/*/lang/<locale>.json`, `loadJsonTranslationsFrom`) and then the area
//! files `lang/<locale>/*.json` on top (`AreaTranslationLoader`, sorted by file name). JSON keys have no locale
//! fallback in Laravel; a missing key is an error here instead of the bare key.

use std::collections::{BTreeMap, HashMap};
use std::path::Path;

use chrono::{DateTime, Datelike, Utc};
use serde_json::Value as Json;

/// The locales the app supports (`config('app.supported_locales')`).
pub const LOCALES: [&str; 2] = ["en", "de"];

#[derive(Debug, thiserror::Error)]
pub enum TranslationError {
    #[error("translation catalog {path}: {message}")]
    Catalog { path: String, message: String },
    #[error("unsupported locale {0}")]
    Locale(String),
    #[error("missing translation {locale} {key}")]
    Missing { locale: String, key: String },
    #[error("translation {key} has a plural form this port does not select: {line}")]
    Plural { key: String, line: String },
}

/// A translation parameter: Laravel replaces `:name`, `:Name` and `:NAME`.
pub type Params = BTreeMap<String, String>;

#[derive(Debug, Clone, Default)]
pub struct Translator {
    lines: HashMap<String, HashMap<String, String>>,
}

impl Translator {
    /// Loads every supported locale from the app at `root` (the directory with `lang/` and `addons/`).
    pub fn load(root: &Path) -> Result<Self, TranslationError> {
        let mut lines = HashMap::new();
        for locale in LOCALES {
            let mut catalog = HashMap::new();
            let mut addon_files: Vec<_> = read_dir(&root.join("addons"))?
                .into_iter()
                .map(|addon| addon.join("lang").join(format!("{locale}.json")))
                .filter(|path| path.is_file())
                .collect();
            addon_files.sort();
            let mut area_files: Vec<_> = read_dir(&root.join("lang").join(locale))?
                .into_iter()
                .filter(|path| {
                    path.extension()
                        .is_some_and(|extension| extension == "json")
                })
                .collect();
            area_files.sort();
            for path in addon_files.iter().chain(&area_files) {
                merge(&mut catalog, path)?;
            }
            lines.insert(locale.to_owned(), catalog);
        }
        Ok(Self { lines })
    }

    /// `__($key, $params, $locale)` for a JSON key.
    pub fn get(
        &self,
        key: &str,
        params: &Params,
        locale: &str,
    ) -> Result<String, TranslationError> {
        Ok(make_replacements(self.line(key, locale)?, params))
    }

    /// `Lang::has($key, $locale)` for a JSON key.
    pub fn has(&self, key: &str, locale: &str) -> bool {
        self.lines
            .get(locale)
            .is_some_and(|lines| lines.contains_key(key))
    }

    /// `trans_choice` for the `one|many` lines the mail catalogs use, with the English and German rule.
    pub fn choice(
        &self,
        key: &str,
        count: i64,
        params: &Params,
        locale: &str,
    ) -> Result<String, TranslationError> {
        let line = self.line(key, locale)?;
        let forms: Vec<&str> = line.split('|').collect();
        let selected = match forms.as_slice() {
            [single] => *single,
            [one, other] if !one.starts_with(['{', '[']) && !other.starts_with(['{', '[']) => {
                if count == 1 {
                    one
                } else {
                    other
                }
            }
            _ => {
                return Err(TranslationError::Plural {
                    key: key.to_owned(),
                    line: line.to_owned(),
                });
            }
        };
        let mut params = params.clone();
        params
            .entry("count".to_owned())
            .or_insert_with(|| count.to_string());
        Ok(make_replacements(selected, &params))
    }

    fn line(&self, key: &str, locale: &str) -> Result<&str, TranslationError> {
        self.lines
            .get(locale)
            .ok_or_else(|| TranslationError::Locale(locale.to_owned()))?
            .get(key)
            .map(String::as_str)
            .ok_or_else(|| TranslationError::Missing {
                locale: locale.to_owned(),
                key: key.to_owned(),
            })
    }
}

fn read_dir(path: &Path) -> Result<Vec<std::path::PathBuf>, TranslationError> {
    let entries = std::fs::read_dir(path).map_err(|error| TranslationError::Catalog {
        path: path.display().to_string(),
        message: error.to_string(),
    })?;
    entries
        .map(|entry| {
            entry
                .map(|entry| entry.path())
                .map_err(|error| TranslationError::Catalog {
                    path: path.display().to_string(),
                    message: error.to_string(),
                })
        })
        .collect()
}

fn merge(catalog: &mut HashMap<String, String>, path: &Path) -> Result<(), TranslationError> {
    let error = |message: String| TranslationError::Catalog {
        path: path.display().to_string(),
        message,
    };
    let text = std::fs::read_to_string(path).map_err(|e| error(e.to_string()))?;
    let lines: BTreeMap<String, String> =
        serde_json::from_str(&text).map_err(|e| error(e.to_string()))?;
    catalog.extend(lines);
    Ok(())
}

/// `Translator::makeReplacements`: one `strtr` pass, the longest placeholder first.
pub fn make_replacements(line: &str, params: &Params) -> String {
    if params.is_empty() {
        return line.to_owned();
    }
    let mut replacements: Vec<(String, String)> = Vec::with_capacity(params.len() * 3);
    for (key, value) in params {
        replacements.push((format!(":{}", ucfirst(key)), ucfirst(value)));
        replacements.push((format!(":{}", key.to_uppercase()), value.to_uppercase()));
        replacements.push((format!(":{key}"), value.clone()));
    }
    strtr(line, &replacements)
}

/// PHP's `strtr($subject, $pairs)`: at each position the longest matching key wins; replaced text is not rescanned.
/// For equal keys the last pair wins, as in a PHP array.
pub fn strtr(subject: &str, pairs: &[(String, String)]) -> String {
    let mut by_key: BTreeMap<&str, &str> = BTreeMap::new();
    for (key, value) in pairs {
        if !key.is_empty() {
            by_key.insert(key, value);
        }
    }
    let mut keys: Vec<(&str, &str)> = by_key.into_iter().collect();
    keys.sort_by_key(|(key, _)| std::cmp::Reverse(key.len()));
    let mut out = String::with_capacity(subject.len());
    let mut rest = subject;
    'scan: while let Some(character) = rest.chars().next() {
        for (key, value) in &keys {
            if rest.starts_with(key) {
                out.push_str(value);
                rest = &rest[key.len()..];
                continue 'scan;
            }
        }
        out.push(character);
        rest = &rest[character.len_utf8()..];
    }
    out
}

/// `Str::ucfirst`.
pub fn ucfirst(text: &str) -> String {
    let mut characters = text.chars();
    match characters.next() {
        Some(first) => first.to_uppercase().chain(characters).collect(),
        None => String::new(),
    }
}

/// A JSON scalar as PHP's string conversion prints it.
pub fn php_string(value: &Json) -> Option<String> {
    match value {
        Json::String(text) => Some(text.clone()),
        Json::Number(number) => Some(number.to_string()),
        Json::Bool(true) => Some("1".to_owned()),
        Json::Bool(false) | Json::Null => Some(String::new()),
        Json::Array(_) | Json::Object(_) => None,
    }
}

/// `Number::format($value, precision: $min, maxPrecision: $max, locale: $locale)` for English and German.
pub fn format_number(value: f64, min_fraction: usize, max_fraction: usize, locale: &str) -> String {
    let (group, decimal) = if locale == "de" {
        ('.', ',')
    } else {
        (',', '.')
    };
    let formatted = format!("{:.*}", max_fraction, value.abs());
    let (integer, fraction) = formatted.split_once('.').unwrap_or((&formatted, ""));
    let mut fraction = fraction.to_owned();
    while fraction.len() > min_fraction && fraction.ends_with('0') {
        fraction.pop();
    }
    let mut grouped = String::new();
    for (index, digit) in integer.chars().enumerate() {
        if index > 0 && (integer.len() - index) % 3 == 0 {
            grouped.push(group);
        }
        grouped.push(digit);
    }
    let sign = if value < 0.0 && formatted.chars().any(|c| c.is_ascii_digit() && c != '0') {
        "-"
    } else {
        ""
    };
    if fraction.is_empty() {
        format!("{sign}{grouped}")
    } else {
        format!("{sign}{grouped}{decimal}{fraction}")
    }
}

/// PHP's `round()`: half away from zero, at `precision` decimals.
pub fn php_round(value: f64, precision: i32) -> f64 {
    let factor = 10f64.powi(precision);
    (value * factor).round() / factor
}

/// `IntlDateFormatter::MEDIUM` without time, in UTC, for English and German.
pub fn medium_date(date: DateTime<Utc>, locale: &str) -> String {
    if locale == "de" {
        format!("{:02}.{:02}.{}", date.day(), date.month(), date.year())
    } else {
        format!(
            "{} {}, {}",
            short_month_en(date.month()),
            date.day(),
            date.year()
        )
    }
}

fn short_month_en(month: u32) -> &'static str {
    [
        "Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec",
    ][usize::try_from(month.saturating_sub(1))
        .unwrap_or(0)
        .min(11)]
}
