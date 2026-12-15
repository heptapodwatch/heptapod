//! The uptime alert mail of `AlertMailBuilder::build()`: opening, cause change, reminder, recovery and late fold.
//!
//! Input is what the builder reads from PHP's `RenderedAlert` (the `AlertMessage` and its `AlertMailContext`); the
//! evidence blocks arrive prebuilt from the context. The channels' [`crate::RenderedAlert`] export carries the rendered
//! channel texts, not the mail context, so the mail builder keeps its own input. Check mail (every other tone, `AlertMailBuilder::checkMail()`) is not
//! ported yet and is refused with [`AlertMailError::CheckMail`].

use std::collections::BTreeMap;

use chrono::{DateTime, Utc};
use chrono_tz::Tz;
use serde::{Deserialize, Deserializer};
use serde_json::Value as Json;

use super::lang::{
    Params, TranslationError, Translator, format_number, medium_date, php_round, php_string,
};
use super::model::{EvidenceBlock, LetterTile, MailDesign, MailLink, MailModel, MailTone};

#[derive(Debug, thiserror::Error)]
pub enum AlertMailError {
    #[error(transparent)]
    Translation(#[from] TranslationError),
    #[error("alert mail input is invalid: {0}")]
    Input(String),
    #[error("check mail (tone {0:?}) is not ported to the engine")]
    CheckMail(MailTone),
}

/// PHP's `RenderedAlert` as `AlertMailBuilder` reads it (see the module doc for why this is not [`crate::RenderedAlert`]).
#[derive(Debug, Clone, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct AlertMailInput {
    pub locale: String,
    pub instance_name: String,
    pub instance_url: String,
    pub message: AlertMailMessage,
    pub context: AlertMailContext,
}

#[derive(Debug, Clone, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct AlertMailMessage {
    pub since: DateTime<Utc>,
    pub downtime_seconds: Option<i64>,
    pub site_label: String,
    pub client_name: Option<String>,
    pub link: Option<String>,
    /// `DeployAttributionData`: the deploy the incident started during or shortly after.
    #[serde(default)]
    pub deploy: Option<DeployAttribution>,
}

#[derive(Debug, Clone, Deserialize)]
pub struct DeployAttribution {
    pub r#ref: Option<String>,
    pub minutes: i64,
}

#[derive(Debug, Clone, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct AlertMailContext {
    pub incident_id: Option<i64>,
    pub event: AlertMailEvent,
    pub event_at: DateTime<Utc>,
    pub timezone: String,
    pub reason: PresentationPart,
    pub blocks: Vec<EvidenceBlock>,
    #[serde(default)]
    pub avatar_png: Option<String>,
    pub avatar_cid: Option<String>,
    pub check_url: String,
    pub routing_why: String,
    pub routing_url: String,
    pub avatar_tile: Option<LetterTile>,
    pub routing_label_key: String,
    pub tone: MailTone,
    pub design: MailDesign,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Deserialize)]
pub enum AlertMailEvent {
    #[serde(rename = "incident.opened")]
    Opened,
    #[serde(rename = "incident.still_down")]
    Reminder,
    #[serde(rename = "incident.resolved")]
    Recovered,
    #[serde(rename = "warning")]
    Warning,
    #[serde(rename = "changed")]
    Changed,
    #[serde(rename = "check-error")]
    CheckError,
    #[serde(rename = "incident.cause_changed")]
    CauseChanged,
    #[serde(rename = "incident.late_fold")]
    LateFold,
}

/// `CheckRunPresentationPartData`: a catalog key with its parameters.
#[derive(Debug, Clone, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct PresentationPart {
    pub key: String,
    #[serde(default, deserialize_with = "php_map")]
    pub params: BTreeMap<String, Json>,
    pub short_key: Option<String>,
    #[serde(default, deserialize_with = "php_map")]
    pub lists: BTreeMap<String, Vec<String>>,
}

