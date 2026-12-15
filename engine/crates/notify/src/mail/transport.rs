//! Sending a rendered mail through the transport the app's `config/mail.php` describes with the `MAIL_*` settings:
//! `smtp` (lettre) or `log`. Other mailers (`MAIL_MAILER=array|sendmail|failover|…`) and `MAIL_URL` are refused.
//!
//! SMTP follows Symfony's `EsmtpTransport`: `MAIL_SCHEME=smtps` (or port 465) is implicit TLS, otherwise STARTTLS is
//! used when the server offers it. The EHLO name is `MAIL_EHLO_DOMAIN`, else the host of `APP_URL`.
//!
//! The log transport decodes every quoted-printable or base64 text part before it redacts capability links, so an
//! encoded `=3D` or a soft line break never hides a token from the redaction.

use std::time::Duration;

use lettre::Message;
use lettre::message::header::ContentType;
use lettre::message::{Attachment, Mailbox, MultiPart, SinglePart};
use lettre::transport::smtp::authentication::{Credentials, DEFAULT_MECHANISMS};
use lettre::transport::smtp::client::{AsyncSmtpConnection, TlsParameters};
use lettre::transport::smtp::commands::{Data, Mail, Rcpt};
use lettre::transport::smtp::extension::{ClientId, Extension, MailBodyParameter, MailParameter};

use super::render::RenderedMail;

/// Symfony's default socket timeout (`default_socket_timeout`), which the app keeps (`'timeout' => null`).
const SMTP_TIMEOUT: Duration = Duration::from_secs(60);

#[derive(Debug, thiserror::Error)]
pub enum MailTransportError {
    #[error("mail configuration: {0}")]
    Config(String),
    #[error("mail message: {0}")]
    Message(String),
    /// The stored diagnosis of PHP `MailTransportDiagnosis::describe()`: `SMTP <code> <RCPT|DATA|config> — <reply>` for
    /// a refused command, else the failure, with credentials and address local parts removed.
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
                    // Symfony keeps $tls null for an explicit smtp scheme, and EsmtpTransport then turns TLS on for port 465
                    // (vendor/symfony/mailer/Transport/Smtp/EsmtpTransport.php:57-62): smtp on 465 is implicit TLS too.
                    implicit_tls: scheme == "smtps" || port == 465,
                    host: env("MAIL_HOST").unwrap_or_else(|| "127.0.0.1".to_owned()),
                    port,
                    username: env("MAIL_USERNAME").filter(|value| !value.is_empty()),
                    password: env("MAIL_PASSWORD").filter(|value| !value.is_empty()),
                    ehlo_domain: env("MAIL_EHLO_DOMAIN")
                        .filter(|value| !value.is_empty())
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
    /// The id the server's final reply names (`250 Ok: queued as …`, as Symfony's `SmtpTransport` reads it), else the
    /// Message-ID header's.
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
            // Like Laravel's log mailer, every mail lands in the log at the default level.
            tracing::info!(target: "mail", "{}", log_text(&message)?);
            Ok(SentMail {
                message_id,
                logged: true,
            })
        }
        MailTransport::Smtp(settings) => {
            let reply = smtp(settings, &message)
                .await
                .map_err(|failure| MailTransportError::Transport(failure.diagnosis(settings)))?;
            Ok(SentMail {
                message_id: queued_id(&reply).unwrap_or(message_id),
                logged: false,
            })
        }
    }
}

/// Where an SMTP exchange stopped, as `MailTransportDiagnosis` names the last command: a refused recipient or message
/// is the recipient's problem (`DeliveryResult::recipientRejected()`), anything before it the server configuration's.
#[derive(Debug, Clone, Copy)]
enum SmtpStage {
    Config,
    Authentication,
    Rcpt,
    Data,
}

struct SmtpFailure {
    stage: SmtpStage,
    error: lettre::transport::smtp::Error,
}

impl SmtpFailure {
    fn at(stage: SmtpStage) -> impl FnOnce(lettre::transport::smtp::Error) -> Self {
        move |error| Self { stage, error }
    }

    fn diagnosis(&self, settings: &SmtpSettings) -> String {
        let detail = std::error::Error::source(&self.error)
            .map(ToString::to_string)
            .unwrap_or_default();
        smtp_diagnosis(
            self.error.status(),
            self.stage,
            &detail,
            &self.error.to_string(),
            settings,
        )
    }
}

