//! How PHP's channel drivers read a provider's answer (`addons/channels/src/*Channel.php` `deliver()` and
//! `TransportChannel::failure()`/`providerError()`): which responses prove delivery, the provider message id they carry,
//! and the documented error fields a failure diagnosis may quote.

use serde_json::Value;

use super::Destination;

const PROVIDER_ERROR_LIMIT: usize = 120;

#[derive(Debug, Clone, PartialEq, Eq)]
pub enum Verdict {
    Sent {
        provider_message_id: Option<String>,
    },
    Failed {
        /// The stored diagnosis: `HTTP <status>`, `RequestException` for a 4xx/5xx (Laravel's `throw()`), and the
        /// provider's own error when it is safe to show.
        diagnosis: String,
        provider_error: Option<String>,
    },
}

pub fn verdict(destination: &Destination, status: u16, body: &[u8], secrets: &[String]) -> Verdict {
    let json = serde_json::from_slice::<Value>(body).ok();
    let field = |path: &[&str]| {
        path.iter()
            .try_fold(json.as_ref()?, |value, key| value.get(key))
            .filter(|value| !value.is_null())
    };
    let thrown = status >= 400;
    let accepted = (200..300).contains(&status)
        && match destination {
            Destination::Slack { .. } | Destination::Telegram { .. } => {
                field(&["ok"]) == Some(&Value::Bool(true))
            }
            Destination::Discord { .. } => field(&["code"]).is_none(),
            Destination::Pushover { .. } => field(&["status"]).and_then(Value::as_i64) == Some(1),
            Destination::Ntfy { topic, .. } => {
                field(&["id"])
                    .and_then(Value::as_str)
                    .is_some_and(|id| !id.is_empty())
                    && field(&["event"]).and_then(Value::as_str) == Some("message")
                    && field(&["topic"]).and_then(Value::as_str) == Some(topic.as_str())
            }
            // Workflows accepts with an empty body; any other body signals failure even on HTTP 200.
            Destination::MicrosoftTeams { .. } => body.is_empty(),
            Destination::SlackWebhook { .. }
            | Destination::DiscordWebhook { .. }
            | Destination::GoogleChat { .. }
            | Destination::Webhook { .. } => true,
        };
    if !thrown && accepted {
        let string = |path: &[&str]| field(path).and_then(Value::as_str).map(str::to_owned);
        let provider_message_id = match destination {
            Destination::Slack { .. } => string(&["ts"]),
            Destination::Discord { .. } => string(&["id"]),
            Destination::Telegram { .. } => field(&["result", "message_id"])
                .and_then(Value::as_i64)
                .map(|id| id.to_string()),
            Destination::Pushover { .. } => string(&["request"]),
            Destination::Ntfy { .. } => string(&["id"]),
            _ => None,
        };
        return Verdict::Sent {
            provider_message_id,
        };
    }
    let fields: Vec<&Value> = match destination {
        Destination::Slack { .. } | Destination::Ntfy { .. } => {
            field(&["error"]).into_iter().collect()
        }
        Destination::Telegram { .. } => field(&["description"]).into_iter().collect(),
        Destination::Pushover { .. } => match field(&["errors"]) {
            Some(Value::Array(errors)) => errors.iter().collect(),
            Some(Value::Object(errors)) => errors.values().collect(),
            _ => Vec::new(),
        },
        Destination::Discord { .. } => [field(&["code"]), field(&["message"])]
            .into_iter()
            .flatten()
            .collect(),
        _ => Vec::new(),
    };
    let provider_error = provider_error(&fields, secrets);
    let diagnosis = [
        Some(format!("HTTP {status}")),
        thrown.then(|| "RequestException".to_owned()),
        provider_error.clone(),
    ]
    .into_iter()
    .flatten()
    .collect::<Vec<_>>()
    .join(" — ");
    Verdict::Failed {
        diagnosis,
        provider_error,
    }
}

/// PHP `providerError()`: only strings and integers, never a URL, never a value that contains a credential, each and the
/// whole cut to 120 characters.
fn provider_error(fields: &[&Value], secrets: &[String]) -> Option<String> {
    let safe: Vec<String> = fields
        .iter()
        .filter_map(|field| match field {
            Value::String(text) => Some(text.clone()),
            Value::Number(number) => number.as_i64().map(|integer| integer.to_string()),
            _ => None,
        })
        .filter(|value| !value.is_empty() && !value.contains("://"))
        // Check the entire value before cutting so credentials beyond the limit also exclude it.
        .filter(|value| {
            let lower = value.to_lowercase();
            !secrets
                .iter()
                .any(|secret| !secret.is_empty() && lower.contains(&secret.to_lowercase()))
        })
        .map(|value| characters(&value, PROVIDER_ERROR_LIMIT))
        .collect();
    (!safe.is_empty()).then(|| characters(&safe.join("; "), PROVIDER_ERROR_LIMIT))
}

/// PHP `mb_substr($text, 0, $limit)`.
fn characters(text: &str, limit: usize) -> String {
    text.chars().take(limit).collect()
}