/// PHP encodes an empty array as `[]` even where it means a map.
fn php_map<'de, D, T>(deserializer: D) -> Result<BTreeMap<String, T>, D::Error>
where
    D: Deserializer<'de>,
    T: Deserialize<'de>,
{
    #[derive(Deserialize)]
    #[serde(untagged)]
    enum PhpMap<T> {
        Map(BTreeMap<String, T>),
        Empty(Vec<Json>),
    }
    match PhpMap::deserialize(deserializer)? {
        PhpMap::Map(map) => Ok(map),
        PhpMap::Empty(list) if list.is_empty() => Ok(BTreeMap::new()),
        PhpMap::Empty(_) => Err(serde::de::Error::custom("expected a map")),
    }
}

/// `AlertMailBuilder::build()` for uptime mail (tone Down).
pub fn build_alert_mail(
    input: &AlertMailInput,
    lang: &Translator,
) -> Result<MailModel, AlertMailError> {
    let context = &input.context;
    let message = &input.message;
    let locale = input.locale.as_str();
    if context.tone != MailTone::Down {
        return Err(AlertMailError::CheckMail(context.tone));
    }
    let reason_params = localized_params(&context.reason, locale, lang)?;
    let reason = lang.get(&context.reason.key, &reason_params, locale)?;
    let subject_reason = lang.get(
        context
            .reason
            .short_key
            .as_deref()
            .unwrap_or(&context.reason.key),
        &reason_params,
        locale,
    )?;
    let incident_id = context
        .incident_id
        .ok_or_else(|| AlertMailError::Input("Uptime mail requires an incident.".to_owned()))?;
    let timezone: Tz = context
        .timezone
        .parse()
        .map_err(|_| AlertMailError::Input(format!("Unknown timezone {}", context.timezone)))?;
    let clock =
        |at: DateTime<Utc>, format: &str| at.with_timezone(&timezone).format(format).to_string();
    // Before a cause change the check could not run, so the outage is only known from the change itself.
    let since_at = if context.event == AlertMailEvent::CauseChanged {
        context.event_at
    } else {
        message.since
    };
    let since = clock(since_at, "%H:%M %Z");
    let late_fold = context.event == AlertMailEvent::LateFold;
    let recovered = matches!(
        context.event,
        AlertMailEvent::Recovered | AlertMailEvent::LateFold
    );
    let reminder = context.event == AlertMailEvent::Reminder;
    let duration_seconds = if recovered {
        message.downtime_seconds.ok_or_else(|| {
            AlertMailError::Input("Recovery email requires outage duration.".to_owned())
        })?
    } else {
        (context.event_at - message.since).num_seconds()
    };
    let duration = duration(duration_seconds, locale, lang)?;
    let mut params: Params = [
        ("site", message.site_label.clone()),
        ("reason", reason.clone()),
        ("since", since.clone()),
        ("duration", duration),
        ("since_clock", clock(message.since, "%H:%M")),
        ("until_clock", clock(context.event_at, "%H:%M")),
    ]
    .into_iter()
    .map(|(key, value)| (key.to_owned(), value))
    .collect();
    let translate = |key: &str, params: &Params| lang.get(key, params, locale);
    let subject = match context.event {
        // A cause change to failed is the outage starting: the check could not run before.
        AlertMailEvent::Opened | AlertMailEvent::CauseChanged => {
            let mut subject_params = params.clone();
            subject_params.insert("reason".to_owned(), subject_reason);
            translate("emails.down_subject", &subject_params)?
        }
        AlertMailEvent::Reminder => translate("emails.reminder_subject", &params)?,
        AlertMailEvent::Recovered => translate("emails.recovered_subject", &params)?,
        AlertMailEvent::LateFold => translate("emails.late_fold_subject", &params)?,
        AlertMailEvent::Warning | AlertMailEvent::Changed | AlertMailEvent::CheckError => {
            return Err(AlertMailError::Input(
                "Unexpected uptime email variant.".to_owned(),
            ));
        }
    };
    let headline_key = match context.event {
        AlertMailEvent::Opened | AlertMailEvent::CauseChanged => "emails.down_headline",
        AlertMailEvent::Reminder => "emails.reminder_headline",
        AlertMailEvent::Recovered => "emails.recovered_headline",
        _ => "emails.late_fold_headline",
    };
    params.insert("reason".to_owned(), headline_reason(&reason, locale));
    let headline = translate(headline_key, &params)?;
    let id = incident_id.to_string();
    let state = if recovered {
        translate(
            "emails.recovered_state",
            &params_of(&[
                ("since", &since),
                ("until", &clock(context.event_at, "%H:%M %Z")),
                ("id", &id),
            ]),
        )?
    } else {
        translate(
            "emails.down_state",
            &params_of(&[("since", &since), ("id", &id)]),
        )?
    };
    // `RenderedAlert::deployLine()`, after the state as `AlertMailBuilder` appends it.
    let state = match &message.deploy {
        Some(deploy) => {
            let minutes = deploy.minutes.to_string();
            let line = match &deploy.r#ref {
                Some(reference) => translate(
                    "deploys.attribution",
                    &params_of(&[("minutes", &minutes), ("ref", reference)]),
                )?,
                None => translate(
                    "deploys.attribution_unnamed",
                    &params_of(&[("minutes", &minutes)]),
                )?,
            };
            format!("{state} · {line}")
        }
        None => state,
    };
    let none = Params::new();
    let preheader = if reminder {
        translate("emails.reminder_preheader", &none)?
    } else if late_fold {
        translate("emails.late_fold_preheader", &none)?
    } else if recovered {
        translate("emails.recovered_preheader", &none)?
    } else {
        reason
    };
    let primary = match &message.link {
        Some(link) => Some(MailLink {
            label: translate("emails.open_incident", &params_of(&[("id", &id)]))?,
            url: link.clone(),
        }),
        None => None,
    };
    let secondary = if reminder {
        match &message.link {
            Some(link) => Some(MailLink {
                label: translate("emails.snooze_reminders", &none)?,
                url: format!("{link}#snooze"),
            }),
            None => None,
        }
    } else if recovered {
        None
    } else {
        Some(MailLink {
            label: translate("emails.open_check", &none)?,
            url: context.check_url.clone(),
        })
    };
    Ok(MailModel {
        locale: locale.to_owned(),
        subject,
        preheader,
        headline,
        footer_why: context.routing_why.clone(),
        instance: format!(
            "{} · {}",
            input.instance_name,
            url_host(&input.instance_url)
        ),
        tone: if recovered {
            MailTone::Recovered
        } else {
            MailTone::Down
        },
        lead: None,
        client: Some(message.client_name.clone().ok_or_else(|| {
            AlertMailError::Input("Uptime email requires client identity.".to_owned())
        })?),
        site: Some(message.site_label.clone()),
        chip: Some(translate(
            if recovered {
                "emails.recovered"
            } else {
                "emails.down"
            },
            &none,
        )?),
        state_meta: Some(state),
        blocks: context.blocks.clone(),
        primary,
        secondary,
        routing_label: Some(translate(&context.routing_label_key, &none)?),
        routing_url: Some(context.routing_url.clone()),
        avatar_png: context
            .avatar_png
            .as_deref()
            .map(|png| {
                use base64::Engine;
                base64::engine::general_purpose::STANDARD
                    .decode(png)
                    .map_err(|error| AlertMailError::Input(error.to_string()))
            })
            .transpose()?,
        avatar_cid: context.avatar_cid.clone(),
        avatar_tile: context.avatar_tile.clone(),
        design: context.design,
    })
}

