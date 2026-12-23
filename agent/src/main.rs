// Command heptapod-agent reports a server's resource sample to a Heptapod instance (ingest contract v1).
// It only reads: no remote commands, no self-update, and no subprocess except `systemctl show` and Ubuntu's apt-check.

mod collect;
mod send;

use std::env;
use std::fs;
use std::io::{self, Write};
use std::net::IpAddr;
use std::path::{Path, PathBuf};
use std::process;
use std::sync::LazyLock;
use std::thread;
use std::time::Duration;

use chrono::Utc;
use url::Url;

/// Release binaries compile their version in (build.sh). The app image's copy takes it from the image's
/// HEPTAPOD_VERSION at runtime, so its build stage does not depend on the release and stays cached.
pub static VERSION: LazyLock<String> =
    LazyLock::new(|| match option_env!("HEPTAPOD_AGENT_VERSION") {
        Some(v) if !v.is_empty() => v.to_owned(),
        _ => match env::var("HEPTAPOD_VERSION") {
            Ok(v) if !v.is_empty() => v.strip_prefix('v').unwrap_or(&v).to_owned(),
            _ => "dev".to_owned(),
        },
    });

const UNIT_FILE: &str = include_str!("../packaging/heptapod-agent.service");
const ENDPOINT_PATH: &str = "/etc/heptapod-agent/endpoint";

/// The one address of `--host-root` (the host-agent service of Heptapod's own Compose project): the app's report
/// listener on the project's internal network, which has no egress. In that mode no other endpoint can be configured,
/// and no proxy ever sees the token (HttpSender).
pub(crate) const BUNDLED_ENDPOINT: &str = "http://app:8081/agent/v1/report";

/// How often the bundled agent looks for its token until the app has written it.
const TOKEN_RETRY: Duration = Duration::from_secs(60);

#[derive(Default)]
struct CliOptions {
    once: bool,
    dry_run: bool,
    print_unit: bool,
    print_version: bool,
    check_config: Option<PathBuf>,
    host_root: Option<PathBuf>,
    allow_writable_host_mounts: bool,
}

fn parse_args<I>(args: I) -> Result<CliOptions, String>
where
    I: IntoIterator<Item = String>,
{
    let mut opts = CliOptions::default();
    let mut iter = args.into_iter();
    while let Some(arg) = iter.next() {
        match arg.as_str() {
            "--once" | "-once" => opts.once = true,
            "--dry-run" | "-dry-run" => opts.dry_run = true,
            "--print-unit" | "-print-unit" => opts.print_unit = true,
            "--version" | "-version" => opts.print_version = true,
            "--check-config" | "-check-config" => {
                let dir = iter
                    .next()
                    .ok_or_else(|| "flag needs an argument: --check-config".to_owned())?;
                opts.check_config = Some(PathBuf::from(dir));
            }
            "--allow-writable-host-mounts" | "-allow-writable-host-mounts" => {
                opts.allow_writable_host_mounts = true
            }
            "--host-root" | "-host-root" => {
                let dir = iter
                    .next()
                    .ok_or_else(|| "flag needs an argument: --host-root".to_owned())?;
                opts.host_root = Some(PathBuf::from(dir));
            }
            "--help" | "-h" | "-help" => {
                print_usage();
                process::exit(0);
            }
            _ => {
                if let Some(dir) = arg
                    .strip_prefix("--check-config=")
                    .or_else(|| arg.strip_prefix("-check-config="))
                {
                    opts.check_config = Some(PathBuf::from(dir));
                } else if arg.starts_with('-') && arg != "-" {
                    return Err(format!("flag provided but not defined: {arg}"));
                } else {
                    return Err(format!("unexpected argument {arg:?}"));
                }
            }
        }
    }
    Ok(opts)
}

fn print_usage() {
    eprintln!("Usage: heptapod-agent [options]");
    eprintln!(
        "  --check-config <dir>  validate the endpoint and token files in this directory and exit"
    );
    eprintln!(
        "  --dry-run             with --once: print the sample as JSON instead of sending it"
    );
    eprintln!(
        "  --host-root <dir>     in a container: read the host through its / mounted read-only at <dir>"
    );
    eprintln!(
        "  --allow-writable-host-mounts  with --host-root: report even when submounts of the host's / are writable (rootless Podman dev stacks only)"
    );
    eprintln!("  --once                with --dry-run: collect a single sample");
    eprintln!("  --print-unit          print the systemd unit this binary expects and exit");
    eprintln!("  --version             print the version and exit");
}

