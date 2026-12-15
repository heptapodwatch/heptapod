//! Provider answers read like the PHP channel drivers (`addons/channels/src/*Channel.php` `deliver()`, `TransportChannel::
//! failure()`): which answers prove delivery, the provider message id, and the failure diagnosis a channel shows.

use heptapod_notify::http::Destination;
use heptapod_notify::http::response::{Verdict, verdict};
use serde_json::{Value, json};

fn destination(channel: &str, config: Value) -> Destination {
    serde_json::from_value(json!({"channel": channel, "config": config})).unwrap()
}

#[test]
fn reads_provider_answers_like_the_php_channels() {
    let slack = destination(
        "slack",
        json!({"channel": "C1", "token": "xoxb-secret-token"}),
    );
    assert_eq!(
        verdict(&slack, 200, br#"{"ok":true,"ts":"1.2"}"#, &[]),
        Verdict::Sent {
            provider_message_id: Some("1.2".to_owned())
        }
    );
    assert_eq!(
        verdict(&slack, 200, br#"{"ok":false,"error":"invalid_auth"}"#, &[]),
        Verdict::Failed {
            diagnosis: "HTTP 200 — invalid_auth".to_owned(),
            provider_error: Some("invalid_auth".to_owned())
        }
    );
    // A provider error that quotes a credential, or a URL, is never recorded.
    let secrets = vec!["xoxb-secret-token".to_owned()];
    assert_eq!(
        verdict(
            &slack,
            401,
            br#"{"ok":false,"error":"bad XOXB-SECRET-TOKEN"}"#,
            &secrets
        ),
        Verdict::Failed {
            diagnosis: "HTTP 401 — RequestException".to_owned(),
            provider_error: None
        }
    );
    let telegram = destination("telegram", json!({"chat_id": "1", "token": "123:abc"}));
    assert_eq!(
        verdict(
            &telegram,
            200,
            br#"{"ok":true,"result":{"message_id":42}}"#,
            &[]
        ),
        Verdict::Sent {
            provider_message_id: Some("42".to_owned())
        }
    );
    let discord = destination("discord", json!({"channel": "1", "token": "t0k3n"}));
    assert_eq!(
        verdict(
            &discord,
            403,
            br#"{"code":50001,"message":"Missing Access"}"#,
            &[]
        ),
        Verdict::Failed {
            diagnosis: "HTTP 403 — RequestException — 50001; Missing Access".to_owned(),
            provider_error: Some("50001; Missing Access".to_owned())
        }
    );
    let ntfy = destination(
        "ntfy",
        json!({"server": "https://ntfy.sh", "topic": "ops", "token": null}),
    );
    assert_eq!(
        verdict(
            &ntfy,
            200,
            br#"{"id":"x1","event":"message","topic":"ops"}"#,
            &[]
        ),
        Verdict::Sent {
            provider_message_id: Some("x1".to_owned())
        }
    );
    // A captive portal also answers 2xx: only ntfy's message for this topic proves delivery.
    assert_eq!(
        verdict(&ntfy, 200, b"<html>login</html>", &[]),
        Verdict::Failed {
            diagnosis: "HTTP 200".to_owned(),
            provider_error: None
        }
    );
    let teams = destination(
        "microsoftTeams",
        json!({"url": "https://example.test/hook"}),
    );
    assert!(matches!(
        verdict(&teams, 202, b"", &[]),
        Verdict::Sent { .. }
    ));
    assert!(matches!(
        verdict(&teams, 200, b"error", &[]),
        Verdict::Failed { .. }
    ));
    let webhook = destination(
        "webhook",
        json!({"url": "https://example.test/hook", "secret": "s3cret-value"}),
    );
    assert_eq!(
        verdict(&webhook, 302, b"", &[]),
        Verdict::Failed {
            diagnosis: "HTTP 302".to_owned(),
            provider_error: None
        }
    );
}
