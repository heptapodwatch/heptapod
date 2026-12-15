//! The Rust mail port against the goldens of tests/Feature/MailDesignTest.php. The second snapshot of its Plain golden
//! test holds, per mail, the model (and for an alert built from its mail context the AlertMailBuilder input) plus the
//! same model's Branded HTML; the first mail also carries an operator branding with every branding branch.

use heptapod_notify::mail::transport::log_text;
use heptapod_notify::mail::{
    AlertMailInput, MailAttachment, MailBranding, MailConfig, MailDesign, MailEnvelope, MailFrom,
    MailModel, MailTransport, Translator, build_alert_mail, compose, limits, render, send,
};
use serde_json::Value;

const SNAPSHOTS: &str = concat!(
    env!("CARGO_MANIFEST_DIR"),
    "/../../../tests/.pest/snapshots/Feature/MailDesignTest/it_renders_every_alert__system_and_client_mail_kind_in_the_Plain_design_through_the_real_send_path_with_data_set____"
);

struct Golden {
    name: String,
    text: String,
    html: String,
}

fn goldens(locale: &str) -> Vec<Golden> {
    let golden = std::fs::read_to_string(format!("{SNAPSHOTS}{locale}___.snap")).unwrap();
    golden
        .split("\n=====\n")
        .map(|section| {
            let (name, rest) = section.split_once('\n').unwrap();
            let (_, rest) = rest.split_once("\n-- PLAIN --\n").unwrap();
            let (text, html) = rest.split_once("\n-- HTML --\n").unwrap();
            Golden {
                name: name.to_owned(),
                text: text.to_owned(),
                html: html.to_owned(),
            }
        })
        .collect()
}

fn inputs(locale: &str) -> serde_json::Map<String, Value> {
    let json = std::fs::read_to_string(format!("{SNAPSHOTS}{locale}_____2.snap")).unwrap();
    serde_json::from_str::<Value>(&json)
        .unwrap()
        .as_object()
        .unwrap()
        .clone()
}

fn model(input: &Value) -> MailModel {
    serde_json::from_value(input["model"].clone()).unwrap()
}

fn branding(value: &Value) -> MailBranding {
    serde_json::from_value(value.clone()).unwrap()
}

fn assert_renders_plain_goldens(locale: &str) {
    let inputs = inputs(locale);
    let goldens = goldens(locale);
    assert_eq!(goldens.len(), inputs.len());
    for golden in goldens {
        let input = &inputs[&golden.name];
        let mail = render(&model(input), &branding(&input["branding"])).unwrap();
        assert_eq!(mail.text, golden.text, "{locale} {} text", golden.name);
        assert_eq!(mail.html, golden.html, "{locale} {} html", golden.name);
        assert!(
            mail.inline_parts.is_empty(),
            "{locale} {} has no images in Plain",
            golden.name
        );
    }
}

fn assert_renders_branded_html(locale: &str) {
    let mut restyled = 0;
    for (name, input) in inputs(locale) {
        let mut branded = model(&input);
        branded.design = MailDesign::Branded;
        let mail = render(&branded, &branding(&input["branding"])).unwrap();
        assert_eq!(
            mail.html,
            input["branded"].as_str().unwrap(),
            "{locale} {name} branded"
        );
        let parts: Vec<_> = mail
            .inline_parts
            .iter()
            .map(|part| part.content_id.as_str())
            .collect();
        assert_eq!(parts, ["lockup@heptapod"], "{locale} {name} inline parts");

        let Some(operator) = input.get("restyled") else {
            continue;
        };
        restyled += 1;
        // The snapshot renders HTML only, so its logos carry no image; a sent mail attaches them.
        let mut operator_branding = branding(&operator["branding"]);
        for logo in [
            &mut operator_branding.logo,
            &mut operator_branding.logo_dark,
        ]
        .into_iter()
        .flatten()
        {
            logo.bytes = Some(b"png".to_vec());
        }
        assert_eq!(
            render(&branded, &operator_branding).unwrap().html,
            operator["branded"].as_str().unwrap(),
            "{locale} {name} operator branded"
        );
        let mut plain = model(&input);
        plain.design = MailDesign::Plain;
        let mail = render(&plain, &operator_branding).unwrap();
        assert_eq!(
            mail.html,
            operator["plain"].as_str().unwrap(),
            "{locale} {name} operator plain"
        );
        assert_eq!(
            mail.text,
            operator["text"].as_str().unwrap(),
            "{locale} {name} operator text"
        );
    }
    assert_eq!(restyled, 1);
}

