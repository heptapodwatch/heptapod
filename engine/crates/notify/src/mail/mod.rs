//! Mail rendering and sending, ported from the `channels` addon (`AlertMailBuilder`, `BladeMailRenderer`,
//! `TemplateMail`, `MailTextLimits` and the Blade mail views). `tests/Feature/MailDesignTest.php` owns the goldens
//! this port must reproduce byte for byte.

pub mod limits;
pub mod model;
pub mod render;

pub use model::{
    Cell, DiffBlock, DiffLine, EvidenceBlock, FactRow, FactsBlock, LetterTile, ListBlock, ListItem,
    MailBranding, MailDesign, MailLink, MailLogo, MailModel, MailTone, NoteBlock, ScoreItem,
    ScoresBlock, TableBlock,
};
pub use render::{InlinePart, RenderError, RenderedMail, render};
