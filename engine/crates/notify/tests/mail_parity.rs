//! The Rust mail port against the goldens of tests/Feature/MailDesignTest.php. The second snapshot of its Plain golden
//! test holds, per mail, the model (and for an alert built from its mail context the AlertMailBuilder input) plus the
//! same model's Branded HTML; the first mail also carries an operator branding with every branding branch.

use heptapod_notify::mail::{MailBranding, MailDesign, MailModel, render};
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
