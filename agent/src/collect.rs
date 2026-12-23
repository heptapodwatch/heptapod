use std::cmp::Ordering;
use std::collections::{HashMap, HashSet};
use std::ffi::{CStr, CString};
use std::fs;
use std::io::{self, ErrorKind, Read};
use std::net::{IpAddr, Ipv4Addr, Ipv6Addr};
use std::path::{Path, PathBuf};
use std::process::{Command, Output, Stdio};
use std::sync::{Arc, Mutex, mpsc};
use std::thread;
use std::time::{Duration, Instant, SystemTime, UNIX_EPOCH};

use chrono::{DateTime, NaiveDateTime, Utc};
use serde::{Serialize, Serializer};

use crate::VERSION;
use crate::send::ShutdownSignal;

const MAX_LIST_ENTRIES: usize = 16;
const APT_CHECK_PATH: &str = "usr/lib/update-notifier/apt-check";
/// The update counts Ubuntu's update-notifier writes for the login message (motd), as root and in the C locale.
const UPDATES_AVAILABLE_PATH: &str = "var/lib/update-notifier/updates-available";
const APT_CHECK_RETRY: Duration = Duration::from_secs(15 * 60);
const APT_CHECK_TIMEOUT: Duration = Duration::from_secs(30);
/// Exists with and without a merged /usr.
const SYSTEMCTL_PATH: &str = "bin/systemctl";
const SYSTEMCTL_TIMEOUT: Duration = Duration::from_secs(10);
/// A service that crashed works again once it ran this long: RestartLoopMinutes of the instance (EvaluateServerIssues).
const STEADY_MINUTES: i64 = 15;

const PSEUDO_FILESYSTEMS: &[&str] = &[
    "tmpfs", "devtmpfs", "overlay", "squashfs", "proc", "sysfs", "cgroup", "cgroup2", "nsfs",
];

// Automount points and network filesystems can hang statfs or trigger a mount; they are not this server's disks.
const REMOTE_FILESYSTEMS: &[&str] = &[
    "autofs",
    "nfs",
    "nfs4",
    "cifs",
    "smb3",
    "smbfs",
    "sshfs",
    "ceph",
    "glusterfs",
    "9p",
    "fuse",
];

/// Request body of ingest contract v1.
#[derive(Debug, Clone, Serialize)]
pub struct Sample {
    pub sample_id: String,
    pub observed_at: String,
    pub agent: AgentInfo,
    pub host: HostInfo,
    pub cpu: CpuInfo,
    pub load: LoadInfo,
    pub memory: MemoryInfo,
    pub filesystems: Vec<Filesystem>,
    pub updates: Updates,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub pressure: Option<Pressure>,
    /// The systemd services with a problem, at most MAX_LIST_ENTRIES; null when systemd could not be read.
    pub services: Option<Vec<ServiceProblem>>,
}

#[derive(Debug, Clone, Serialize)]
pub struct AgentInfo {
    pub version: String,
    pub os: String,
    pub arch: String,
    pub distro: String,
    pub kernel: String,
}

#[derive(Debug, Clone, Serialize)]
pub struct HostInfo {
    pub hostname: String,
    pub uptime_seconds: u64,
    pub reboot_required: Option<bool>,
    pub ips: Vec<String>,
}

#[derive(Debug, Clone, Serialize)]
pub struct CpuInfo {
    pub cores: usize,
    #[serde(serialize_with = "serialize_compact_f64")]
    pub used_percent: f64,
}

#[derive(Debug, Clone, Serialize)]
pub struct LoadInfo {
    #[serde(rename = "1", serialize_with = "serialize_compact_f64")]
    pub one: f64,
    #[serde(rename = "5", serialize_with = "serialize_compact_f64")]
    pub five: f64,
    #[serde(rename = "15", serialize_with = "serialize_compact_f64")]
    pub fifteen: f64,
}

#[derive(Debug, Clone, Serialize)]
pub struct MemoryInfo {
    pub total_bytes: u64,
    pub available_bytes: u64,
}

#[derive(Debug, Clone, Serialize)]
pub struct Filesystem {
    pub mount: String,
    pub total_bytes: u64,
    pub free_bytes: u64,
}

/// Holds `None` counts where the distribution offers no unprivileged, offline count.
#[derive(Debug, Clone, Default, Serialize)]
pub struct Updates {
    pub pending: Option<u64>,
    pub security: Option<u64>,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, PartialOrd, Ord, Serialize)]
#[serde(rename_all = "lowercase")]
pub enum ServiceState {
    Failed,
    Restarting,
}

/// A service that failed, or that systemd restarted since the agent's previous read.
#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct ServiceProblem {
    pub unit: String,
    pub state: ServiceState,
    /// systemd's `Result`, such as `exit-code` or `timeout`.
    pub result: String,
    /// When it failed; null while restarting.
    pub failed_at: Option<String>,
    /// Automatic restarts since the previous read; 0 on the first one.
    pub restarts: u64,
    /// Whether a timer starts it.
    pub timer: bool,
}

/// Percent of time some or all non-idle tasks waited for each resource since the agent's previous PSI read.
/// A resource without two comparable reads (first read after start, missing file, counter decrease) is left out.
#[derive(Debug, Clone, Default, PartialEq, Serialize)]
pub struct Pressure {
    #[serde(skip_serializing_if = "Option::is_none")]
    pub cpu: Option<PressureShare>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub memory: Option<PressureShare>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub io: Option<PressureShare>,
}

/// Kernels before 5.13 have no cpu "full" line.
#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct PressureShare {
    #[serde(serialize_with = "serialize_compact_f64")]
    pub some: f64,
    #[serde(
        skip_serializing_if = "Option::is_none",
        serialize_with = "serialize_opt_compact_f64"
    )]
    pub full: Option<f64>,
}

/// Formats whole-number floats without a trailing `.0` to match the ingest contract JSON examples.
fn serialize_compact_f64<S: Serializer>(value: &f64, serializer: S) -> Result<S::Ok, S::Error> {
    if value.is_finite()
        && value.fract() == 0.0
        && *value >= i64::MIN as f64
        && *value < (1u64 << 63) as f64
    {
        serializer.serialize_i64(*value as i64)
    } else {
        serializer.serialize_f64(*value)
    }
}

fn serialize_opt_compact_f64<S: Serializer>(
    value: &Option<f64>,
    serializer: S,
) -> Result<S::Ok, S::Error> {
    match value {
        Some(v) => serialize_compact_f64(v, serializer),
        None => serializer.serialize_none(),
    }
}

#[derive(Debug, Clone, Copy, Default)]
pub struct CpuTimes {
    pub busy: u64,
    pub total: u64,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
struct PressureTotals {
    some: u64,
    full: Option<u64>,
}

struct PressureRead {
    at: Instant,
    totals: HashMap<&'static str, PressureTotals>,
}

#[derive(Default)]
struct AptCheckResult {
    key: String,
    ok: bool,
    /// Monotonic, so a wall-clock step back cannot delay the retry of a failed run.
    at: Option<Instant>,
    updates: Updates,
}

/// What the previous reads of systemd leave for the next one.
#[derive(Default)]
struct ServiceMemory {
    /// `NRestarts` per service of the previous read; None after a failed read, so a count never spans a gap.
    restarts: Option<HashMap<String, u64>>,
    /// Time and result per service whose last finished run failed: systemd forgets them once the next run starts.
    failures: HashMap<String, (DateTime<Utc>, String)>,
    /// Since when each service that systemd restarts after a failure has not run for STEADY_MINUTES: its first crash.
    crashing: HashMap<String, DateTime<Utc>>,
    /// The last logged error, so an unreadable systemd is logged once and not every minute.
    error: String,
}

#[derive(Debug, Clone)]
struct MountEntry {
    device: String,
    mount: String,
    fs_type: String,
    /// The mount's own `ro` flag (field 6), not the filesystem's.
    read_only: bool,
}

struct StatfsResult {
    total: u64,
    free: u64,
    err: Option<String>,
}

type UnameFn = Box<dyn Fn() -> Result<(String, String), String>>;
type StatfsFn = Arc<dyn Fn(&Path) -> Result<(u64, u64), String> + Send + Sync>;
type InterfaceAddrsFn = Box<dyn Fn() -> Result<Vec<IpAddr>, String>>;
type ClockFn = Box<dyn Fn() -> Instant>;

/// The machine the agent reads. Production reads `/`; tests point `root` at a fixture tree.
pub struct System {
    root: PathBuf,
    /// `--host-root`: the agent runs in a container and `root` is the host's `/`, mounted read-only (System::mounted_host).
    mounted: bool,
    /// The agent's own mount table; with `mounted`, the host's mounts are the entries below `root` in it.
    own_mountinfo: PathBuf,
    uname: UnameFn,
    statfs: StatfsFn,
    interface_addrs: InterfaceAddrsFn,
    statfs_budget: Duration,
    /// A `statfs` that outlived `statfs_budget` may never return (a hung mount); skip it until it does.
    stuck_mounts: Arc<Mutex<HashSet<PathBuf>>>,
    /// Monotonic clock read at each PSI sample so wall-clock steps do not skew pressure shares.
    clock: ClockFn,
    last_pressure: Option<PressureRead>,
    /// `apt-check` costs about a second of CPU, so its count is cached until dpkg or apt lists change.
    apt_check: AptCheckResult,
    /// With `mounted`: the counts of UPDATES_AVAILABLE_PATH, keyed by its modification time.
    updates_available: (String, Updates),
    services: ServiceMemory,
}

impl System {
    pub fn host() -> Self {
        Self {
            root: PathBuf::from("/"),
            mounted: false,
            own_mountinfo: PathBuf::from("/proc/self/mountinfo"),
            statfs_budget: Duration::from_secs(3),
            clock: Box::new(Instant::now),
            uname: Box::new(host_uname),
            statfs: Arc::new(host_statfs),
            interface_addrs: Box::new(host_interface_addrs),
            stuck_mounts: Arc::new(Mutex::new(HashSet::new())),
            last_pressure: None,
            apt_check: AptCheckResult::default(),
            updates_available: (String::new(), Updates::default()),
            services: ServiceMemory::default(),
        }
    }

    /// The host seen from a container through `root`, its `/` bind-mounted recursively and read-only with its submounts
    /// (/proc among them), as a slave of the host's mounts. Its mounts are the agent's own entries below `root`, renamed
    /// to their host path; a mount added later propagates in with its own device, so it is never reported under another
    /// disk's figures. The host name comes from `etc/hostname`, since uname names the container. apt-check is never run:
    /// it would run the container's interpreter, if any, against the host's package lists; the update counts come from
    /// update-notifier's file instead (updates_available).
    pub fn mounted_host(root: PathBuf) -> Self {
        Self {
            root,
            mounted: true,
            ..Self::host()
        }
    }

    /// With `mounted`, the host's mounts below `root` that are writable here and that this user can reach: the bind must
    /// be recursively read-only, and a runtime that cannot do that (Docker before 25, Linux before 5.12, rootless Podman)
    /// leaves the submounts writable. A mount below a directory this user cannot enter (the container runtime's own,
    /// such as a network namespace under /run/docker, mode 0700) is out of reach whatever its flags.
    pub fn writable_host_mounts(&self) -> Result<Vec<String>, String> {
        let data = fs::read(&self.own_mountinfo)
            .map_err(|e| format!("{}: {e}", self.own_mountinfo.display()))?;
        Ok(below_root(parse_mountinfo(&data), &self.root)
            .into_iter()
            .filter(|entry| {
                !entry.read_only && fs::symlink_metadata(self.join_root(&entry.mount)).is_ok()
            })
            .map(|entry| entry.mount)
            .collect())
    }

    fn join_root(&self, path: &str) -> PathBuf {
        self.root.join(path.trim_start_matches('/'))
    }

    fn read(&self, path: &str) -> io::Result<Vec<u8>> {
        fs::read(self.join_root(path))
    }

    fn read_checked(&self, path: &str) -> Result<Vec<u8>, String> {
        let full = self.join_root(path);
        fs::read(&full).map_err(|e| format!("{}: {e}", full.display()))
    }

    pub fn cpu(&self) -> Result<(CpuTimes, usize), String> {
        let data = self.read_checked("proc/stat")?;
        parse_stat(&data)
    }

