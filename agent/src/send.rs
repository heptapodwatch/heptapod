use std::io::{self, Read};
use std::os::fd::AsRawFd;
use std::os::unix::net::UnixStream;
use std::sync::Arc;
use std::sync::atomic::{AtomicBool, Ordering};
use std::time::{Duration, Instant, SystemTime};

use chrono::Utc;
use serde::Deserialize;
use ureq::tls::{RootCerts, TlsConfig};

use crate::VERSION;
use crate::collect::{Sample, System};

const DEFAULT_INTERVAL: Duration = Duration::from_secs(60);
const UNAUTHORIZED_WAIT: Duration = Duration::from_secs(10 * 60);
const NOT_FOUND_WAIT: Duration = Duration::from_secs(15 * 60);
const FIRST_FAILURE_WAIT: Duration = Duration::from_secs(30);
// After instance downtime the agent reports within a minute of it answering again.
const MAX_FAILURE_WAIT: Duration = Duration::from_secs(60);
// The instance accepts one sample per 20 s.
const MIN_WAIT: Duration = Duration::from_secs(20);
const MAX_INTERVAL: Duration = Duration::from_secs(60 * 60);
const REQUEST_TIMEOUT: Duration = Duration::from_secs(10);
// The instance rejects samples older than 10 minutes.
const MAX_BUFFERED_SAMPLE_AGE: Duration = Duration::from_secs(9 * 60);

/// Wakes `sleep` immediately when `SIGTERM` or `SIGINT` arrives, without an async runtime.
pub struct ShutdownSignal {
    triggered: Arc<AtomicBool>,
    reader: UnixStream,
}

impl ShutdownSignal {
    pub fn install() -> io::Result<Self> {
        let (reader, writer) = UnixStream::pair()?;
        reader.set_nonblocking(true)?;
        writer.set_nonblocking(true)?;
        let triggered = Arc::new(AtomicBool::new(false));

        for sig in [signal_hook::consts::SIGTERM, signal_hook::consts::SIGINT] {
            signal_hook::flag::register(sig, Arc::clone(&triggered))?;
            signal_hook::low_level::pipe::register(sig, writer.try_clone()?)?;
        }
        Ok(Self { triggered, reader })
    }

    pub fn is_triggered(&self) -> bool {
        self.triggered.load(Ordering::Acquire)
    }

    /// Sleeps for `wait` unless a shutdown signal arrives first; returns `false` on shutdown.
    pub fn sleep(&self, wait: Duration) -> bool {
        if self.is_triggered() {
            return false;
        }
        let deadline = Instant::now() + wait;
        loop {
            let remaining = deadline.saturating_duration_since(Instant::now());
            if remaining.is_zero() {
                return !self.is_triggered();
            }
            let timeout_ms = remaining.as_millis().min(i32::MAX as u128) as i32;
            let mut pfd = libc::pollfd {
                fd: self.reader.as_raw_fd(),
                events: libc::POLLIN,
                revents: 0,
            };
            // SAFETY: `pfd` points to a single valid `pollfd` struct.
            let rc = unsafe { libc::poll(&mut pfd, 1, timeout_ms) };
            if self.is_triggered() || (rc > 0 && (pfd.revents & libc::POLLIN) != 0) {
                return false;
            }
            if rc == 0 {
                return !self.is_triggered();
            }
            if io::Error::last_os_error().kind() != io::ErrorKind::Interrupted {
                return !self.is_triggered();
            }
        }
    }
}

pub struct HttpSender {
    endpoint: String,
    token: String,
    agent: ureq::Agent,
}

impl HttpSender {
    pub fn new(endpoint: String, token: String) -> Self {
        Self::with_timeout(endpoint, token, REQUEST_TIMEOUT)
    }

    fn with_timeout(endpoint: String, token: String, timeout: Duration) -> Self {
        let config = ureq::Agent::config_builder()
            // A proxy variable must never see the token of a plain-HTTP endpoint (loopback or the bundled agent's);
            // others keep ureq's env proxy.
            .proxy(if crate::direct_endpoint(&endpoint) {
                None
            } else {
                ureq::Proxy::try_from_env()
            })
            .timeout_global(Some(timeout))
            // A redirect would resend the token somewhere the admin never configured.
            .max_redirects(0)
            .max_redirects_will_error(false)
            .http_status_as_error(false)
            .tls_config(
                TlsConfig::builder()
                    .root_certs(RootCerts::PlatformVerifier)
                    .build(),
            )
            .build();
        Self {
            endpoint,
            token,
            agent: config.into(),
        }
    }