fn params_of(pairs: &[(&str, &str)]) -> Params {
    pairs
        .iter()
        .map(|(key, value)| ((*key).to_owned(), (*value).to_owned()))
        .collect()
}

/// English headlines continue the sentence: "is down: connection refused", unless the reason starts with an acronym.
fn headline_reason(reason: &str, locale: &str) -> String {
    let mut characters = reason.chars();
    let starts_as_word = matches!(
        (characters.next(), characters.next()),
        (Some(first), Some(second)) if first.is_uppercase() && second.is_lowercase()
    );
    // PHP's lcfirst() only lowers an ASCII letter.
    if locale == "en" && starts_as_word && reason.starts_with(|c: char| c.is_ascii_uppercase()) {
        let mut lowered = reason.to_owned();
        lowered[..1].make_ascii_lowercase();
        return lowered;
    }
    reason.to_owned()
}

/// `parse_url($url, PHP_URL_HOST)` for the instance URL.
fn url_host(url: &str) -> &str {
    let rest = url.split_once("://").map_or(url, |(_, rest)| rest);
    let authority = rest.split(['/', '?', '#']).next().unwrap_or(rest);
    let host = authority
        .rsplit_once('@')
        .map_or(authority, |(_, host)| host);
    if host.starts_with('[') {
        return host
            .split_once(']')
            .map_or(host, |(inside, _)| inside)
            .trim_start_matches('[');
    }
    host.split(':').next().unwrap_or(host)
}

