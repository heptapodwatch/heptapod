//! The localized block mail model, as `Heptapod\Contracts\Mail\MailModel` and its blocks serialize to JSON.

use base64::Engine;
use serde::{Deserialize, Deserializer, Serialize, Serializer};

/// Localized facts shared by the HTML, text and preview outputs.
#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct MailModel {
    pub locale: String,
    pub subject: String,
    pub preheader: String,
    pub headline: String,
    pub footer_why: String,
    pub instance: String,
    #[serde(default)]
    pub tone: MailTone,
    #[serde(default)]
    pub lead: Option<String>,
    #[serde(default)]
    pub client: Option<String>,
    #[serde(default)]
    pub site: Option<String>,
    #[serde(default)]
    pub chip: Option<String>,
    #[serde(default)]
    pub state_meta: Option<String>,
    #[serde(default)]
    pub blocks: Vec<EvidenceBlock>,
    #[serde(default)]
    pub primary: Option<MailLink>,
    #[serde(default)]
    pub secondary: Option<MailLink>,
    #[serde(default)]
    pub routing_label: Option<String>,
    #[serde(default)]
    pub routing_url: Option<String>,
    #[serde(default, with = "base64_bytes")]
    pub avatar_png: Option<Vec<u8>>,
    #[serde(default)]
    pub avatar_cid: Option<String>,
    #[serde(default)]
    pub avatar_tile: Option<LetterTile>,
    #[serde(default)]
    pub design: MailDesign,
}

impl MailModel {
    /// The header line: client and site, or the name once when a client is named like its site.
    pub fn site_line(&self) -> Option<String> {
        match (&self.client, &self.site) {
            (Some(client), Some(site)) if client == site => Some(site.clone()),
            (Some(client), Some(site)) => Some(format!("{client} · {site}")),
            _ => None,
        }
    }
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct MailLink {
    pub label: String,
    pub url: String,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Default, Serialize, Deserialize)]
pub enum MailTone {
    #[serde(rename = "down")]
    Down,
    #[serde(rename = "failed")]
    Failed,
    #[serde(rename = "warn")]
    Warning,
    #[serde(rename = "ok")]
    Recovered,
    #[serde(rename = "error")]
    CheckError,
    #[serde(rename = "info")]
    Changed,
    #[default]
    #[serde(rename = "neutral")]
    Neutral,
}

impl MailTone {
    /// The palette key of the tone, as `MailTone::color()`.
    pub fn color(self) -> &'static str {
        match self {
            Self::Down | Self::Failed => "down",
            Self::Warning => "warn",
            Self::Recovered => "ok",
            Self::CheckError => "error",
            Self::Changed => "info",
            Self::Neutral => "fg3",
        }
    }
}