    pub fn post(&self, body: &[u8]) -> Reply {
        let response = self
            .agent
            .post(&self.endpoint)
            .header("Authorization", &format!("Bearer {}", self.token))
            .header("Content-Type", "application/json")
            .header("Accept", "application/json")
            .header("User-Agent", &format!("heptapod-agent/{}", *VERSION))
            .send(body);

        let mut response = match response {
            Ok(resp) => resp,
            Err(err) => {
                return Reply {
                    status: 0,
                    body: Vec::new(),
                    retry_after: String::new(),
                    err: Some(err.to_string()),
                };
            }
        };

        let status = response.status().as_u16();
        let retry_after = response
            .headers()
            .get("Retry-After")
            .and_then(|v| v.to_str().ok())
            .unwrap_or("")
            .to_owned();

        // Only a success carries a body we use; a slow or broken one keeps the default interval instead of
        // turning a received status into a network error.
        let mut resp_body = Vec::new();
        if status == 202 || status == 200 {
            let mut reader = response.body_mut().as_reader().take(4096);
            let _ = reader.read_to_end(&mut resp_body);
        }

        Reply {
            status,
            body: resp_body,
            retry_after,
            err: None,
        }
    }
}

/// What one POST produced: a status with its headers (and the body of a success), or a transport error.
pub struct Reply {
    pub status: u16,
    pub body: Vec<u8>,
    pub retry_after: String,
    pub err: Option<String>,
}

/// Turns replies into the contract's response table: how long to wait, whether to resend the same sample,
/// and what to log. Logs a repeated 2xx, 401, 404 or 429 only once.
#[derive(Default)]
pub struct Schedule {
    interval: Duration,
    failures: u32,
    last_outcome: &'static str,
}

#[derive(Debug, PartialEq, Eq)]
pub struct Decision {
    pub wait: Duration,
    pub keep_sample: bool,
    pub log_line: String,
}

#[derive(Deserialize)]
struct AcceptedBody {
    interval_seconds: Option<i64>,
}

impl Schedule {
    pub fn next(&mut self, r: Reply, now: SystemTime) -> Decision {
        if self.interval.is_zero() {
            self.interval = DEFAULT_INTERVAL;
        }
        let (outcome, mut decision) = self.decide(r, now);
        if outcome != "failure" {
            self.failures = 0;
        }
        let repeated = outcome == self.last_outcome && outcome != "invalid" && outcome != "failure";
        self.last_outcome = outcome;
        if repeated {
            decision.log_line.clear();
        }
        decision
    }

    fn decide(&mut self, r: Reply, now: SystemTime) -> (&'static str, Decision) {
        if let Some(err) = r.err {
            return self.failure(&format!("send failed: {err}"));
        }
        match r.status {
            202 | 200 => {
                if let Ok(parsed) = serde_json::from_slice::<AcceptedBody>(&r.body)
                    && let Some(secs) = parsed.interval_seconds
                    && secs > 0
                {
                    self.interval = clamp(Duration::from_secs(secs as u64));
                }
                (
                    "accepted",
                    Decision {
                        wait: self.interval,
                        keep_sample: false,
                        log_line: format!(
                            "report accepted (HTTP {}); next in {}",
                            r.status,
                            format_duration(self.interval)
                        ),
                    },
                )
            }
            401 => (
                "unauthorized",
                Decision {
                    wait: UNAUTHORIZED_WAIT,
                    keep_sample: false,
                    log_line: "token rejected (HTTP 401): check /etc/heptapod-agent/token or rotate the token; retrying every 10 minutes".to_owned(),
                },
            ),
            404 => (
                "not-found",
                Decision {
                    wait: NOT_FOUND_WAIT,
                    keep_sample: false,
                    log_line: "endpoint not found (HTTP 404): servers are off on the instance or this server was removed; retrying every 15 minutes".to_owned(),
                },
            ),
            413 | 422 => {
                // The body is never logged: an instance may echo request data, including the Authorization header.
                (
                    "invalid",
                    Decision {
                        wait: self.interval,
                        keep_sample: false,
                        log_line: format!("sample rejected (HTTP {}), dropped", r.status),
                    },
                )
            }
            429 => {
                let wait = retry_after(&r.retry_after, now, self.interval).min(MAX_INTERVAL);
                (
                    "rate-limited",
                    Decision {
                        wait,
                        keep_sample: false,
                        log_line: format!(
                            "rate limited (HTTP 429); next in {}",
                            format_duration(wait)
                        ),
                    },
                )
            }
            503 if !r.retry_after.is_empty() => {
                // Maintenance: the instance says when to come back, never later than the longest failure wait.
                let (kind, mut d) = self.failure("instance unavailable (HTTP 503)");
                d.wait = retry_after(&r.retry_after, now, d.wait).min(MAX_FAILURE_WAIT);
                d.log_line = format!(
                    "instance unavailable (HTTP 503); retrying in {}",
                    format_duration(d.wait)
                );
                (kind, d)
            }
            status => self.failure(&format!("instance error (HTTP {status})")),
        }
    }

