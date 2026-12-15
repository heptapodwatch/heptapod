//! Every HTTP channel request PHP sent for the shared alert shapes (tests/Feature/NotificationChannelParityTest.php):
//! the same method, URL, headers and body bytes from the same rendered alert.

use heptapod_notify::RenderedAlert;
use heptapod_notify::http::{Destination, SendAttempt, request};
use serde::Deserialize;
use serde_json::{Map, Value, json};
use std::collections::BTreeMap;

const FIXTURE: &str = include_str!(
    "../../../../tests/.pest/snapshots/Feature/NotificationChannelParityTest/it_exports_every_HTTP_channel_request_with_its_rendered_alert_for_the_engine_parity_fixture.snap"
);

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct Fixture {
    destination_id: i64,
    timestamp: i64,
    multipart_boundary: String,
    channels: Map<String, Value>,
    alerts: BTreeMap<String, AlertVariants>,
    requests: Vec<Case>,
}

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct AlertVariants {
    human: RenderedAlert,
    machine: RenderedAlert,
}

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct Case {
    channel: String,
    alert: String,
    idempotency_key: String,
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

#[test]
fn builds_the_request_php_sent_for_every_channel_and_alert_shape() {
    let fixture: Fixture = serde_json::from_str(FIXTURE).unwrap();
    let mut channels = Vec::new();
    for case in &fixture.requests {
        let config = &fixture.channels[&case.channel];
        let destination: Destination =
            serde_json::from_value(json!({"channel": case.channel, "config": config})).unwrap();
        let variants = &fixture.alerts[&case.alert];
        // Only the webhook renders machine-readable values.
        let alert = if case.channel == "webhook" {
            &variants.machine
        } else {
            &variants.human
        };
        let attempt = SendAttempt {
            destination_id: fixture.destination_id,
            idempotency_key: &case.idempotency_key,
            timestamp: fixture.timestamp,
            multipart_boundary: &fixture.multipart_boundary,
        };
        let actual = request(alert, &destination, attempt).unwrap();
        let expected = &case.request;
        let name = format!("{} {}", case.channel, case.alert);
        assert_eq!(actual.method, expected.method, "{name} method");
        assert_eq!(actual.url, expected.url, "{name} url");
        assert_eq!(actual.headers, expected.headers, "{name} headers");
        assert_eq!(actual.body, expected.body, "{name} body");
        channels.push(case.channel.clone());
    }
    channels.dedup();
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
fn debug_output_never_shows_destination_or_request_secrets() {
    let fixture: Fixture = serde_json::from_str(FIXTURE).unwrap();
    for channel in ["telegram", "webhook"] {
        let case = fixture
            .requests
            .iter()
            .find(|case| case.channel == channel)
            .unwrap();
        let config = &fixture.channels[channel];
        let destination: Destination =
            serde_json::from_value(json!({"channel": channel, "config": config})).unwrap();
        let variants = &fixture.alerts[&case.alert];
        let alert = if channel == "webhook" {
            &variants.machine
        } else {
            &variants.human
        };
        let attempt = SendAttempt {
            destination_id: fixture.destination_id,
            idempotency_key: &case.idempotency_key,
            timestamp: fixture.timestamp,
            multipart_boundary: &fixture.multipart_boundary,
        };
        let request = request(alert, &destination, attempt).unwrap();
        let signature = request
            .headers
            .iter()
            .find(|(name, _)| name == "Signature")
            .map(|(_, value)| value.clone());
        let debug = format!("{destination:?} {request:?}");
        let secrets = [
            "123:parity-bot",
            "parity-webhook-secret",
            "receiver-parity-value",
            "cGFyaXR5",
            "receiver.example",
        ];
        for secret in secrets.iter().copied().chain(signature.as_deref()) {
            assert!(
                !debug.contains(secret),
                "{channel} Debug shows {secret}: {debug}"
            );
        }
        assert!(debug.contains(channel), "{debug}");
    }
}
