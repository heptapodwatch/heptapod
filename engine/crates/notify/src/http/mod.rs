//! HTTP notification channels: a rendered alert and a destination's configuration become the exact request PHP's
//! channel drivers (`addons/channels/src`) send. Sending, the delivery guard, retries and the response
//! interpretation stay with the caller. The transport sets `Host`, `Content-Length` and `User-Agent` itself.
//!
//! Caller contract:
//! - `Destination::Webhook` takes the machine-readable `RenderedAlert` (check keys, ISO instants); every other
//!   channel takes the human-readable one.
//! - The sender sets `User-Agent` from PHP's `PublicRequestProfile`, as `GuardedDeliveryHttp` does.
//! - `ChannelRequest.url` carries secrets (Telegram's bot token, webhook URLs): redact it in failure messages and
//!   logs, like its headers and body.

mod php;
pub mod response;
mod slack;

use crate::rendered::{AlertCause, RenderError, RenderedAlert};
use hmac::{Hmac, KeyInit, Mac};
use serde::Deserialize;
use serde_json::{Value, json};
use sha2::{Digest, Sha256};
use std::fmt;
use thiserror::Error;

// https://core.telegram.org/bots/api#sendmessage
const TELEGRAM_LIMIT: usize = 4096;
// https://discord.com/developers/docs/resources/message#embed-object-embed-limits
const DISCORD_TITLE_LIMIT: usize = 256;
const DISCORD_BODY_LIMIT: usize = 4096;
// https://pushover.net/api#messages
const PUSHOVER_TITLE_LIMIT: usize = 250;
const PUSHOVER_BODY_LIMIT: usize = 1024;
// https://docs.ntfy.sh/publish/#message-length
const NTFY_LIMIT: usize = 4096;
// https://learn.microsoft.com/en-us/microsoftteams/platform/webhooks-and-connectors/how-to/connectors-using
// JSON can expand each input byte sixfold. These text budgets leave room for the envelope; the serialized body
// is checked as a whole as well.
const TEAMS_TITLE_LIMIT: usize = 150;
const TEAMS_BODY_LIMIT: usize = 4000;
const TEAMS_PAYLOAD_LIMIT: usize = 27000;
const GOOGLE_CHAT_TITLE_LIMIT: usize = 150;
const GOOGLE_CHAT_BODY_LIMIT: usize = 4000;

#[derive(Debug, Error, PartialEq, Eq)]
pub enum ChannelError {
    #[error(transparent)]
    Render(#[from] RenderError),
    #[error("Teams notification exceeds the serialized payload budget")]
    TeamsPayloadTooLarge,
    #[error("webhook signing key rejected")]
    SigningKey,
}

/// A destination's stored channel configuration, keyed as PHP's channel keys and config schemas.
#[derive(Clone, PartialEq, Eq, Deserialize)]
#[serde(tag = "channel", content = "config", rename_all = "camelCase")]
pub enum Destination {
    Slack {
        channel: String,
        token: String,
    },
    SlackWebhook {
        url: String,
    },
    Discord {
        channel: String,
        token: String,
    },
    DiscordWebhook {
        url: String,
    },
    GoogleChat {
        url: String,
    },
    MicrosoftTeams {
        url: String,
    },
    Ntfy {
        server: String,
        topic: String,
        token: Option<String>,
    },
    Pushover {
        user_key: String,
        token: String,
    },
    Telegram {
        chat_id: String,
        token: String,
    },
    Webhook {
        url: String,
        secret: String,
        #[serde(default)]
        headers: Vec<WebhookHeader>,
    },
}

impl fmt::Debug for Destination {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        // Only the channel: URLs, tokens, secrets and header values are credentials.
        let channel = match self {
            Self::Slack { .. } => "slack",
            Self::SlackWebhook { .. } => "slackWebhook",
            Self::Discord { .. } => "discord",
            Self::DiscordWebhook { .. } => "discordWebhook",
            Self::GoogleChat { .. } => "googleChat",
            Self::MicrosoftTeams { .. } => "microsoftTeams",
            Self::Ntfy { .. } => "ntfy",
            Self::Pushover { .. } => "pushover",
            Self::Telegram { .. } => "telegram",
            Self::Webhook { .. } => "webhook",
        };
        f.debug_struct("Destination")
            .field("channel", &channel)
            .finish_non_exhaustive()
    }
}

