//! The rendered alert: one alert message rendered for one destination's locale, time zone and instance.
//!
//! This is the boundary between rendering (translations, localized dates and numbers, check headlines) and delivery
//! (channel requests, mails). PHP's `RenderedAlert::export()` produces exactly this shape; texts are unbounded, and
//! each channel applies its own byte limits with the methods below (ports of the PHP methods of the same names).

use serde::Deserialize;
use thiserror::Error;

/// PHP `RenderedAlert::RENDER_LIMITS`.
pub const TITLE_LIMIT: usize = 1000;
pub const BODY_LIMIT: usize = 16000;
pub const SITE_URL_LIMIT: usize = 2048;

const ELLIPSIS: &str = "…";

#[derive(Debug, Error, PartialEq, Eq)]
pub enum RenderError {
    #[error("notification link leaves no room for bounded content")]
    NoRoomForContent,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum AlertSeverity {
    Down,
    Recovered,
    Warning,
    Error,
    Info,
}

impl AlertSeverity {
    pub fn as_str(self) -> &'static str {
        match self {
            Self::Down => "down",
            Self::Recovered => "recovered",
            Self::Warning => "warning",
            Self::Error => "error",
            Self::Info => "info",
        }
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum AlertCause {
    Failed,
    Errored,
}

impl AlertCause {
    pub fn as_str(self) -> &'static str {
        match self {
            Self::Failed => "failed",
            Self::Errored => "errored",
        }
    }
}

#[derive(Debug, Clone, PartialEq, Eq, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct Repository {
    pub url: String,
    pub label: Option<String>,
}

/// The server of a server issue; `url` is null once the server is removed.
#[derive(Debug, Clone, PartialEq, Eq, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct Server {
    pub id: i64,
    pub name: String,
    pub url: Option<String>,
}

/// Translated labels the channels place next to the rendered texts.
#[derive(Debug, Clone, PartialEq, Eq, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct Labels {
    /// Suffix of a shortened body (`notifications.truncated`).
    pub truncated: String,
    pub view: String,
    pub open_incident: String,
    pub open_site: String,
    pub field_check: String,
    pub field_site: String,
    pub field_since: String,
    /// "Total duration" for a non-uptime check, else "Total downtime".
    pub field_duration: String,
}

#[derive(Debug, Clone, PartialEq, Eq, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct RenderedAlert {
    pub event_id: i64,
    pub severity: AlertSeverity,
    pub cause: Option<AlertCause>,
    pub site_id: Option<i64>,
    /// Raw; bounded by [`RenderedAlert::site_label`].
    pub site_label: String,
    /// Raw (redacted); bounded by [`RenderedAlert::site_url`].
    pub site_url: String,
    pub check_type: Option<String>,
    /// ISO 8601 UTC instant, as PHP's `toIso8601String()`.
    pub since: String,
    pub downtime_seconds: Option<i64>,
    pub link: Option<String>,
    pub is_test: bool,
    pub also_affected: Vec<String>,
    pub rechecking: Vec<String>,
    pub repositories: Vec<Repository>,
    pub server: Option<Server>,
    /// A system or server issue: no site or check, its facts are the whole body.
    pub system: bool,
    pub instance_name: String,
    /// The full title, including the test prefix.
    pub title: String,
    /// The title with Markdown-escaped parameters.
    pub title_markdown: String,
    /// The detail lines joined by newlines.
    pub details: String,
    pub details_markdown: String,
    /// The narrative lines (the system facts for a system issue).
    pub narrative: Vec<String>,
    pub headline: String,
    pub changes: Vec<String>,
    pub presentation_details: Vec<String>,
    pub check_name: String,
    /// "Check: <name>" when the alert has a check.
    pub check_line: Option<String>,
    /// `since` in the destination's locale and zone.
    pub since_text: String,
    /// "Since: <since_text>".
    pub since_line: String,
    pub duration: Option<String>,
    pub duration_line: Option<String>,
    pub labels: Labels,
}

impl RenderedAlert {
    pub fn title(&self, markdown: bool, limit: usize) -> Result<String, RenderError> {
        let title = if markdown {
            &self.title_markdown
        } else {
            &self.title
        };
        bounded(title, limit, ELLIPSIS)
    }

    pub fn details(&self, markdown: bool, limit: usize) -> Result<String, RenderError> {
        let details = if markdown {
            &self.details_markdown
        } else {
            &self.details
        };
        bounded(details, limit, &self.labels.truncated)
    }

    /// Title and details as plain text, with the link kept whole at the end.
    pub fn text(&self, limit: usize) -> Result<String, RenderError> {
        let content = format!(
            "{}\n{}",
            self.title(false, TITLE_LIMIT)?,
            self.details(false, BODY_LIMIT)?
        );
        let link = self
            .link
            .as_ref()
            .map_or_else(String::new, |link| format!("\n{link}"));
        let content_limit = limit
            .checked_sub(link.len())
            .ok_or(RenderError::NoRoomForContent)?;
        Ok(bounded(&content, content_limit, &self.labels.truncated)? + &link)
    }

    pub fn site_url(&self) -> Result<String, RenderError> {
        bounded(&self.site_url, SITE_URL_LIMIT, ELLIPSIS)
    }

    pub fn site_label(&self) -> Result<String, RenderError> {
        bounded(&self.site_label, TITLE_LIMIT, ELLIPSIS)
    }

    pub fn is_non_uptime_check(&self) -> bool {
        self.check_type
            .as_deref()
            .is_some_and(|check| check != "uptime")
    }
}

/// Byte-bounds `text`, appending `suffix` when it is cut. Byte limits are conservative for character-based APIs;
/// like PHP's `mb_strcut`, the cut never splits a UTF-8 sequence.
pub fn bounded(text: &str, limit: usize, suffix: &str) -> Result<String, RenderError> {
    if limit < suffix.len() {
        return Err(RenderError::NoRoomForContent);
    }
    if text.len() <= limit {
        return Ok(text.to_owned());
    }
    Ok(cut(text, limit - suffix.len()).to_owned() + suffix)
}

/// PHP `mb_strcut($text, 0, $bytes, 'UTF-8')`.
pub fn cut(text: &str, bytes: usize) -> &str {
    &text[..text.floor_char_boundary(bytes)]
}
