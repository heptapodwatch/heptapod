//! Notices a dead PHP scheduler. The scheduler evaluates system issues every five minutes; while its tick or its last
//! evaluation is stale, the engine runs that PHP evaluation itself (`heptapod:evaluate-system-issues --fallback`), so
//! `scheduler_stale` still opens and its System alert goes out. The rule is the one the former PHP dispatcher applied.

use std::process::Stdio;
use std::time::{Duration as StdDuration, Instant};

use anyhow::{Context, Result, bail};
use chrono::{DateTime, Utc};
use heptapod_db::RedisConfig;
use tokio::io::{AsyncBufReadExt, BufReader};
use tokio::sync::watch;

use crate::runner::MAINTENANCE_CACHE_KEY;

const CHECK_INTERVAL: StdDuration = StdDuration::from_secs(60);
/// The scheduler's own cadence for the evaluation.
const FALLBACK_INTERVAL: StdDuration = StdDuration::from_secs(300);
/// Above the evaluation's own lock wait (60 s) and its usual run time.
const FALLBACK_TIMEOUT: StdDuration = StdDuration::from_secs(240);
/// `heptapod.health.scheduler_cache_key`, written every minute by `RecordSchedulerTick`.
const SCHEDULER_TICK_KEY: &str = "heptapod:scheduler:last-tick";
/// `EvaluateSystemIssues::EvaluationKey`: `['evaluated_at' => ISO-8601|null, …]` after every evaluation.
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
    let client = redis::Client::open(redis.cache_connection_info())?;
    let mut conn = tokio::time::timeout(
        StdDuration::from_secs(2),
        client.get_multiplexed_async_connection(),
    )
    .await
    .context("redis connect timeout")??;
    let (down, tick, evaluation): (bool, Option<String>, Option<String>) = tokio::time::timeout(
        StdDuration::from_secs(2),
        redis::pipe()
            .cmd("EXISTS")
            .arg(redis.cache_key(MAINTENANCE_CACHE_KEY))
            .cmd("GET")
            .arg(redis.cache_key(SCHEDULER_TICK_KEY))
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
    let tick = tick
        .as_deref()
        .and_then(php_string)
        .map(parse_time)
        .transpose()?;
    let evaluated_at = evaluation
        .as_deref()
        .and_then(|serialized| php_array_string(serialized, "evaluated_at"))
        .map(parse_time)
        .transpose()?;
    Ok(scheduler_stale(Utc::now(), tick, evaluated_at))
}

/// Evaluate unless both the scheduler's tick and the last evaluation are fresh.
fn scheduler_stale(
    now: DateTime<Utc>,
    tick: Option<DateTime<Utc>>,
    evaluated_at: Option<DateTime<Utc>>,
) -> bool {
    let fresh = |at: Option<DateTime<Utc>>, seconds: i64| {
        at.is_some_and(|at| (now - at).num_seconds() <= seconds)
    };
    !(fresh(tick, HEARTBEAT_STALE_AFTER_SECONDS)
        && fresh(evaluated_at, EVALUATION_STALE_AFTER_SECONDS))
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

/// Kills the evaluation's whole process group when dropped while armed: on the timeout, and when the daemon stops and
/// aborts this task. Killing only `php` would leave anything it started running and holding the log pipes.
struct ProcessGroupKill(Option<u32>);

impl Drop for ProcessGroupKill {
    fn drop(&mut self) {
        let Some(pgid) = self.0 else {
            return;
        };
        // procps `kill` from the app image: signalling a group needs no unsafe libc call.
        match std::process::Command::new("kill")
            .args(["-KILL", "--", &format!("-{pgid}")])
            .stderr(Stdio::null())
            .status()
        {
            Ok(status) if status.success() => {
                tracing::warn!(pgid, "stopped the fallback evaluation's process group");
            }
            Ok(_) => {}
            Err(err) => {
                tracing::error!(error = %err, pgid, "could not stop the fallback evaluation's process group")
            }
        }
    }
}

async fn run_fallback_evaluation() -> Result<()> {
    let mut child = tokio::process::Command::new("php")
        .args([
            "artisan",
            "heptapod:evaluate-system-issues",
            "--fallback",
            "--no-interaction",
        ])
        .stdin(Stdio::null())
        .stdout(Stdio::piped())
        .stderr(Stdio::piped())
        .process_group(0)
        .kill_on_drop(true)
        .spawn()
        .context("could not start php artisan heptapod:evaluate-system-issues")?;
    let mut group = ProcessGroupKill(child.id());
    let stdout = child.stdout.take().context("missing stdout pipe")?;
    let stderr = child.stderr.take().context("missing stderr pipe")?;
    let log_lines = async {
        let mut out = BufReader::new(stdout).lines();
        let mut err = BufReader::new(stderr).lines();
        let (mut out_open, mut err_open) = (true, true);
        while out_open || err_open {
            tokio::select! {
                line = out.next_line(), if out_open => match line {
                    Ok(Some(line)) => tracing::info!(target: "scheduler_watch", "{line}"),
                    _ => out_open = false,
                },
                line = err.next_line(), if err_open => match line {
                    Ok(Some(line)) => tracing::warn!(target: "scheduler_watch", "{line}"),
                    _ => err_open = false,
                },
            }
        }
    };
    let status = tokio::time::timeout(FALLBACK_TIMEOUT, async {
        log_lines.await;
        child.wait().await
    })
    .await;
    match status {
        Ok(status) => {
            let status = status?;
            // The group leader exited after closing its output: nothing is left to stop.
            group.0 = None;
            if !status.success() {
                bail!("evaluation exited with {status}");
            }
            Ok(())
        }
        Err(_) => bail!(
            "evaluation still running after {} s; stopped",
            FALLBACK_TIMEOUT.as_secs()
        ),
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn evaluates_unless_the_tick_and_the_last_evaluation_are_fresh() {
        let now = DateTime::parse_from_rfc3339("2026-12-15T12:00:00+00:00")
            .unwrap()
            .with_timezone(&Utc);
        let ago = |seconds: i64| Some(now - chrono::Duration::seconds(seconds));

        assert!(!scheduler_stale(now, ago(60), ago(300)));
        assert!(!scheduler_stale(now, ago(600), ago(900)));
        assert!(scheduler_stale(now, ago(601), ago(300)));
        assert!(scheduler_stale(now, ago(60), ago(901)));
        assert!(scheduler_stale(now, None, ago(300)));
        assert!(scheduler_stale(now, ago(60), None));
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
