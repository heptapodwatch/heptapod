//! Short-lived PHP runs the engine starts: the scheduler-stale fallback evaluation and the notification decide run. Each
//! runs `php artisan` in its own process group with the worker ini (OPcache off, the entrypoint's `PHP_INI_SCAN_DIR`),
//! its output in the engine log, under a timeout; the timeout or an engine stop kills the whole group. One at a time: the
//! engine's memory cap holds one PHP process beside the engine.

use std::process::Stdio;
use std::time::Duration;

use anyhow::{Context, Result, bail};
use tokio::io::{AsyncBufReadExt, BufReader};
use tokio::sync::Mutex;

static ONE_AT_A_TIME: Mutex<()> = Mutex::const_new(());

/// Kills a run's whole process group when dropped while armed: on the timeout, and when the daemon stops and aborts the
/// task. Killing only `php` would leave anything it started running and holding the log pipes.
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
                tracing::warn!(pgid, "stopped a PHP run's process group");
            }
            Ok(_) => {}
            Err(err) => {
                tracing::error!(error = %err, pgid, "could not stop a PHP run's process group")
            }
        }
    }
}

/// Runs `php artisan <args> --no-interaction`, its stdout logged as info and its stderr as warnings under `target`.
pub async fn run_artisan(args: &[&str], timeout: Duration, target: &'static str) -> Result<()> {
    let _turn = ONE_AT_A_TIME.lock().await;
    let mut child = tokio::process::Command::new("php")
        .arg("artisan")
        .args(args)
        .arg("--no-interaction")
        .stdin(Stdio::null())
        .stdout(Stdio::piped())
        .stderr(Stdio::piped())
        .process_group(0)
        .kill_on_drop(true)
        .spawn()
        .with_context(|| format!("could not start php artisan {}", args.join(" ")))?;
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
                    Ok(Some(line)) => tracing::info!(target: "php", run = target, "{line}"),
                    _ => out_open = false,
                },
                line = err.next_line(), if err_open => match line {
                    Ok(Some(line)) => tracing::warn!(target: "php", run = target, "{line}"),
                    _ => err_open = false,
                },
            }
        }
    };
    let status = tokio::time::timeout(timeout, async {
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
                bail!("php artisan {} exited with {status}", args.join(" "));
            }
            Ok(())
        }
        Err(_) => bail!(
            "php artisan {} still running after {} s; stopped",
            args.join(" "),
            timeout.as_secs()
        ),
    }
}