/// `AlertMailBuilder::duration()`: minute precision below a day, hour precision above it.
fn duration(seconds: i64, locale: &str, lang: &Translator) -> Result<String, TranslationError> {
    let count = |unit: &str, value: i64| {
        lang.get(
            &format!("emails.duration_{unit}"),
            &params_of(&[("count", &value.to_string())]),
            locale,
        )
    };
    if seconds < 60 {
        return count("seconds", seconds);
    }
    let precision = if seconds >= 86_400 { 3600 } else { 60 };
    // PHP's round() of the quotient: half away from zero.
    let mut remaining =
        ((seconds as f64 / f64::from(precision)).round() as i64) * i64::from(precision);
    let mut parts = Vec::new();
    let mut started = false;
    for (size, unit) in [(86_400, "days"), (3600, "hours"), (60, "minutes")] {
        let value = remaining / size;
        remaining %= size;
        if value > 0 {
            parts.push(count(unit, value)?);
        }
        if started {
            break;
        }
        started = value > 0;
    }
    Ok(parts.join(" "))
}

/// Response-time params rounded to whole milliseconds (`SummaryParameters::MillisecondKeys`).
const MILLISECOND_KEYS: [&str; 6] = [
    "average",
    "median",
    "baseline",
    "p90",
    "delta",
    "relative_threshold",
];

/// `CheckRunPresentationPartData::localizedParams()`.
pub fn localized_params(
    part: &PresentationPart,
    locale: &str,
    lang: &Translator,
) -> Result<Params, AlertMailError> {
    let mut params = Params::new();
    for (key, value) in &part.params {
        params.insert(key.clone(), localized_value(key, value, locale)?);
    }
    let mut lists = part.lists.clone();
    // Older retained presentation parameters used comma-separated DNS types.
    if part.key.starts_with("dns.")
        && !lists.contains_key("types")
        && let Some(Json::String(types)) = part.params.get("types")
    {
        lists.insert(
            "types".to_owned(),
            types.split(", ").map(str::to_owned).collect(),
        );
    }
    for (name, mut values) in lists {
        let joined = if name != "types" || !part.key.starts_with("dns.") {
            values.join(", ")
        } else {
            let last = values.pop().unwrap_or_default();
            if values.is_empty() {
                last
            } else {
                let none = Params::new();
                format!(
                    "{}{}{last}",
                    values.join(&lang.get("dns.record_types.separator", &none, locale)?),
                    lang.get("dns.record_types.last_separator", &none, locale)?
                )
            }
        };
        params.insert(name, joined);
    }
    Ok(params)
}

/// `SummaryParameters::localizedMeasurements()` for one value.
fn localized_value(key: &str, value: &Json, locale: &str) -> Result<String, AlertMailError> {
    let invalid = || AlertMailError::Input(format!("presentation parameter {key} is not a scalar"));
    match value {
        Json::String(date) if key == "date" => {
            let parsed = DateTime::parse_from_rfc3339(date)
                .map_err(|error| AlertMailError::Input(format!("summary date {date}: {error}")))?;
            Ok(medium_date(parsed.with_timezone(&Utc), locale))
        }
        Json::Number(number) if key != "status" => {
            let value = number.as_f64().ok_or_else(invalid)?;
            Ok(if key == "recovery_below" {
                format_number(value.floor(), 0, 0, locale)
            } else if MILLISECOND_KEYS.contains(&key) {
                format_number(php_round(value, 0), 0, 0, locale)
            } else if key == "minimum_increase" || key.ends_with("_percentage") {
                format_number(php_round(value, 1), 1, 1, locale)
            } else {
                format_number(php_round(value, 3), 0, 3, locale)
            })
        }
        other => php_string(other).ok_or_else(invalid),
    }
}