    /// Reads one sample; `before` is the previous `/proc/stat` reading, and the current one is returned for the next call.
    pub fn collect(
        &mut self,
        before: CpuTimes,
        now: DateTime<Utc>,
        shutdown: Option<&ShutdownSignal>,
    ) -> Result<(Sample, CpuTimes), String> {
        let (after, cores) = self.cpu()?;
        let (mut hostname, kernel) = (self.uname)().map_err(|e| format!("uname: {e}"))?;
        if self.mounted
            && let Ok(data) = self.read("etc/hostname")
            && let Some(name) = String::from_utf8_lossy(&data)
                .lines()
                .next()
                .map(str::trim)
                .filter(|name| !name.is_empty())
        {
            hostname = name.to_owned();
        }
        let os_release = self.os_release()?;
        let distro = os_release
            .get("PRETTY_NAME")
            .map(String::as_str)
            .unwrap_or("");
        let distro_id = os_release.get("ID").map(String::as_str).unwrap_or("");

        let load = self.load()?;
        let memory = self.memory()?;
        let uptime_seconds = self.uptime()?;
        let filesystems = self.filesystems()?;
        let addrs = (self.interface_addrs)().map_err(|e| format!("interfaces: {e}"))?;
        let ips = reportable_ips(&addrs);
        let reboot_required = self.reboot_required(distro_id, &kernel);
        let updates = self.updates(distro_id, shutdown);
        let pressure = self.pressure();
        let services = self.services(now, shutdown);

        let sample = Sample {
            sample_id: new_sample_id()?,
            observed_at: rfc3339(now),
            agent: AgentInfo {
                version: cap_runes(&VERSION, 32),
                os: "linux".to_owned(),
                arch: agent_arch().to_owned(),
                distro: cap_runes(distro, 64),
                kernel: cap_runes(&kernel, 128),
            },
            host: HostInfo {
                hostname: cap_runes(&hostname, 253),
                uptime_seconds,
                reboot_required,
                ips,
            },
            cpu: CpuInfo {
                cores,
                used_percent: used_percent(before, after),
            },
            load,
            memory,
            filesystems,
            updates,
            pressure,
            services,
        };
        Ok((sample, after))
    }

    fn os_release(&self) -> Result<HashMap<String, String>, String> {
        let data = match self.read("etc/os-release") {
            Ok(data) => data,
            Err(err) if err.kind() == ErrorKind::NotFound => {
                self.read_checked("usr/lib/os-release")?
            }
            Err(err) => {
                return Err(format!(
                    "{}: {err}",
                    self.join_root("etc/os-release").display()
                ));
            }
        };
        let text = String::from_utf8_lossy(&data);
        let mut values = HashMap::new();
        for line in text.lines() {
            let trimmed = line.trim();
            let Some((key, raw_value)) = trimmed.split_once('=') else {
                continue;
            };
            if key.starts_with('#') {
                continue;
            }
            values.insert(key.to_owned(), unquote_os_release(raw_value));
        }
        Ok(values)
    }

    fn load(&self) -> Result<LoadInfo, String> {
        let data = self.read_checked("proc/loadavg")?;
        let text = String::from_utf8_lossy(&data);
        let fields: Vec<&str> = text.split_whitespace().collect();
        if fields.len() < 3 {
            return Err("proc/loadavg: short line".to_owned());
        }
        let mut values = [0.0_f64; 3];
        for (i, slot) in values.iter_mut().enumerate() {
            let v: f64 = fields[i]
                .parse()
                .map_err(|_| format!("proc/loadavg: invalid value {:?}", fields[i]))?;
            if !v.is_finite() || v < 0.0 {
                return Err(format!("proc/loadavg: invalid value {:?}", fields[i]));
            }
            *slot = v;
        }
        Ok(LoadInfo {
            one: values[0],
            five: values[1],
            fifteen: values[2],
        })
    }

    fn memory(&self) -> Result<MemoryInfo, String> {
        let data = self.read_checked("proc/meminfo")?;
        let text = String::from_utf8_lossy(&data);
        let mut total_kib: Option<u64> = None;
        let mut available_kib: Option<u64> = None;
        for line in text.lines() {
            let mut fields = line.split_whitespace();
            let Some(key) = fields.next() else {
                continue;
            };
            if key == "MemTotal:" || key == "MemAvailable:" {
                let Some(raw) = fields.next() else {
                    continue;
                };
                let value: u64 = raw.parse().map_err(|e| format!("proc/meminfo: {e}"))?;
                if key == "MemTotal:" {
                    total_kib = Some(value);
                } else {
                    available_kib = Some(value);
                }
            }
        }
        let (Some(total), Some(available)) = (total_kib, available_kib) else {
            return Err("proc/meminfo: MemTotal or MemAvailable missing".to_owned());
        };
        Ok(MemoryInfo {
            total_bytes: total.saturating_mul(1024),
            available_bytes: available.saturating_mul(1024),
        })
    }

    fn uptime(&self) -> Result<u64, String> {
        let data = self.read_checked("proc/uptime")?;
        let text = String::from_utf8_lossy(&data);
        let Some(first) = text.split_whitespace().next() else {
            return Err("proc/uptime: empty".to_owned());
        };
        let seconds: f64 = first
            .parse()
            .map_err(|_| format!("proc/uptime: invalid value {first:?}"))?;
        if !seconds.is_finite() || seconds < 0.0 {
            return Err(format!("proc/uptime: invalid value {first:?}"));
        }
        Ok(seconds as u64)
    }

    /// Reads PSI and returns the shares since the previous read.
    /// Kernels without PSI (`psi=0`, some containers) have missing/unreadable files: left out, never an error.
    pub fn pressure(&mut self) -> Option<Pressure> {
        let now = (self.clock)();
        let mut totals = HashMap::new();
        for name in ["cpu", "memory", "io"] {
            let Ok(data) = self.read(&format!("proc/pressure/{name}")) else {
                continue;
            };
            match parse_pressure(&data) {
                Ok(parsed) => {
                    totals.insert(name, parsed);
                }
                Err(err) => {
                    crate::log_err(&format!("proc/pressure/{name}: {err}"));
                }
            }
        }
        let current = PressureRead { at: now, totals };
        let previous = self.last_pressure.replace(current)?;
        let current = self.last_pressure.as_ref()?;
        let elapsed_us = current.at.checked_duration_since(previous.at)?.as_micros();
        if elapsed_us == 0 {
            return None;
        }
        let share = |name: &'static str| -> Option<PressureShare> {
            let before = previous.totals.get(name)?;
            let after = current.totals.get(name)?;
            if after.some < before.some {
                return None;
            }
            let some = percent_of(after.some - before.some, elapsed_us);
            let full = match (before.full, after.full) {
                (Some(b), Some(a)) => {
                    if a < b {
                        return None;
                    }
                    Some(percent_of(a - b, elapsed_us))
                }
                _ => None,
            };
            Some(PressureShare { some, full })
        };
        let out = Pressure {
            cpu: share("cpu"),
            memory: share("memory"),
            io: share("io"),
        };
        if out == Pressure::default() {
            None
        } else {
            Some(out)
        }
    }

    fn filesystems(&self) -> Result<Vec<Filesystem>, String> {
        let mounts = if self.mounted {
            let data = fs::read(&self.own_mountinfo)
                .map_err(|e| format!("{}: {e}", self.own_mountinfo.display()))?;
            real_mounts(below_root(parse_mountinfo(&data), &self.root))
        } else {
            real_mounts(parse_mountinfo(&self.read_checked("proc/self/mountinfo")?))
        };
        let paths: Vec<PathBuf> = mounts
            .iter()
            .map(|entry| self.join_root(&entry.mount))
            .collect();
        let sizes = self.statfs_all(&paths);
        let mut out = Vec::new();
        for (entry, size) in mounts.into_iter().zip(sizes) {
            if size.err.is_some() || size.total == 0 {
                continue;
            }
            out.push(Filesystem {
                mount: entry.mount,
                total_bytes: size.total,
                free_bytes: size.free,
            });
            if out.len() == MAX_LIST_ENTRIES {
                break;
            }
        }
        Ok(out)
    }

    /// Runs one `statfs` per path concurrently and waits at most `statfs_budget` for all of them.
    /// A path whose earlier call never returned gets no second call until that one finishes.
    fn statfs_all(&self, paths: &[PathBuf]) -> Vec<StatfsResult> {
        let mut results: Vec<StatfsResult> = (0..paths.len())
            .map(|_| StatfsResult {
                total: 0,
                free: 0,
                err: Some("statfs pending".to_owned()),
            })
            .collect();
        let (tx, rx) = mpsc::channel();
        let mut outstanding = 0usize;

        for (index, path) in paths.iter().enumerate() {
            {
                let mut stuck = self.stuck_mounts.lock().unwrap_or_else(|e| e.into_inner());
                if !stuck.insert(path.clone()) {
                    continue;
                }
            }
            outstanding += 1;
            let statfs_fn = Arc::clone(&self.statfs);
            let stuck_mounts = Arc::clone(&self.stuck_mounts);
            let path_owned = path.clone();
            let tx_clone = tx.clone();
            thread::spawn(move || {
                let res = match statfs_fn(&path_owned) {
                    Ok((total, free)) => StatfsResult {
                        total,
                        free,
                        err: None,
                    },
                    Err(err) => StatfsResult {
                        total: 0,
                        free: 0,
                        err: Some(err),
                    },
                };
                stuck_mounts
                    .lock()
                    .unwrap_or_else(|e| e.into_inner())
                    .remove(&path_owned);
                let _ = tx_clone.send((index, res));
            });
        }
        drop(tx);

        let deadline = Instant::now() + self.statfs_budget;
        while outstanding > 0 {
            let remaining = deadline.saturating_duration_since(Instant::now());
            if remaining.is_zero() {
                crate::log_err(&format!(
                    "{outstanding} statfs calls did not return within {:?}; skipping those mounts",
                    self.statfs_budget
                ));
                return results;
            }
            match rx.recv_timeout(remaining) {
                Ok((index, res)) => {
                    results[index] = res;
                    outstanding -= 1;
                }
                Err(_) => {
                    crate::log_err(&format!(
                        "{outstanding} statfs calls did not return within {:?}; skipping those mounts",
                        self.statfs_budget
                    ));
                    return results;
                }
            }
        }
        results
    }

    /// Uses Ubuntu's (and unattended-upgrades') flag file, then on Debian checks whether a newer kernel is installed.
    fn reboot_required(&self, distro_id: &str, running_kernel: &str) -> Option<bool> {
        if fs::metadata(self.join_root("run/reboot-required")).is_ok() {
            return Some(true);
        }
        match distro_id {
            "ubuntu" => Some(false),
            "debian" => {
                let entries = fs::read_dir(self.join_root("boot")).ok()?;
                let mut newest: Option<String> = None;
                for entry in entries.flatten() {
                    let name = entry.file_name();
                    let Some(name_str) = name.to_str() else {
                        continue;
                    };
                    let Some(candidate) = name_str.strip_prefix("vmlinuz-") else {
                        continue;
                    };
                    if newest
                        .as_deref()
                        .is_none_or(|cur| compare_versions(candidate, cur) == Ordering::Greater)
                    {
                        newest = Some(candidate.to_owned());
                    }
                }
                let newest = newest?;
                Some(compare_versions(&newest, running_kernel) == Ordering::Greater)
            }
            _ => None,
        }
    }

    /// Runs Ubuntu's `apt-check`, the only update count available without root or network.
    fn updates(&mut self, distro_id: &str, shutdown: Option<&ShutdownSignal>) -> Updates {
        if self.mounted {
            return self.updates_available();
        }
        if distro_id != "ubuntu" {
            return Updates::default();
        }
        let key = format!(
            "{}|{}",
            self.mod_time("var/lib/dpkg/status"),
            self.mod_time("var/lib/apt/lists")
        );
        let cache_valid = key == self.apt_check.key
            && (self.apt_check.ok
                || self.apt_check.at.is_some_and(|at| {
                    (self.clock)().saturating_duration_since(at) < APT_CHECK_RETRY
                }));
        if cache_valid {
            return self.apt_check.updates.clone();
        }
        let (value, ok) = run_apt_check(&self.join_root(APT_CHECK_PATH), shutdown);
        self.apt_check = AptCheckResult {
            key,
            ok,
            at: Some((self.clock)()),
            updates: value.clone(),
        };
        value
    }

    /// The counts in UPDATES_AVAILABLE_PATH, read again only after the file changed (as apt-check's are); both null
    /// while the file is missing (not Ubuntu, or update-notifier not installed) or says something else.
    fn updates_available(&mut self) -> Updates {
        let key = self.mod_time(UPDATES_AVAILABLE_PATH);
        if key != self.updates_available.0 {
            let updates = self
                .read(UPDATES_AVAILABLE_PATH)
                .ok()
                .and_then(|data| parse_updates_available(&String::from_utf8_lossy(&data)))
                .unwrap_or_default();
            self.updates_available = (key, updates);
        }
        self.updates_available.1.clone()
    }