/// The stored diagnosis of a failed exchange: the server's reply code and message (`detail`), or lettre's error text.
fn smtp_diagnosis(
    status: Option<lettre::transport::smtp::response::Code>,
    stage: SmtpStage,
    detail: &str,
    error: &str,
    settings: &SmtpSettings,
) -> String {
    let (prefix, reply) = match (status, stage) {
        (Some(code), SmtpStage::Config | SmtpStage::Rcpt | SmtpStage::Data) => {
            let stage = match stage {
                SmtpStage::Rcpt => "RCPT",
                SmtpStage::Data => "DATA",
                _ => "config",
            };
            (format!("SMTP {code} {stage}"), format!("{code} {detail}"))
        }
        // Symfony reports a refused login as a TransportException of its authenticators.
        (_, SmtpStage::Authentication) => (
            "TransportException".to_owned(),
            format!("Failed to authenticate on SMTP server: {error}"),
        ),
        (None, _) => ("TransportException".to_owned(), error.to_owned()),
    };
    let credentials: Vec<&str> = [settings.username.as_deref(), settings.password.as_deref()]
        .into_iter()
        .flatten()
        .filter(|value| !value.is_empty())
        .collect();
    describe(&prefix, &reply, &credentials)
}

/// PHP `MailTransportDiagnosis::describe()`: the reply without credentials or address local parts, on one line, at most
/// 200 characters.
fn describe(prefix: &str, reply: &str, credentials: &[&str]) -> String {
    let mut reply = reply.to_owned();
    for credential in credentials {
        reply = regex::RegexBuilder::new(&regex::escape(credential))
            .case_insensitive(true)
            .build()
            .map(|pattern| pattern.replace_all(&reply, "[redacted]").into_owned())
            .unwrap_or(reply);
    }
    // Local parts may be quoted ("Jane Doe"@example.com) or plain; only the domain stays.
    let local_parts =
        regex::Regex::new(r#"(?:"(?:[^"\\\r\n]|\\.)*"|[^\s<>"'@:;,]+)@([A-Za-z0-9.-]+)"#);
    if let Ok(pattern) = local_parts {
        reply = pattern.replace_all(&reply, "…@$1").into_owned();
    }
    let reply = reply.split_whitespace().collect::<Vec<_>>().join(" ");
    let text = if reply.is_empty() {
        prefix.to_owned()
    } else {
        format!("{prefix} — {reply}")
    };
    if text.chars().count() <= 200 {
        return text;
    }
    text.chars().take(199).chain(['…']).collect()
}

/// Symfony `SmtpTransport::parseMessageId()`.
fn queued_id(reply: &str) -> Option<String> {
    let pattern =
        regex::Regex::new(r"(?im)^250 (?:\S+ )?Ok:? (queued as |ids?=)?([A-Z0-9._-]+)").ok()?;
    pattern.captures_iter(reply).find_map(|captures| {
        let id = captures.get(2)?.as_str();
        // An id without a prefix must contain a digit, so that a word like "queued" is not taken as the id.
        (captures.get(1).is_some() || id.chars().any(|c| c.is_ascii_digit())).then(|| id.to_owned())
    })
}

/// One SMTP exchange like lettre's transport and Symfony's `EsmtpTransport`: implicit TLS or opportunistic STARTTLS, the
/// login, MAIL, RCPT, DATA, then the message. Returns the server's final reply.
async fn smtp(settings: &SmtpSettings, message: &Message) -> Result<String, SmtpFailure> {
    let tls =
        TlsParameters::new(settings.host.clone()).map_err(SmtpFailure::at(SmtpStage::Config))?;
    let hello = ClientId::Domain(settings.ehlo_domain.clone());
    let mut conn = AsyncSmtpConnection::connect_tokio1(
        (settings.host.as_str(), settings.port),
        Some(SMTP_TIMEOUT),
        &hello,
        settings.implicit_tls.then(|| tls.clone()),
        None,
    )
    .await
    .map_err(SmtpFailure::at(SmtpStage::Config))?;
    if !settings.implicit_tls && conn.can_starttls() {
        conn.starttls(tls, &hello)
            .await
            .map_err(SmtpFailure::at(SmtpStage::Config))?;
    }
    if let Some(username) = &settings.username {
        let credentials = Credentials::new(
            username.clone(),
            settings.password.clone().unwrap_or_default(),
        );
        conn.auth(DEFAULT_MECHANISMS, &credentials)
            .await
            .map_err(SmtpFailure::at(SmtpStage::Authentication))?;
    }
    let reply = exchange(&mut conn, message).await;
    if reply.is_err() {
        conn.abort().await;
    } else {
        // The message is accepted; a failed goodbye changes nothing.
        let _ = conn.quit().await;
    }
    reply
}

async fn exchange(
    conn: &mut AsyncSmtpConnection,
    message: &Message,
) -> Result<String, SmtpFailure> {
    let envelope = message.envelope();
    let email = message.formatted();
    let mut options = Vec::new();
    let non_ascii_address = envelope
        .from()
        .into_iter()
        .chain(envelope.to())
        .any(|address| !AsRef::<str>::as_ref(address).is_ascii());
    if non_ascii_address && conn.server_info().supports_feature(Extension::SmtpUtfEight) {
        options.push(MailParameter::SmtpUtfEight);
    }
    if !email.is_ascii() && conn.server_info().supports_feature(Extension::EightBitMime) {
        options.push(MailParameter::Body(MailBodyParameter::EightBitMime));
    }
    conn.command(Mail::new(envelope.from().cloned(), options))
        .await
        .map_err(SmtpFailure::at(SmtpStage::Config))?;
    for to in envelope.to() {
        conn.command(Rcpt::new(to.clone(), Vec::new()))
            .await
            .map_err(SmtpFailure::at(SmtpStage::Rcpt))?;
    }
    conn.command(Data)
        .await
        .map_err(SmtpFailure::at(SmtpStage::Data))?;
    let reply = conn
        .message(&email)
        .await
        .map_err(SmtpFailure::at(SmtpStage::Data))?;
    Ok(format!(
        "{} {}",
        reply.code(),
        reply.message().collect::<Vec<_>>().join("\n")
    ))
}

/// What the log transport writes: the message with its text parts decoded (Laravel's
/// `LogTransport::decodeQuotedPrintableContent()`, here for every nested part and base64 too), then redacted.
pub fn log_text(message: &Message) -> Result<String, MailTransportError> {
    redact_capabilities(&decode_text_parts(&String::from_utf8_lossy(
        &message.formatted(),
    )))
}

/// Decodes the body of every MIME part whose headers declare a text type in quoted-printable or base64.
fn decode_text_parts(raw: &str) -> String {
    let boundaries: Vec<String> = raw
        .lines()
        .filter_map(|line| {
            let start = line.to_ascii_lowercase().find("boundary=")? + "boundary=".len();
            let value = line[start..].trim_start_matches('"');
            let end = value.find(['"', ';']).unwrap_or(value.len());
            Some(format!("--{}", value[..end].trim()))
        })
        .collect();
    let is_delimiter = |line: &str| {
        boundaries
            .iter()
            .any(|boundary| line == boundary || line.strip_prefix(boundary.as_str()) == Some("--"))
    };
    let mut out = String::with_capacity(raw.len());
    let mut part: Vec<&str> = Vec::new();
    for line in raw.split("\r\n") {
        if is_delimiter(line) {
            out.push_str(&decode_part(&part));
            out.push_str(line);
            out.push_str("\r\n");
            part.clear();
        } else {
            part.push(line);
        }
    }
    // The split leaves one empty piece after the final CRLF; decode_part ends every line with a CRLF again.
    let tail = decode_part(&part);
    out.push_str(tail.strip_suffix("\r\n").unwrap_or(&tail));
    out
}

/// One part's lines: headers, a blank line, the body. Only a text part with a decodable transfer encoding changes.
fn decode_part(lines: &[&str]) -> String {
    let joined = |lines: &[&str]| {
        lines
            .iter()
            .map(|line| format!("{line}\r\n"))
            .collect::<String>()
    };
    let Some(blank) = lines.iter().position(|line| line.is_empty()) else {
        return joined(lines);
    };
    let headers = lines[..blank].join("\n").to_ascii_lowercase();
    let body = lines[blank + 1..].join("\r\n");
    let decoded = if !headers.contains("content-type: text/") {
        None
    } else if headers.contains("content-transfer-encoding: quoted-printable") {
        Some(quoted_printable_decode(&body))
    } else if headers.contains("content-transfer-encoding: base64") {
        use base64::Engine;
        base64::engine::general_purpose::STANDARD
            .decode(body.split_whitespace().collect::<String>())
            .ok()
    } else {
        None
    };
    match decoded {
        Some(bytes) => format!(
            "{}\r\n{}\r\n",
            joined(&lines[..blank]),
            String::from_utf8_lossy(&bytes)
        ),
        None => joined(lines),
    }
}

/// PHP's `quoted_printable_decode()`: soft line breaks vanish, `=XX` becomes its byte, anything else stays.
fn quoted_printable_decode(body: &str) -> Vec<u8> {
    let bytes = body.as_bytes();
    let mut out = Vec::with_capacity(bytes.len());
    let mut index = 0;
    while index < bytes.len() {
        if bytes[index] == b'=' {
            let rest = &bytes[index + 1..];
            if rest.starts_with(b"\r\n") {
                index += 3;
                continue;
            }
            if rest.starts_with(b"\n") {
                index += 2;
                continue;
            }
            if let [high, low, ..] = rest
                && let (Some(high), Some(low)) = (hex_value(*high), hex_value(*low))
            {
                out.push(high * 16 + low);
                index += 3;
                continue;
            }
        }
        out.push(bytes[index]);
        index += 1;
    }
    out
}

fn hex_value(byte: u8) -> Option<u8> {
    match byte {
        b'0'..=b'9' => Some(byte - b'0'),
        b'a'..=b'f' => Some(byte - b'a' + 10),
        b'A'..=b'F' => Some(byte - b'A' + 10),
        _ => None,
    }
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

#[cfg(test)]
mod tests {
    use super::*;
    use lettre::transport::smtp::response::{Category, Code, Detail, Severity};

    fn settings() -> SmtpSettings {
        SmtpSettings {
            implicit_tls: false,
            host: "smtp.example.test".to_owned(),
            port: 587,
            username: Some("relay-user".to_owned()),
            password: Some("Relay-Pass".to_owned()),
            ehlo_domain: "monitor.example.test".to_owned(),
        }
    }

    fn code(severity: Severity, category: Category, detail: Detail) -> Option<Code> {
        Some(Code::new(severity, category, detail))
    }

    #[test]
    fn names_the_refused_command_as_php_mail_transport_diagnosis_does() {
        let unknown = code(
            Severity::PermanentNegativeCompletion,
            Category::MailSystem,
            Detail::Zero,
        );
        // DeliveryResult::recipientRejected() reads exactly this shape: "SMTP 5xx RCPT|DATA — …".
        assert_eq!(
            smtp_diagnosis(
                unknown,
                SmtpStage::Rcpt,
                "5.1.1 <jane.doe@client.example>: Recipient address rejected",
                "",
                &settings()
            ),
            "SMTP 550 RCPT — 550 5.1.1 <…@client.example>: Recipient address rejected"
        );
        assert_eq!(
            smtp_diagnosis(
                unknown,
                SmtpStage::Data,
                "5.7.1 Message rejected as spam",
                "",
                &settings()
            ),
            "SMTP 550 DATA — 550 5.7.1 Message rejected as spam"
        );
        let busy = code(
            Severity::TransientNegativeCompletion,
            Category::MailSystem,
            Detail::One,
        );
        assert_eq!(
            smtp_diagnosis(
                busy,
                SmtpStage::Config,
                "4.3.1 Insufficient system storage",
                "",
                &settings()
            ),
            "SMTP 451 config — 451 4.3.1 Insufficient system storage"
        );
        // A refused login or a broken connection names no command; credentials never reach the stored text.
        assert_eq!(
            smtp_diagnosis(
                None,
                SmtpStage::Authentication,
                "",
                "invalid credentials for relay-user / RELAY-PASS",
                &settings()
            ),
            "TransportException — Failed to authenticate on SMTP server: invalid credentials for [redacted] / [redacted]"
        );
        assert_eq!(
            smtp_diagnosis(
                None,
                SmtpStage::Config,
                "",
                "Connection error: connection refused",
                &settings()
            ),
            "TransportException — Connection error: connection refused"
        );
    }

    #[test]
    fn keeps_a_diagnosis_on_one_line_within_200_characters() {
        assert_eq!(describe("SMTP 550 RCPT", "", &[]), "SMTP 550 RCPT");
        assert_eq!(describe("X", "a\r\n  b\tc", &[]), "X — a b c");
        let long = describe("SMTP 550 RCPT", &"x".repeat(400), &[]);
        assert_eq!(long.chars().count(), 200);
        assert!(long.ends_with('…'));
    }

    #[test]
    fn reads_the_queue_id_as_symfony_smtp_transport_does() {
        assert_eq!(
            queued_id("250 2.0.0 Ok: queued as 4F2X9z").as_deref(),
            Some("4F2X9z")
        );
        assert_eq!(queued_id("250 Ok id=1abc-02").as_deref(), Some("1abc-02"));
        assert_eq!(
            queued_id("250 OK 1vXyZ2-0004Ab-Cd").as_deref(),
            Some("1vXyZ2-0004Ab-Cd")
        );
        // Without a prefix the id needs a digit, so a word like "queued" is not taken.
        assert_eq!(queued_id("250 2.0.0 Ok: queued"), None);
        assert_eq!(queued_id("354 End data with <CR><LF>.<CR><LF>"), None);
    }
}
