//! Mail rendering and sending, ported from the `channels` addon (`AlertMailBuilder`, `BladeMailRenderer`,
//! `TemplateMail`, `MailTextLimits` and the Blade mail views). `tests/Feature/MailDesignTest.php` owns the goldens
//! this port must reproduce byte for byte.
//!
//! ## Left for N3 (delivery wiring)
//!
//! - `AlertMailBuilder::checkMail()`, the mail of every tone but Down (failed, warning, check error, changed, check
//!   recovered), is not ported: [`build_alert_mail`] refuses it with [`AlertMailError::CheckMail`].
//! - The other mail models are still built in PHP from the database: `DigestMail`, `CatchUpMail`,
//!   `RetainedEventMail`, `SystemIssueMailer`, `ServerIssueMailer`, `ClientMessageComposer`, `AccountMailFactory`, and
//!   the evidence blocks of an alert (`MailEvidenceProvider`s). [`render`] renders all of their models; building them
//!   needs a port or a persisted model.
//! - `MAIL_URL` and the `failover`, `roundrobin`, `sendmail` and `array` mailers are refused by [`MailConfig::from_env`].
//! - The log transport writes the decoded, redacted MIME message, not Laravel's log text byte for byte.
//! - [`SentMail::message_id`] is the Message-ID lettre generates; which id becomes a delivery's `providerMessageId`
//!   (Symfony may report the server's queue id) is N3's decision.

pub mod alert;
pub mod lang;
pub mod limits;
pub mod model;
pub mod render;
pub mod transport;

pub use alert::{AlertMailError, AlertMailInput, build_alert_mail};
pub use lang::Translator;
pub use model::{
    Cell, DiffBlock, DiffLine, EvidenceBlock, FactRow, FactsBlock, LetterTile, ListBlock, ListItem,
    MailBranding, MailDesign, MailLink, MailLogo, MailModel, MailTone, NoteBlock, ScoreItem,
    ScoresBlock, TableBlock,
};
pub use render::{InlinePart, RenderError, RenderedMail, render};
pub use transport::{
    MailAttachment, MailConfig, MailEnvelope, MailFrom, MailTransport, MailTransportError,
    SentMail, compose, send,
};
