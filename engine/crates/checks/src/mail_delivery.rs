//! Port of `addons/mail_delivery` (`MailDeliveryCheck::execute`, `DatabaseMailCanaryInbox::inbox` and `watch`): the
//! relay records each canary mail that arrives, and this check compares the latest arrival with the expected interval
//! plus grace.

use std::collections::BTreeMap;

use chrono::{DateTime, Duration, SubsecRound, Utc};
use heptapod_core::{CheckContext, CheckOutcome, NoResultReason, RunResult};
use heptapod_db::{DbError, RunOutcome};
use serde_json::{Value, json};
use sqlx::PgPool;
use thiserror::Error;

/// Evaluations every 5 minutes: a longer silence means the check was off or paused (or the scheduler down), and
/// watching restarts.
const GAP_MINUTES: i64 = 15;
const DEFAULT_INTERVAL_MINUTES: i64 = 1440;
const DEFAULT_GRACE_MINUTES: i64 = 60;

#[derive(Debug, Error)]
pub enum MailDeliveryError {
    #[error("{0}")]
    InvalidConfig(String),

    #[error("database error: {0}")]
    Db(#[from] DbError),
}

/// The expected interval plus grace, as `MailDeliveryCheck::settings()` reads it after `Schema::knownValues` and
/// `validateConfig`.
pub fn mail_delivery_window(config: &Value) -> Result<Duration, MailDeliveryError> {
    let obj = match config {
        Value::Object(map) => Some(map),
        Value::Null => None,
        Value::Array(items) if items.is_empty() => None,
        _ => {
            return Err(MailDeliveryError::InvalidConfig(
                "Mail delivery config must be an object.".to_owned(),
            ));
        }
    };
    let interval_minutes = match obj.and_then(|m| m.get("expected_interval")) {
        None => DEFAULT_INTERVAL_MINUTES,
        Some(Value::String(name)) => match name.as_str() {
            "hourly" => 60,
            "six_hours" => 360,
            "daily" => 1440,
            "weekly" => 10080,
            // An interval only a newer release offers reads as the default, as Schema::knownValues drops it in PHP.
            _ => DEFAULT_INTERVAL_MINUTES,
        },
        Some(_) => {
            return Err(MailDeliveryError::InvalidConfig(
                "The expected interval must be hourly, six_hours, daily or weekly.".to_owned(),
            ));
        }
    };
    let grace_minutes = match obj.and_then(|m| m.get("grace_minutes")) {
        None => DEFAULT_GRACE_MINUTES,
        Some(value) => value
            .as_i64()
            .filter(|grace| (5..=1440).contains(grace))
            .ok_or_else(|| {
                MailDeliveryError::InvalidConfig(
                    "The grace period must be a whole number of minutes between 5 and 1440."
                        .to_owned(),
                )
            })?,
    };
    Ok(Duration::minutes(interval_minutes + grace_minutes))
}

/// The inbox's newest canary mail as the relay reported it.
#[derive(Debug, Clone, Default)]
pub struct MailDeliveryInbox {
    pub last_mail: Option<Value>,
    pub last_mail_at: Option<DateTime<Utc>>,
}

/// `MailDeliveryCheck::execute` once the inbox is read and watching recorded: `watching` is since when the check has
/// been watching without a gap.
pub fn evaluate_mail_delivery(
    inbox: &MailDeliveryInbox,
    watching: DateTime<Utc>,
    started_at: DateTime<Utc>,
    window: Duration,
) -> RunOutcome {
    // Since when the next mail is awaited: time without a relay or without evaluations never counts as missing mail.
    let since = inbox.last_mail_at.map_or(watching, |at| at.max(watching));
    // The last mail's verdicts count while it was still within its window when watching (re)started.
    let current = inbox.last_mail_at.filter(|at| *at + window > watching);
    let metrics = json!({
        "seconds_since_last_mail": inbox.last_mail_at.map(|at| (started_at - at).num_seconds().max(0)),
    });
    if started_at >= since + window {
        return completed(
            RunResult::Failed,
            "mail_delivery.no_mail_since",
            [("date", Value::String(iso8601(since)))],
            metrics,
        );
    }
    let Some(current) = current else {
        return RunOutcome::NoResult(NoResultReason::MailDeliveryAwaitingFirstMail);
    };
    let reported = |key: &str| inbox.last_mail.as_ref().and_then(|mail| mail.get(key));
    let failed: Vec<String> = ["spf", "dkim", "dmarc"]
        .into_iter()
        .filter(|method| reported(method).and_then(Value::as_str) == Some("fail"))
        .map(str::to_uppercase)
        .collect();
    if !failed.is_empty() {
        return completed(
            RunResult::Warning,
            "mail_delivery.authentication_failed",
            [("checks", Value::String(failed.join(", ")))],
            metrics,
        );
    }
    let date = ("date", Value::String(iso8601(current)));
    // A mail without a Date header has no delay to report.
    match reported("delay_seconds").filter(|delay| !delay.is_null()) {
        None => completed(
            RunResult::Succeeded,
            "mail_delivery.received",
            [date],
            metrics,
        ),
        Some(delay) => completed(
            RunResult::Succeeded,
            "mail_delivery.received_after",
            [date, ("delay_seconds", delay.clone())],
            metrics,
        ),
    }
}

pub async fn execute_mail_delivery(
    pool: &PgPool,
    context: &CheckContext,
) -> Result<RunOutcome, MailDeliveryError> {
    // PHP validates the config before the check touches its inbox.
    let window = mail_delivery_window(&context.config)?;
    // PHP's clock and the inbox columns keep microseconds.
    let started_at = context.started_at.trunc_subsecs(6);
    let inbox = read_inbox(pool, context.check_id).await?;
    let watching = watch(pool, context.check_id, started_at).await?;
    Ok(evaluate_mail_delivery(&inbox, watching, started_at, window))
}

/// The check's inbox, created with a fresh token on first use.
async fn read_inbox(pool: &PgPool, check_id: i64) -> Result<MailDeliveryInbox, DbError> {
    sqlx::query("INSERT INTO mail_delivery_inboxes (check_id) VALUES ($1) ON CONFLICT DO NOTHING")
        .bind(check_id)
        .execute(pool)
        .await?;
    let (last_mail, last_mail_at): (Option<Value>, Option<DateTime<Utc>>) = sqlx::query_as(
        "SELECT last_mail, last_mail_at FROM mail_delivery_inboxes WHERE check_id = $1",
    )
    .bind(check_id)
    .fetch_optional(pool)
    .await?
    .ok_or_else(|| DbError::Invariant("The inbox was not created.".to_owned()))?;
    Ok(MailDeliveryInbox {
        last_mail,
        last_mail_at,
    })
}

/// Records an evaluation at `at` and returns since when the check has been watching: the first evaluation, or the first
/// one after a silence longer than `GAP_MINUTES`.
async fn watch(pool: &PgPool, check_id: i64, at: DateTime<Utc>) -> Result<DateTime<Utc>, DbError> {
    sqlx::query_scalar(
        r#"
        UPDATE mail_delivery_inboxes
        SET watching_since = CASE WHEN evaluated_at IS NULL OR evaluated_at < $1 THEN $2 ELSE watching_since END,
            evaluated_at = $2
        WHERE check_id = $3
        RETURNING watching_since
        "#,
    )
    .bind(at - Duration::minutes(GAP_MINUTES))
    .bind(at)
    .bind(check_id)
    .fetch_optional(pool)
    .await?
    .flatten()
    .ok_or_else(|| DbError::Invariant("Watching needs the inbox.".to_owned()))
}

/// `MailDeliveryCheck::availability()`: the environment allows the feature, the Owner switched it on, and the instance
/// has a canary address and a relay secret. PHP's dispatcher claims no check of an unavailable type.
pub async fn mail_delivery_available<'e>(
    db: impl sqlx::PgExecutor<'e>,
    environment_enabled: bool,
) -> Result<bool, DbError> {
    if !environment_enabled {
        return Ok(false);
    }
    // shortcut: a stored secret counts without decrypting it; only CanaryMailRelaySecret::replace() writes one.
    Ok(sqlx::query_scalar(
        r#"
        SELECT EXISTS (SELECT 1 FROM settings WHERE "group" = 'features' AND name = 'mail_delivery' AND payload::jsonb = 'true'::jsonb)
           AND EXISTS (SELECT 1 FROM settings WHERE "group" = 'instance' AND name = 'canary_mail_address' AND payload::jsonb <> 'null'::jsonb)
           AND EXISTS (SELECT 1 FROM settings WHERE "group" = 'canary_mail_relay' AND name = 'secret' AND jsonb_typeof(payload::jsonb) = 'string')
        "#,
    )
    .fetch_one(db)
    .await?)
}

fn completed<const N: usize>(
    result: RunResult,
    summary: &str,
    params: [(&str, Value); N],
    metrics: Value,
) -> RunOutcome {
    let params: BTreeMap<String, Value> =
        params.into_iter().map(|(k, v)| (k.to_owned(), v)).collect();
    RunOutcome::Completed(Box::new(CheckOutcome::new(
        result,
        summary,
        params,
        Some(metrics),
    )))
}

/// Carbon's `toIso8601String()` of a UTC instant.
fn iso8601(at: DateTime<Utc>) -> String {
    at.format("%Y-%m-%dT%H:%M:%S+00:00").to_string()
}