    /// The services with a problem, from `systemctl show`. None when systemd cannot be read: not installed or running, too
    /// slow, or, with `mounted`, out of the container's reach.
    fn services(
        &mut self,
        now: DateTime<Utc>,
        shutdown: Option<&ShutdownSignal>,
    ) -> Option<Vec<ServiceProblem>> {
        if self.mounted {
            return None;
        }
        match run_systemctl(&self.join_root(SYSTEMCTL_PATH), shutdown)
            .and_then(|stdout| parse_services(&stdout))
        {
            Ok(units) => {
                self.services.error.clear();
                Some(service_problems(units, now, &mut self.services))
            }
            Err(err) => {
                if self.services.error != err && !shutdown.is_some_and(ShutdownSignal::is_triggered)
                {
                    crate::log_err(&format!("systemctl failed, services unknown: {err}"));
                    self.services.error = err;
                }
                self.services.restarts = None;
                None
            }
        }
    }

    fn mod_time(&self, path: &str) -> String {
        let Ok(meta) = fs::metadata(self.join_root(path)) else {
            return String::new();
        };
        let Ok(mtime) = meta.modified() else {
            return String::new();
        };
        format_system_time(mtime)
    }
}

fn format_system_time(t: SystemTime) -> String {
    match t.duration_since(UNIX_EPOCH) {
        Ok(d) => format!("{}.{:09}", d.as_secs(), d.subsec_nanos()),
        Err(err) => {
            let d = err.duration();
            format!("-{}.{:09}", d.as_secs(), d.subsec_nanos())
        }
    }
}

fn agent_arch() -> &'static str {
    match std::env::consts::ARCH {
        "x86_64" => "amd64",
        "aarch64" => "arm64",
        other => other,
    }
}

fn host_uname() -> Result<(String, String), String> {
    // SAFETY: `utsname` is a plain C struct; zeroed initialization followed by `libc::uname` is safe.
    let mut u: libc::utsname = unsafe { std::mem::zeroed() };
    // SAFETY: `u` is valid writable memory of size `utsname`.
    if unsafe { libc::uname(&mut u) } != 0 {
        return Err(io::Error::last_os_error().to_string());
    }
    // SAFETY: `libc::uname` NUL-terminates `nodename` and `release` on success.
    let hostname = unsafe { CStr::from_ptr(u.nodename.as_ptr()) }
        .to_string_lossy()
        .into_owned();
    // SAFETY: `libc::uname` NUL-terminates `release` on success.
    let kernel = unsafe { CStr::from_ptr(u.release.as_ptr()) }
        .to_string_lossy()
        .into_owned();
    Ok((hostname, kernel))
}

#[allow(clippy::unnecessary_cast)]
fn host_statfs(path: &Path) -> Result<(u64, u64), String> {
    use std::os::unix::ffi::OsStrExt;
    let c_path = CString::new(path.as_os_str().as_bytes())
        .map_err(|e| format!("invalid path {:?}: {e}", path))?;
    // SAFETY: `statfs` is a plain C struct.
    let mut st: libc::statfs = unsafe { std::mem::zeroed() };
    // SAFETY: `c_path` is NUL-terminated and `st` is valid writable memory.
    if unsafe { libc::statfs(c_path.as_ptr(), &mut st) } != 0 {
        return Err(io::Error::last_os_error().to_string());
    }
    let size = if st.f_frsize > 0 {
        st.f_frsize as u64
    } else if st.f_bsize > 0 {
        st.f_bsize as u64
    } else {
        0
    };
    let total = (st.f_blocks as u64).saturating_mul(size);
    let free = (st.f_bavail as u64).saturating_mul(size);
    Ok((total, free))
}

fn host_interface_addrs() -> Result<Vec<IpAddr>, String> {
    let mut ifap: *mut libc::ifaddrs = std::ptr::null_mut();
    // SAFETY: `ifap` is a valid out-pointer for `getifaddrs`.
    if unsafe { libc::getifaddrs(&mut ifap) } != 0 {
        return Err(io::Error::last_os_error().to_string());
    }
    struct Guard(*mut libc::ifaddrs);
    impl Drop for Guard {
        fn drop(&mut self) {
            if !self.0.is_null() {
                // SAFETY: pointer returned by `getifaddrs`.
                unsafe { libc::freeifaddrs(self.0) };
            }
        }
    }
    let _guard = Guard(ifap);

    let mut ips = Vec::new();
    let mut cur = ifap;
    while !cur.is_null() {
        // SAFETY: `cur` points to a valid `ifaddrs` node from `getifaddrs`.
        let ifa = unsafe { &*cur };
        if !ifa.ifa_addr.is_null() {
            // SAFETY: `ifa_addr` is non-null and points to a valid `sockaddr`.
            let family = unsafe { (*ifa.ifa_addr).sa_family } as i32;
            if family == libc::AF_INET {
                // SAFETY: `sa_family == AF_INET` guarantees `sockaddr_in` layout; `read_unaligned` avoids alignment assumptions.
                let sin =
                    unsafe { std::ptr::read_unaligned(ifa.ifa_addr as *const libc::sockaddr_in) };
                let octets = u32::from_be(sin.sin_addr.s_addr).to_be_bytes();
                ips.push(IpAddr::V4(Ipv4Addr::from(octets)));
            } else if family == libc::AF_INET6 {
                // SAFETY: `sa_family == AF_INET6` guarantees `sockaddr_in6` layout; `read_unaligned` avoids alignment assumptions.
                let sin6 =
                    unsafe { std::ptr::read_unaligned(ifa.ifa_addr as *const libc::sockaddr_in6) };
                ips.push(IpAddr::V6(Ipv6Addr::from(sin6.sin6_addr.s6_addr)));
            }
        }
        cur = ifa.ifa_next;
    }
    Ok(ips)
}

fn parse_stat(data: &[u8]) -> Result<(CpuTimes, usize), String> {
    let text = String::from_utf8_lossy(data);
    let mut times = CpuTimes::default();
    let mut found = false;
    let mut cores = 0usize;

    for line in text.lines() {
        let fields: Vec<&str> = line.split_whitespace().collect();
        if fields.is_empty() || !fields[0].starts_with("cpu") {
            continue;
        }
        if fields[0] != "cpu" {
            cores += 1;
            continue;
        }
        // user nice system idle iowait irq softirq steal; guest time is already part of user.
        if fields.len() < 9 {
            return Err("proc/stat: short cpu line".to_owned());
        }
        for (i, field) in fields[1..9].iter().enumerate() {
            let value: u64 = field.parse().map_err(|e| format!("proc/stat: {e}"))?;
            times.total = times.total.saturating_add(value);
            if i != 3 && i != 4 {
                times.busy = times.busy.saturating_add(value);
            }
        }
        found = true;
    }
    if !found || cores == 0 {
        return Err("proc/stat: no cpu lines".to_owned());
    }
    Ok((times, cores))
}

fn used_percent(before: CpuTimes, after: CpuTimes) -> f64 {
    if after.total <= before.total || after.busy < before.busy {
        return 0.0;
    }
    let percent = (after.busy - before.busy) as f64 / (after.total - before.total) as f64 * 100.0;
    (percent.min(100.0) * 10.0).round() / 10.0
}

fn new_sample_id() -> Result<String, String> {
    let mut b = [0u8; 16];
    getrandom::fill(&mut b).map_err(|e| format!("random sample_id: {e}"))?;
    b[6] = (b[6] & 0x0f) | 0x40; // version 4
    b[8] = (b[8] & 0x3f) | 0x80; // RFC 4122 variant
    Ok(format!(
        "{:02x}{:02x}{:02x}{:02x}-{:02x}{:02x}-{:02x}{:02x}-{:02x}{:02x}-{:02x}{:02x}{:02x}{:02x}{:02x}{:02x}",
        b[0],
        b[1],
        b[2],
        b[3],
        b[4],
        b[5],
        b[6],
        b[7],
        b[8],
        b[9],
        b[10],
        b[11],
        b[12],
        b[13],
        b[14],
        b[15]
    ))
}

pub(crate) fn cap_runes(value: &str, limit: usize) -> String {
    if value.chars().count() <= limit {
        return value.to_owned();
    }
    value.chars().take(limit).collect()
}

fn unquote_os_release(raw: &str) -> String {
    if raw.len() >= 2 && raw.starts_with('"') && raw.ends_with('"') {
        let inner = &raw[1..raw.len() - 1];
        let mut out = String::with_capacity(inner.len());
        let mut chars = inner.chars();
        let mut ok = true;
        while let Some(c) = chars.next() {
            if c == '\\' {
                match chars.next() {
                    Some('"') => out.push('"'),
                    Some('\\') => out.push('\\'),
                    Some('n') => out.push('\n'),
                    Some('r') => out.push('\r'),
                    Some('t') => out.push('\t'),
                    Some(other) => out.push(other),
                    None => {
                        ok = false;
                        break;
                    }
                }
            } else {
                out.push(c);
            }
        }
        if ok {
            return out;
        }
    }
    raw.trim_matches(['\'', '"']).to_owned()
}

/// Rounds to 0.01 %; files are read a moment apart from the clock, so a fully stalled interval is capped at 100.
fn percent_of(waited: u64, elapsed_us: u128) -> f64 {
    let pct = (waited as f64 / elapsed_us as f64 * 100.0).min(100.0);
    (pct * 100.0).round() / 100.0
}

/// Reads the `total=` field of the `some` and `full` lines. A repeated line or `total=` field is malformed.
fn parse_pressure(data: &[u8]) -> Result<PressureTotals, String> {
    let text = String::from_utf8_lossy(data);
    let mut totals: HashMap<&str, u64> = HashMap::new();
    for line in text.lines() {
        let fields: Vec<&str> = line.split_whitespace().collect();
        if fields.is_empty() || (fields[0] != "some" && fields[0] != "full") {
            continue;
        }
        let kind = fields[0];
        if totals.contains_key(kind) {
            return Err(format!("repeated {kind} line"));
        }
        let mut found = false;
        for field in &fields[1..] {
            let Some(raw) = field.strip_prefix("total=") else {
                continue;
            };
            if found {
                return Err(format!("{kind} line with two totals"));
            }
            let value: u64 = raw.parse().map_err(|e| format!("{e}"))?;
            totals.insert(kind, value);
            found = true;
        }
        if !found {
            return Err(format!("{kind} line without total"));
        }
    }
    let Some(&some) = totals.get("some") else {
        return Err("no some line".to_owned());
    };
    Ok(PressureTotals {
        some,
        full: totals.get("full").copied(),
    })
}

fn skipped_filesystem(fs_type: &str) -> bool {
    PSEUDO_FILESYSTEMS.contains(&fs_type)
        || REMOTE_FILESYSTEMS.contains(&fs_type)
        || fs_type.starts_with("fuse.")
}

/// Returns the visible mount per mount point: a later mount on the same point hides the earlier one.
fn parse_mountinfo(data: &[u8]) -> Vec<MountEntry> {
    let text = String::from_utf8_lossy(data);
    let mut entries: Vec<MountEntry> = Vec::new();
    let mut index: HashMap<String, usize> = HashMap::new();
    for line in text.lines() {
        let fields: Vec<&str> = line.split_whitespace().collect();
        let Some(separator) = fields.iter().position(|f| *f == "-") else {
            continue;
        };
        if separator < 6 || fields.len() < separator + 2 {
            continue;
        }
        let entry = MountEntry {
            device: fields[2].to_owned(),
            mount: unescape_mount(fields[4]),
            fs_type: fields[separator + 1].to_owned(),
            read_only: fields[5].split(',').any(|option| option == "ro"),
        };
        if let Some(&i) = index.get(&entry.mount) {
            entries[i] = entry;
        } else {
            index.insert(entry.mount.clone(), entries.len());
            entries.push(entry);
        }
    }
    entries
}

/// Decodes octal escapes (`\040` for a space) written by the kernel into mountinfo paths.
fn unescape_mount(path: &str) -> String {
    let bytes = path.as_bytes();
    let mut out = Vec::with_capacity(bytes.len());
    let mut i = 0;
    while i < bytes.len() {
        if bytes[i] == b'\\' && i + 3 < bytes.len() {
            let octal = &bytes[i + 1..i + 4];
            if octal.iter().all(|b| (b'0'..=b'7').contains(b)) {
                let value = ((octal[0] - b'0') as u16) * 64
                    + ((octal[1] - b'0') as u16) * 8
                    + ((octal[2] - b'0') as u16);
                if value <= u8::MAX as u16 {
                    out.push(value as u8);
                    i += 4;
                    continue;
                }
            }
        }
        out.push(bytes[i]);
        i += 1;
    }
    String::from_utf8_lossy(&out).into_owned()
}