fn main() {
    let opts = match parse_args(env::args().skip(1)) {
        Ok(o) => o,
        Err(err) => fatal(&err),
    };

    if opts.print_version {
        println!("{}", *VERSION);
        return;
    }
    if opts.print_unit {
        print!("{UNIT_FILE}");
        return;
    }
    let bundled = opts.host_root.is_some();
    if let Some(dir) = opts.check_config {
        let checked = if bundled {
            load_token(Some(dir.as_path())).map(|_| BUNDLED_ENDPOINT.to_owned())
        } else {
            load_config(&dir.join("endpoint"), Some(dir.as_path())).map(|(endpoint, _)| endpoint)
        };
        match checked {
            Ok(endpoint) => println!("config ok: reporting to {endpoint}"),
            Err(err) => fatal(&err),
        }
        return;
    }
    if opts.once != opts.dry_run {
        fatal("--once and --dry-run go together; without both the agent runs as a service");
    }
    let system = || match &opts.host_root {
        Some(root) => collect::System::mounted_host(root.clone()),
        None => collect::System::host(),
    };
    if opts.once {
        let mut stdout = io::stdout().lock();
        if let Err(err) = print_sample(&mut stdout, system()) {
            fatal(&err);
        }
        return;
    }

    let creds_dir = env::var_os("CREDENTIALS_DIRECTORY")
        .filter(|v| !v.is_empty())
        .map(PathBuf::from);
    let shutdown = match send::ShutdownSignal::install() {
        Ok(sig) => sig,
        Err(err) => fatal(&format!("install signal handlers: {err}")),
    };
    let (endpoint, token) = if bundled {
        match wait_for_token(&shutdown, creds_dir.as_deref()) {
            Some(token) => (BUNDLED_ENDPOINT.to_owned(), token),
            None => return,
        }
    } else {
        match load_config(Path::new(ENDPOINT_PATH), creds_dir.as_deref()) {
            Ok(cfg) => cfg,
            Err(err) => fatal(&err),
        }
    };

    let mut sys = system();
    if bundled && !opts.allow_writable_host_mounts {
        let writable = match sys.writable_host_mounts() {
            Ok(writable) => writable,
            Err(err) => fatal(&err),
        };
        if let Some(first) = writable.first() {
            // Stays up without reporting: the own host shows "No report" (System → Server), and no restart loop starts.
            log_err(&format!(
                "refusing to report: {} mounts of the host's / are writable here, the first {first}; the bind needs \
                 recursive read-only (Docker 25 or later on Linux 5.12 or later)",
                writable.len()
            ));
            while shutdown.sleep(Duration::from_secs(3600)) {}
            return;
        }
    }
    log_err(&format!(
        "heptapod-agent {} reporting to {endpoint}",
        *VERSION
    ));
    let sender = send::HttpSender::new(endpoint, token);
    if let Err(err) = send::run(&shutdown, &mut sys, &sender) {
        fatal(&err);
    }
}

pub(crate) fn print_sample<W: Write>(out: &mut W, mut sys: collect::System) -> Result<(), String> {
    let (before, _) = sys.cpu()?;
    let _ = sys.pressure();
    thread::sleep(Duration::from_secs(1));
    let (value, _) = sys.collect(before, Utc::now(), None)?;
    serde_json::to_writer_pretty(&mut *out, &value).map_err(|e| e.to_string())?;
    out.write_all(b"\n").map_err(|e| e.to_string())
}

/// The bundled agent may start before the app wrote its token, or without one when that failed: it waits instead of
/// exiting, so its container keeps running and the own host shows "No report" (System → Server) until a token arrives.
/// None on shutdown.
fn wait_for_token(
    shutdown: &send::ShutdownSignal,
    credentials_dir: Option<&Path>,
) -> Option<String> {
    let mut logged: Option<String> = None;
    loop {
        match load_token(credentials_dir) {
            Ok(token) => return Some(token),
            Err(err) => {
                if logged.as_deref() != Some(err.as_str()) {
                    log_err(&format!("{err}; looking again every minute"));
                    logged = Some(err);
                }
            }
        }
        if !shutdown.sleep(TOKEN_RETRY) {
            return None;
        }
    }
}

/// Reads the endpoint file and the token from systemd's credentials directory (`LoadCredential=token:…`).
pub(crate) fn load_config(
    endpoint_file: &Path,
    credentials_dir: Option<&Path>,
) -> Result<(String, String), String> {
    let raw_endpoint = fs::read_to_string(endpoint_file)
        .map_err(|e| format!("endpoint {}: {e}", endpoint_file.display()))?;
    let endpoint = raw_endpoint.trim().to_owned();
    if let Err(err) = validate_endpoint(&endpoint) {
        return Err(format!("endpoint {}: {err}", endpoint_file.display()));
    }
    Ok((endpoint, load_token(credentials_dir)?))
}

