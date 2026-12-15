mod notify;
mod php;
mod runner;
mod scheduler_watch;
mod telemetry;

use std::path::PathBuf;

use anyhow::{Context, Result, bail};
use chrono::{DateTime, Utc};
use clap::{Args, Parser, Subcommand};
use heptapod_db::{EngineEnv, parse_check_types};

use crate::runner::{
    DaemonConfig, DispatchConfig, MaintainCheckDataConfig, RunOnceConfig, RunOnceTarget,
    dispatch_once, maintain_check_data, run_daemon, run_once,
};

#[derive(Debug, Parser)]
#[command(
    name = "heptapod-engine",
    version,
    about = "Heptapod Rust check execution engine"
)]
struct Cli {
    #[command(subcommand)]
    command: Command,
}

#[derive(Debug, Subcommand)]
enum Command {
    /// Run the full check dispatcher and concurrent worker daemon.
    Run(RunArgs),
    /// Execute a single check attempt or claim-and-run one check, outputting memory and timing telemetry.
    RunOnce(RunOnceArgs),
    /// Run the due-check dispatcher.
    Dispatch(DispatchArgs),
    /// Create daily run partitions, recompute rollups, and prune expired history.
    MaintainCheckData(MaintainCheckDataArgs),
}

#[derive(Debug, Args)]
struct RunArgs {
    /// Comma-separated check types owned by this engine instance (defaults to every check type).
    #[arg(long)]
    types: Option<String>,

    /// Maximum concurrent checks on the checks-fast queue (defaults to HEPTAPOD_FAST_CONCURRENCY or 16).
    #[arg(long)]
    fast_concurrency: Option<usize>,

    /// Maximum concurrent checks on the checks-crawl queue (defaults to HEPTAPOD_CRAWL_CONCURRENCY or 2).
    #[arg(long)]
    crawl_concurrency: Option<usize>,

    /// Maximum concurrent checks on the checks-browser queue (defaults to HEPTAPOD_BROWSER_CONCURRENCY or 1).
    #[arg(long)]
    browser_concurrency: Option<usize>,

    /// Maximum checks claimed per dispatcher tick (1..=1000).
    #[arg(long, default_value_t = 100)]
    batch: i64,

    /// Enable the built-in hourly check-data maintenance scheduler task (disabled by default while PHP scheduler owns maintenance).
    #[arg(long, default_value_t = false)]
    enable_maintenance: bool,
}

#[derive(Debug, Args)]
struct RunOnceArgs {
    /// Existing check_run_attempts.id to execute.
    #[arg(
        long,
        conflicts_with = "check_id",
        required_unless_present = "check_id"
    )]
    attempt_id: Option<i64>,

    /// Check ID to execute (reuses queued attempt if present, otherwise claims one).
    #[arg(
        long,
        conflicts_with = "attempt_id",
        required_unless_present = "attempt_id"
    )]
    check_id: Option<i64>,

    /// Optional file path to write the JSON telemetry line (VmHWM, VmRSS, cgroup peak, wall seconds).
    #[arg(long)]
    peak_out: Option<PathBuf>,

    /// Optional RFC3339 timestamp to freeze the engine clock for deterministic runs.
    #[arg(long)]
    clock: Option<String>,
}

#[derive(Debug, Args)]
struct DispatchArgs {
    /// Dispatch one bounded batch and exit.
    #[arg(long)]
    once: bool,

    /// Comma-separated check types to dispatch (defaults to every check type).
    #[arg(long)]
    types: Option<String>,

    /// Maximum checks claimed per tick (1..=1000).
    #[arg(long, default_value_t = 100)]
    batch: i64,
}

#[derive(Debug, Args)]
struct MaintainCheckDataArgs {
    /// UTC from,to timestamps; recompute complete intersecting buckets for repair or backfill.
    #[arg(long)]
    recompute_range: Option<String>,

    /// Optional RFC3339 timestamp to freeze the maintenance clock for deterministic runs.
    #[arg(long)]
    clock: Option<String>,
}