/// The entries mounted at or below `root`, renamed to their path there (`<root>/srv` is `/srv`).
fn below_root(entries: Vec<MountEntry>, root: &Path) -> Vec<MountEntry> {
    let root = root.to_string_lossy().trim_end_matches('/').to_owned();
    entries
        .into_iter()
        .filter_map(|mut entry| {
            let rest = entry.mount.strip_prefix(&root)?;
            if rest.is_empty() {
                entry.mount = "/".to_owned();
            } else if rest.starts_with('/') {
                entry.mount = rest.to_owned();
            } else {
                return None;
            }
            Some(entry)
        })
        .collect()
}

/// Drops pseudo/remote filesystems and keeps one mount per device (shortest path wins), sorted by path.
fn real_mounts(entries: Vec<MountEntry>) -> Vec<MountEntry> {
    let mut by_device: HashMap<String, MountEntry> = HashMap::new();
    for entry in entries {
        if skipped_filesystem(&entry.fs_type)
            || !entry.mount.starts_with('/')
            || entry.mount.len() > 256
            || skipped_tree(&entry.mount)
        {
            continue;
        }
        if let Some(kept) = by_device.get(&entry.device)
            && kept.mount.len() <= entry.mount.len()
        {
            continue;
        }
        by_device.insert(entry.device.clone(), entry);
    }
    let mut mounts: Vec<MountEntry> = by_device.into_values().collect();
    mounts.sort_by(|a, b| a.mount.cmp(&b.mount));
    mounts
}

// The boot partitions (/boot, /boot/efi) are small, nearly static and refilled only by kernel updates.
fn skipped_tree(mount: &str) -> bool {
    for tree in ["/proc", "/sys", "/dev", "/run", "/boot"] {
        if mount == tree || mount.starts_with(&format!("{tree}/")) {
            return true;
        }
    }
    false
}

/// Keeps public unicast addresses: the instance matches them against the sites' DNS records.
fn reportable_ips(addrs: &[IpAddr]) -> Vec<String> {
    let mut ips = Vec::new();
    for &raw in addrs {
        let addr = match raw {
            IpAddr::V6(v6) => v6
                .to_ipv4_mapped()
                .map(IpAddr::V4)
                .unwrap_or(IpAddr::V6(v6)),
            v4 => v4,
        };
        if !is_reportable_ip(addr) {
            continue;
        }
        let text = addr.to_string();
        if ips.contains(&text) {
            continue;
        }
        ips.push(text);
        if ips.len() == MAX_LIST_ENTRIES {
            break;
        }
    }
    ips
}

fn is_reportable_ip(addr: IpAddr) -> bool {
    match addr {
        IpAddr::V4(v4) => {
            let octets = v4.octets();
            // Shared address space 100.64.0.0/10 (RFC 6598): carrier NAT and tailnets.
            let is_shared = octets[0] == 100 && (octets[1] & 0xc0) == 64;
            !v4.is_unspecified()
                && !v4.is_loopback()
                && !v4.is_multicast()
                && !v4.is_link_local()
                && !v4.is_broadcast()
                && !v4.is_private()
                && !is_shared
        }
        IpAddr::V6(v6) => {
            let first = v6.segments()[0];
            let is_link_local = (first & 0xffc0) == 0xfe80;
            let is_ula = (first & 0xfe00) == 0xfc00;
            !v6.is_unspecified()
                && !v6.is_loopback()
                && !v6.is_multicast()
                && !is_link_local
                && !is_ula
        }
    }
}

/// Orders kernel release strings by their digit runs numerically and everything else bytewise.
fn compare_versions(mut a: &str, mut b: &str) -> Ordering {
    while !a.is_empty() && !b.is_empty() {
        let a_digits = a.as_bytes()[0].is_ascii_digit();
        let b_digits = b.as_bytes()[0].is_ascii_digit();
        if a_digits != b_digits {
            return if a_digits {
                Ordering::Greater
            } else {
                Ordering::Less
            };
        }
        let a_run = leading_run(a, a_digits);
        let b_run = leading_run(b, b_digits);
        let order = if a_digits {
            let a_num = a_run.trim_start_matches('0');
            let b_num = b_run.trim_start_matches('0');
            a_num.len().cmp(&b_num.len()).then_with(|| a_num.cmp(b_num))
        } else {
            a_run.cmp(b_run)
        };
        if order != Ordering::Equal {
            return order;
        }
        a = &a[a_run.len()..];
        b = &b[b_run.len()..];
    }
    a.len().cmp(&b.len())
}

fn leading_run(value: &str, digits: bool) -> &str {
    let end = value
        .bytes()
        .position(|b| b.is_ascii_digit() != digits)
        .unwrap_or(value.len());
    &value[..end]
}

/// Runs a command to its end within `timeout`; it is killed on timeout and on shutdown.
fn run_bounded(
    command: &mut Command,
    timeout: Duration,
    shutdown: Option<&ShutdownSignal>,
) -> Result<Output, String> {
    let mut child = command
        .stdin(Stdio::null())
        .stdout(Stdio::piped())
        .stderr(Stdio::piped())
        .spawn()
        .map_err(|e| e.to_string())?;
    let stdout = read_in_background(child.stdout.take());
    let stderr = read_in_background(child.stderr.take());

    let deadline = Instant::now() + timeout;
    let status = loop {
        match child.try_wait() {
            Ok(Some(status)) => break Ok(status),
            Ok(None) => {
                let cancelled = shutdown.is_some_and(ShutdownSignal::is_triggered);
                if cancelled || Instant::now() >= deadline {
                    let _ = child.kill();
                    let _ = child.wait();
                    break Err(if cancelled { "cancelled" } else { "timed out" }.to_owned());
                }
                thread::sleep(Duration::from_millis(25));
            }
            Err(err) => break Err(err.to_string()),
        }
    };
    let stdout = stdout.join().unwrap_or_default();
    let stderr = stderr.join().unwrap_or_default();
    let failure = match status {
        Ok(status) if status.success() => {
            return Ok(Output {
                status,
                stdout,
                stderr,
            });
        }
        Ok(status) => status.to_string(),
        Err(err) => err,
    };
    let text = String::from_utf8_lossy(&stderr);
    Err(format!("{failure}: {}", cap_runes(text.trim(), 200)))
}

fn read_in_background<R: Read + Send + 'static>(pipe: Option<R>) -> thread::JoinHandle<Vec<u8>> {
    thread::spawn(move || {
        let mut buf = Vec::new();
        if let Some(mut pipe) = pipe {
            let _ = pipe.read_to_end(&mut buf);
        }
        buf
    })
}

fn run_apt_check(path: &Path, shutdown: Option<&ShutdownSignal>) -> (Updates, bool) {
    match run_bounded(&mut Command::new(path), APT_CHECK_TIMEOUT, shutdown)
        .and_then(|out| parse_apt_check(&out.stderr))
    {
        Ok(value) => (value, true),
        Err(err) => {
            if !shutdown.is_some_and(ShutdownSignal::is_triggered) {
                crate::log_err(&format!("apt-check failed, updates unknown: {err}"));
            }
            (Updates::default(), false)
        }
    }
}

/// Asks systemd for the loaded services. `systemctl` formats the timestamps itself: UTC and the C locale fix their form in
/// every version.
fn run_systemctl(path: &Path, shutdown: Option<&ShutdownSignal>) -> Result<Vec<u8>, String> {
    let mut command = Command::new(path);
    command
        .args([
            "show",
            "--no-pager",
            "--property=Id,ActiveState,SubState,Result,NRestarts,TriggeredBy,StateChangeTimestamp",
            "*.service",
        ])
        .env("LC_ALL", "C")
        .env("TZ", "UTC");
    run_bounded(&mut command, SYSTEMCTL_TIMEOUT, shutdown).map(|out| out.stdout)
}

/// One loaded service as `systemctl show` prints it.
#[derive(Debug, Default)]
struct ServiceUnit {
    id: String,
    active_state: String,
    sub_state: String,
    result: String,
    restarts: u64,
    timer: bool,
    /// When it entered this state; None for a service that never ran.
    changed_at: Option<DateTime<Utc>>,
}

impl ServiceUnit {
    /// "failed" on the way to an automatic restart has a sub-state of its own and does not end the attempts.
    fn failed(&self) -> bool {
        self.active_state == "failed" && self.sub_state == "failed"
    }

    /// Down until systemd starts it again after `RestartSec`; `Result` still tells how its last run ended.
    fn waits_for_restart(&self) -> bool {
        self.active_state == "activating" && self.sub_state.starts_with("auto-restart")
    }

    /// Whether it may still be the same trouble as before: not stopped, and not running for STEADY_MINUTES.
    fn unsteady(&self, now: DateTime<Utc>) -> bool {
        match self.active_state.as_str() {
            "inactive" => false,
            "active" | "reloading" => self
                .changed_at
                .is_some_and(|at| (now - at).num_minutes() < STEADY_MINUTES),
            _ => true,
        }
    }
}

/// Reads the blocks of `Key=value` lines, one per unit and separated by an empty line.
fn parse_services(stdout: &[u8]) -> Result<Vec<ServiceUnit>, String> {
    let text = String::from_utf8_lossy(stdout);
    let mut units = Vec::new();
    for block in text.split("\n\n") {
        let mut unit = ServiceUnit::default();
        for line in block.lines() {
            let Some((key, value)) = line.split_once('=') else {
                continue;
            };
            match key {
                "Id" => unit.id = value.to_owned(),
                "ActiveState" => unit.active_state = value.to_owned(),
                "SubState" => unit.sub_state = value.to_owned(),
                "Result" => unit.result = value.to_owned(),
                "NRestarts" => {
                    unit.restarts = value
                        .parse()
                        .map_err(|_| format!("unexpected NRestarts {:?}", cap_runes(value, 80)))?;
                }
                "TriggeredBy" => {
                    unit.timer = value.split_whitespace().any(|by| by.ends_with(".timer"));
                }
                "StateChangeTimestamp" => unit.changed_at = utc_timestamp(value),
                _ => {}
            }
        }
        if unit.id.is_empty() {
            continue;
        }
        if unit.failed() && unit.changed_at.is_none() {
            return Err(format!("{} failed at an unknown time", unit.id));
        }
        units.push(unit);
    }
    if units.is_empty() {
        // A running systemd always has services loaded.
        return Err("no services in its output".to_owned());
    }
    Ok(units)
}

/// The failed services and those restarted since the previous read, failed ones first, then by name.
fn service_problems(
    units: Vec<ServiceUnit>,
    now: DateTime<Utc>,
    memory: &mut ServiceMemory,
) -> Vec<ServiceProblem> {
    let previous = memory.restarts.take();
    let mut counts = HashMap::new();
    let mut failures = HashMap::new();
    let mut crashing = HashMap::new();
    let mut problems = Vec::new();
    for unit in units {
        // A manual start sets the counter back to 0.
        let before = previous
            .as_ref()
            .map(|previous| previous.get(&unit.id).copied().unwrap_or(0));
        let started_by_hand = before.is_some_and(|before| unit.restarts < before);
        let restarts = match before {
            None => 0,
            Some(_) if started_by_hand => unit.restarts,
            Some(before) => unit.restarts - before,
        };
        counts.insert(unit.id.clone(), unit.restarts);
        let result = cap_runes(&unit.result, 32);
        // A timer's job is left out: its attempts are one run, which has failed only when systemd gives up.
        let crashed = unit.waits_for_restart() && !unit.timer && result != "success";
        // The first crash counts, not the last: a service that crashes after each start never waits long enough by itself.
        let mut crashing_since = memory.crashing.remove(&unit.id).filter(|_| {
            !started_by_hand && unit.unsteady(now) && (crashed || !unit.waits_for_restart())
        });
        if crashed {
            crashing_since = crashing_since.or(unit.changed_at);
        }
        if let Some(since) = crashing_since {
            crashing.insert(unit.id.clone(), since);
        }
        // A run that has not ended says nothing yet, so the service keeps the outcome of the one before. What a timer
        // starts is a job: for it running is not success either, and `exited` is a finished job that stays active.
        let failure = match unit.active_state.as_str() {
            "failed" if unit.failed() => crashing_since
                .or(unit.changed_at)
                .map(|at| (at, result.clone())),
            // Restarted since the previous read: a short loop, which the number of restarts describes.
            "activating" if unit.waits_for_restart() && !unit.timer => crashing_since
                .filter(|_| restarts == 0)
                .map(|at| (at, result.clone())),
            "activating" | "deactivating" | "failed" => memory.failures.remove(&unit.id),
            "active" | "reloading" if unit.timer && unit.sub_state != "exited" => {
                memory.failures.remove(&unit.id)
            }
            _ => None,
        };
        if failure.is_none() && restarts == 0 {
            continue;
        }
        let (state, failed_at, result) = match failure {
            Some((at, result)) => {
                failures.insert(unit.id.clone(), (at, result.clone()));
                (ServiceState::Failed, Some(rfc3339(at)), result)
            }
            None => (ServiceState::Restarting, None, result),
        };
        problems.push(ServiceProblem {
            unit: unit.id,
            state,
            result,
            failed_at,
            restarts,
            timer: unit.timer,
        });
    }
    memory.restarts = Some(counts);
    memory.failures = failures;
    memory.crashing = crashing;
    problems.sort_by(|a, b| (a.state, &a.unit).cmp(&(b.state, &b.unit)));
    problems.truncate(MAX_LIST_ENTRIES);
    problems
}

