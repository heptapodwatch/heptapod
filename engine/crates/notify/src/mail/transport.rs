//! Sending a rendered mail through the transport the app's `config/mail.php` describes with the `MAIL_*` settings:
//! `smtp` (lettre) or `log`. Other mailers (`MAIL_MAILER=array|sendmail|failover|…`) and `MAIL_URL` are refused.
//!
//! SMTP follows Symfony's `EsmtpTransport`: `MAIL_SCHEME=smtps` (or port 465) is implicit TLS, otherwise STARTTLS is
//! used when the server offers it. The EHLO name is `MAIL_EHLO_DOMAIN`, else the host of `APP_URL`.

use std::time::Duration;

use lettre::message::header::ContentType;
use lettre::message::{Attachment, Mailbox, MultiPart, SinglePart};
use lettre::transport::smtp::authentication::Credentials;
use lettre::transport::smtp::client::{Tls, TlsParameters};
use lettre::transport::smtp::extension::ClientId;
use lettre::{AsyncSmtpTransport, AsyncTransport, Message, Tokio1Executor};

use super::render::RenderedMail;

/// Symfony's default socket timeout (`default_socket_timeout`), which the app keeps (`'timeout' => null`).
const SMTP_TIMEOUT: Duration = Duration::from_secs(60);

