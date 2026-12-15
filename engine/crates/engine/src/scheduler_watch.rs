//! Notices a dead PHP scheduler. The scheduler evaluates system issues every five minutes; while its tick or its last
//! evaluation is stale, the engine runs that PHP evaluation itself (`heptapod:evaluate-system-issues --fallback`), so
//! `scheduler_stale` still opens and its System alert goes out. Thresholds and the evaluation it reads are those of
//! `EvaluateSystemIssues::schedulerStale`.

use std::time::{Duration as StdDuration, Instant};

use anyhow::{Context, Result};
use chrono::{DateTime, Utc};
use heptapod_db::RedisConfig;
use tokio::sync::watch;

use crate::runner::MAINTENANCE_CACHE_KEY;

const CHECK_INTERVAL: StdDuration = StdDuration::from_secs(60);
/// The scheduler's own cadence for the evaluation.
const FALLBACK_INTERVAL: StdDuration = StdDuration::from_secs(300);
/// Above the evaluation's own lock wait (60 s) and its usual run time.
const FALLBACK_TIMEOUT: StdDuration = StdDuration::from_secs(240);
/// `heptapod.health.scheduler_cache_key`, written every minute by `RecordSchedulerTick`.
const SCHEDULER_TICK_KEY: &str = "heptapod:scheduler:last-tick";
/// `EvaluateSystemIssues::CommandEvaluationKey`: ISO-8601, the last success of the scheduled evaluation; the fallback
/// does not write it.
const COMMAND_EVALUATION_KEY: &str = "heptapod:system-issues:command-evaluation";
/// `EvaluateSystemIssues::EvaluationKey`: `['evaluated_at' => ISO-8601|null, …]` after every evaluation, fallbacks
/// included.
const EVALUATION_KEY: &str = "heptapod:system-issues:evaluation";
/// `EvaluateSystemIssues::HeartbeatStaleAfterSeconds`.
const HEARTBEAT_STALE_AFTER_SECONDS: i64 = 600;
/// `EvaluateSystemIssues::EvaluationStaleAfterSeconds`.
const EVALUATION_STALE_AFTER_SECONDS: i64 = 900;

pub async fn run_scheduler_watch(redis: RedisConfig, mut shutdown_rx: watch::Receiver<bool>) {
    let mut last_fallback: Option<Instant> = None;
    // After a start (an upgrade, a reboot) the scheduler gets the same five minutes to tick again before the engine steps in.
    let mut interval = tokio::time::interval_at(
        tokio::time::Instant::now() + FALLBACK_INTERVAL,
        CHECK_INTERVAL,
    );
    interval.set_missed_tick_behavior(tokio::time::MissedTickBehavior::Delay);
    loop {
        tokio::select! {
            biased;
            _ = shutdown_rx.changed() => {
                if *shutdown_rx.borrow() {
                    return;
                }
                continue;
            }
            _ = interval.tick() => {}
        }
        if last_fallback.is_some_and(|at| at.elapsed() < FALLBACK_INTERVAL) {
            continue;
        }
        match needs_fallback(&redis).await {
            Ok(false) => {}
            Ok(true) => {
                last_fallback = Some(Instant::now());
                tracing::warn!("the scheduler is stale; evaluating system issues in its place");
                if let Err(err) = run_fallback_evaluation().await {
                    tracing::error!(error = %err, "fallback system issue evaluation failed");
                }
            }
            Err(err) => tracing::error!(error = %err, "could not read the scheduler heartbeat"),
        }
    }
}

