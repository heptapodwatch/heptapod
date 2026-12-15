//! What PHP approved for the engine to send (`deliveries.send_payload`, decrypted): `ApproveNotificationDelivery` stores
//! `TransportChannel::enginePayload()` or `MailChannel::enginePayload()` of one claim. Secrets travel inside, so no type
//! here derives `Debug`.

use base64::Engine;
use base64::engine::general_purpose::STANDARD;
use serde::{Deserialize, Deserializer};
use serde_json::{Value, json};

use crate::http::Destination;
use crate::mail::{MailAttachment, MailBranding, MailModel};
use crate::rendered::RenderedAlert;

#[derive(Deserialize)]
#[serde(tag = "transport", rename_all = "lowercase")]
pub enum ApprovedSend {
    Http(Box<HttpSend>),
    Mail(Box<MailSend>),
}

#[derive(Deserialize)]
pub struct HttpSend {
    /// The channel key (`slack`, `webhook`, …) and its stored configuration, the shape [`Destination`] reads.
    pub channel: String,
    pub config: Value,
    pub destination_id: i64,
    pub idempotency_key: String,
    pub alert: RenderedAlert,
    /// `HEPTAPOD_DELIVERY_PRIVATE_HOSTS`, normalized: the only hosts a delivery may reach at a private address.
    pub private_hosts: Vec<String>,
    /// ntfy and Teams: plain HTTP only to a private address (PHP `delivery_https`).
    pub plain_http_private_only: bool,
    /// The configuration's secret values: a provider error that contains one is never recorded.
    pub secrets: Vec<String>,
    pub diagnoses: RefusalTexts,
}

impl HttpSend {
    pub fn destination(&self) -> Result<Destination, serde_json::Error> {
        serde_json::from_value(json!({"channel": self.channel, "config": self.config}))
    }
}

/// The delivery guard's refusal texts in the channel's locale.
#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
pub struct RefusalTexts {
    pub dns_failed: String,
    pub needs_https: String,
    pub destination_refused: String,
    /// Holds `:address`.
    pub destination_refused_address: String,
}

#[derive(Deserialize)]
pub struct MailSend {
    pub model: MailModel,
    pub branding: MailBranding,
    pub to: String,
    pub reply_to: Option<ReplyTo>,
    #[serde(deserialize_with = "attachments")]
    pub attachments: Vec<MailAttachment>,
}

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
pub struct ReplyTo {
    pub address: String,
    pub name: String,
}

fn attachments<'de, D: Deserializer<'de>>(
    deserializer: D,
) -> Result<Vec<MailAttachment>, D::Error> {
    #[derive(Deserialize)]
    #[serde(deny_unknown_fields)]
    struct Encoded {
        filename: String,
        mime: String,
        bytes: String,
    }
    Vec::<Encoded>::deserialize(deserializer)?
        .into_iter()
        .map(|file| {
            Ok(MailAttachment {
                filename: file.filename,
                mime: file.mime,
                bytes: STANDARD
                    .decode(file.bytes)
                    .map_err(serde::de::Error::custom)?,
            })
        })
        .collect()
}
