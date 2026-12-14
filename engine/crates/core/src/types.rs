use chrono::{DateTime, Utc};
use serde::{Deserialize, Serialize};
use serde_json::Value;
use std::collections::BTreeMap;
use std::fmt;
use std::str::FromStr;
use std::sync::Arc;
use uuid::Uuid;

use crate::failure::{AvailabilityFailure, PolicyRefusals};

#[derive(Debug, Clone, Copy, PartialEq, Eq, Hash, PartialOrd, Ord, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum CheckKey {
    Uptime,
    Performance,
    CertificateHealth,
    BrokenLinks,
    MixedContent,
    Dns,
    Domain,
    Lighthouse,
    Cron,
    ApplicationHealth,
    Sitemap,
    MailDelivery,
}

impl CheckKey {
    pub const ALL_ENGINE: &'static [CheckKey] = &[
        CheckKey::Uptime,
        CheckKey::Performance,
        CheckKey::CertificateHealth,
        CheckKey::BrokenLinks,
        CheckKey::MixedContent,
        CheckKey::Dns,
        CheckKey::Domain,
        CheckKey::Lighthouse,
        CheckKey::Cron,
        CheckKey::ApplicationHealth,
        CheckKey::Sitemap,
        CheckKey::MailDelivery,
    ];

    pub const fn as_str(self) -> &'static str {
        match self {
            Self::Uptime => "uptime",
            Self::Performance => "performance",
            Self::CertificateHealth => "certificate_health",
            Self::BrokenLinks => "broken_links",
            Self::MixedContent => "mixed_content",
            Self::Dns => "dns",
            Self::Domain => "domain",
            Self::Lighthouse => "lighthouse",
            Self::Cron => "cron",
            Self::ApplicationHealth => "application_health",
            Self::Sitemap => "sitemap",
            Self::MailDelivery => "mail_delivery",
        }
    }

    pub const fn queue(self) -> &'static str {
        match self {
            Self::BrokenLinks | Self::MixedContent | Self::Sitemap => "checks-crawl",
            Self::Lighthouse => "checks-browser",
            _ => "checks-fast",
        }
    }

    pub fn timeout_seconds(self) -> i64 {
        match self {
            Self::Uptime => 60,
            Self::Performance => 10,
            Self::BrokenLinks | Self::MixedContent => {
                std::env::var("HEPTAPOD_CRAWL_TIMEOUT_SECONDS")
                    .ok()
                    .and_then(|v| v.parse::<i64>().ok())
                    .map(|v| v.clamp(1, 1200))
                    .unwrap_or(1200)
            }
            Self::Sitemap => 300,
            Self::Dns | Self::Domain => 120,
            Self::CertificateHealth | Self::ApplicationHealth | Self::Cron => 30,
            Self::Lighthouse => 170,
            Self::MailDelivery => 10,
        }
    }

    pub const fn default_interval_seconds(self) -> i32 {
        match self {
            Self::Uptime | Self::Performance | Self::ApplicationHealth | Self::Cron => 60,
            Self::CertificateHealth | Self::Dns => 3600,
            Self::BrokenLinks
            | Self::MixedContent
            | Self::Sitemap
            | Self::Domain
            | Self::Lighthouse => 86_400,
            Self::MailDelivery => 300,
        }
    }

    pub const fn default_failure_threshold(self) -> i32 {
        match self {
            Self::Uptime => 2,
            _ => 1,
        }
    }

    pub const fn requires_https(self) -> bool {
        matches!(self, Self::CertificateHealth | Self::MixedContent)
    }

    pub const fn guards_acceptance(self) -> bool {
        matches!(self, Self::Cron)
    }

    pub const fn can_cancel_run(self) -> bool {
        matches!(
            self,
            Self::BrokenLinks | Self::MixedContent | Self::Lighthouse
        )
    }

    pub const fn is_uptime_dependent(self) -> bool {
        matches!(
            self,
            Self::Lighthouse | Self::Sitemap | Self::BrokenLinks | Self::MixedContent
        )
    }

    pub const fn mode(self) -> ExecutionMode {
        match self {
            Self::Performance => ExecutionMode::Derived,
            Self::Cron => ExecutionMode::Push,
            _ => ExecutionMode::Poll,
        }
    }
}

impl fmt::Display for CheckKey {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str(self.as_str())
    }
}

#[derive(Debug, Clone, thiserror::Error)]
#[error("unknown check type: {0}")]
pub struct ParseCheckKeyError(pub String);

impl FromStr for CheckKey {
    type Err = ParseCheckKeyError;