/// `Wed 2026-12-23 00:46:01 UTC`.
fn utc_timestamp(value: &str) -> Option<DateTime<Utc>> {
    let (_, moment) = value.split_once(' ')?;
    NaiveDateTime::parse_from_str(moment, "%Y-%m-%d %H:%M:%S UTC")
        .ok()
        .map(|at| at.and_utc())
}

fn rfc3339(at: DateTime<Utc>) -> String {
    at.format("%Y-%m-%dT%H:%M:%SZ").to_string()
}

/// Reads `apt-check`'s `pending;security` from the last non-empty line of its stderr.
/// The counts of update-notifier's login message, in its English (C locale) wording, current and older:
/// "5 updates can be applied immediately." / "3 of these updates are standard security updates." and
/// "12 packages can be updated." / "7 updates are security updates." (singular forms too). The security line is left out
/// when there are none. None without a pending count.
fn parse_updates_available(text: &str) -> Option<Updates> {
    const PENDING: &[&str] = &[
        "updates can be applied immediately.",
        "update can be applied immediately.",
        "packages can be updated.",
        "package can be updated.",
    ];
    const SECURITY: &[&str] = &[
        "of these updates are standard security updates.",
        "of these updates is a standard security update.",
        "of these updates are security updates.",
        "of these updates is a security update.",
        "updates are security updates.",
        "update is a security update.",
    ];
    let mut pending = None;
    let mut security = None;
    for line in text.lines() {
        let Some((count, rest)) = line.trim().split_once(' ') else {
            continue;
        };
        let Ok(count) = count.parse::<u64>() else {
            continue;
        };
        let rest = rest.split_whitespace().collect::<Vec<_>>().join(" ");
        if PENDING.contains(&rest.as_str()) {
            pending = Some(count);
        } else if SECURITY.contains(&rest.as_str()) {
            security = Some(count);
        }
    }
    let pending = pending?;
    Some(Updates {
        pending: Some(pending),
        security: Some(security.unwrap_or(0)),
    })
}