#[test]
fn renders_every_plain_golden_in_english() {
    assert_renders_plain_goldens("en");
}

#[test]
fn renders_every_plain_golden_in_german() {
    assert_renders_plain_goldens("de");
}

#[test]
fn renders_every_mail_kind_branded_in_english() {
    assert_renders_branded_html("en");
}

#[test]
fn renders_every_mail_kind_branded_in_german() {
    assert_renders_branded_html("de");
}

/// The golden's id normalisation for the incident id the snapshot fixes at 1: `#1` after a space or slash.
fn normalise_ids(value: &mut Value) {
    match value {
        Value::String(text) => {
            let pattern = regex::Regex::new(r"([ /])#[1-9][0-9]*\b").unwrap();
            *text = pattern.replace_all(text, "${1}#{id}").into_owned();
        }
        Value::Array(items) => items.iter_mut().for_each(normalise_ids),
        Value::Object(map) => map.values_mut().for_each(normalise_ids),
        _ => {}
    }
}

fn assert_builds_alert_models(locale: &str) {
    let lang = Translator::load(std::path::Path::new(concat!(
        env!("CARGO_MANIFEST_DIR"),
        "/../../.."
    )))
    .unwrap();
    let mut built = Vec::new();
    for (name, input) in inputs(locale) {
        let Some(alert) = input.get("alert") else {
            continue;
        };
        let alert: AlertMailInput = serde_json::from_value(alert.clone()).unwrap();
        let mail = limits::automatic(build_alert_mail(&alert, &lang).unwrap());
        let mut actual = serde_json::to_value(&mail).unwrap();
        normalise_ids(&mut actual);
        assert_eq!(actual, input["model"], "{locale} {name} model");
        built.push(name);
    }
    assert_eq!(built, ["alert opened", "recovery"]);
}

#[test]
fn builds_the_uptime_alert_models_in_english() {
    assert_builds_alert_models("en");
}

#[test]
fn builds_the_uptime_alert_models_in_german() {
    assert_builds_alert_models("de");
}

fn env_of(pairs: &[(&str, &str)]) -> impl Fn(&str) -> Option<String> {
    let pairs: Vec<(String, String)> = pairs
        .iter()
        .map(|(key, value)| ((*key).to_owned(), (*value).to_owned()))
        .collect();
    move |key| {
        pairs
            .iter()
            .find(|(name, _)| name == key)
            .map(|(_, value)| value.clone())
    }
}

#[test]
fn reads_the_transport_from_the_mail_settings_the_app_reads() {
    use heptapod_notify::mail::transport::SmtpSettings;

    let fresh = MailConfig::from_env(env_of(&[])).unwrap();
    assert_eq!(fresh.transport, MailTransport::Log);
    assert_eq!(
        (fresh.from.address.as_str(), fresh.from.name.as_str()),
        ("hello@example.com", "Heptapod")
    );

    let starttls = MailConfig::from_env(env_of(&[
        ("MAIL_MAILER", "smtp"),
        ("MAIL_SCHEME", "null"),
        ("MAIL_HOST", "smtp.example.test"),
        ("MAIL_PORT", "587"),
        ("MAIL_USERNAME", "ops"),
        ("MAIL_PASSWORD", "secret"),
        ("APP_URL", "https://monitor.example.test/"),
    ]))
    .unwrap();
    assert_eq!(
        starttls.transport,
        MailTransport::Smtp(SmtpSettings {
            implicit_tls: false,
            host: "smtp.example.test".to_owned(),
            port: 587,
            username: Some("ops".to_owned()),
            password: Some("secret".to_owned()),
            ehlo_domain: "monitor.example.test".to_owned(),
        })
    );
    let implicit =
        MailConfig::from_env(env_of(&[("MAIL_MAILER", "smtp"), ("MAIL_SCHEME", "smtps")])).unwrap();
    assert!(matches!(
        implicit.transport,
        MailTransport::Smtp(SmtpSettings {
            implicit_tls: true,
            port: 2525,
            ..
        })
    ));

    // Parity with Symfony's EsmtpTransport: an explicit smtp scheme on port 465 is still implicit TLS.
    let smtp_on_465 = MailConfig::from_env(env_of(&[
        ("MAIL_MAILER", "smtp"),
        ("MAIL_SCHEME", "smtp"),
        ("MAIL_PORT", "465"),
        ("MAIL_EHLO_DOMAIN", ""),
    ]))
    .unwrap();
    assert!(matches!(
        smtp_on_465.transport,
        MailTransport::Smtp(SmtpSettings {
            implicit_tls: true,
            port: 465,
            ref ehlo_domain,
            ..
        }) if ehlo_domain == "localhost"
    ));

    for refused in [
        vec![("MAIL_MAILER", "failover")],
        vec![("MAIL_MAILER", "smtp"), ("MAIL_URL", "smtp://u:p@h:25")],
        vec![("MAIL_MAILER", "smtp"), ("MAIL_SCHEME", "http")],
    ] {
        assert!(
            MailConfig::from_env(env_of(&refused)).is_err(),
            "{refused:?}"
        );
    }
}

