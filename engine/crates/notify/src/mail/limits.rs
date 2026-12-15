//! The subject limit of every mail, as `MailTextLimits::subject`: at most 1000 bytes. PHP applies the body limits when
//! it builds a model.

use super::model::MailModel;

pub use crate::rendered::TITLE_LIMIT as TEXT_LIMIT;
use crate::rendered::cut;

pub fn subject(mut mail: MailModel) -> MailModel {
    mail.subject = text(mail.subject);
    mail
}

/// At most [`TEXT_LIMIT`] (`RenderedAlert::RENDER_LIMITS['title']`) bytes; a cut never splits a UTF-8 sequence and
/// ends in an ellipsis (`mb_strcut`).
pub fn text(value: String) -> String {
    if value.len() <= TEXT_LIMIT {
        return value;
    }
    format!("{}…", cut(&value, TEXT_LIMIT - "…".len()))
}