#[derive(Debug, thiserror::Error)]
pub enum MailTransportError {
    #[error("mail configuration: {0}")]
    Config(String),
    #[error("mail message: {0}")]
    Message(String),
    #[error("mail transport failed: {0}")]
    Transport(String),
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub enum MailTransport {
    Smtp(SmtpSettings),
    /// The `log` mailer: the message goes to the engine log, nothing leaves the host.
    Log,
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct SmtpSettings {
    pub implicit_tls: bool,
    pub host: String,
    pub port: u16,
    pub username: Option<String>,
    pub password: Option<String>,
    pub ehlo_domain: String,
}

/// The From mailbox: the address stays server configuration; the operator's sender name replaces only the name.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct MailFrom {
    pub address: String,
    pub name: String,
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct MailConfig {
    pub transport: MailTransport,
    pub from: MailFrom,
}

impl MailConfig {
    /// Reads the settings `config/mail.php` reads, through Laravel's `env()` conversions (`null`, `(null)`, `empty`).
    pub fn from_env(get: impl Fn(&str) -> Option<String>) -> Result<Self, MailTransportError> {
        let env = |key: &str| -> Option<String> {
            let value = get(key)?;
            match value.as_str() {
                "null" | "(null)" => None,
                "empty" | "(empty)" => Some(String::new()),
                _ => Some(value),
            }
        };
        if env("MAIL_URL").is_some_and(|url| !url.is_empty()) {
            return Err(MailTransportError::Config(
                "MAIL_URL is not supported by the engine; set MAIL_HOST and friends.".to_owned(),
            ));
        }
        let mailer = env("MAIL_MAILER").unwrap_or_else(|| "log".to_owned());
        let transport = match mailer.as_str() {
            "log" => MailTransport::Log,
            "smtp" => {
                let scheme = env("MAIL_SCHEME").unwrap_or_default();
                if !matches!(scheme.as_str(), "" | "smtp" | "smtps") {
                    return Err(MailTransportError::Config(format!(
                        "MAIL_SCHEME {scheme} is not smtp or smtps."
                    )));
                }
                let port = match env("MAIL_PORT") {
                    Some(port) => port.parse().map_err(|_| {
                        MailTransportError::Config(format!("MAIL_PORT {port} is not a port."))
                    })?,
                    None => 2525,
                };
                let app_host = env("APP_URL")
                    .and_then(|url| url.split_once("://").map(|(_, rest)| rest.to_owned()))
                    .and_then(|rest| rest.split(['/', ':', '?', '#']).next().map(str::to_owned))
                    .filter(|host| !host.is_empty());
                MailTransport::Smtp(SmtpSettings {
                    implicit_tls: scheme == "smtps" || port == 465,
                    host: env("MAIL_HOST").unwrap_or_else(|| "127.0.0.1".to_owned()),
                    port,
                    username: env("MAIL_USERNAME").filter(|value| !value.is_empty()),
                    password: env("MAIL_PASSWORD").filter(|value| !value.is_empty()),
                    ehlo_domain: env("MAIL_EHLO_DOMAIN")
                        .or(app_host)
                        .unwrap_or_else(|| "localhost".to_owned()),
                })
            }
            other => {
                return Err(MailTransportError::Config(format!(
                    "MAIL_MAILER {other} is not supported by the engine (smtp or log)."
                )));
            }
        };
        Ok(Self {
            transport,
            from: MailFrom {
                address: env("MAIL_FROM_ADDRESS").unwrap_or_else(|| "hello@example.com".to_owned()),
                name: env("MAIL_FROM_NAME").unwrap_or_else(|| "Heptapod".to_owned()),
            },
        })
    }
}

/// A file attached to the mail (a client message's CSV).
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct MailAttachment {
    pub filename: String,
    pub mime: String,
    pub bytes: Vec<u8>,
}

/// Who gets the mail; `sender_name` is the operator's display name (`MailBranding::senderName`).
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct MailEnvelope {
    pub to: String,
    pub reply_to: Option<(String, String)>,
    pub sender_name: Option<String>,
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct SentMail {
    pub message_id: String,
    /// The `log` mailer kept the mail local: a delivery records it as Logged, not Sent.
    pub logged: bool,
}

/// The MIME message: text and HTML alternatives, the HTML related to its inline images, other files mixed in.
pub fn compose(
    mail: &RenderedMail,
    envelope: &MailEnvelope,
    from: &MailFrom,
    attachments: &[MailAttachment],
) -> Result<Message, MailTransportError> {
    let mailbox = |name: Option<String>, address: &str| -> Result<Mailbox, MailTransportError> {
        Ok(Mailbox::new(
            name,
            address.parse().map_err(|error| {
                MailTransportError::Message(format!("address {address}: {error}"))
            })?,
        ))
    };
    let mut builder = Message::builder()
        .from(mailbox(
            Some(
                envelope
                    .sender_name
                    .clone()
                    .unwrap_or_else(|| from.name.clone()),
            ),
            &from.address,
        )?)
        .to(mailbox(None, &envelope.to)?)
        .subject(mail.subject.clone())
        .message_id(None);
    if let Some((address, name)) = &envelope.reply_to {
        builder = builder.reply_to(mailbox(Some(name.clone()), address)?);
    }
    let html = if mail.inline_parts.is_empty() {
        MultiPart::alternative_plain_html(mail.text.clone(), mail.html.clone())
    } else {
        let mut related = MultiPart::related().singlepart(SinglePart::html(mail.html.clone()));
        for part in &mail.inline_parts {
            related = related.singlepart(
                Attachment::new_inline(part.content_id.clone())
                    .body(part.bytes.clone(), content_type(&part.mime)?),
            );
        }
        MultiPart::alternative()
            .singlepart(SinglePart::plain(mail.text.clone()))
            .multipart(related)
    };
    let body = if attachments.is_empty() {
        html
    } else {
        let mut mixed = MultiPart::mixed().multipart(html);
        for file in attachments {
            mixed = mixed.singlepart(
                Attachment::new(file.filename.clone())
                    .body(file.bytes.clone(), content_type(&file.mime)?),
            );
        }
        mixed
    };
    builder
        .multipart(body)
        .map_err(|error| MailTransportError::Message(error.to_string()))
}

fn content_type(mime: &str) -> Result<ContentType, MailTransportError> {
    ContentType::parse(mime)
        .map_err(|error| MailTransportError::Message(format!("content type {mime}: {error}")))
}

/// Sends `message` through the configured transport.
pub async fn send(
    transport: &MailTransport,
    message: Message,
) -> Result<SentMail, MailTransportError> {
    let message_id = message
        .headers()
        .get_raw("Message-ID")
        .map(|id| {
            id.trim()
                .trim_start_matches('<')
                .trim_end_matches('>')
                .to_owned()
        })
        .ok_or_else(|| MailTransportError::Message("The message has no Message-ID.".to_owned()))?;
    match transport {
        MailTransport::Log => {
            let formatted = String::from_utf8_lossy(&message.formatted()).into_owned();
            tracing::debug!(target: "mail", "{}", redact_capabilities(&formatted)?);
            Ok(SentMail {
                message_id,
                logged: true,
            })
        }
        MailTransport::Smtp(settings) => {
            smtp(settings)?
                .send(message)
                .await
                .map_err(|error| MailTransportError::Transport(error.to_string()))?;
            Ok(SentMail {
                message_id,
                logged: false,
            })
        }
    }
}

fn smtp(settings: &SmtpSettings) -> Result<AsyncSmtpTransport<Tokio1Executor>, MailTransportError> {
    let tls_parameters = TlsParameters::new(settings.host.clone())
        .map_err(|error| MailTransportError::Config(error.to_string()))?;
    let mut builder =
        AsyncSmtpTransport::<Tokio1Executor>::builder_dangerous(settings.host.clone())
            .port(settings.port)
            .tls(if settings.implicit_tls {
                Tls::Wrapper(tls_parameters)
            } else {
                Tls::Opportunistic(tls_parameters)
            })
            .hello_name(ClientId::Domain(settings.ehlo_domain.clone()))
            .timeout(Some(SMTP_TIMEOUT));
    if let Some(username) = &settings.username {
        builder = builder.credentials(Credentials::new(
            username.clone(),
            settings.password.clone().unwrap_or_default(),
        ));
    }
    Ok(builder.build())
}

/// `CapabilityRedactingMailLogger`: invitation, reset, verification and signed-URL tokens never reach the log.
pub fn redact_capabilities(message: &str) -> Result<String, MailTransportError> {
    let patterns = [
        r"(?i)(/invitations/)[a-f0-9]{64}",
        r#"(?i)(/reset-password/)[^?\s"'<>]+"#,
        r#"(?i)(/email/verify/)[^?\s"'<>]+"#,
        r#"(?i)((?:\?|&amp;|&)(?:token|signature)=)[^&\s"'<>]+"#,
    ];
    let mut redacted = message.to_owned();
    let mut count = 0;
    for pattern in patterns {
        let pattern = regex::Regex::new(pattern)
            .map_err(|error| MailTransportError::Config(error.to_string()))?;
        count += pattern.find_iter(&redacted).count();
        redacted = pattern
            .replace_all(&redacted, "${1}[redacted]")
            .into_owned();
    }
    if count > 0 {
        redacted.push_str(
            "\n[Heptapod] Capability links were redacted. Get a link with: php artisan heptapod:user:access-link <email> --type=invite|reset",
        );
    }
    Ok(redacted)
}