#[tokio::test]
async fn composes_branded_mail_with_inline_images_and_attachments() {
    let input = &inputs("en")["client findings with CSV"];
    let mut model = model(input);
    model.design = MailDesign::Branded;
    model.footer_why =
        "Reset: https://monitor.example.test/reset-password/abc123?email=x".to_owned();
    let mail = render(&model, &branding(&input["branding"])).unwrap();
    let from = MailFrom {
        address: "hello@example.com".to_owned(),
        name: "Heptapod".to_owned(),
    };
    let envelope = MailEnvelope {
        to: "office@client.test".to_owned(),
        reply_to: Some(("anna@studio.test".to_owned(), "Anna Berger".to_owned())),
        sender_name: Some("Golden Ops".to_owned()),
    };
    let csv = MailAttachment {
        filename: "broken-links.csv".to_owned(),
        mime: "text/csv".to_owned(),
        bytes: b"url,status\n".to_vec(),
    };
    let message = compose(&mail, &envelope, &from, &[csv]).unwrap();
    let raw = String::from_utf8(message.formatted()).unwrap();
    for expected in [
        "From: \"Golden Ops\" <hello@example.com>",
        "Reply-To: \"Anna Berger\" <anna@studio.test>",
        "To: office@client.test",
        "Content-Type: multipart/mixed;",
        "Content-Type: multipart/alternative;",
        "Content-Type: multipart/related;",
        "Content-ID: <lockup@heptapod>",
        "Content-Disposition: attachment; filename=\"broken-links.csv\"",
    ] {
        assert!(raw.contains(expected), "{expected} missing in\n{raw}");
    }

    let sent = send(&MailTransport::Log, message).await.unwrap();
    assert!(sent.logged);
    assert!(!sent.message_id.is_empty());
}

#[test]
fn logs_mail_with_capability_links_redacted_after_decoding_its_parts() {
    let input = &inputs("de")["client findings with CSV"];
    let invitation = "0123456789abcdef".repeat(4);
    for design in [MailDesign::Plain, MailDesign::Branded] {
        let mut model = model(input);
        model.design = design;
        // Long, non-ASCII lines with `=` in them: the parts go out quoted-printable with `=3D` and soft line breaks.
        model.footer_why = format!(
            "Einladung für Anna Berger über Golden Monitor: https://monitor.example.test/invitations/{invitation}?expires=1&signature=sig-secret-2 \
             und https://monitor.example.test/reset-password/reset-secret-3?email=anna \
             und https://monitor.example.test/signed?token=tok-secret-1"
        );
        let mail = render(&model, &branding(&input["branding"])).unwrap();
        let envelope = MailEnvelope {
            to: "office@client.test".to_owned(),
            reply_to: None,
            sender_name: None,
        };
        let from = MailFrom {
            address: "hello@example.com".to_owned(),
            name: "Heptapod".to_owned(),
        };
        let message = compose(&mail, &envelope, &from, &[]).unwrap();
        let raw = String::from_utf8(message.formatted()).unwrap();
        // The encoding the review found: the wire form hides `token=` and the unbroken invitation id from a raw scan.
        assert!(
            !raw.contains("?token=tok-secret-1")
                && !raw.contains(&format!("/invitations/{invitation}")),
            "{design:?}"
        );

        let logged = log_text(&message).unwrap();
        for secret in [
            "tok-secret-1",
            "sig-secret-2",
            "reset-secret-3",
            &invitation,
        ] {
            assert!(!logged.contains(secret), "{design:?} logs {secret}");
        }
        for redacted in [
            "/invitations/[redacted]?expires",
            "signature=[redacted]",
            "?token=[redacted]",
            "/reset-password/[redacted]?email",
        ] {
            assert!(logged.contains(redacted), "{design:?} misses {redacted}");
        }
        assert!(logged.ends_with("--type=invite|reset"));
    }
}