    /// Backs off and keeps the sample: its `sample_id` makes the resend safe if the first one was stored.
    fn failure(&mut self, message: &str) -> (&'static str, Decision) {
        self.failures = self.failures.saturating_add(1);
        let wait = if self.failures == 1 {
            FIRST_FAILURE_WAIT
        } else {
            MAX_FAILURE_WAIT
        };
        (
            "failure",
            Decision {
                wait,
                keep_sample: true,
                log_line: format!("{message}; retrying in {}", format_duration(wait)),
            },
        )
    }
}

/// Reads `Retry-After` as delta seconds or an HTTP date, falling back to `fallback` if it is neither.
/// Values beyond what a `Duration` holds saturate instead of overflowing; callers cap the result.
fn retry_after(header: &str, now: SystemTime, fallback: Duration) -> Duration {
    let trimmed = header.trim();
    if !trimmed.is_empty() && trimmed.bytes().all(|b| b.is_ascii_digit()) {
        return match trimmed.parse::<u64>() {
            Ok(seconds) => Duration::from_secs(seconds.max(1)),
            Err(_) => Duration::MAX,
        };
    }
    if let Ok(date) = httpdate::parse_http_date(trimmed) {
        return date
            .duration_since(now)
            .unwrap_or(Duration::ZERO)
            .max(Duration::from_secs(1));
    }
    fallback
}

fn clamp(wait: Duration) -> Duration {
    wait.clamp(MIN_WAIT, MAX_INTERVAL)
}

fn format_duration(d: Duration) -> String {
    let total_secs = d.as_secs();
    if total_secs >= 3600 {
        let h = total_secs / 3600;
        let m = (total_secs % 3600) / 60;
        let s = total_secs % 60;
        format!("{h}h{m}m{s}s")
    } else if total_secs >= 60 {
        let m = total_secs / 60;
        let s = total_secs % 60;
        format!("{m}m{s}s")
    } else {
        format!("{total_secs}s")
    }
}

