//! Byte limits of block mail, as `MailTextLimits`.
//!
//! - [`subject`]: every mail's subject, at most 1000 bytes.
//! - [`automatic`]: automatic alert mail built from check and evidence data (alert, recovery, digest, catch-up,
//!   retained): every rendered text value at most 1000 bytes.
//!
//! Human-written content (client-message notes, system issue text, account mail) is bounded by its own validation
//! and is never cut here.

use super::model::{Cell, EvidenceBlock, MailLink, MailModel};

/// `RenderedAlert::RENDER_LIMITS['title']`.
pub const TEXT_LIMIT: usize = 1000;

pub fn subject(mut mail: MailModel) -> MailModel {
    mail.subject = text(mail.subject);
    mail
}

pub fn automatic(mail: MailModel) -> MailModel {
    MailModel {
        subject: text(mail.subject),
        preheader: text(mail.preheader),
        headline: text(mail.headline),
        footer_why: text(mail.footer_why),
        instance: text(mail.instance),
        lead: mail.lead.map(text),
        client: mail.client.map(text),
        site: mail.site.map(text),
        chip: mail.chip.map(text),
        state_meta: mail.state_meta.map(text),
        blocks: mail.blocks.into_iter().map(block).collect(),
        primary: mail.primary.map(link),
        secondary: mail.secondary.map(link),
        routing_label: mail.routing_label.map(text),
        ..mail
    }
}

fn link(link: MailLink) -> MailLink {
    MailLink {
        label: text(link.label),
        url: link.url,
    }
}

fn cell(cell: Cell) -> Cell {
    Cell {
        text: text(cell.text),
        badge: cell.badge.map(text),
        plain_html_text: cell.plain_html_text.map(text),
        ..cell
    }
}

fn block(block: EvidenceBlock) -> EvidenceBlock {
    match block {
        EvidenceBlock::Note(mut note) => {
            note.text = text(note.text);
            EvidenceBlock::Note(note)
        }
        EvidenceBlock::List(mut list) => {
            list.title = text(list.title);
            for item in &mut list.items {
                item.text = text(std::mem::take(&mut item.text));
                item.meta = text(std::mem::take(&mut item.meta));
            }
            EvidenceBlock::List(list)
        }
        EvidenceBlock::Facts(mut facts) => {
            facts.title = text(facts.title);
            for row in &mut facts.rows {
                row.label = text(std::mem::take(&mut row.label));
                row.value = cell(row.value.clone());
            }
            EvidenceBlock::Facts(facts)
        }
        EvidenceBlock::Table(mut table) => {
            table.title = text(table.title);
            table.head = table.head.into_iter().map(text).collect();
            table.rows = table
                .rows
                .into_iter()
                .map(|row| row.into_iter().map(cell).collect())
                .collect();
            table.more = table.more.map(text);
            EvidenceBlock::Table(table)
        }
        EvidenceBlock::Diff(mut diff) => {
            diff.title = text(diff.title);
            for line in &mut diff.lines {
                line.text = text(std::mem::take(&mut line.text));
            }
            diff.action = diff.action.map(link);
            EvidenceBlock::Diff(diff)
        }
        EvidenceBlock::Scores(mut scores) => {
            scores.title = text(scores.title);
            for item in &mut scores.items {
                item.label = text(std::mem::take(&mut item.label));
            }
            scores.note = scores.note.map(text);
            EvidenceBlock::Scores(scores)
        }
    }
}

/// At most [`TEXT_LIMIT`] bytes; a cut never splits a UTF-8 sequence and ends in an ellipsis (`mb_strcut`).
pub fn text(value: String) -> String {
    bounded(value, TEXT_LIMIT, "…")
}

pub(crate) fn bounded(value: String, limit: usize, suffix: &str) -> String {
    if value.len() <= limit {
        return value;
    }
    let mut end = limit - suffix.len();
    while !value.is_char_boundary(end) {
        end -= 1;
    }
    format!("{}{suffix}", &value[..end])
}
