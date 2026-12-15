//! The engine sends what PHP approved, in the bytes PHP would send (tests/Feature/EngineNotificationParityTest.php):
//! every channel's stored payload builds the request the PHP send of the same delivery made, and the mail payload
//! renders the mail PHP sent. The transport owns Host, Content-Length, User-Agent, the MIME boundaries and the Message-ID.

use heptapod_notify::http::{SendAttempt, request};
use heptapod_notify::mail::{MailEnvelope, MailFrom, compose, render};
use heptapod_notify::payload::ApprovedSend;
use serde::Deserialize;
use serde_json::Value;

const FIXTURE: &str = include_str!(
    "../../../../tests/.pest/snapshots/Feature/EngineNotificationParityTest/it_approves_for_the_engine_exactly_what_the_PHP_send_transmits__on_every_channel.snap"
);

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct Fixture {
    timestamp: i64,
    multipart_boundary: String,
    requests: Vec<Case>,
    mail: MailCase,
}

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct Case {
    channel: String,
    payload: Value,
    request: ExpectedRequest,
}

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct ExpectedRequest {
    method: String,
    url: String,
    headers: Vec<(String, String)>,
    body: String,
}

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct MailCase {
    payload: Value,
    subject: String,
    to: String,
    from: String,
    text: String,
    html: String,
    inline: Vec<String>,
}

#[test]
fn builds_the_request_php_sent_from_every_approved_channel_payload() {
    let fixture: Fixture = serde_json::from_str(FIXTURE).unwrap();
    let mut channels = Vec::new();
    for case in &fixture.requests {
        let ApprovedSend::Http(send) = serde_json::from_value(case.payload.clone()).unwrap() else {
            panic!("{} approved a mail", case.channel);
        };
        assert_eq!(send.channel, case.channel);
        let destination = send.destination().unwrap();
        let actual = request(
            &send.alert,
            &destination,
            SendAttempt {
                destination_id: send.destination_id,
                idempotency_key: &send.idempotency_key,
                timestamp: fixture.timestamp,
                multipart_boundary: &fixture.multipart_boundary,
            },
        )
        .unwrap();
        let expected = &case.request;
        assert_eq!(actual.method, expected.method, "{} method", case.channel);
        assert_eq!(actual.url, expected.url, "{} url", case.channel);
        assert_eq!(actual.headers, expected.headers, "{} headers", case.channel);
        assert_eq!(actual.body, expected.body, "{} body", case.channel);
        // The refusal texts arrive translated; the address placeholder is the engine's to fill.
        assert!(
            send.diagnoses
                .destination_refused_address
                .contains(":address")
        );
        channels.push(case.channel.clone());
    }
    assert_eq!(
        channels,
        [
            "slack",
            "slackWebhook",
            "discord",
            "discordWebhook",
            "googleChat",
            "microsoftTeams",
            "ntfy",
            "pushover",
            "telegram",
            "webhook"
        ]
    );
}

#[test]
fn renders_the_mail_php_sent_from_the_approved_mail_payload() {
    let fixture: Fixture = serde_json::from_str(FIXTURE).unwrap();
    let expected = &fixture.mail;
    let ApprovedSend::Mail(send) = serde_json::from_value(expected.payload.clone()).unwrap() else {
        panic!("the mail channel approved an HTTP request");
    };
    let mail = render(&send.model, &send.branding).unwrap();
    assert_eq!(mail.subject, expected.subject);
    assert_eq!(mail.text, expected.text);
    assert_eq!(mail.html, expected.html);
    assert_eq!(
        mail.inline_parts
            .iter()
            .map(|part| part.content_id.clone())
            .collect::<Vec<_>>(),
        expected.inline
    );
    assert_eq!(send.to, expected.to);
    let message = compose(
        &mail,
        &MailEnvelope {
            to: send.to.clone(),
            reply_to: None,
            sender_name: send.branding.sender_name.clone(),
        },
        &MailFrom {
            address: "hello@example.com".to_owned(),
            name: "Heptapod".to_owned(),
        },
        &send.attachments,
    )
    .unwrap();
    // Header encoding is the transport's (Symfony quotes every display name, lettre only where needed).
    let headers = String::from_utf8_lossy(&message.formatted()).into_owned();
    assert!(
        headers.contains(&format!("To: {}\r\n", expected.to)),
        "{headers}"
    );
    assert!(expected.from.ends_with("<hello@example.com>"));
}