async fn needs_fallback(redis: &RedisConfig) -> Result<bool> {
    let mut conn = redis.connect_cache().await?;
    let (down, tick, command_evaluation, evaluation): (
        bool,
        Option<String>,
        Option<String>,
        Option<String>,
    ) = tokio::time::timeout(
        StdDuration::from_secs(2),
        redis::pipe()
            .cmd("EXISTS")
            .arg(redis.cache_key(MAINTENANCE_CACHE_KEY))
            .cmd("GET")
            .arg(redis.cache_key(SCHEDULER_TICK_KEY))
            .cmd("GET")
            .arg(redis.cache_key(COMMAND_EVALUATION_KEY))
            .cmd("GET")
            .arg(redis.cache_key(EVALUATION_KEY))
            .query_async(&mut conn),
    )
    .await
    .context("redis read timeout")??;
    // Like the former dispatcher: no evaluation while the app is down for maintenance (an upgrade).
    if down {
        return Ok(false);
    }
    scheduler_stale(
        Utc::now(),
        tick.as_deref(),
        command_evaluation.as_deref(),
        evaluation.as_deref(),
    )
}

/// Evaluate unless both the scheduler's tick and its last evaluation are fresh. As in PHP, a fallback evaluation does
/// not count once the scheduled evaluation has succeeded; before that, any evaluation does. Unlike PHP, which opens no
/// issue then, no evaluation at all is stale: the engine evaluates.
fn scheduler_stale(
    now: DateTime<Utc>,
    tick: Option<&str>,
    command_evaluation: Option<&str>,
    evaluation: Option<&str>,
) -> Result<bool> {
    let tick = tick.and_then(php_string).map(parse_time).transpose()?;
    let evaluated_at = match command_evaluation {
        Some(serialized) => php_string(serialized),
        None => evaluation.and_then(|serialized| php_array_string(serialized, "evaluated_at")),
    }
    .map(parse_time)
    .transpose()?;
    // PHP's `diffInSeconds() > threshold` counts fractions of a second.
    let fresh = |at: Option<DateTime<Utc>>, seconds: i64| {
        at.is_some_and(|at| now - at <= chrono::TimeDelta::seconds(seconds))
    };
    Ok(!(fresh(tick, HEARTBEAT_STALE_AFTER_SECONDS)
        && fresh(evaluated_at, EVALUATION_STALE_AFTER_SECONDS)))
}

fn parse_time(value: &str) -> Result<DateTime<Utc>> {
    Ok(DateTime::parse_from_rfc3339(value)
        .with_context(|| format!("invalid timestamp in the scheduler heartbeat: {value}"))?
        .with_timezone(&Utc))
}

/// The value of a PHP-serialized string (`s:<bytes>:"…";`), as Laravel's Redis cache stores it.
fn php_string(serialized: &str) -> Option<&str> {
    let rest = serialized.strip_prefix("s:")?;
    let (length, rest) = rest.split_once(":\"")?;
    let length: usize = length.parse().ok()?;
    let value = rest.get(..length)?;
    rest.get(length..)?.starts_with("\";").then_some(value)
}

/// The string value of `key` in a PHP-serialized array; `None` for a missing key or a null value.
fn php_array_string<'a>(serialized: &'a str, key: &str) -> Option<&'a str> {
    let marker = format!("s:{}:\"{key}\";", key.len());
    let start = serialized.find(&marker)? + marker.len();
    php_string(serialized.get(start..)?)
}

async fn run_fallback_evaluation() -> Result<()> {
    crate::php::run_artisan(
        &["heptapod:evaluate-system-issues", "--fallback"],
        FALLBACK_TIMEOUT,
        "scheduler_watch",
    )
    .await
}

#[cfg(test)]
mod tests {
    use super::*;

    fn at(now: DateTime<Utc>, seconds_ago: i64) -> String {
        let at = (now - chrono::Duration::seconds(seconds_ago)).format("%Y-%m-%dT%H:%M:%S+00:00");
        format!("s:25:\"{at}\";")
    }