/// The HTML layout: Branded (lockup, card, chips) or Plain (simple text, no images).
#[derive(Debug, Clone, Copy, PartialEq, Eq, Default, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum MailDesign {
    #[default]
    Branded,
    Plain,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct LetterTile {
    pub text: String,
    pub background: String,
    pub foreground: String,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
#[serde(tag = "type", rename_all = "lowercase")]
pub enum EvidenceBlock {
    Note(NoteBlock),
    List(ListBlock),
    Facts(FactsBlock),
    Table(TableBlock),
    Diff(DiffBlock),
    Scores(ScoresBlock),
}

impl EvidenceBlock {
    pub fn kind(&self) -> &'static str {
        match self {
            Self::Note(_) => "note",
            Self::List(_) => "list",
            Self::Facts(_) => "facts",
            Self::Table(_) => "table",
            Self::Diff(_) => "diff",
            Self::Scores(_) => "scores",
        }
    }
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct NoteBlock {
    pub text: String,
    #[serde(default)]
    pub tone: Option<MailTone>,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct ListBlock {
    pub title: String,
    pub items: Vec<ListItem>,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct ListItem {
    pub text: String,
    pub meta: String,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct FactsBlock {
    pub title: String,
    pub rows: Vec<FactRow>,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct FactRow {
    pub label: String,
    pub value: Cell,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct TableBlock {
    pub title: String,
    pub head: Vec<String>,
    pub rows: Vec<Vec<Cell>>,
    #[serde(default)]
    pub more: Option<String>,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct DiffBlock {
    pub title: String,
    pub lines: Vec<DiffLine>,
    #[serde(default)]
    pub action: Option<MailLink>,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct DiffLine {
    /// `+`, `-` or a space.
    pub sign: String,
    pub text: String,
    pub tone: MailTone,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct ScoresBlock {
    pub title: String,
    pub items: Vec<ScoreItem>,
    #[serde(default)]
    pub note: Option<String>,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct ScoreItem {
    pub label: String,
    pub value: i64,
    pub min: Option<i64>,
}

/// One table or facts value, as `Heptapod\Contracts\Mail\Cell`.
#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct Cell {
    pub text: String,
    #[serde(default)]
    pub mono: bool,
    #[serde(default)]
    pub tone: Option<MailTone>,
    /// A short marker kept on one line after the text, such as "new".
    #[serde(default)]
    pub badge: Option<String>,
    #[serde(default)]
    pub keep_on_one_line: bool,
    /// A shorter display for the Plain HTML table only; the text part and Branded always show `text`.
    #[serde(default)]
    pub plain_html_text: Option<String>,
    /// `text` marks code with Markdown backtick pairs: HTML shows them as code, the text part drops the backticks.
    #[serde(default)]
    pub inline_code: bool,
}

/// One run of cell text, code or not.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Segment<'a> {
    pub text: &'a str,
    pub code: bool,
}

impl Cell {
    /// `Cell::segments()`: the text split at backtick pairs `` `x` `` (no newline inside), empty runs dropped.
    pub fn segments(&self) -> Vec<Segment<'_>> {
        if !self.inline_code {
            return vec![Segment {
                text: &self.text,
                code: false,
            }];
        }
        let mut segments = Vec::new();
        let mut rest = self.text.as_str();
        while let Some((before, code, after)) = next_inline_code(rest) {
            if !before.is_empty() {
                segments.push(Segment {
                    text: before,
                    code: false,
                });
            }
            segments.push(Segment {
                text: code,
                code: true,
            });
            rest = after;
        }
        if !rest.is_empty() {
            segments.push(Segment {
                text: rest,
                code: false,
            });
        }
        segments
    }

    /// `Cell::plainText()`: the text with the backticks of each code pair removed.
    pub fn plain_text(&self) -> String {
        self.segments().iter().map(|segment| segment.text).collect()
    }
}

/// The first `` `([^`\n]+)` `` match: the text before it, the code inside and the rest after it.
fn next_inline_code(text: &str) -> Option<(&str, &str, &str)> {
    let mut search = 0;
    while let Some(open) = text[search..].find('`').map(|offset| search + offset) {
        let inner = &text[open + 1..];
        let close = inner.find(['`', '\n'])?;
        if inner.as_bytes()[close] == b'`' && close > 0 {
            return Some((&text[..open], &inner[..close], &inner[close + 1..]));
        }
        // An empty pair or a newline: the regex retries from the next character.
        search = open + 1;
    }
    None
}

/// The operator's look for every email; a null field keeps the Heptapod default.
#[derive(Debug, Clone, Default, PartialEq, Serialize, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct MailBranding {
    #[serde(default)]
    pub sender_name: Option<String>,
    #[serde(default)]
    pub accent: Option<String>,
    #[serde(default)]
    pub footer: Option<String>,
    #[serde(default)]
    pub logo: Option<MailLogo>,
    #[serde(default)]
    pub logo_dark: Option<MailLogo>,
}

/// An operator logo for Branded mail, with the size it is rendered at in the header.
#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct MailLogo {
    #[serde(default, with = "base64_bytes")]
    pub bytes: Option<Vec<u8>>,
    pub mime: String,
    pub width: u32,
    pub height: u32,
}

impl MailLogo {
    pub fn filename(&self, name: &str) -> String {
        format!(
            "{name}{}",
            if self.mime == "image/png" {
                ".png"
            } else {
                ".jpg"
            }
        )
    }
}

/// Binary images travel as base64 in the JSON form.
mod base64_bytes {
    use super::{Deserialize, Deserializer, Engine, Serializer};

    pub fn serialize<S: Serializer>(
        value: &Option<Vec<u8>>,
        serializer: S,
    ) -> Result<S::Ok, S::Error> {
        match value {
            Some(bytes) => {
                serializer.serialize_str(&base64::engine::general_purpose::STANDARD.encode(bytes))
            }
            None => serializer.serialize_none(),
        }
    }

    pub fn deserialize<'de, D: Deserializer<'de>>(
        deserializer: D,
    ) -> Result<Option<Vec<u8>>, D::Error> {
        Option::<String>::deserialize(deserializer)?
            .map(|text| {
                base64::engine::general_purpose::STANDARD
                    .decode(text)
                    .map_err(serde::de::Error::custom)
            })
            .transpose()
    }
}