/// Sends a sample per interval until a shutdown signal arrives. At most one unsent sample is kept, while fresh.
pub fn run(shutdown: &ShutdownSignal, sys: &mut System, out: &HttpSender) -> Result<(), String> {
    let (mut cpu, _) = sys.cpu()?;
    if !shutdown.sleep(Duration::from_secs(1)) {
        return Ok(());
    }
    let mut pending: Option<(Sample, Instant)> = None;
    let mut plan = Schedule::default();
    loop {
        let mono_now = Instant::now();
        let need_fresh = match &pending {
            None => true,
            Some((_, since)) => {
                mono_now.saturating_duration_since(*since) > MAX_BUFFERED_SAMPLE_AGE
            }
        };
        if need_fresh {
            match sys.collect(cpu, Utc::now(), Some(shutdown)) {
                Ok((fresh, next_cpu)) => {
                    if shutdown.is_triggered() {
                        return Ok(());
                    }
                    cpu = next_cpu;
                    pending = Some((fresh, mono_now));
                }
                Err(err) => {
                    if shutdown.is_triggered() {
                        return Ok(());
                    }
                    crate::log_err(&format!("collect failed: {err}"));
                    if !shutdown.sleep(DEFAULT_INTERVAL) {
                        return Ok(());
                    }
                    continue;
                }
            }
        }
        let body = serde_json::to_vec(&pending.as_ref().unwrap().0).map_err(|e| e.to_string())?;
        let d = plan.next(out.post(&body), SystemTime::now());
        if shutdown.is_triggered() {
            return Ok(());
        }
        if !d.log_line.is_empty() {
            crate::log_err(&d.log_line);
        }
        if !d.keep_sample {
            pending = None;
        }
        if !shutdown.sleep(d.wait) {
            return Ok(());
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::collections::HashMap;
    use std::fs;
    use std::io::{BufRead, BufReader, Write};
    use std::net::TcpListener;
    use std::sync::{Arc, Mutex, mpsc};
    use std::thread;

    struct CapturedRequest {
        method: String,
        path: String,
        headers: HashMap<String, String>,
        body: String,
    }

    fn read_http_request(stream: &mut std::net::TcpStream) -> Option<CapturedRequest> {
        let mut reader = BufReader::new(stream);
        let mut request_line = String::new();
        if reader.read_line(&mut request_line).ok()? == 0 {
            return None;
        }
        let parts: Vec<&str> = request_line.split_whitespace().collect();
        if parts.len() < 2 {
            return None;
        }
        let method = parts[0].to_owned();
        let path = parts[1].to_owned();

        let mut headers = HashMap::new();
        let mut content_length = 0usize;
        loop {
            let mut line = String::new();
            if reader.read_line(&mut line).ok()? == 0 {
                break;
            }
            let trimmed = line.trim_end_matches(['\r', '\n']);
            if trimmed.is_empty() {
                break;
            }
            if let Some((k, v)) = trimmed.split_once(':') {
                let key = k.trim().to_ascii_lowercase();
                let val = v.trim().to_owned();
                if key == "content-length" {
                    content_length = val.parse().unwrap_or(0);
                }
                headers.insert(key, val);
            }
        }
        let mut body_bytes = vec![0u8; content_length];
        if content_length > 0 {
            reader.read_exact(&mut body_bytes).ok()?;
        }
        Some(CapturedRequest {
            method,
            path,
            headers,
            body: String::from_utf8_lossy(&body_bytes).into_owned(),
        })
    }

    #[derive(Clone)]
    struct Step {
        status: u16,
        body: &'static str,
        retry_after: &'static str,
        wait: Duration,
        keep_sample: bool,
        logs: bool,
    }

    impl Step {
        fn new(status: u16, wait: Duration) -> Self {
            Self {
                status,
                body: "",
                retry_after: "",
                wait,
                keep_sample: false,
                logs: false,
            }
        }
        fn body(mut self, b: &'static str) -> Self {
            self.body = b;
            self
        }
        fn retry_after(mut self, r: &'static str) -> Self {
            self.retry_after = r;
            self
        }
        fn keep(mut self) -> Self {
            self.keep_sample = true;
            self
        }
        fn logs(mut self) -> Self {
            self.logs = true;
            self
        }
    }

    #[test]
    fn test_schedule_follows_contract_response_table() {
        let min = Duration::from_secs(60);
        let sec = Duration::from_secs(1);
        let hour = Duration::from_secs(3600);

        let steps = vec![
            Step::new(202, min)
                .body(r#"{"interval_seconds": 60}"#)
                .logs(),
            Step::new(202, min).body(r#"{"interval_seconds": 60}"#),
            Step::new(200, min).body(r#"{"interval_seconds": 60}"#),
            Step::new(202, 2 * min).body(r#"{"interval_seconds": 120}"#),
            Step::new(202, 20 * sec).body(r#"{"interval_seconds": 1}"#),
            Step::new(401, 10 * min).logs(),
            Step::new(401, 10 * min),
            Step::new(404, 15 * min).logs(),
            Step::new(404, 15 * min),
            Step::new(413, 20 * sec)
                .body(r#"{"message":"too large", "echo":"Bearer hpa_srv1_secret"}"#)
                .logs(),
            Step::new(422, 20 * sec)
                .body(r#"{"message":"observed_at is stale"}"#)
                .logs(),
            Step::new(422, 20 * sec)
                .body(r#"{"message":"observed_at is stale"}"#)
                .logs(),
            Step::new(429, 45 * sec).retry_after("45").logs(),
            Step::new(429, 2 * min).retry_after("Fri, 27 Nov 2026 07:02:00 GMT"),
            Step::new(429, 20 * sec),
            Step::new(429, hour).retry_after("7200"),
            Step::new(429, hour).retry_after("Fri, 27 Nov 2026 09:00:00 GMT"),
            Step::new(429, hour).retry_after("99999999999999999999"),
            Step::new(429, sec).retry_after("0"),
            Step::new(429, sec).retry_after("Fri, 27 Nov 2026 06:00:00 GMT"),
            Step::new(429, 20 * sec).retry_after("-5"),
            Step::new(429, 20 * sec).retry_after("soon"),
            Step::new(429, 20 * sec).retry_after("99999999999999999999junk"),
            Step::new(429, 20 * sec).retry_after("+30"),
            Step::new(500, 30 * sec).keep().logs(),
            Step::new(502, min).keep().logs(),
            Step::new(503, min).keep().logs(),
            Step::new(504, min).keep().logs(),
            Step::new(500, min).keep().logs(),
            Step::new(202, min)
                .body(r#"{"interval_seconds": 60}"#)
                .logs(),
            Step::new(503, 30 * sec).keep().logs(),
            Step::new(503, 15 * sec).retry_after("15").keep().logs(),
            Step::new(503, 40 * sec)
                .retry_after("Fri, 27 Nov 2026 07:00:40 GMT")
                .keep()
                .logs(),
            Step::new(503, min).retry_after("3600").keep().logs(),
            Step::new(503, min).retry_after("junk").keep().logs(),
            Step::new(500, min).retry_after("5").keep().logs(),
        ];

        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        let addr = listener.local_addr().unwrap();
        let current_step: Arc<Mutex<Option<Step>>> = Arc::new(Mutex::new(None));
        let received: Arc<Mutex<Vec<CapturedRequest>>> = Arc::new(Mutex::new(Vec::new()));

        let step_srv = Arc::clone(&current_step);
        let recv_srv = Arc::clone(&received);
        let step_count = steps.len();
        let server_thread = thread::spawn(move || {
            for _ in 0..step_count {
                let (mut stream, _) = listener.accept().unwrap();
                let req = read_http_request(&mut stream).unwrap();
                recv_srv.lock().unwrap().push(req);
                let step = step_srv.lock().unwrap().clone().unwrap();
                let mut resp = format!(
                    "HTTP/1.1 {} Test\r\nContent-Length: {}\r\nConnection: close\r\n",
                    step.status,
                    step.body.len()
                );
                if !step.retry_after.is_empty() {
                    resp.push_str(&format!("Retry-After: {}\r\n", step.retry_after));
                }
                resp.push_str("\r\n");
                resp.push_str(step.body);
                let _ = stream.write_all(resp.as_bytes());
            }
        });

        let out = HttpSender::new(
            format!("http://{addr}/agent/v1/report"),
            "hpa_srv1_secret".to_owned(),
        );
        let mut plan = Schedule::default();
        let now =
            SystemTime::from(chrono::DateTime::parse_from_rfc3339("2026-11-27T07:00:00Z").unwrap());

        for (i, step) in steps.iter().enumerate() {
            *current_step.lock().unwrap() = Some(step.clone());
            let got = plan.next(out.post(br#"{"sample_id":"s"}"#), now);
            assert_eq!(
                (got.wait, got.keep_sample, !got.log_line.is_empty()),
                (step.wait, step.keep_sample, step.logs),
                "step {i} (HTTP {}): got {got:?}",
                step.status
            );
            assert!(
                !got.log_line.contains("hpa_") && !got.log_line.contains("message"),
                "step {i} (HTTP {}) logged response body content: {:?}",
                step.status,
                got.log_line
            );
        }
        server_thread.join().unwrap();

        let reqs = received.lock().unwrap();
        let first = &reqs[0];
        assert_eq!(first.method, "POST");
        assert_eq!(first.path, "/agent/v1/report");
        assert_eq!(
            first.headers.get("authorization").map(String::as_str),
            Some("Bearer hpa_srv1_secret")
        );
        assert_eq!(
            first.headers.get("content-type").map(String::as_str),
            Some("application/json")
        );
        assert_eq!(first.body, r#"{"sample_id":"s"}"#);
    }

    #[test]
    fn test_status_is_acted_on_without_waiting_for_a_slow_body() {
        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        let addr = listener.local_addr().unwrap();
        let (release_tx, release_rx) = mpsc::channel::<()>();

        let server_thread = thread::spawn(move || {
            let (mut stream, _) = listener.accept().unwrap();
            let _ = read_http_request(&mut stream);
            let _ = stream.write_all(
                b"HTTP/1.1 401 Unauthorized\r\nContent-Length: 500\r\nConnection: close\r\n\r\n{\"message\":",
            );
            let _ = stream.flush();
            let _ = release_rx.recv();
        });

        let out = HttpSender::with_timeout(
            format!("http://{addr}"),
            "hpa_x".to_owned(),
            Duration::from_secs(1),
        );
        let mut plan = Schedule::default();
        let got = plan.next(out.post(b"{}"), SystemTime::now());
        drop(release_tx);
        let _ = server_thread.join();

        assert_eq!(got.wait, UNAUTHORIZED_WAIT);
        assert!(!got.keep_sample);
    }

    #[test]
    fn test_rejection_log_never_contains_the_response_body() {
        let mut plan = Schedule::default();
        for status in [413, 422] {
            let got = plan.next(
                Reply {
                    status,
                    body: br#"{"echo":"Bearer hpa_srv1_secret"}"#.to_vec(),
                    retry_after: String::new(),
                    err: None,
                },
                SystemTime::now(),
            );
            assert!(
                !got.log_line.is_empty() && !got.log_line.contains("hpa_"),
                "HTTP {status} logged {:?}",
                got.log_line
            );
        }
    }

    #[test]
    fn test_network_error_keeps_sample_and_backs_off() {
        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        let addr = listener.local_addr().unwrap();
        drop(listener);

        let mut plan = Schedule::default();
        let got = plan.next(
            HttpSender::new(format!("http://{addr}"), "hpa_x".to_owned()).post(b"{}"),
            SystemTime::now(),
        );
        assert_eq!(got.wait, FIRST_FAILURE_WAIT);
        assert!(got.keep_sample);
        assert!(
            got.log_line.contains("send failed"),
            "unexpected log: {:?}",
            got.log_line
        );
    }

    #[test]
    fn test_redirect_is_not_followed() {
        let elsewhere = TcpListener::bind("127.0.0.1:0").unwrap();
        let elsewhere_addr = elsewhere.local_addr().unwrap();
        elsewhere.set_nonblocking(true).unwrap();

        let instance = TcpListener::bind("127.0.0.1:0").unwrap();
        let instance_addr = instance.local_addr().unwrap();

        let server_thread = thread::spawn(move || {
            let (mut stream, _) = instance.accept().unwrap();
            let _ = read_http_request(&mut stream);
            let resp = format!(
                "HTTP/1.1 307 Temporary Redirect\r\nLocation: http://{elsewhere_addr}/steal\r\nContent-Length: 0\r\nConnection: close\r\n\r\n"
            );
            let _ = stream.write_all(resp.as_bytes());
        });

        let mut plan = Schedule::default();
        let got = plan.next(
            HttpSender::new(format!("http://{instance_addr}"), "hpa_x".to_owned()).post(b"{}"),
            SystemTime::now(),
        );
        server_thread.join().unwrap();

        assert!(got.keep_sample, "redirect must count as an instance error");
        assert!(
            got.log_line.contains("instance error (HTTP 307)"),
            "unexpected redirect log: {:?}",
            got.log_line
        );
        assert!(
            elsewhere.accept().is_err(),
            "redirect was followed to another server!"
        );
    }

    #[test]
    fn test_https_platform_verifier_trusts_ssl_cert_file_and_rejects_untrusted() {
        let trusted = rcgen::generate_simple_self_signed(vec!["127.0.0.1".to_owned()]).unwrap();
        let untrusted = rcgen::generate_simple_self_signed(vec!["127.0.0.1".to_owned()]).unwrap();

        let ca_path =
            std::env::temp_dir().join(format!("heptapod-agent-ca-{}.pem", std::process::id()));
        fs::write(&ca_path, trusted.cert.pem()).unwrap();
        // SAFETY: only this test touches `SSL_CERT_FILE`, and all other tests use plaintext HTTP.
        unsafe { std::env::set_var("SSL_CERT_FILE", &ca_path) };

        let serve_once = |cert_der: Vec<u8>, key_der: Vec<u8>| {
            let server_config = Arc::new(
                rustls::ServerConfig::builder_with_provider(Arc::new(
                    rustls::crypto::aws_lc_rs::default_provider(),
                ))
                .with_safe_default_protocol_versions()
                .unwrap()
                .with_no_client_auth()
                .with_single_cert(
                    vec![rustls_pki_types::CertificateDer::from(cert_der)],
                    rustls_pki_types::PrivateKeyDer::Pkcs8(
                        rustls_pki_types::PrivatePkcs8KeyDer::from(key_der),
                    ),
                )
                .unwrap(),
            );
            let listener = TcpListener::bind("127.0.0.1:0").unwrap();
            let addr = listener.local_addr().unwrap();
            let handle = thread::spawn(move || {
                let (mut tcp, _) = listener.accept().unwrap();
                let mut conn = rustls::ServerConnection::new(server_config).unwrap();
                let mut tls = rustls::Stream::new(&mut conn, &mut tcp);
                let mut buf = [0u8; 4096];
                let _ = tls.read(&mut buf);
                let resp = "HTTP/1.1 202 Accepted\r\nContent-Type: application/json\r\nContent-Length: 23\r\nConnection: close\r\n\r\n{\"interval_seconds\":90}";
                let _ = tls.write_all(resp.as_bytes());
                let _ = tls.flush();
            });
            (addr, handle)
        };

        let (trusted_addr, trusted_srv) = serve_once(
            trusted.cert.der().to_vec(),
            trusted.signing_key.serialize_der(),
        );
        let trusted_sender = HttpSender::with_timeout(
            format!("https://{trusted_addr}/agent/v1/report"),
            "hpa_tls_test".to_owned(),
            Duration::from_secs(5),
        );
        let reply = trusted_sender.post(br#"{"sample_id":"tls"}"#);
        let _ = trusted_srv.join();
        assert!(reply.err.is_none(), "trusted HTTPS failed: {:?}", reply.err);
        assert_eq!(reply.status, 202);
        let mut plan = Schedule::default();
        let decision = plan.next(reply, SystemTime::now());
        assert_eq!(decision.wait, Duration::from_secs(90));

        let (untrusted_addr, untrusted_srv) = serve_once(
            untrusted.cert.der().to_vec(),
            untrusted.signing_key.serialize_der(),
        );
        let untrusted_sender = HttpSender::with_timeout(
            format!("https://{untrusted_addr}/agent/v1/report"),
            "hpa_tls_test".to_owned(),
            Duration::from_secs(5),
        );
        let bad_reply = untrusted_sender.post(br#"{"sample_id":"tls"}"#);
        let _ = untrusted_srv.join();
        assert!(
            bad_reply.err.is_some(),
            "untrusted self-signed cert must be rejected, got HTTP {}",
            bad_reply.status
        );

        let _ = fs::remove_file(&ca_path);
    }

    #[test]
    fn test_load_config() {
        let dir =
            std::env::temp_dir().join(format!("heptapod-agent-config-test-{}", std::process::id()));
        let _ = fs::remove_dir_all(&dir);
        let credentials = dir.join("credentials");
        fs::create_dir_all(&credentials).unwrap();
        let endpoint = dir.join("endpoint");

        fs::write(credentials.join("token"), "hpa_srv1_c2VjcmV0\n").unwrap();

        let cases = [
            ("https://heptapod.example.com/agent/v1/report\n", true),
            ("http://127.0.0.1:8080/agent/v1/report", true),
            ("http://localhost:8080/agent/v1/report", true),
            ("http://heptapod.example.com/agent/v1/report", false),
            ("https://user:pass@heptapod.example.com/", false),
            ("heptapod.example.com/agent/v1/report", false),
        ];
        for (url, ok) in cases {
            fs::write(&endpoint, url).unwrap();
            let res = crate::load_config(&endpoint, Some(&credentials));
            assert_eq!(res.is_ok(), ok, "endpoint {url:?}: got {res:?}");
            if let Ok((got_ep, got_tok)) = res {
                assert_eq!(got_ep, url.trim());
                assert_eq!(got_tok, "hpa_srv1_c2VjcmV0");
            }
        }

        fs::write(&endpoint, "https://heptapod.example.com/agent/v1/report").unwrap();
        assert!(crate::load_config(&endpoint, None).is_err());
        assert!(crate::load_config(&endpoint, Some(std::path::Path::new(""))).is_err());

        fs::write(credentials.join("token"), "hpa_one\nhpa_two").unwrap();
        assert!(crate::load_config(&endpoint, Some(&credentials)).is_err());

        let _ = fs::remove_dir_all(&dir);
    }
}