    fn from_str(s: &str) -> Result<Self, Self::Err> {
        match s {
            "uptime" => Ok(Self::Uptime),
            "performance" => Ok(Self::Performance),
            "certificate_health" => Ok(Self::CertificateHealth),
            "broken_links" => Ok(Self::BrokenLinks),
            "mixed_content" => Ok(Self::MixedContent),
            "dns" => Ok(Self::Dns),
            "domain" => Ok(Self::Domain),
            "lighthouse" => Ok(Self::Lighthouse),
            "cron" => Ok(Self::Cron),
            "application_health" => Ok(Self::ApplicationHealth),
            "sitemap" => Ok(Self::Sitemap),
            "mail_delivery" => Ok(Self::MailDelivery),
            other => Err(ParseCheckKeyError(other.to_owned())),
        }
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum ExecutionMode {
    Poll,
    Push,
    Derived,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
pub enum RunResult {
    #[serde(rename = "succeeded")]
    Succeeded,
    #[serde(rename = "warning")]
    Warning,
    #[serde(rename = "failed")]
    Failed,
    #[serde(rename = "errored-or-timed-out")]
    Errored,
}

impl RunResult {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::Succeeded => "succeeded",
            Self::Warning => "warning",
            Self::Failed => "failed",
            Self::Errored => "errored-or-timed-out",
        }
    }

    pub const fn is_failing(self) -> bool {
        matches!(self, Self::Failed | Self::Errored)
    }

    pub const fn is_good(self) -> bool {
        matches!(self, Self::Succeeded | Self::Warning)
    }

    pub const fn incident_cause(self) -> Option<&'static str> {
        match self {
            Self::Failed => Some("failed"),
            Self::Errored => Some("errored"),
            Self::Succeeded | Self::Warning => None,
        }
    }
}

impl fmt::Display for RunResult {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str(self.as_str())
    }
}

impl FromStr for RunResult {
    type Err = String;

    fn from_str(s: &str) -> Result<Self, Self::Err> {
        match s {
            "succeeded" => Ok(Self::Succeeded),
            "warning" => Ok(Self::Warning),
            "failed" => Ok(Self::Failed),
            "errored-or-timed-out" => Ok(Self::Errored),
            other => Err(format!("unknown run result: {other}")),
        }
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
pub enum CheckResult {
    #[serde(rename = "pending")]
    Pending,
    #[serde(rename = "succeeded")]
    Succeeded,
    #[serde(rename = "warning")]
    Warning,
    #[serde(rename = "failed")]
    Failed,
    #[serde(rename = "errored-or-timed-out")]
    Errored,
}

impl CheckResult {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::Pending => "pending",
            Self::Succeeded => "succeeded",
            Self::Warning => "warning",
            Self::Failed => "failed",
            Self::Errored => "errored-or-timed-out",
        }
    }
}

impl From<RunResult> for CheckResult {
    fn from(value: RunResult) -> Self {
        match value {
            RunResult::Succeeded => Self::Succeeded,
            RunResult::Warning => Self::Warning,
            RunResult::Failed => Self::Failed,
            RunResult::Errored => Self::Errored,
        }
    }
}

impl FromStr for CheckResult {
    type Err = String;

    fn from_str(s: &str) -> Result<Self, Self::Err> {
        match s {
            "pending" => Ok(Self::Pending),
            "succeeded" => Ok(Self::Succeeded),
            "warning" => Ok(Self::Warning),
            "failed" => Ok(Self::Failed),
            "errored-or-timed-out" => Ok(Self::Errored),
            other => Err(format!("unknown check result: {other}")),
        }
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum RunOrigin {
    Scheduled,
    Manual,
    System,
}

impl RunOrigin {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::Scheduled => "scheduled",
            Self::Manual => "manual",
            Self::System => "system",
        }
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
pub struct RunReference {
    pub id: i64,
    pub ended_at: DateTime<Utc>,
}

#[derive(Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct HeaderPair {
    pub name: String,
    pub value: String,
}

impl fmt::Debug for HeaderPair {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("HeaderPair")
            .field("name", &self.name)
            .field("value", &"[redacted]")
            .finish()
    }
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct PreviousResult {
    pub result: CheckResult,
    pub run_id: Option<i64>,
    pub ended_at: Option<DateTime<Utc>>,
    pub metrics: Option<Value>,
    pub evidence: Value,
    pub summary: Option<String>,
}

#[derive(Clone)]
pub struct CheckContext {
    pub site_id: i64,
    pub check_id: i64,
    pub check_type: CheckKey,
    pub run_id: i64,
    pub claim_token: Uuid,
    pub url: String,
    pub started_at: DateTime<Utc>,
    pub deadline: DateTime<Utc>,
    pub next_run_at: DateTime<Utc>,
    pub interval_seconds: i32,
    pub config: Value,
    pub secrets: Vec<String>,
    pub crawler_headers: Vec<HeaderPair>,
    pub previous: Option<PreviousResult>,
    pub manual_run: bool,
    pub confirms_alert: bool,
    pub acceptance_revision: Option<i64>,
    pub policy_refusals: Arc<PolicyRefusals>,
}

impl fmt::Debug for CheckContext {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        // Deliberately omit config, secrets, and crawler_headers.
        f.debug_struct("CheckContext")
            .field("site_id", &self.site_id)
            .field("check_id", &self.check_id)
            .field("check_type", &self.check_type)
            .field("run_id", &self.run_id)
            .field("claim_token", &self.claim_token)
            .field("started_at", &self.started_at)
            .field("deadline", &self.deadline)
            .finish()
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum SuppressionComponent {
    Cron,
    ApplicationHealth,
}

impl SuppressionComponent {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::Cron => "cron",
            Self::ApplicationHealth => "application_health",
        }
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
pub struct SuppressionSubject {
    pub check_id: i64,
    pub component_type: Option<SuppressionComponent>,
    pub component_id: Option<i64>,
}

impl SuppressionSubject {
    pub const fn whole_check(check_id: i64) -> Self {
        Self {
            check_id,
            component_type: None,
            component_id: None,
        }
    }