    fn evaluation(now: DateTime<Utc>, seconds_ago: i64) -> String {
        let at = (now - chrono::Duration::seconds(seconds_ago)).format("%Y-%m-%dT%H:%M:%S+00:00");
        format!(r#"a:3:{{s:12:"evaluated_at";s:25:"{at}";s:9:"failed_at";N;s:5:"error";N;}}"#)
    }

    fn stale(
        now: DateTime<Utc>,
        tick: Option<String>,
        command: Option<String>,
        any: Option<String>,
    ) -> bool {
        scheduler_stale(now, tick.as_deref(), command.as_deref(), any.as_deref()).unwrap()
    }

    #[test]
    fn evaluates_unless_the_tick_and_the_scheduled_evaluation_are_fresh() {
        let now = DateTime::parse_from_rfc3339("2026-12-15T12:00:00+00:00")
            .unwrap()
            .with_timezone(&Utc);
        let tick = |seconds| Some(at(now, seconds));
        let command = |seconds| Some(at(now, seconds));
        let any = |seconds| Some(evaluation(now, seconds));

        assert!(!stale(now, tick(60), command(300), any(300)));
        // Inclusive bounds, in fractions of a second like PHP's diffInSeconds.
        assert!(!stale(now, tick(600), command(900), any(900)));
        let later = now + chrono::Duration::milliseconds(1);
        assert!(stale(later, tick(600), command(60), any(60)));
        assert!(stale(later, tick(60), command(900), any(60)));
        assert!(stale(now, None, command(300), any(300)));

        // A fallback success does not hide a failing scheduled evaluation.
        assert!(stale(now, tick(60), command(901), any(60)));
        // It recovers with the next scheduled success.
        assert!(!stale(now, tick(60), command(0), any(901)));
        // Before the scheduled evaluation ever succeeded, any evaluation counts; none at all is stale.
        assert!(!stale(now, tick(60), None, any(300)));
        assert!(stale(now, tick(60), None, any(901)));
        assert!(stale(now, tick(60), None, None));
    }

    /// The PHP side of the contract: its thresholds and cache keys, so neither side drifts alone.
    #[test]
    fn matches_the_php_scheduler_stale_contract() {
        let root = concat!(env!("CARGO_MANIFEST_DIR"), "/../../..");
        let evaluator =
            std::fs::read_to_string(format!("{root}/app/SystemHealth/EvaluateSystemIssues.php"))
                .unwrap();
        for line in [
            format!(
                "public const int HeartbeatStaleAfterSeconds = {HEARTBEAT_STALE_AFTER_SECONDS};"
            ),
            format!(
                "public const int EvaluationStaleAfterSeconds = {EVALUATION_STALE_AFTER_SECONDS};"
            ),
            format!("public const string EvaluationKey = '{EVALUATION_KEY}';"),
            format!("public const string CommandEvaluationKey = '{COMMAND_EVALUATION_KEY}';"),
        ] {
            assert!(
                evaluator.contains(&line),
                "EvaluateSystemIssues.php lacks `{line}`"
            );
        }
        let config = std::fs::read_to_string(format!("{root}/config/heptapod.php")).unwrap();
        let tick_key = format!("'scheduler_cache_key' => '{SCHEDULER_TICK_KEY}',");
        assert!(
            config.contains(&tick_key),
            "config/heptapod.php lacks `{tick_key}`"
        );
    }

    #[test]
    fn reads_laravel_cache_values() {
        assert_eq!(
            php_string(r#"s:25:"2026-12-15T12:00:00+00:00";"#),
            Some("2026-12-15T12:00:00+00:00")
        );
        assert_eq!(php_string("i:5;"), None);
        let evaluation = r#"a:3:{s:12:"evaluated_at";s:25:"2026-12-15T11:55:00+00:00";s:9:"failed_at";N;s:5:"error";N;}"#;
        assert_eq!(
            php_array_string(evaluation, "evaluated_at"),
            Some("2026-12-15T11:55:00+00:00")
        );
        assert_eq!(php_array_string(evaluation, "failed_at"), None);
        let failing = r#"a:3:{s:12:"evaluated_at";N;s:9:"failed_at";s:25:"2026-12-15T11:55:00+00:00";s:5:"error";s:4:"boom";}"#;
        assert_eq!(php_array_string(failing, "evaluated_at"), None);
    }
}