#[derive(Clone, PartialEq, Eq, Deserialize)]
pub struct WebhookHeader {
    pub name: String,
    pub value: String,
}

impl fmt::Debug for WebhookHeader {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("WebhookHeader")
            .field("name", &self.name)
            .field("value", &"[redacted]")
            .finish()
    }
}

/// Per-attempt values of one delivery.
#[derive(Debug, Clone, Copy)]
pub struct SendAttempt<'a> {
    pub destination_id: i64,
    pub idempotency_key: &'a str,
    /// Unix seconds the webhook signs.
    pub timestamp: i64,
    /// Pushover's multipart boundary (Guzzle draws a random one per request).
    pub multipart_boundary: &'a str,
}

#[derive(Clone, PartialEq, Eq)]
pub struct ChannelRequest {
    pub method: &'static str,
    /// Secret-bearing: Telegram's bot token, webhook URLs.
    pub url: String,
    /// In PHP's order, without the transport's `Host`, `Content-Length` and `User-Agent`.
    pub headers: Vec<(String, String)>,
    pub body: String,
}

impl fmt::Debug for ChannelRequest {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        // Deliberately omit url, header values and body: they carry tokens, secrets and signatures.
        let header_names = self
            .headers
            .iter()
            .map(|(name, _)| name)
            .collect::<Vec<_>>();
        f.debug_struct("ChannelRequest")
            .field("method", &self.method)
            .field("headers", &header_names)
            .field("body_bytes", &self.body.len())
            .finish_non_exhaustive()
    }
}

const JSON: &str = "application/json";

pub fn request(
    alert: &RenderedAlert,
    destination: &Destination,
    attempt: SendAttempt<'_>,
) -> Result<ChannelRequest, ChannelError> {
    Ok(match destination {
        Destination::Slack { channel, token } => {
            let mut payload = slack::message(alert, Some(channel))?;
            // `parse: none` stops Slack from auto-linking untrusted text or mentions.
            payload.insert("parse".into(), "none".into());
            post(
                "https://slack.com/api/chat.postMessage",
                vec![content_type(JSON), authorization("Bearer", token)],
                php::json_encode(&Value::Object(payload), false),
            )
        }
        // Slack renders Block Kit `blocks`; Mattermost ignores them and renders `text`.
        Destination::SlackWebhook { url } => {
            json_post(url, &Value::Object(slack::message(alert, None)?))
        }
        Destination::Discord { channel, token } => {
            let nonce = hex::encode(Sha256::digest(attempt.idempotency_key.as_bytes()));
            let payload = json!({
                "content": "", "embeds": [discord_embed(alert)?], "nonce": &nonce[..24], "enforce_nonce": true,
                "allowed_mentions": {"parse": []},
            });
            post(
                &format!("https://discord.com/api/channels/{channel}/messages"),
                vec![content_type(JSON), authorization("Bot", token)],
                php::json_encode(&payload, false),
            )
        }
        Destination::DiscordWebhook { url } => json_post(
            url,
            &json!({"embeds": [discord_embed(alert)?], "allowed_mentions": {"parse": []}}),
        ),
        Destination::GoogleChat { url } => json_post(url, &google_chat_card(alert)?),
        Destination::MicrosoftTeams { url } => {
            // Keep UTF-8 as UTF-8: JSON \u escapes would expand bounded emoji text beyond the payload budget.
            let body = php::json_encode(&teams_card(alert)?, true);
            if body.len() > TEAMS_PAYLOAD_LIMIT {
                return Err(ChannelError::TeamsPayloadTooLarge);
            }
            post(url, vec![content_type(JSON)], body)
        }
        Destination::Ntfy {
            server,
            topic,
            token,
        } => {
            let mut payload = json!({
                "topic": topic, "title": alert.title(false, NTFY_LIMIT)?, "message": alert.details(false, NTFY_LIMIT)?,
            });
            if let Some(link) = &alert.link {
                payload["click"] = link.as_str().into();
            }
            let mut headers = vec![content_type(JSON)];
            if let Some(token) = token.as_deref().filter(|token| !token.is_empty()) {
                headers.push(authorization("Bearer", token));
            }
            post(server, headers, php::json_encode(&payload, false))
        }
        Destination::Pushover { user_key, token } => {
            let title = alert.title(false, PUSHOVER_TITLE_LIMIT)?;
            let message = alert.details(false, PUSHOVER_BODY_LIMIT)?;
            let mut parts = vec![
                ("token", token.as_str()),
                ("user", user_key),
                ("title", &title),
                ("message", &message),
            ];
            if let Some(link) = &alert.link {
                parts.extend([
                    ("url", link.as_str()),
                    ("url_title", alert.labels.view.as_str()),
                ]);
            }
            parts.extend([("html", "0"), ("monospace", "0")]);
            let boundary = attempt.multipart_boundary;
            post(
                "https://api.pushover.net/1/messages.json",
                vec![content_type(&format!(
                    "multipart/form-data; boundary={boundary}"
                ))],
                multipart(boundary, &parts),
            )
        }
        Destination::Telegram { chat_id, token } => post(
            &format!("https://api.telegram.org/bot{token}/sendMessage"),
            vec![content_type("application/x-www-form-urlencoded")],
            php::form_encode(&[("text", &alert.text(TELEGRAM_LIMIT)?), ("chat_id", chat_id)]),
        ),
        Destination::Webhook {
            url,
            secret,
            headers,
        } => webhook(alert, url, secret, headers, attempt)?,
    })
}

