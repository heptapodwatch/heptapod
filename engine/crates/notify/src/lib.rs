//! Notification delivery: rendered alerts and the requests and mails built from them.

pub mod http;
pub mod mail;
pub mod payload;
pub mod rendered;

pub use rendered::RenderedAlert;