#[tokio::main]
async fn main() -> Result<()> {
    let _ = dotenvy::dotenv();
    telemetry::init_tracing();

    let cli = Cli::parse();
    let env = EngineEnv::from_env().context("failed to load engine environment configuration")?;

    match cli.command {
        Command::Run(args) => {
            let owned_types = parse_check_types(args.types)?;
            let fast_concurrency = args
                .fast_concurrency
                .or_else(|| env_usize("HEPTAPOD_FAST_CONCURRENCY"))
                .unwrap_or(16);
            let crawl_concurrency = args
                .crawl_concurrency
                .or_else(|| env_usize("HEPTAPOD_CRAWL_CONCURRENCY"))
                .unwrap_or(2);
            let browser_concurrency = args
                .browser_concurrency
                .or_else(|| env_usize("HEPTAPOD_BROWSER_CONCURRENCY"))
                .unwrap_or(1);
            let enable_maintenance =
                args.enable_maintenance || env_bool("HEPTAPOD_RUST_ENGINE_ENABLE_MAINTENANCE");
            let claim_checks = claims_checks(
                std::env::var("APP_ENV").ok().as_deref(),
                std::env::var("HEPTAPOD_ENGINE_DISPATCH").ok().as_deref(),
            );
            run_daemon(
                env,
                DaemonConfig {
                    owned_types,
                    fast_concurrency,
                    crawl_concurrency,
                    browser_concurrency,
                    batch_size: args.batch,
                    enable_maintenance,
                    claim_checks,
                },
            )
            .await
        }
        Command::RunOnce(args) => {
            let target = match (args.attempt_id, args.check_id) {
                (Some(aid), None) => RunOnceTarget::AttemptId(aid),
                (None, Some(cid)) => RunOnceTarget::CheckId(cid),
                _ => bail!("exactly one of --attempt-id or --check-id must be provided"),
            };
            let clock = match args.clock {
                Some(raw) => {
                    let parsed = DateTime::parse_from_rfc3339(&raw)
                        .with_context(|| format!("invalid RFC3339 --clock value: {raw}"))?;
                    Some(parsed.with_timezone(&Utc))
                }
                None => None,
            };
            run_once(
                env,
                RunOnceConfig {
                    target,
                    peak_out: args.peak_out,
                    clock,
                },
            )
            .await
        }
        Command::Dispatch(args) => {
            if !args.once {
                bail!("dispatch currently requires --once (use `run` for the continuous daemon)");
            }
            let owned_types = parse_check_types(args.types)?;
            dispatch_once(
                env,
                DispatchConfig {
                    owned_types,
                    batch_size: args.batch,
                },
            )
            .await
        }
        Command::MaintainCheckData(args) => {
            let (from, until) = match args.recompute_range {
                Some(raw) => {
                    let parts: Vec<&str> = raw.split(',').collect();
                    if parts.len() != 2 || parts[0].trim().is_empty() || parts[1].trim().is_empty()
                    {
                        bail!("The recompute range must contain two UTC timestamps: from,to.");
                    }
                    let f = DateTime::parse_from_rfc3339(parts[0].trim())
                        .with_context(|| format!("invalid recompute start: {}", parts[0]))?
                        .with_timezone(&Utc);
                    let u = DateTime::parse_from_rfc3339(parts[1].trim())
                        .with_context(|| format!("invalid recompute end: {}", parts[1]))?
                        .with_timezone(&Utc);
                    (Some(f), Some(u))
                }
                None => (None, None),
            };
            let clock = match args.clock {
                Some(raw) => {
                    let parsed = DateTime::parse_from_rfc3339(&raw)
                        .with_context(|| format!("invalid RFC3339 --clock value: {raw}"))?;
                    Some(parsed.with_timezone(&Utc))
                }
                None => None,
            };
            maintain_check_data(env, MaintainCheckDataConfig { from, until, clock }).await
        }
    }
}

fn env_usize(name: &str) -> Option<usize> {
    std::env::var(name)
        .ok()
        .and_then(|v| v.trim().parse::<usize>().ok())
        .filter(|&n| n > 0)
}

/// `HEPTAPOD_ENGINE_DISPATCH=false` keeps a dev stack's heartbeat fresh without running its seeded checks. Production
/// ignores it, so no setting there can stop the checks.
fn claims_checks(app_env: Option<&str>, dispatch: Option<&str>) -> bool {
    let off = dispatch.is_some_and(|v| v.trim().eq_ignore_ascii_case("false"));
    if off && app_env.is_some_and(|env| env.trim() == "production") {
        tracing::warn!(
            "HEPTAPOD_ENGINE_DISPATCH=false is ignored in production; the engine runs every check"
        );
        return true;
    }
    !off
}

fn env_bool(name: &str) -> bool {
    std::env::var(name)
        .ok()
        .is_some_and(|v| matches!(v.trim().to_ascii_lowercase().as_str(), "1" | "true" | "yes"))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn honours_dispatch_off_only_outside_production() {
        assert!(!claims_checks(Some("local"), Some("false")));
        assert!(!claims_checks(None, Some("false")));
        assert!(claims_checks(Some("production"), Some("false")));
        assert!(claims_checks(Some("local"), None));
        assert!(claims_checks(Some("local"), Some("true")));
        assert!(claims_checks(Some("production"), None));
    }

    #[test]
    fn parses_run_once_attempt_and_check_cli_flags() {
        let cli = Cli::try_parse_from([
            "heptapod-engine",
            "run-once",
            "--attempt-id",
            "42",
            "--clock",
            "2026-10-05T12:00:00Z",
        ])
        .unwrap();
        assert!(matches!(
            cli.command,
            Command::RunOnce(RunOnceArgs {
                attempt_id: Some(42),
                check_id: None,
                ..
            })
        ));

        let cli2 = Cli::try_parse_from([
            "heptapod-engine",
            "run",
            "--types",
            "uptime,performance",
            "--fast-concurrency",
            "8",
        ])
        .unwrap();
        assert!(matches!(
            cli2.command,
            Command::Run(RunArgs {
                fast_concurrency: Some(8),
                crawl_concurrency: None,
                browser_concurrency: None,
                ..
            })
        ));

        let cli3 = Cli::try_parse_from([
            "heptapod-engine",
            "dispatch",
            "--once",
            "--types",
            "uptime",
            "--batch",
            "50",
        ])
        .unwrap();
        assert!(matches!(
            cli3.command,
            Command::Dispatch(DispatchArgs {
                once: true,
                batch: 50,
                ..
            })
        ));

        assert!(Cli::try_parse_from(["heptapod-engine", "run-once"]).is_err());
        assert!(
            Cli::try_parse_from([
                "heptapod-engine",
                "run-once",
                "--attempt-id",
                "1",
                "--check-id",
                "2",
            ])
            .is_err()
        );
    }
}