/// The signed outgoing webhook: the public contract in docs/webhook-receivers.md.
fn webhook(
    alert: &RenderedAlert,
    url: &str,
    secret: &str,
    custom_headers: &[WebhookHeader],
    attempt: SendAttempt<'_>,
) -> Result<ChannelRequest, ChannelError> {
    // A system or server issue has no site: same keys, site and check fields null; a server issue adds its server.
    let site = |value: String| {
        if alert.system {
            Value::Null
        } else {
            value.into()
        }
    };
    let severity = if alert.cause == Some(AlertCause::Errored) {
        "error"
    } else {
        alert.severity.as_str()
    };
    let mut payload = json!({
        "event_id": alert.event_id, "destination_id": attempt.destination_id, "severity": severity,
        "cause": alert.cause.map(AlertCause::as_str), "title": alert.title(false, crate::rendered::TITLE_LIMIT)?,
        "summary": alert.details(false, crate::rendered::BODY_LIMIT)?, "headline": alert.headline,
        "changes": alert.changes, "details": alert.presentation_details, "site_id": alert.site_id,
        "site_label": site(alert.site_label()?), "site_url": site(alert.site_url()?), "check_type": alert.check_type,
        "also_affected": alert.also_affected, "rechecking": alert.rechecking, "since": alert.since,
        "downtime_seconds": alert.downtime_seconds, "link": alert.link, "is_test": alert.is_test,
        "repositories": alert.repositories.iter().map(|repository| json!({"url": repository.url, "label": repository.label})).collect::<Vec<_>>(),
    });
    if let Some(server) = &alert.server {
        payload["server"] = json!({"id": server.id, "name": server.name, "url": server.url});
    }
    let body = php::json_encode(&payload, false);
    let mut headers = custom_headers
        .iter()
        // Guzzle trims spaces and tabs around header values.
        .map(|header| {
            (
                header.name.clone(),
                header.value.trim_matches([' ', '\t']).to_owned(),
            )
        })
        .collect::<Vec<_>>();
    headers.extend([
        (
            "X-Heptapod-Timestamp".to_owned(),
            attempt.timestamp.to_string(),
        ),
        (
            "Signature".to_owned(),
            sign(secret, attempt.timestamp, &body)?,
        ),
        (
            "X-Heptapod-Delivery".to_owned(),
            format!("{}:{}", alert.event_id, attempt.destination_id),
        ),
        (
            "Idempotency-Key".to_owned(),
            attempt.idempotency_key.to_owned(),
        ),
        content_type(JSON),
    ]);
    Ok(post(url, headers, body))
}

