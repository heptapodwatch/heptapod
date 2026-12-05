use serde::{Deserialize, Serialize};
use serde_json::Value;
use std::collections::BTreeMap;
use std::sync::Mutex;

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum FetchFailureKind {
    Timeout,
    TooLarge,
    Tls,
    Dns,
    Connect,
    RedirectBlocked,
    TooManyRedirects,
    PrivateTarget,
    HttpStatus,
    InvalidRequest,
}

impl FetchFailureKind {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::Timeout => "timeout",
            Self::TooLarge => "too_large",
            Self::Tls => "tls",
            Self::Dns => "dns",
            Self::Connect => "connect",
            Self::RedirectBlocked => "redirect_blocked",
            Self::TooManyRedirects => "too_many_redirects",
            Self::PrivateTarget => "private_target",
            Self::HttpStatus => "http_status",
            Self::InvalidRequest => "invalid_request",
        }
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum TlsFailureReason {
    NameMismatch,
    Expired,
    SelfSigned,
    IncompleteChain,
    NotYetValid,
    DateInvalid,
    Handshake,
}

impl TlsFailureReason {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::NameMismatch => "name_mismatch",
            Self::Expired => "expired",
            Self::SelfSigned => "self_signed",
            Self::IncompleteChain => "incomplete_chain",
            Self::NotYetValid => "not_yet_valid",
            Self::DateInvalid => "date_invalid",
            Self::Handshake => "handshake",
        }
    }

    pub const fn summary_key(self) -> &'static str {
        match self {
            Self::NameMismatch => "causes.tls.name_mismatch",
            Self::Expired => "causes.tls.expired",
            Self::SelfSigned => "causes.tls.self_signed",
            Self::IncompleteChain => "causes.tls.incomplete_chain",
            Self::NotYetValid => "causes.tls.not_yet_valid",
            Self::DateInvalid => "causes.tls.date_invalid",
            Self::Handshake => "causes.tls.handshake",
        }
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum ConnectionFailureReason {
    ConnectFailed,
    Reset,
}

impl ConnectionFailureReason {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::ConnectFailed => "connect_failed",
            Self::Reset => "reset",
        }
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum AvailabilityFailure {
    Dns,
    Connect,
    Timeout,
    Tls,
    Http5xx,
}

impl AvailabilityFailure {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::Dns => "dns",
            Self::Connect => "connect",
            Self::Timeout => "timeout",
            Self::Tls => "tls",
            Self::Http5xx => "http_5xx",
        }
    }

    pub const fn from_status(status: Option<u16>) -> Option<Self> {
        match status {
            Some(500..=599) => Some(Self::Http5xx),
            _ => None,
        }
    }

    pub const fn from_failure_kind(kind: FetchFailureKind) -> Option<Self> {
        match kind {
            FetchFailureKind::Dns => Some(Self::Dns),
            FetchFailureKind::Connect => Some(Self::Connect),
            FetchFailureKind::Timeout => Some(Self::Timeout),
            FetchFailureKind::Tls => Some(Self::Tls),
            _ => None,
        }
    }
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct FetchFailure {
    pub kind: FetchFailureKind,
    pub status: Option<u16>,
    pub exception_class: Option<String>,
    pub header_name: Option<String>,
    pub header_position: Option<usize>,
    pub header_value_position: Option<usize>,
    pub target_address: Option<String>,
    pub target_class: Option<String>,
    pub redirected: bool,
    pub tls_reason: Option<TlsFailureReason>,
    pub tls_summary: Option<String>,
    pub tls_target: Option<String>,
    pub connection_reason: Option<ConnectionFailureReason>,
}

impl FetchFailure {
    pub fn new(kind: FetchFailureKind) -> Self {
        Self {
            kind,
            status: None,
            exception_class: None,
            header_name: None,
            header_position: None,
            header_value_position: None,
            target_address: None,
            target_class: None,
            redirected: false,
            tls_reason: None,
            tls_summary: None,
            tls_target: None,
            connection_reason: None,
        }
    }

    pub fn is_policy_refusal(&self) -> bool {
        matches!(
            self.kind,
            FetchFailureKind::PrivateTarget | FetchFailureKind::RedirectBlocked
        )
    }

    pub fn detail(&self) -> String {
        match self.status {
            Some(status) => format!(
                "Outbound HTTP failed: {} (HTTP {status}).",
                self.kind.as_str()
            ),
            None => format!("Outbound HTTP failed: {}.", self.kind.as_str()),
        }
    }

    pub fn policy_summary(&self) -> (String, BTreeMap<String, Value>) {
        if self.kind == FetchFailureKind::RedirectBlocked {
            return ("checks.policy.redirect_blocked".to_owned(), BTreeMap::new());
        }
        let class = self.target_class.as_deref().unwrap_or("private_network");
        if class == "changed_private" {
            return ("checks.policy.changed_private".to_owned(), BTreeMap::new());
        }
        let prefix = if self.redirected { "redirect_" } else { "" };
        if let Some(addr) = &self.target_address {
            let mut params = BTreeMap::new();
            params.insert("address".to_owned(), Value::String(addr.clone()));
            return (format!("checks.policy.{prefix}{class}_address"), params);
        }
        (format!("checks.policy.{prefix}{class}"), BTreeMap::new())
    }
}

#[derive(Debug, Default)]
pub struct PolicyRefusals {
    first: Mutex<Option<FetchFailure>>,
}

impl PolicyRefusals {
    pub fn new() -> Self {
        Self::default()
    }

    pub fn record(&self, failure: FetchFailure) {
        if !failure.is_policy_refusal() {
            return;
        }
        if let Ok(mut guard) = self.first.lock()
            && guard.is_none()
        {
            *guard = Some(failure);
        }
    }

    pub fn first(&self) -> Option<FetchFailure> {
        self.first.lock().ok().and_then(|g| g.clone())
    }
}
