//! Renders a [`MailModel`] into subject, text and HTML, as `TemplateMail` with the Blade views under
//! `addons/channels/resources/views/mail` does.
//!
//! The templates are line-for-line ports of those views. `trim_blocks` drops the newline after a block tag the way
//! PHP's `?>` drops the newline after a Blade directive; `{{ }}` keeps its newline like a Blade echo. HTML output is
//! escaped like Laravel's `e()` (`htmlspecialchars` with `ENT_QUOTES`).

use std::sync::OnceLock;

use minijinja::{AutoEscape, Environment, Value, context};
use serde_json::{Map, Value as Json, json};

use super::limits;
use super::model::{Cell, EvidenceBlock, MailBranding, MailDesign, MailModel};

/// The rendered parts of one mail. `inline_parts` lists the CID images a Branded mail references.
#[derive(Debug, Clone, PartialEq)]
pub struct RenderedMail {
    pub subject: String,
    pub text: String,
    pub html: String,
    pub inline_parts: Vec<InlinePart>,
}

/// An inline image: `<content_id>` is what the HTML references as `cid:<content_id>`.
#[derive(Debug, Clone, PartialEq)]
pub struct InlinePart {
    pub content_id: String,
    pub filename: String,
    pub mime: String,
    pub bytes: Vec<u8>,
}