/// The token from the credentials directory: systemd's (`LoadCredential=token:…`) or, for `--host-root`, the volume the
/// app writes it to.
pub(crate) fn load_token(credentials_dir: Option<&Path>) -> Result<String, String> {
    let creds = credentials_dir
        .filter(|p| !p.as_os_str().is_empty())
        .ok_or_else(|| {
            "no token: run under systemd with LoadCredential=token:/etc/heptapod-agent/token"
                .to_owned()
        })?;
    let token_path = creds.join("token");
    let raw_token = fs::read_to_string(&token_path)
        .map_err(|e| format!("token {}: {e}", token_path.display()))?;
    let token = raw_token.trim().to_owned();
    if !token.starts_with("hpa_")
        || token.len() <= 4
        || token
            .chars()
            .any(|c| (c as u32) <= 0x20 || (c as u32) == 0x7f)
    {
        return Err("token: expected one hpa_… token from the server's install command".to_owned());
    }
    Ok(token)
}

/// Allows plain HTTP only to loopback, for local testing; the token must never cross a network in clear text. The
/// bundled agent's plain-HTTP address is not configured here: it is BUNDLED_ENDPOINT.
pub(crate) fn validate_endpoint(endpoint: &str) -> Result<(), String> {
    let parsed = Url::parse(endpoint).map_err(|e| e.to_string())?;
    let host = parsed.host_str().unwrap_or("");
    if host.is_empty()
        || !parsed.username().is_empty()
        || parsed.password().is_some()
        || parsed.query().is_some()
        || parsed.fragment().is_some()
    {
        return Err("expected a URL like https://heptapod.example.com/agent/v1/report".to_owned());
    }
    match parsed.scheme() {
        "https" => Ok(()),
        "http" if loopback_host(host) => Ok(()),
        _ => Err("must use https".to_owned()),
    }
}

/// True for an endpoint reached without any proxy: one on this machine (`localhost` or a loopback IP) or the bundled
/// agent's BUNDLED_ENDPOINT. A proxy variable must never see the token of a plain-HTTP endpoint.
pub(crate) fn direct_endpoint(endpoint: &str) -> bool {
    endpoint == BUNDLED_ENDPOINT
        || Url::parse(endpoint).is_ok_and(|parsed| loopback_host(parsed.host_str().unwrap_or("")))
}

fn loopback_host(host: &str) -> bool {
    host.eq_ignore_ascii_case("localhost")
        || host
            .trim_start_matches('[')
            .trim_end_matches(']')
            .parse::<IpAddr>()
            .is_ok_and(|ip| ip.is_loopback())
}

/// Writes a diagnostic line to stderr without panicking if the log pipe is closed.
pub(crate) fn log_err(message: &str) {
    let _ = writeln!(io::stderr(), "{message}");
}

fn fatal(message: &str) -> ! {
    log_err(&format!("heptapod-agent: {message}"));
    process::exit(1);
}

#[cfg(test)]
mod tests {
    use super::{BUNDLED_ENDPOINT, direct_endpoint, validate_endpoint};

    #[test]
    fn test_only_loopback_endpoints_bypass_the_proxy() {
        for endpoint in [
            "http://localhost:8080/agent/v1/report",
            "http://127.0.0.1:8080/agent/v1/report",
            "http://[::1]:8080/agent/v1/report",
        ] {
            assert!(direct_endpoint(endpoint), "{endpoint} is loopback");
            assert!(validate_endpoint(endpoint).is_ok(), "{endpoint} is allowed");
        }
        for endpoint in [
            "https://heptapod.example.com/agent/v1/report",
            "http://127.0.0.1.example.com/agent/v1/report",
            "http://localhost.example.com/agent/v1/report",
        ] {
            assert!(!direct_endpoint(endpoint), "{endpoint} is not loopback");
        }
        assert!(validate_endpoint("http://127.0.0.1.example.com/agent/v1/report").is_err());
    }

    #[test]
    fn test_plain_http_only_to_the_bundled_endpoint_and_never_through_a_proxy() {
        // The bundled address is not configurable: an endpoint file may not name it or any other plain-HTTP host.
        for endpoint in [
            BUNDLED_ENDPOINT,
            "http://app/agent/v1/report",
            "http://app:8081/agent/v1/report/",
            "http://heptapod.example.com/agent/v1/report",
        ] {
            assert!(
                validate_endpoint(endpoint).is_err(),
                "{endpoint} is refused"
            );
        }
        assert!(direct_endpoint(BUNDLED_ENDPOINT));
        assert!(!direct_endpoint("http://app/agent/v1/report"));
        assert!(!direct_endpoint("https://app:8081/agent/v1/report"));
    }
}