fn parse_apt_check(stderr: &[u8]) -> Result<Updates, String> {
    let text = String::from_utf8_lossy(stderr);
    let mut last = "";
    for line in text.lines() {
        let trimmed = line.trim();
        if !trimmed.is_empty() {
            last = trimmed;
        }
    }
    let Some((pending_text, security_text)) = last.split_once(';') else {
        return Err(format!("unexpected output {:?}", cap_runes(last, 80)));
    };
    let Ok(pending) = pending_text.parse::<u64>() else {
        return Err(format!("unexpected output {:?}", cap_runes(last, 80)));
    };
    let Ok(security) = security_text.parse::<u64>() else {
        return Err(format!("unexpected output {:?}", cap_runes(last, 80)));
    };
    Ok(Updates {
        pending: Some(pending),
        security: Some(security),
    })
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::os::unix::fs::PermissionsExt;
    use std::sync::atomic::{AtomicI32, AtomicU64, Ordering as AtomicOrdering};

    static TEMP_SEQ: AtomicU64 = AtomicU64::new(0);

    struct TempDir(PathBuf);

    impl TempDir {
        fn new(prefix: &str) -> Self {
            let id = TEMP_SEQ.fetch_add(1, AtomicOrdering::Relaxed);
            let dir = std::env::temp_dir().join(format!(
                "heptapod-agent-test-{prefix}-{}-{id}",
                std::process::id()
            ));
            let _ = fs::remove_dir_all(&dir);
            fs::create_dir_all(&dir).expect("create temp dir");
            Self(dir)
        }

        fn path(&self) -> &Path {
            &self.0
        }
    }

    impl Drop for TempDir {
        fn drop(&mut self) {
            let _ = fs::remove_dir_all(&self.0);
        }
    }

    fn copy_dir_recursive(src: &Path, dst: &Path) {
        fs::create_dir_all(dst).expect("mkdir dst");
        for entry in fs::read_dir(src).expect("read_dir src") {
            let entry = entry.expect("dir entry");
            let from = entry.path();
            let to = dst.join(entry.file_name());
            if entry.file_type().expect("file_type").is_dir() {
                copy_dir_recursive(&from, &to);
            } else {
                fs::copy(&from, &to).expect("copy file");
                let perms = entry.metadata().expect("meta").permissions();
                fs::set_permissions(&to, perms).expect("set perms");
            }
        }
    }

    fn observed_at() -> DateTime<Utc> {
        DateTime::parse_from_rfc3339("2026-11-27T07:00:00Z")
            .unwrap()
            .with_timezone(&Utc)
    }

    fn fixture_system(
        fixture: &str,
        kernel: &str,
        disks: HashMap<String, (u64, u64)>,
    ) -> (TempDir, System) {
        let temp = TempDir::new(fixture);
        let src = Path::new(env!("CARGO_MANIFEST_DIR"))
            .join("testdata")
            .join(fixture);
        copy_dir_recursive(&src, temp.path());
        let root_for_statfs = temp.path().to_path_buf();
        let kernel_owned = kernel.to_owned();
        let base_instant = Instant::now();

        let sys = System {
            root: temp.path().to_path_buf(),
            mounted: false,
            own_mountinfo: temp.path().join("proc/self/mountinfo"),
            statfs_budget: Duration::from_secs(3),
            clock: Box::new(move || base_instant),
            uname: Box::new(move || Ok(("web-1".to_owned(), kernel_owned.clone()))),
            statfs: Arc::new(move |path| {
                let rel = path
                    .strip_prefix(&root_for_statfs)
                    .unwrap_or(path)
                    .to_string_lossy();
                let key = format!("/{}", rel.trim_start_matches('/'));
                disks
                    .get(&key)
                    .copied()
                    .ok_or_else(|| "not found".to_owned())
            }),
            interface_addrs: Box::new(|| {
                let raw = [
                    "127.0.0.1",
                    "10.0.0.5",
                    "172.17.0.1",
                    "203.0.113.10",
                    "fe80::1",
                    "2001:db8::1",
                    "100.101.1.2",
                    "fd00::1",
                    "::ffff:203.0.113.10",
                ];
                Ok(raw.iter().map(|s| s.parse::<IpAddr>().unwrap()).collect())
            }),
            stuck_mounts: Arc::new(Mutex::new(HashSet::new())),
            last_pressure: None,
            apt_check: AptCheckResult::default(),
            updates_available: (String::new(), Updates::default()),
            services: ServiceMemory::default(),
        };
        (temp, sys)
    }

    fn stat_before() -> CpuTimes {
        let data =
            fs::read(Path::new(env!("CARGO_MANIFEST_DIR")).join("testdata/proc-stat-before"))
                .expect("read proc-stat-before");
        parse_stat(&data).expect("parse proc-stat-before").0
    }

    fn assert_json<T: Serialize>(got: &T, want: &str) {
        let got_json = serde_json::to_string(got).expect("serialize got");
        let got_val: serde_json::Value = serde_json::from_str(&got_json).expect("parse got");
        let want_val: serde_json::Value = serde_json::from_str(want).expect("parse want");
        assert_eq!(got_val, want_val, "got  {got_json}\nwant {want}");
    }

    fn is_uuid_v4(s: &str) -> bool {
        let bytes = s.as_bytes();
        if bytes.len() != 36 {
            return false;
        }
        for (i, &b) in bytes.iter().enumerate() {
            match i {
                8 | 13 | 18 | 23 => {
                    if b != b'-' {
                        return false;
                    }
                }
                14 => {
                    if b != b'4' {
                        return false;
                    }
                }
                19 => {
                    if !matches!(b, b'8' | b'9' | b'a' | b'b') {
                        return false;
                    }
                }
                _ => {
                    if !matches!(b, b'0'..=b'9' | b'a'..=b'f') {
                        return false;
                    }
                }
            }
        }
        true
    }

    fn is_uuid_any(s: &str) -> bool {
        let bytes = s.as_bytes();
        if bytes.len() != 36 {
            return false;
        }
        for (i, &b) in bytes.iter().enumerate() {
            match i {
                8 | 13 | 18 | 23 => {
                    if b != b'-' {
                        return false;
                    }
                }
                _ => {
                    if !matches!(b, b'0'..=b'9' | b'a'..=b'f') {
                        return false;
                    }
                }
            }
        }
        true
    }

    #[test]
    fn test_debian_sample() {
        let disks = HashMap::from([
            ("/".to_owned(), (81923145728, 6549790720)),
            ("/boot".to_owned(), (1023303680, 870318080)),
            ("/boot/efi".to_owned(), (535805952, 529530880)),
            ("/var/lib/docker".to_owned(), (163857235968, 47552321536)),
            ("/srv/client data".to_owned(), (52710469632, 52710469632)),
            ("/mnt/archive".to_owned(), (1 << 30, 1 << 29)),
            ("/mnt/backup".to_owned(), (1 << 30, 1 << 29)),
            ("/mnt/remote".to_owned(), (1 << 30, 1 << 29)),
            ("/mnt/share".to_owned(), (1 << 30, 1 << 29)),
            ("/home".to_owned(), (4096, 4096)),
        ]);
        let (_tmp, mut sys) = fixture_system("debian13", "6.12.48+deb13-amd64", disks);
        let (mut got, _) = sys
            .collect(stat_before(), observed_at(), None)
            .expect("collect debian13");
        assert!(
            is_uuid_v4(&got.sample_id),
            "sample_id {:?} is not a v4 UUID",
            got.sample_id
        );
        got.sample_id.clear();
        got.agent.arch.clear();

        let want = r#"{"sample_id":"","observed_at":"2026-11-27T07:00:00Z",
            "agent":{"version":"dev","os":"linux","arch":"","distro":"Debian GNU/Linux 13 (trixie)","kernel":"6.12.48+deb13-amd64"},
            "host":{"hostname":"web-1","uptime_seconds":3542400,"reboot_required":true,"ips":["203.0.113.10","2001:db8::1"]},
            "cpu":{"cores":2,"used_percent":56},
            "load":{"1":1.8,"5":1.6,"15":1.4},
            "memory":{"total_bytes":8589934592,"available_bytes":1825361920},
            "filesystems":[
                {"mount":"/","total_bytes":81923145728,"free_bytes":6549790720},
                {"mount":"/srv/client data","total_bytes":52710469632,"free_bytes":52710469632},
                {"mount":"/var/lib/docker","total_bytes":163857235968,"free_bytes":47552321536}],
            "updates":{"pending":null,"security":null},"services":null}"#;
        assert_json(&got, want);
    }

    fn write_pressure(sys: &System, name: &str, some: u64, full: Option<u64>) {
        let mut content = format!("some avg10=0.00 avg60=0.00 avg300=0.00 total={some}\n");
        if let Some(full) = full {
            content.push_str(&format!(
                "full avg10=0.00 avg60=0.00 avg300=0.00 total={full}\n"
            ));
        }
        fs::write(sys.root.join("proc/pressure").join(name), content).expect("write pressure");
    }

    fn pressure_after(sys: &mut System, base: Instant, offset: Duration) -> String {
        let at = base + offset;
        sys.clock = Box::new(move || at);
        let obs = observed_at()
            + chrono::Duration::from_std(offset).expect("offset fits chrono::Duration");
        let (got, _) = sys
            .collect(stat_before(), obs, None)
            .expect("collect pressure");
        let body = serde_json::to_string(&got).unwrap();
        if got.pressure.is_none() {
            assert!(
                !body.contains("\"pressure\""),
                "pressure key sent without a value: {body}"
            );
        }
        serde_json::to_string(&got.pressure).unwrap()
    }

    #[test]
    fn test_pressure_shares_since_previous_read() {
        let (_tmp, mut sys) = fixture_system("debian13", "6.12.48+deb13-amd64", HashMap::new());
        let base = Instant::now();

        assert_eq!(pressure_after(&mut sys, base, Duration::ZERO), "null");

        write_pressure(&sys, "cpu", 87_234_567, Some(0));
        write_pressure(&sys, "memory", 5_345_678, Some(2_734_567));
        write_pressure(&sys, "io", 472_345_678, Some(228_765_432));
        assert_eq!(
            pressure_after(&mut sys, base, Duration::from_secs(60)),
            r#"{"cpu":{"some":10,"full":0},"memory":{"some":5,"full":2.5},"io":{"some":100,"full":50}}"#
        );

        write_pressure(&sys, "cpu", 1000, Some(0));
        let _ = fs::remove_file(sys.root.join("proc/pressure/memory"));
        write_pressure(&sys, "io", 472_945_678, Some(228_765_432));
        assert_eq!(
            pressure_after(&mut sys, base, Duration::from_secs(120)),
            r#"{"io":{"some":1,"full":0}}"#
        );

        write_pressure(&sys, "cpu", 1600, Some(0));
        write_pressure(&sys, "memory", 5_345_678, Some(2_734_567));
        write_pressure(&sys, "io", 472_945_678, Some(1000));
        assert_eq!(
            pressure_after(&mut sys, base, Duration::from_secs(180)),
            r#"{"cpu":{"some":0,"full":0}}"#
        );
    }

    #[test]
    fn test_pressure_after_agent_restart_starts_over() {
        let (_tmp, mut sys) = fixture_system("debian13", "6.12.48+deb13-amd64", HashMap::new());
        let base = Instant::now();
        pressure_after(&mut sys, base, Duration::ZERO);
        write_pressure(&sys, "cpu", 87_234_567, Some(0));
        let before_restart = pressure_after(&mut sys, base, Duration::from_secs(60));
        assert!(
            before_restart.contains(r#""cpu":{"some":10,"#),
            "got {before_restart} before restart"
        );

        let (_tmp2, mut restarted) =
            fixture_system("debian13", "6.12.48+deb13-amd64", HashMap::new());
        restarted.root = sys.root.clone();
        assert_eq!(
            pressure_after(&mut restarted, base, Duration::from_secs(120)),
            "null"
        );
    }

    #[test]
    fn test_pressure_partial_and_absent() {
        let (_tmp, mut partial) = fixture_system("ubuntu2404", "6.1.0", HashMap::new());
        let base = Instant::now();
        pressure_after(&mut partial, base, Duration::ZERO);
        write_pressure(&partial, "cpu", 6_150_000, None);
        assert_eq!(
            pressure_after(&mut partial, base, Duration::from_secs(60)),
            r#"{"cpu":{"some":1},"memory":{"some":0,"full":0}}"#
        );

        let (_tmp2, mut absent) = fixture_system("debian13", "6.1.0", HashMap::new());
        fs::remove_dir_all(absent.root.join("proc/pressure")).unwrap();
        pressure_after(&mut absent, base, Duration::ZERO);
        assert_eq!(
            pressure_after(&mut absent, base, Duration::from_secs(60)),
            "null"
        );
    }

    #[test]
    fn test_parse_pressure() {
        let some = "some avg10=0.00 avg60=0.00 avg300=0.00 total=10\n";
        let full = "full avg10=0.00 avg60=0.00 avg300=0.00 total=4\n";
        let got = parse_pressure(format!("{some}{full}").as_bytes()).unwrap();
        assert_eq!(
            got,
            PressureTotals {
                some: 10,
                full: Some(4)
            }
        );
        let got_some = parse_pressure(some.as_bytes()).unwrap();
        assert_eq!(
            got_some,
            PressureTotals {
                some: 10,
                full: None
            }
        );

        let bad = [
            ("repeated some line", format!("{some}{full}{some}")),
            ("repeated full line", format!("{some}{full}{full}")),
            (
                "two totals",
                "some avg10=0.00 total=10 total=11\n".to_owned(),
            ),
            (
                "line without total",
                "some avg10=0.00 avg60=0.00\n".to_owned(),
            ),
            ("no some line", full.to_owned()),
            ("total not a number", "some total=-1\n".to_owned()),
        ];
        for (name, data) in bad {
            assert!(
                parse_pressure(data.as_bytes()).is_err(),
                "{name}: accepted {data:?}"
            );
        }
    }

    /// A fake `systemctl` in the fixture that prints the given units as the real one does.
    fn write_units(sys: &System, units: &[&str]) {
        let dir = sys.root.join("bin");
        fs::create_dir_all(&dir).unwrap();
        fs::write(dir.join("units"), units.join("\n\n")).unwrap();
        let script = dir.join("systemctl");
        if !script.exists() {
            fs::write(&script, "#!/bin/sh\ncat \"$(dirname \"$0\")/units\"\n").unwrap();
            fs::set_permissions(&script, fs::Permissions::from_mode(0o755)).unwrap();
        }
    }

    fn unit(id: &str, active: &str, sub: &str, restarts: u64, timer: bool, at: &str) -> String {
        let result = if active == "failed" {
            "exit-code"
        } else {
            "success"
        };
        let by = if timer { "x.timer" } else { "x.socket" };
        format!(
            "Id={id}.service\nTriggeredBy={by}\nActiveState={active}\nSubState={sub}\nStateChangeTimestamp=Wed 2026-12-23 {at} UTC\nResult={result}\nNRestarts={restarts}"
        )
    }

    fn services_after(sys: &mut System, units: &[String]) -> String {
        write_units(sys, &units.iter().map(String::as_str).collect::<Vec<_>>());
        serde_json::to_string(&sys.services(observed_at(), None)).unwrap()
    }

    #[test]
    fn test_services_reports_only_failed_and_restarted_ones() {
        let (_tmp, mut sys) = fixture_system("debian13", "6.12.48+deb13-amd64", HashMap::new());
        let units = |restarts| {
            [
                unit("web", "active", "running", 3, false, "00:10:00"),
                unit(
                    "queue",
                    "activating",
                    "auto-restart",
                    restarts,
                    false,
                    "00:20:00",
                ),
                unit("logrotate", "failed", "failed", 0, true, "00:46:01"),
            ]
        };
        // Without a previous read the restarts so far are no news.
        let failed = r#"{"unit":"logrotate.service","state":"failed","result":"exit-code","failed_at":"2026-12-23T00:46:01Z","restarts":0,"timer":true}"#;
        assert_eq!(services_after(&mut sys, &units(40)), format!("[{failed}]"));
        assert_eq!(
            services_after(&mut sys, &units(52)),
            format!(
                r#"[{failed},{{"unit":"queue.service","state":"restarting","result":"success","failed_at":null,"restarts":12,"timer":false}}]"#
            )
        );
        // A manual start set the counter back to 0; 2 restarts followed.
        assert!(services_after(&mut sys, &units(2)).contains(r#""restarts":2"#));
    }

    #[test]
    fn test_a_running_job_keeps_the_failure_of_its_last_run_until_it_succeeds() {
        let (_tmp, mut sys) = fixture_system("debian13", "6.12.48+deb13-amd64", HashMap::new());
        let mut read =
            |active, sub, at| services_after(&mut sys, &[unit("backup", active, sub, 0, true, at)]);
        assert_eq!(read("activating", "start", "00:00:10"), "[]");
        let failed = read("failed", "failed", "00:01:00");
        assert!(failed.contains("2026-12-23T00:01:00Z"), "{failed}");
        assert_eq!(read("activating", "start", "12:00:00"), failed);
        assert_eq!(read("active", "running", "12:00:01"), failed);
        assert_eq!(read("inactive", "dead", "12:05:00"), "[]");
        assert_eq!(read("activating", "start", "23:00:00"), "[]");
    }

    #[test]
    fn test_a_service_that_crashes_after_each_long_restart_wait_fails_since_its_first_crash() {
        let (_tmp, mut sys) = fixture_system("debian13", "6.12.48+deb13-amd64", HashMap::new());
        // Restart=on-failure, RestartSec=5min: it crashes a minute after each start.
        let mut read = |now: &str, active, sub, result: &str, restarts, since: &str| {
            let text = unit("api", active, sub, restarts, false, since);
            let (head, _) = text.split_once("Result=").unwrap();
            write_units(
                &sys,
                &[&format!("{head}Result={result}\nNRestarts={restarts}")],
            );
            let now = utc_timestamp(&format!("Wed 2026-12-23 {now} UTC")).unwrap();
            let services = sys.services(now, None).unwrap();
            services
                .first()
                .map(|s| (s.state, s.failed_at.clone(), s.restarts))
        };
        let failed = |restarts| {
            let at = "2026-12-23T10:01:00Z".to_owned();
            Some((ServiceState::Failed, Some(at), restarts))
        };
        let wait = ("activating", "auto-restart");
        assert_eq!(
            read("10:00:30", "active", "running", "success", 0, "10:00:00"),
            None
        );
        assert_eq!(
            read("10:01:30", wait.0, wait.1, "exit-code", 0, "10:01:00"),
            failed(0)
        );
        assert_eq!(
            read("10:05:30", wait.0, wait.1, "exit-code", 0, "10:01:00"),
            failed(0)
        );
        // Running for half a minute: the restart is reported, not a failure.
        assert_eq!(
            read("10:06:30", "active", "running", "success", 1, "10:06:00"),
            Some((ServiceState::Restarting, None, 1))
        );
        assert_eq!(
            read("10:07:30", wait.0, wait.1, "exit-code", 1, "10:07:00"),
            failed(0)
        );
        // systemd gives up: still the same trouble.
        assert_eq!(
            read("10:08:30", "failed", "failed", "exit-code", 1, "10:08:00"),
            failed(0)
        );

        // Started by hand, and later steady for a quarter of an hour: a crash after that is a new one.
        assert_eq!(
            read("10:20:30", "active", "running", "success", 0, "10:20:00"),
            None
        );
        let again = Some((
            ServiceState::Failed,
            Some("2026-12-23T10:21:00Z".to_owned()),
            0,
        ));
        assert_eq!(
            read("10:21:30", wait.0, wait.1, "exit-code", 0, "10:21:00"),
            again
        );
        assert!(read("10:26:30", "active", "running", "success", 1, "10:26:00").is_some());
        assert_eq!(
            read("10:41:30", "active", "running", "success", 1, "10:26:00"),
            None
        );
        let later = Some((
            ServiceState::Failed,
            Some("2026-12-23T10:42:00Z".to_owned()),
            0,
        ));
        assert_eq!(
            read("10:42:30", wait.0, wait.1, "exit-code", 1, "10:42:00"),
            later
        );

        // A clean exit with a long wait is how some services run periodically.
        assert_eq!(
            read("10:48:30", wait.0, wait.1, "success", 1, "10:48:00"),
            None
        );
    }

    #[test]
    fn test_a_timer_job_has_failed_only_when_its_attempts_ended() {
        let (_tmp, mut sys) = fixture_system("debian13", "6.12.48+deb13-amd64", HashMap::new());
        let mut wait = unit("backup", "activating", "auto-restart", 0, true, "00:01:00");
        wait = wait.replace("Result=success", "Result=exit-code");
        assert_eq!(services_after(&mut sys, &[wait]), "[]");
        let gave_up = unit("backup", "failed", "failed", 0, true, "00:09:00");
        assert!(services_after(&mut sys, &[gave_up]).contains("2026-12-23T00:09:00Z"));
    }

    #[test]
    fn test_services_are_unknown_when_systemd_cannot_be_read() {
        let (_tmp, mut sys) = fixture_system("debian13", "6.12.48+deb13-amd64", HashMap::new());
        let queue = |restarts| {
            [unit(
                "queue", "active", "running", restarts, false, "00:20:00",
            )]
        };
        assert_eq!(services_after(&mut sys, &queue(1)), "[]");

        let script = sys.root.join("bin/systemctl");
        let working = fs::read(&script).unwrap();
        for broken in [
            "echo 'System has not been booted with systemd as init system' >&2; exit 1",
            "exit 0",
            "printf 'Id=a.service\\nActiveState=failed\\nSubState=failed\\nStateChangeTimestamp=\\n'",
        ] {
            fs::write(&script, format!("#!/bin/sh\n{broken}\n")).unwrap();
            let (got, _) = sys.collect(stat_before(), observed_at(), None).unwrap();
            assert_eq!(got.services, None, "{broken}");
        }
        fs::write(&script, working).unwrap();
        // The restarts during the gap are not counted as one interval's.
        assert_eq!(services_after(&mut sys, &queue(30)), "[]");
        sys.mounted = true;
        assert_eq!(services_after(&mut sys, &queue(60)), "null");
    }

    #[test]
    fn test_services_are_bounded_with_failed_ones_first() {
        let (_tmp, mut sys) = fixture_system("debian13", "6.12.48+deb13-amd64", HashMap::new());
        let units = |restarts| {
            let mut units: Vec<String> = (10..30)
                .map(|n| {
                    unit(
                        &format!("a{n}"),
                        "active",
                        "running",
                        restarts,
                        false,
                        "00:20:00",
                    )
                })
                .collect();
            units.push(unit("z", "failed", "failed", 0, false, "00:20:00"));
            units
        };
        services_after(&mut sys, &units(0));
        services_after(&mut sys, &units(1));
        let got = sys.services(observed_at(), None).unwrap();
        assert_eq!(got.len(), 1, "no restarts since the last read");
        write_units(
            &sys,
            &units(2).iter().map(String::as_str).collect::<Vec<_>>(),
        );
        let got = sys.services(observed_at(), None).unwrap();
        assert_eq!(got.len(), MAX_LIST_ENTRIES);
        assert_eq!(got[0].unit, "z.service");
    }

    #[test]
    fn test_debian_reboot_required() {
        let cases: &[(&str, &str, &[&str], &str)] = &[
            (
                "running the newest kernel",
                "6.12.57+deb13-amd64",
                &["vmlinuz-6.12.48+deb13-amd64", "vmlinuz-6.12.57+deb13-amd64"],
                "false",
            ),
            (
                "newer kernel installed",
                "6.12.9+deb13-amd64",
                &["vmlinuz-6.12.9+deb13-amd64", "vmlinuz-6.12.10+deb13-amd64"],
                "true",
            ),
            (
                "only older kernels left in /boot",
                "6.12.57+deb13-amd64",
                &["vmlinuz-6.12.48+deb13-amd64"],
                "false",
            ),
            (
                "no kernel images in /boot",
                "6.12.57+deb13-amd64",
                &[],
                "null",
            ),
        ];
        for (name, kernel, boot, want) in cases {
            let (_tmp, mut sys) = fixture_system("debian13", kernel, HashMap::new());
            let boot_dir = sys.root.join("boot");
            let _ = fs::remove_dir_all(&boot_dir);
            fs::create_dir_all(&boot_dir).unwrap();
            for image in *boot {
                fs::write(boot_dir.join(image), b"").unwrap();
            }
            let (got, _) = sys.collect(stat_before(), observed_at(), None).unwrap();
            assert_eq!(
                serde_json::to_string(&got.host.reboot_required).unwrap(),
                *want,
                "case: {name}"
            );
        }
    }

    #[test]
    fn test_unknown_distribution_reports_nulls() {
        let (_tmp, mut sys) = fixture_system("debian13", "6.1.0", HashMap::new());
        fs::write(
            sys.root.join("etc/os-release"),
            "NAME=\"Alpine Linux\"\nID=alpine\nPRETTY_NAME=\"Alpine Linux v3.23\"\n",
        )
        .unwrap();
        let (got, _) = sys.collect(stat_before(), observed_at(), None).unwrap();
        assert_json(&got.host.reboot_required, "null");
        assert_json(&got.updates, r#"{"pending":null,"security":null}"#);
    }

    #[test]
    fn test_ubuntu_sample_runs_apt_check_only_when_packages_change() {
        let disks = HashMap::from([("/".to_owned(), (40_000_000_000, 30_000_000_000))]);
        let (_tmp, mut sys) = fixture_system("ubuntu2404", "6.8.0-88-generic", disks);
        let runs = sys.root.join("usr/lib/update-notifier/runs");

        let (got, _) = sys.collect(stat_before(), observed_at(), None).unwrap();
        assert_json(&got.updates, r#"{"pending":7,"security":3}"#);
        assert_json(&got.host.reboot_required, "true");
        assert_json(&got.agent.distro, r#""Ubuntu 24.04.3 LTS""#);

        let _ = sys.collect(stat_before(), observed_at(), None).unwrap();
        let count = fs::read_to_string(&runs)
            .unwrap_or_default()
            .matches("run")
            .count();
        assert_eq!(
            count, 1,
            "apt-check ran {count} times for unchanged packages"
        );

        let status_path = sys.root.join("var/lib/dpkg/status");
        let later = SystemTime::now() + Duration::from_secs(60);
        let file = fs::OpenOptions::new()
            .write(true)
            .open(&status_path)
            .unwrap();
        file.set_modified(later).unwrap();
        fs::remove_file(sys.root.join("run/reboot-required")).unwrap();

        let (got, _) = sys.collect(stat_before(), observed_at(), None).unwrap();
        assert_json(&got.updates, r#"{"pending":7,"security":3}"#);
        assert_json(&got.host.reboot_required, "false");
        let count = fs::read_to_string(&runs)
            .unwrap_or_default()
            .matches("run")
            .count();
        assert_eq!(count, 2, "apt-check did not rerun after dpkg changed");
    }

    #[test]
    fn test_mounted_host_reads_its_own_mounts_below_the_root_and_the_host_name_and_runs_no_apt_check()
     {
        let disks = HashMap::from([
            ("/".to_owned(), (40_000_000_000, 30_000_000_000)),
            ("/srv".to_owned(), (20_000_000_000, 1_000_000_000)),
        ]);
        let (_tmp, mut sys) = fixture_system("ubuntu2404", "6.8.0-88-generic", disks);
        sys.mounted = true;
        // The container's own table: its overlay root and volume, and the host's / with its submounts below the root.
        let root = sys.root.display().to_string();
        sys.own_mountinfo = sys.root.join("own-mountinfo");
        fs::write(
            &sys.own_mountinfo,
            format!(
                "500 400 0:90 / / rw,relatime - overlay overlay rw\n\
                 501 500 8:1 /var/lib/docker/volumes/x/_data /etc/heptapod-agent ro,relatime - ext4 /dev/sda1 rw\n\
                 502 500 8:1 / {root} ro,relatime - ext4 /dev/sda1 rw\n\
                 503 502 8:17 / {root}/srv rw,relatime - ext4 /dev/sdb1 rw\n\
                 504 502 0:22 / {root}/proc ro,relatime - proc proc rw\n\
                 505 502 0:50 / {root}/var/lib/docker/overlay2/abc/merged rw - overlay overlay rw\n\
                 506 500 8:33 / {root}x/data rw - ext4 /dev/sdc1 rw\n"
            ),
        )
        .unwrap();
        fs::write(sys.root.join("etc/hostname"), "heptapod-host\n").unwrap();
        // /srv can be reached here; the overlay below /var/lib/docker cannot (no such directory, as for a 0700 parent).
        fs::create_dir_all(sys.root.join("srv")).unwrap();

        let (got, _) = sys.collect(stat_before(), observed_at(), None).unwrap();
        assert_json(
            &got.filesystems,
            r#"[{"mount":"/","total_bytes":40000000000,"free_bytes":30000000000},
                {"mount":"/srv","total_bytes":20000000000,"free_bytes":1000000000}]"#,
        );
        assert_eq!(got.host.hostname, "heptapod-host");
        // Only the host's / is read-only in this table; of its writable submounts only /srv can be reached.
        assert_eq!(sys.writable_host_mounts().unwrap(), vec!["/srv"]);
        assert_json(&got.host.reboot_required, "true");
        // No update-notifier file in this host: both counts unknown, as on Debian.
        assert_json(&got.updates, r#"{"pending":null,"security":null}"#);
        assert!(
            !sys.root.join("usr/lib/update-notifier/runs").exists(),
            "apt-check ran against the mounted host"
        );

        // update-notifier wrote its file: read once, again only after it changed, and never through apt-check.
        let file = sys.root.join(UPDATES_AVAILABLE_PATH);
        fs::create_dir_all(file.parent().unwrap()).unwrap();
        fs::copy(notifier_fixture("current"), &file).unwrap();
        let (got, _) = sys.collect(stat_before(), observed_at(), None).unwrap();
        assert_json(&got.updates, r#"{"pending":5,"security":3}"#);
        let unchanged = fs::metadata(&file).unwrap().modified().unwrap();
        fs::copy(notifier_fixture("older"), &file).unwrap();
        fs::OpenOptions::new()
            .write(true)
            .open(&file)
            .unwrap()
            .set_modified(unchanged)
            .unwrap();
        let (got, _) = sys.collect(stat_before(), observed_at(), None).unwrap();
        assert_json(&got.updates, r#"{"pending":5,"security":3}"#);
        fs::OpenOptions::new()
            .write(true)
            .open(&file)
            .unwrap()
            .set_modified(unchanged + Duration::from_secs(60))
            .unwrap();
        let (got, _) = sys.collect(stat_before(), observed_at(), None).unwrap();
        assert_json(&got.updates, r#"{"pending":12,"security":7}"#);
        fs::remove_file(&file).unwrap();
        let (got, _) = sys.collect(stat_before(), observed_at(), None).unwrap();
        assert_json(&got.updates, r#"{"pending":null,"security":null}"#);
        assert!(!sys.root.join("usr/lib/update-notifier/runs").exists());
    }

    fn notifier_fixture(name: &str) -> PathBuf {
        Path::new(env!("CARGO_MANIFEST_DIR"))
            .join("testdata/update-notifier")
            .join(name)
    }

    #[test]
    fn test_parse_updates_available() {
        let parse = |name: &str| {
            let text = fs::read_to_string(notifier_fixture(name)).unwrap();
            serde_json::to_string(&parse_updates_available(&text)).unwrap()
        };
        assert_eq!(parse("current"), r#"{"pending":5,"security":3}"#);
        assert_eq!(parse("older"), r#"{"pending":12,"security":7}"#);
        assert_eq!(parse("singular"), r#"{"pending":1,"security":1}"#);
        // Without a security line there are none.
        assert_eq!(parse("zero"), r#"{"pending":0,"security":0}"#);
        assert_eq!(parse("garbage"), "null");
        assert_eq!(
            serde_json::to_string(&parse_updates_available("")).unwrap(),
            "null"
        );
        // A security line alone is no count.
        assert_eq!(
            serde_json::to_string(&parse_updates_available(
                "3 updates are security updates.\n"
            ))
            .unwrap(),
            "null"
        );
    }

    #[test]
    fn test_failed_apt_check_is_retried_after_fifteen_minutes() {
        let (_tmp, mut sys) = fixture_system("ubuntu2404", "6.8.0-88-generic", HashMap::new());
        let script = sys.root.join("usr/lib/update-notifier/apt-check");
        let working = fs::read(&script).unwrap();
        fs::write(&script, "#!/bin/sh\necho 'E: lock held' >&2\nexit 1\n").unwrap();

        let (got, _) = sys.collect(stat_before(), observed_at(), None).unwrap();
        assert_json(&got.updates, r#"{"pending":null,"security":null}"#);

        fs::write(&script, working).unwrap();
        // The retry follows the monotonic clock: a wall clock stepping back an hour does not hold it back.
        let failed_at = (sys.clock)();
        let at = failed_at + Duration::from_secs(14 * 60);
        sys.clock = Box::new(move || at);
        let (got, _) = sys
            .collect(
                stat_before(),
                observed_at() - chrono::Duration::hours(1),
                None,
            )
            .unwrap();
        assert_json(&got.updates, r#"{"pending":null,"security":null}"#);

        let at = failed_at + Duration::from_secs(15 * 60);
        sys.clock = Box::new(move || at);
        let (got, _) = sys
            .collect(
                stat_before(),
                observed_at() - chrono::Duration::hours(1),
                None,
            )
            .unwrap();
        assert_json(&got.updates, r#"{"pending":7,"security":3}"#);
    }

    #[test]
    fn test_hung_mount_does_not_block_the_sample() {
        let (_tmp, mut sys) = fixture_system("ubuntu2404", "6.8.0-88-generic", HashMap::new());
        sys.statfs_budget = Duration::from_millis(200);
        let (release_tx, release_rx) = mpsc::channel::<()>();
        let release_rx = Arc::new(Mutex::new(release_rx));
        let calls = Arc::new(AtomicI32::new(0));
        let calls_clone = Arc::clone(&calls);

        sys.statfs = Arc::new(move |_| {
            calls_clone.fetch_add(1, AtomicOrdering::SeqCst);
            let _ = release_rx.lock().unwrap().recv();
            Ok((1, 1))
        });

        for _ in 0..2 {
            let (got, _) = sys.collect(stat_before(), observed_at(), None).unwrap();
            assert_json(&got.filesystems, "[]");
        }
        drop(release_tx);
        assert_eq!(
            calls.load(AtomicOrdering::SeqCst),
            1,
            "hung mount must be queried once until it returns"
        );
    }

    #[test]
    fn test_several_hung_mounts_share_one_budget() {
        let (_tmp, mut sys) = fixture_system("debian13", "6.12.57+deb13-amd64", HashMap::new());
        sys.statfs_budget = Duration::from_millis(300);
        let (release_tx, release_rx) = mpsc::channel::<()>();
        let release_rx = Arc::new(Mutex::new(release_rx));
        let calls: Arc<Mutex<HashMap<String, usize>>> = Arc::new(Mutex::new(HashMap::new()));
        let calls_clone = Arc::clone(&calls);
        let root_clone = sys.root.clone();

        sys.statfs = Arc::new(move |path| {
            let rel = path
                .strip_prefix(&root_clone)
                .unwrap_or(path)
                .to_string_lossy();
            let mount = format!("/{}", rel.trim_start_matches('/'));
            *calls_clone
                .lock()
                .unwrap()
                .entry(mount.clone())
                .or_insert(0) += 1;
            if mount != "/" {
                let _ = release_rx.lock().unwrap().recv();
            }
            Ok((100, 50))
        });

        for _ in 0..2 {
            let started = Instant::now();
            let (got, _) = sys.collect(stat_before(), observed_at(), None).unwrap();
            assert!(
                started.elapsed() < Duration::from_millis(800),
                "sample took {:?} with three hung mounts and a 300ms budget",
                started.elapsed()
            );
            assert_json(
                &got.filesystems,
                r#"[{"mount":"/","total_bytes":100,"free_bytes":50}]"#,
            );
        }
        drop(release_tx);

        let counts = calls.lock().unwrap();
        for mount in ["/srv/client data", "/var/lib/docker", "/var/www"] {
            assert_eq!(
                counts.get(mount).copied().unwrap_or(0),
                1,
                "hung mount {mount} queried wrong number of times"
            );
        }
        assert_eq!(
            counts.get("/").copied().unwrap_or(0),
            2,
            "healthy mount must be queried once per sample"
        );
    }

    #[test]
    fn test_parse_apt_check() {
        let got = parse_apt_check(b"W: some apt warning\n12;0").unwrap();
        assert_json(&got, r#"{"pending":12,"security":0}"#);
        for output in ["", "E: Error: BrokenCount > 0", "3", "-1;0"] {
            assert!(
                parse_apt_check(output.as_bytes()).is_err(),
                "parse_apt_check({output:?}) accepted invalid output"
            );
        }
    }

    #[test]
    fn test_unescape_mount_handles_octal_and_utf8_after_backslash() {
        assert_eq!(unescape_mount(r"/srv/client\040data"), "/srv/client data");
        assert_eq!(unescape_mount(r"/mnt/back\134slash"), r"/mnt/back\slash");
        assert_eq!(unescape_mount("/mnt/a\\12é"), "/mnt/a\\12é");
        assert_eq!(unescape_mount("/mnt/\\😀"), "/mnt/\\😀");
        assert_eq!(unescape_mount(r"/mnt/trunc\1"), r"/mnt/trunc\1");
        assert_eq!(unescape_mount(r"/mnt/overflow\777"), r"/mnt/overflow\777");
    }

    #[test]
    fn test_compare_versions() {
        let ordered = [
            "6.1.0-9-amd64",
            "6.1.0-10-amd64",
            "6.12.9+deb13-amd64",
            "6.12.10+deb13-amd64",
            "6.12.57+deb13-amd64",
        ];
        for i in 1..ordered.len() {
            assert_eq!(compare_versions(ordered[i - 1], ordered[i]), Ordering::Less);
            assert_eq!(
                compare_versions(ordered[i], ordered[i - 1]),
                Ordering::Greater
            );
        }
        assert_eq!(
            compare_versions("6.12.57+deb13-amd64", "6.12.57+deb13-amd64"),
            Ordering::Equal
        );
    }

    #[test]
    fn test_host_sample_matches_contract() {
        let mut out = Vec::new();
        crate::print_sample(&mut out, System::host()).expect("print_sample");
        let problems = contract_problems(&out);
        assert!(
            problems.is_empty(),
            "sample violates ingest contract: {problems:?}\n{}",
            String::from_utf8_lossy(&out)
        );
    }

    #[test]
    fn test_contract_problems_rejects_invalid_samples() {
        let valid = r#"{"sample_id":"0b9c6f8e-1c2d-4e5f-8a9b-0c1d2e3f4a5b","observed_at":"2026-11-27T07:00:00Z",
            "agent":{"version":"0.1.0","os":"linux","arch":"amd64","distro":"Debian 13","kernel":"6.12.0-1-amd64"},
            "host":{"hostname":"web-1","uptime_seconds":3542400,"reboot_required":null,"ips":["203.0.113.10"]},
            "cpu":{"cores":4,"used_percent":23.4},"load":{"1":1.8,"5":1.6,"15":1.4},
            "memory":{"total_bytes":8589934592,"available_bytes":1825361100},
            "filesystems":[{"mount":"/","total_bytes":81923145728,"free_bytes":6549790720}],
            "updates":{"pending":null,"security":null}}"#;
        let problems = contract_problems(valid.as_bytes());
        assert!(
            problems.is_empty(),
            "contract example rejected: {problems:?}"
        );

        let broken_cases = [
            valid.replacen(r#""used_percent":23.4"#, r#""used_percent":123.4"#, 1),
            valid.replacen(
                r#""observed_at":"2026-11-27T07:00:00Z""#,
                r#""observed_at":"2026-11-27 07:00""#,
                1,
            ),
            valid.replacen(r#""mount":"/""#, r#""mount":"relative""#, 1),
            valid.replacen(r#""203.0.113.10""#, r#""not-an-ip""#, 1),
            valid.replacen(r#""total_bytes":8589934592"#, r#""total_bytes":-1"#, 1),
            valid.replacen(r#""pending":null"#, r#""pending":"7""#, 1),
            valid.replacen(
                r#""updates""#,
                r#""pressure":{"io":{"some":100.5}},"updates""#,
                1,
            ),
        ];
        for broken in broken_cases {
            assert!(
                !contract_problems(broken.as_bytes()).is_empty(),
                "accepted invalid sample: {broken}"
            );
        }
    }

    /// Checks a sample against the field rules of ingest contract v1, independently of the sample types.
    fn contract_problems(body: &[u8]) -> Vec<String> {
        let mut problems = Vec::new();
        let val: serde_json::Value = match serde_json::from_slice(body) {
            Ok(v) => v,
            Err(err) => return vec![err.to_string()],
        };
        let Some(root) = val.as_object() else {
            return vec!["root must be an object".to_owned()];
        };

        let object = |parent: &serde_json::Map<String, serde_json::Value>,
                      key: &str,
                      problems: &mut Vec<String>|
         -> Option<serde_json::Map<String, serde_json::Value>> {
            match parent.get(key).and_then(|v| v.as_object()) {
                Some(obj) => Some(obj.clone()),
                None => {
                    problems.push(format!("{key} must be an object"));
                    None
                }
            }
        };

        let text = |parent: &serde_json::Map<String, serde_json::Value>,
                    key: &str,
                    limit: usize,
                    problems: &mut Vec<String>|
         -> String {
            match parent.get(key).and_then(|v| v.as_str()) {
                Some(s) if !s.is_empty() && s.chars().count() <= limit => s.to_owned(),
                other => {
                    problems.push(format!(
                        "{key} must be a string of 1..{limit} chars, got {other:?}"
                    ));
                    String::new()
                }
            }
        };

        let number = |parent: &serde_json::Map<String, serde_json::Value>,
                      key: &str,
                      low: f64,
                      high: f64,
                      problems: &mut Vec<String>|
         -> Option<f64> {
            match parent.get(key).and_then(|v| v.as_f64()) {
                Some(v) if v >= low && v <= high => Some(v),
                other => {
                    problems.push(format!(
                        "{key} must be a number in {low}..{high}, got {other:?}"
                    ));
                    None
                }
            }
        };

        let count = |parent: &serde_json::Map<String, serde_json::Value>,
                     key: &str,
                     problems: &mut Vec<String>| {
            if let Some(v) = parent.get(key).and_then(|v| v.as_u64()) {
                if v > (1u64 << 63) {
                    problems.push(format!("{key} out of range"));
                }
            } else {
                problems.push(format!("{key} must be a non-negative integer"));
            }
        };

        let nullable_count = |parent: &serde_json::Map<String, serde_json::Value>,
                              key: &str,
                              problems: &mut Vec<String>| {
            match parent.get(key) {
                Some(serde_json::Value::Null) => {}
                _ => count(parent, key, problems),
            }
        };

        let sample_id = text(root, "sample_id", 36, &mut problems);
        if !is_uuid_any(&sample_id) {
            problems.push("sample_id must be a UUID".to_owned());
        }
        let observed = text(root, "observed_at", 40, &mut problems);
        match DateTime::parse_from_rfc3339(&observed) {
            Ok(dt) if dt.offset().local_minus_utc() == 0 && observed.ends_with('Z') => {}
            _ => problems.push("observed_at must be RFC 3339 UTC".to_owned()),
        }

        if let Some(agent) = object(root, "agent", &mut problems) {
            text(&agent, "version", 32, &mut problems);
            text(&agent, "os", 32, &mut problems);
            text(&agent, "arch", 32, &mut problems);
            text(&agent, "distro", 64, &mut problems);
            text(&agent, "kernel", 128, &mut problems);
        }

        if let Some(host) = object(root, "host", &mut problems) {
            text(&host, "hostname", 253, &mut problems);
            count(&host, "uptime_seconds", &mut problems);
            match host.get("reboot_required") {
                Some(serde_json::Value::Null) | Some(serde_json::Value::Bool(_)) => {}
                _ => problems.push("reboot_required must be a boolean or null".to_owned()),
            }
            match host.get("ips").and_then(|v| v.as_array()) {
                Some(ips) if ips.len() <= 16 => {
                    for ip in ips {
                        let s = ip.as_str().unwrap_or("");
                        if s.parse::<IpAddr>().is_err() {
                            problems.push(format!("invalid ip {ip:?}"));
                        }
                    }
                }
                _ => problems.push("ips must be a list of at most 16".to_owned()),
            }
        }

        if let Some(cpu) = object(root, "cpu", &mut problems) {
            count(&cpu, "cores", &mut problems);
            number(&cpu, "used_percent", 0.0, 100.0, &mut problems);
        }

        if let Some(load) = object(root, "load", &mut problems) {
            for key in ["1", "5", "15"] {
                number(&load, key, 0.0, 1e9, &mut problems);
            }
        }

        if let Some(memory) = object(root, "memory", &mut problems) {
            count(&memory, "total_bytes", &mut problems);
            count(&memory, "available_bytes", &mut problems);
        }

        match root.get("filesystems").and_then(|v| v.as_array()) {
            Some(filesystems) if filesystems.len() <= 16 => {
                for entry in filesystems {
                    let Some(fs_obj) = entry.as_object() else {
                        problems.push("filesystem entry must be an object".to_owned());
                        continue;
                    };
                    let mount = text(fs_obj, "mount", 256, &mut problems);
                    if !mount.starts_with('/') {
                        problems.push(format!("mount {mount:?} must be absolute"));
                    }
                    count(fs_obj, "total_bytes", &mut problems);
                    count(fs_obj, "free_bytes", &mut problems);
                }
            }
            _ => problems.push("filesystems must be a list of at most 16".to_owned()),
        }

        if let Some(updates) = object(root, "updates", &mut problems) {
            nullable_count(&updates, "pending", &mut problems);
            nullable_count(&updates, "security", &mut problems);
        }

        match root.get("services") {
            None | Some(serde_json::Value::Null) => {}
            Some(serde_json::Value::Array(services)) if services.len() <= 16 => {
                for entry in services {
                    let Some(service) = entry.as_object() else {
                        problems.push("service entry must be an object".to_owned());
                        continue;
                    };
                    let unit = text(service, "unit", 255, &mut problems);
                    if !unit.ends_with(".service") {
                        problems.push(format!("unit {unit:?} must be a service"));
                    }
                    text(service, "result", 32, &mut problems);
                    count(service, "restarts", &mut problems);
                    let state = text(service, "state", 10, &mut problems);
                    let failed_at = service.get("failed_at").and_then(|v| v.as_str());
                    if (state == "failed") != failed_at.is_some() {
                        problems.push(format!("{state} with failed_at {failed_at:?}"));
                    }
                }
            }
            _ => problems.push("services must be a list of at most 16 or null".to_owned()),
        }

        if root.contains_key("pressure")
            && let Some(pressure) = object(root, "pressure", &mut problems)
        {
            for resource in ["cpu", "memory", "io"] {
                if pressure.contains_key(resource)
                    && let Some(share) = object(&pressure, resource, &mut problems)
                {
                    number(&share, "some", 0.0, 100.0, &mut problems);
                    if share.contains_key("full") {
                        number(&share, "full", 0.0, 100.0, &mut problems);
                    }
                }
            }
        }

        problems
    }
}