    pub const fn component(
        check_id: i64,
        component_type: SuppressionComponent,
        component_id: i64,
    ) -> Self {
        Self {
            check_id,
            component_type: Some(component_type),
            component_id: Some(component_id),
        }
    }
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct AddonEvent {
    pub event_type: String,
    pub dedupe_key: String,
    pub payload_version: i32,
    pub payload: Value,
    pub subject: Option<SuppressionSubject>,
    pub presentation_params: Option<Value>,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct CheckError {
    pub exception_class: String,
    pub message: String,
}

impl CheckError {
    pub fn new(exception_class: impl Into<String>, message: impl Into<String>) -> Self {
        Self {
            exception_class: exception_class.into(),
            message: message.into(),
        }
    }

    pub fn format_stored(&self) -> String {
        format!("{}: {}", self.exception_class, self.message)
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
pub enum NoResultReason {
    PerformanceNoSamples,
    PerformanceUptimeIntervalTooLong,
    MixedContentStartPageNotScanned,
    CronTasksPending,
    MailDeliveryAwaitingFirstMail,
}

impl NoResultReason {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::PerformanceNoSamples => "performance_no_samples",
            Self::PerformanceUptimeIntervalTooLong => "performance_uptime_interval_too_long",
            Self::MixedContentStartPageNotScanned => "mixed_content_start_page_not_scanned",
            Self::CronTasksPending => "cron_tasks_pending",
            Self::MailDeliveryAwaitingFirstMail => "mail_delivery_awaiting_first_mail",
        }
    }

    pub const fn resets_freshness(self) -> bool {
        matches!(
            self,
            Self::PerformanceNoSamples
                | Self::PerformanceUptimeIntervalTooLong
                | Self::CronTasksPending
                | Self::MailDeliveryAwaitingFirstMail
        )
    }
}

#[derive(Debug, Clone)]
pub struct CheckOutcome {
    pub result: RunResult,
    pub summary: String,
    pub summary_params: BTreeMap<String, Value>,
    pub metrics: Option<Value>,
    pub evidence: Option<Value>,
    pub events: Vec<AddonEvent>,
    pub error: Option<CheckError>,
    pub incomplete: bool,
    pub confirmed_incomplete_failure: bool,
    pub verified_nothing: bool,
    pub time_budget_reached: bool,
    pub monitor_outage: bool,
    pub availability_failure: Option<AvailabilityFailure>,
    pub acceptance_revision: Option<i64>,
    pub unverified_reason: Option<String>,
    pub unverified_reason_params: BTreeMap<String, Value>,
}

impl CheckOutcome {
    pub fn new(
        result: RunResult,
        summary: impl Into<String>,
        summary_params: BTreeMap<String, Value>,
        metrics: Option<Value>,
    ) -> Self {
        Self {
            result,
            summary: summary.into(),
            summary_params,
            metrics,
            evidence: None,
            events: Vec::new(),
            error: None,
            incomplete: false,
            confirmed_incomplete_failure: false,
            verified_nothing: false,
            time_budget_reached: false,
            monitor_outage: false,
            availability_failure: None,
            acceptance_revision: None,
            unverified_reason: None,
            unverified_reason_params: BTreeMap::new(),
        }
    }
}
