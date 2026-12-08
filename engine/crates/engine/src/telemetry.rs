use std::fs;
use std::io;
use std::path::Path;

use serde::Serialize;
use tracing_subscriber::EnvFilter;

#[derive(Debug, Clone, Copy, Default, PartialEq, Eq, Serialize)]
pub struct MemorySnapshot {
    pub vm_hwm_kb: Option<u64>,
    pub vm_hwm_bytes: Option<u64>,
    pub vm_rss_kb: Option<u64>,
    pub vm_rss_bytes: Option<u64>,
    pub cgroup_memory_peak_bytes: Option<u64>,
}

impl MemorySnapshot {
    pub fn capture() -> Self {
        let (vm_hwm_kb, vm_rss_kb) = fs::read_to_string("/proc/self/status")
            .ok()
            .map(|content| parse_proc_status_memory(&content))
            .unwrap_or((None, None));
        let cgroup_memory_peak_bytes = fs::read_to_string("/sys/fs/cgroup/memory.peak")
            .ok()
            .and_then(|raw| parse_cgroup_peak(&raw));

        Self {
            vm_hwm_kb,
            vm_hwm_bytes: vm_hwm_kb.map(|kb| kb.saturating_mul(1024)),
            vm_rss_kb,
            vm_rss_bytes: vm_rss_kb.map(|kb| kb.saturating_mul(1024)),
            cgroup_memory_peak_bytes,
        }
    }
}

#[derive(Debug, Clone, Serialize)]
pub struct RunOnceReport {
    pub check_id: i64,
    pub attempt_id: Option<i64>,
    pub run_id: Option<i64>,
    pub accepted: bool,
    pub wall_seconds: f64,
    pub vm_hwm_kb: Option<u64>,
    pub vm_hwm_bytes: Option<u64>,
    pub vm_rss_kb: Option<u64>,
    pub vm_rss_bytes: Option<u64>,
    pub cgroup_memory_peak_bytes: Option<u64>,
}

impl RunOnceReport {
    pub fn new(
        check_id: i64,
        attempt_id: Option<i64>,
        run_id: Option<i64>,
        accepted: bool,
        wall_seconds: f64,
        mem: MemorySnapshot,
    ) -> Self {
        Self {
            check_id,
            attempt_id,
            run_id,
            accepted,
            wall_seconds,
            vm_hwm_kb: mem.vm_hwm_kb,
            vm_hwm_bytes: mem.vm_hwm_bytes,
            vm_rss_kb: mem.vm_rss_kb,
            vm_rss_bytes: mem.vm_rss_bytes,
            cgroup_memory_peak_bytes: mem.cgroup_memory_peak_bytes,
        }
    }

    pub fn write_to_path(&self, path: &Path) -> io::Result<()> {
        let mut line = serde_json::to_string(self)
            .map_err(|err| io::Error::new(io::ErrorKind::InvalidData, err))?;
        line.push('\n');
        fs::write(path, line)
    }
}

pub fn parse_proc_status_memory(status_text: &str) -> (Option<u64>, Option<u64>) {
    let mut vm_hwm_kb = None;
    let mut vm_rss_kb = None;
    for line in status_text.lines() {
        if let Some(rest) = line.strip_prefix("VmHWM:") {
            vm_hwm_kb = parse_kb_field(rest);
        } else if let Some(rest) = line.strip_prefix("VmRSS:") {
            vm_rss_kb = parse_kb_field(rest);
        }
    }
    (vm_hwm_kb, vm_rss_kb)
}

fn parse_kb_field(field: &str) -> Option<u64> {
    field.split_whitespace().next()?.parse::<u64>().ok()
}

pub fn parse_cgroup_peak(raw: &str) -> Option<u64> {
    let trimmed = raw.trim();
    if trimmed.is_empty() || trimmed.eq_ignore_ascii_case("max") {
        return None;
    }
    trimmed.parse::<u64>().ok()
}

pub fn init_tracing() {
    let filter = EnvFilter::try_from_default_env().unwrap_or_else(|_| EnvFilter::new("info"));
    let use_json = std::env::var("RUST_LOG_FORMAT")
        .map(|v| v.eq_ignore_ascii_case("json"))
        .unwrap_or(false);

    if use_json {
        let _ = tracing_subscriber::fmt()
            .with_env_filter(filter)
            .with_writer(io::stderr)
            .json()
            .try_init();
    } else {
        let _ = tracing_subscriber::fmt()
            .with_env_filter(filter)
            .with_writer(io::stderr)
            // Container logs are files, not terminals: no colour escape codes there.
            .with_ansi(io::IsTerminal::is_terminal(&io::stderr()))
            .compact()
            .try_init();
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn parses_proc_status_vm_hwm_and_rss() {
        let sample = "Name:\theptapod-engine\nVmPeak:\t   50000 kB\nVmHWM:\t   12345 kB\nVmRSS:\t    9876 kB\n";
        assert_eq!(
            parse_proc_status_memory(sample),
            (Some(12_345), Some(9_876))
        );
    }

    #[test]
    fn parses_cgroup_memory_peak() {
        assert_eq!(parse_cgroup_peak("18432000\n"), Some(18_432_000));
        assert_eq!(parse_cgroup_peak("max\n"), None);
        assert_eq!(parse_cgroup_peak(""), None);
    }

    #[test]
    fn captures_current_process_memory_snapshot() {
        let snap = MemorySnapshot::capture();
        assert!(snap.vm_rss_kb.is_some());
        assert_eq!(snap.vm_rss_bytes, snap.vm_rss_kb.map(|k| k * 1024));
    }
}