/// PHP `TimestampSigner::calculateSignature()`: HMAC-SHA256 over "<timestamp>.<body>", hex.
fn sign(secret: &str, timestamp: i64, body: &str) -> Result<String, ChannelError> {
    let mut mac =
        Hmac::<Sha256>::new_from_slice(secret.as_bytes()).map_err(|_| ChannelError::SigningKey)?;
    mac.update(format!("{timestamp}.{body}").as_bytes());
    Ok(hex::encode(mac.finalize().into_bytes()))
}

fn discord_embed(alert: &RenderedAlert) -> Result<Value, RenderError> {
    let mut embed = json!({
        "title": alert.title(true, DISCORD_TITLE_LIMIT)?, "description": alert.details(true, DISCORD_BODY_LIMIT)?,
    });
    if let Some(link) = &alert.link {
        embed["url"] = link.as_str().into();
    }
    embed["timestamp"] = alert.since.as_str().into();
    Ok(embed)
}

fn google_chat_card(alert: &RenderedAlert) -> Result<Value, RenderError> {
    let text = php::nl2br(&php::htmlspecialchars(
        &alert.details(false, GOOGLE_CHAT_BODY_LIMIT)?,
    ));
    let mut widgets = vec![json!({"textParagraph": {"text": text}})];
    if let Some(link) = &alert.link {
        widgets.push(json!({"buttonList": {"buttons": [{"text": alert.labels.view, "onClick": {"openLink": {"url": link}}}]}}));
    }
    Ok(json!({"cardsV2": [{"cardId": "heptapod-alert", "card": {
        "header": {"title": alert.title(false, GOOGLE_CHAT_TITLE_LIMIT)?},
        "sections": [{"widgets": widgets}],
    }}]}))
}

fn teams_card(alert: &RenderedAlert) -> Result<Value, RenderError> {
    let actions = match &alert.link {
        Some(link) => json!([{"type": "Action.OpenUrl", "title": alert.labels.view, "url": link}]),
        None => json!([]),
    };
    Ok(json!({
        "type": "message",
        "attachments": [{
            "contentType": "application/vnd.microsoft.card.adaptive",
            "contentUrl": null,
            "content": {
                "$schema": "http://adaptivecards.io/schemas/adaptive-card.json",
                "type": "AdaptiveCard", "version": "1.5",
                "body": [
                    {"type": "TextBlock", "wrap": true, "style": "heading", "text": alert.title(true, TEAMS_TITLE_LIMIT)?, "weight": "bolder", "size": "large"},
                    {"type": "TextBlock", "wrap": true, "text": alert.details(true, TEAMS_BODY_LIMIT)?},
                ],
                "actions": actions,
            },
        }],
    }))
}

/// Guzzle's `MultipartStream` for string parts.
fn multipart(boundary: &str, parts: &[(&str, &str)]) -> String {
    let mut body = String::new();
    for (name, contents) in parts {
        body.push_str(&format!(
            "--{boundary}\r\nContent-Disposition: form-data; name=\"{name}\"\r\nContent-Length: {}\r\n\r\n{contents}\r\n",
            contents.len()
        ));
    }
    body.push_str(&format!("--{boundary}--\r\n"));
    body
}

fn json_post(url: &str, payload: &Value) -> ChannelRequest {
    post(
        url,
        vec![content_type(JSON)],
        php::json_encode(payload, false),
    )
}

fn post(url: &str, headers: Vec<(String, String)>, body: String) -> ChannelRequest {
    ChannelRequest {
        method: "POST",
        url: url.to_owned(),
        headers,
        body,
    }
}

fn content_type(value: &str) -> (String, String) {
    ("Content-Type".to_owned(), value.to_owned())
}

fn authorization(scheme: &str, token: &str) -> (String, String) {
    ("Authorization".to_owned(), format!("{scheme} {token}"))
}