#[derive(Debug, thiserror::Error)]
pub enum RenderError {
    #[error("mail template failed: {0}")]
    Template(#[from] minijinja::Error),
    #[error("mail model is invalid: {0}")]
    Model(String),
}

/// The Heptapod lockup a Branded mail shows without an operator logo.
const LOCKUP_PNG: &[u8] =
    include_bytes!("../../../../../addons/channels/resources/mail/lockup.png");

const LIGHT: [(&str, &str); 13] = [
    ("bg", "#e8ebed"),
    ("card", "#ffffff"),
    ("line", "#d3d8dc"),
    ("soft", "#e1e5e8"),
    ("sunken", "#f5f6f7"),
    ("fg", "#101418"),
    ("fg2", "#3f4952"),
    ("fg3", "#5c6771"),
    ("down", "#b42f28"),
    ("warn", "#94490a"),
    ("ok", "#2c6a4e"),
    ("info", "#3e6a96"),
    ("error", "#5c6771"),
];

const DARK: [(&str, &str); 13] = [
    ("bg", "#0d1013"),
    ("card", "#13171b"),
    ("line", "#262c33"),
    ("soft", "#1c2127"),
    ("sunken", "#0f1215"),
    ("fg", "#e6e9ec"),
    ("fg2", "#a2abb4"),
    ("fg3", "#848e99"),
    ("down", "#e6574d"),
    ("warn", "#dd8a43"),
    ("ok", "#79ad95"),
    ("info", "#7f9fc0"),
    ("error", "#8b96a1"),
];

/// Renders `mail` like `TemplateMail`: the subject limit applies to every mail; body limits are the caller's
/// ([`limits::automatic`] for automatic alert mail).
pub fn render(mail: &MailModel, branding: &MailBranding) -> Result<RenderedMail, RenderError> {
    let mail = limits::subject(mail.clone());
    if branding.logo_dark.is_some() && branding.logo.is_none() {
        return Err(RenderError::Model(
            "A dark-mode mail logo needs a logo.".to_owned(),
        ));
    }
    let view = view(&mail, branding)?;
    let env = environment()?;
    let html_template = match mail.design {
        MailDesign::Plain => "plain.html.j2",
        MailDesign::Branded => "branded.html.j2",
    };
    let html = php_ltrim(&env.get_template(html_template)?.render(&view)?).to_owned();
    let text = php_ltrim(&env.get_template("text.txt.j2")?.render(&view)?).to_owned();
    Ok(RenderedMail {
        subject: mail.subject.clone(),
        text,
        html,
        inline_parts: inline_parts(&mail, branding)?,
    })
}

/// Plain carries no images at all; Branded carries the operator logos (or the lockup) and the client avatar.
fn inline_parts(mail: &MailModel, branding: &MailBranding) -> Result<Vec<InlinePart>, RenderError> {
    if mail.design == MailDesign::Plain {
        return Ok(Vec::new());
    }
    let mut parts = Vec::new();
    match &branding.logo {
        Some(logo) => {
            for (cid, logo) in [
                ("brand-logo", Some(logo)),
                ("brand-logo-dark", branding.logo_dark.as_ref()),
            ] {
                let Some(logo) = logo else { continue };
                let bytes = logo.bytes.clone().ok_or_else(|| {
                    RenderError::Model("A sent mail logo needs its image.".to_owned())
                })?;
                parts.push(InlinePart {
                    content_id: format!("{cid}@heptapod"),
                    filename: logo.filename(cid),
                    mime: logo.mime.clone(),
                    bytes,
                });
            }
        }
        None => parts.push(InlinePart {
            content_id: "lockup@heptapod".to_owned(),
            filename: "lockup.png".to_owned(),
            mime: "image/png".to_owned(),
            bytes: LOCKUP_PNG.to_vec(),
        }),
    }
    if let Some(png) = &mail.avatar_png {
        let cid = mail
            .avatar_cid
            .as_ref()
            .ok_or_else(|| RenderError::Model("Avatar CID missing.".to_owned()))?;
        parts.push(InlinePart {
            content_id: format!("{cid}@heptapod"),
            filename: format!("{cid}.png"),
            mime: "image/png".to_owned(),
            bytes: png.clone(),
        });
    }
    Ok(parts)
}

fn environment() -> Result<&'static Environment<'static>, RenderError> {
    static ENV: OnceLock<Environment<'static>> = OnceLock::new();
    if let Some(env) = ENV.get() {
        return Ok(env);
    }
    let mut env = Environment::new();
    env.set_trim_blocks(true);
    env.set_keep_trailing_newline(true);
    env.set_auto_escape_callback(|name| {
        if name.ends_with(".html.j2") {
            AutoEscape::Html
        } else {
            AutoEscape::None
        }
    });
    env.set_formatter(|out, state, value| {
        // Blade prints null as nothing.
        if value.is_none() || value.is_undefined() {
            return Ok(());
        }
        let text = value.to_string();
        if state.auto_escape() == AutoEscape::Html && !value.is_safe() {
            out.write_str(&php_escape(&text))?;
        } else {
            out.write_str(&text)?;
        }
        Ok(())
    });
    // Laravel's view engine returns `ltrim(ob_get_clean())`: every view and every included view loses its leading whitespace.
    env.add_filter("ltrim", |value: Value| {
        Value::from_safe_string(php_ltrim(&value.to_string()).to_owned())
    });
    for (name, source) in TEMPLATES {
        env.add_template(name, source)?;
    }
    Ok(ENV.get_or_init(|| env))
}

macro_rules! templates {
    ($($name:literal),* $(,)?) => {
        [$(($name, include_str!(concat!("templates/", $name)))),*]
    };
}

const TEMPLATES: [(&str, &str); 25] = templates!(
    "plain.html.j2",
    "branded.html.j2",
    "text.txt.j2",
    "plain/cell.html.j2",
    "plain/diff.html.j2",
    "plain/facts.html.j2",
    "plain/list.html.j2",
    "plain/note.html.j2",
    "plain/scores.html.j2",
    "plain/table.html.j2",
    "plain/title.html.j2",
    "branded/cell.html.j2",
    "branded/diff.html.j2",
    "branded/facts.html.j2",
    "branded/list.html.j2",
    "branded/note.html.j2",
    "branded/scores.html.j2",
    "branded/table.html.j2",
    "branded/title.html.j2",
    "text/diff.txt.j2",
    "text/facts.txt.j2",
    "text/list.txt.j2",
    "text/note.txt.j2",
    "text/scores.txt.j2",
    "text/table.txt.j2",
);

/// PHP's `ltrim()` with its default characters.
fn php_ltrim(text: &str) -> &str {
    text.trim_start_matches([' ', '\t', '\n', '\r', '\0', '\x0B'])
}

/// Laravel's `e()`: `htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')`.
pub fn php_escape(text: &str) -> String {
    let mut escaped = String::with_capacity(text.len());
    for character in text.chars() {
        match character {
            '&' => escaped.push_str("&amp;"),
            '"' => escaped.push_str("&quot;"),
            '\'' => escaped.push_str("&#039;"),
            '<' => escaped.push_str("&lt;"),
            '>' => escaped.push_str("&gt;"),
            other => escaped.push(other),
        }
    }
    escaped
}

/// The template context: the model as JSON plus the values the Blade views compute inline.
fn view(mail: &MailModel, branding: &MailBranding) -> Result<Value, RenderError> {
    let mut model =
        serde_json::to_value(mail).map_err(|error| RenderError::Model(error.to_string()))?;
    if let Some(blocks) = model.get_mut("blocks").and_then(Json::as_array_mut) {
        for (json, block) in blocks.iter_mut().zip(&mail.blocks) {
            decorate_block(json, block);
        }
    }
    let branding_json =
        serde_json::to_value(branding).map_err(|error| RenderError::Model(error.to_string()))?;
    let tone = mail.tone.color();
    let (dark_rules, ogsc_rules) = dark_rules(mail, branding)?;
    let light: Map<String, Json> = LIGHT
        .iter()
        .map(|(key, color)| ((*key).to_owned(), json!(color)))
        .collect();
    Ok(context! {
        mail => Value::from_serialize(&model),
        branding => Value::from_serialize(&branding_json),
        site_line => mail.site_line(),
        tone => tone,
        light => Value::from_serialize(&light),
        dark_rules => dark_rules,
        ogsc_rules => ogsc_rules,
    })
}

fn decorate_block(json: &mut Json, block: &EvidenceBlock) {
    match block {
        EvidenceBlock::Note(note) => {
            json["color"] = json!(note.tone.map_or("fg2", |tone| tone.color()));
        }
        EvidenceBlock::Facts(facts) => {
            if let Some(rows) = json.get_mut("rows").and_then(Json::as_array_mut) {
                for (row, fact) in rows.iter_mut().zip(&facts.rows) {
                    decorate_cell(&mut row["value"], &fact.value);
                }
            }
        }
        EvidenceBlock::Table(table) => {
            if let Some(rows) = json.get_mut("rows").and_then(Json::as_array_mut) {
                for (row, cells) in rows.iter_mut().zip(&table.rows) {
                    if let Some(row) = row.as_array_mut() {
                        for (json, cell) in row.iter_mut().zip(cells) {
                            decorate_cell(json, cell);
                        }
                    }
                }
            }
        }
        EvidenceBlock::Diff(diff) => {
            if let Some(lines) = json.get_mut("lines").and_then(Json::as_array_mut) {
                for (json, line) in lines.iter_mut().zip(&diff.lines) {
                    json["color"] = json!(line.tone.color());
                }
            }
        }
        EvidenceBlock::Scores(scores) => {
            if let Some(items) = json.get_mut("items").and_then(Json::as_array_mut) {
                for (json, item) in items.iter_mut().zip(&scores.items) {
                    let color = match item.min {
                        None => "fg",
                        Some(min) if item.value >= min => "ok",
                        Some(_) => "warn",
                    };
                    json["color"] = json!(color);
                }
            }
        }
        EvidenceBlock::List(_) => {}
    }
}

fn decorate_cell(json: &mut Json, cell: &Cell) {
    let segments_html = |font_size: &str| -> String {
        cell.segments()
            .iter()
            .map(|segment| {
                if segment.code {
                    format!(
                        "<code style=\"font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,'Liberation Mono',monospace;font-size:{font_size};\">{}</code>",
                        php_escape(segment.text)
                    )
                } else {
                    php_escape(segment.text)
                }
            })
            .collect()
    };
    let plain_html = match &cell.plain_html_text {
        Some(text) => php_escape(text),
        None => segments_html("13px"),
    };
    let plain_text = cell.plain_text();
    json["color"] = json!(cell.tone.map_or("fg", |tone| tone.color()));
    json["plainHtml"] = json!(plain_html);
    json["brandedHtml"] = json!(segments_html("12px"));
    json["plainWithBadge"] = json!(match &cell.badge {
        Some(badge) => format!("{plain_text} ({badge})"),
        None => plain_text,
    });
}

/// The Branded dark-scheme rules and their `[data-ogsc]` copy, as skeleton.blade.php builds them.
fn dark_rules(mail: &MailModel, branding: &MailBranding) -> Result<(String, String), RenderError> {
    let dark = |key: &str| {
        DARK.iter()
            .find(|(name, _)| *name == key)
            .map_or("", |(_, color)| *color)
    };
    let mut rules = format!(
        ".bg-bg{{background:{}!important}}.bg-card{{background:{}!important;border-color:{}!important}}.bg-sunken{{background:{}!important;border-color:{}!important}}.bd-soft{{border-color:{}!important}}.btn-primary{{background:{}!important}}.btn-primary a{{color:{}!important}}",
        dark("bg"),
        dark("card"),
        dark("line"),
        dark("sunken"),
        dark("soft"),
        dark("soft"),
        dark("fg"),
        dark("bg"),
    );
    for (key, color) in DARK {
        rules.push_str(&format!(
            ".c-{key}{{color:{color}!important}}.chip-{key}{{color:{color}!important;border-color:{color}!important}}"
        ));
    }
    if branding.logo.is_some() {
        // Standard light/dark image swap; without a dark logo the light one keeps a light plate so dark ink stays visible.
        rules.push_str(if branding.logo_dark.is_some() {
            ".logo-light{display:none!important}.logo-dark{display:inline-block!important}"
        } else {
            ".logo-plate{background:#ffffff!important;padding:4px 6px!important;border-radius:6px!important}"
        });
    }
    if let Some(accent) = &branding.accent {
        // The label keeps its 4.5:1 on the accent; the hairline keeps a dark accent's button edge visible on the dark card.
        rules.push_str(&format!(
            ".btn-primary{{background:{accent}!important;border:1px solid #3a424b!important}}.btn-primary a{{color:#ffffff!important}}"
        ));
    }
    if let Some(tile) = &mail.avatar_tile {
        rules.push_str(&format!(
            ".avatar-letter{{background:{}!important;color:{}!important}}",
            tile.background, tile.foreground
        ));
    }
    let ogsc = ogsc(&rules)?;
    Ok((rules, ogsc))
}

/// `preg_replace('/(^|})(\.[^{]+)/', '$1[data-ogsc] $2', $rules)`.
fn ogsc(rules: &str) -> Result<String, RenderError> {
    let pattern = regex::Regex::new(r"(^|\})(\.[^{]+)")
        .map_err(|error| RenderError::Model(error.to_string()))?;
    Ok(pattern
        .replace_all(rules, "${1}[data-ogsc] ${2}")
        .into_owned())
}
