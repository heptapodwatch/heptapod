use std::collections::{HashMap, VecDeque};
use std::io::{Cursor, Write};
use std::net::{IpAddr, Ipv4Addr, SocketAddr};
use std::path::{Path, PathBuf};
use std::sync::atomic::{AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};

use chrono::{Duration as ChronoDuration, Utc};
use flate2::Compression;
use flate2::write::{DeflateEncoder, GzEncoder, ZlibEncoder};
use heptapod_core::{
    CheckContext, CheckKey, ConnectionFailureReason, FetchFailureKind, PolicyRefusals,
    TlsFailureReason,
};
use heptapod_http::{
    ALLOWED_ADDITIONAL_DELAYS_MS, BoundedWhoisClient, FetchRequest, GuardedHttpClient,
    GuardedHttpClientConfig, GuardedTlsFetcher, HttpConfigError, PacedHttpClient,
    PublicRequestProfile, RedirectPolicy, ResolveError, ResolveFuture, ScopeError,
    SystemTargetResolver, TargetAddressPolicy, TargetAddressScope, TargetHost, TargetResolution,
    TargetResolver, TlsFetchConfig, TransferTiming, WhoisError, escape_and_truncate_header_name,
    validate_configured_headers,
};
use rustls::ServerConfig;
use rustls_pki_types::{CertificateDer, PrivateKeyDer};
use serde::Deserialize;
use tokio::io::{AsyncReadExt, AsyncWriteExt};
use tokio::net::TcpListener;
use tokio_rustls::TlsAcceptor;

static NEXT_TOKEN_ID: AtomicUsize = AtomicUsize::new(1);

fn next_claim_token<T: serde::de::DeserializeOwned>() -> T {
    let id = NEXT_TOKEN_ID.fetch_add(1, Ordering::SeqCst);
    let raw = format!("\"00000000-0000-4000-8000-{id:012x}\"");
    serde_json::from_str(&raw).expect("valid uuid json")
}

fn repo_root() -> PathBuf {
    PathBuf::from(env!("CARGO_MANIFEST_DIR"))
        .join("../../..")
        .canonicalize()
        .expect("repo root")
}

fn fixture_tls_path(name: &str) -> PathBuf {
    repo_root().join("docker/fixtures/tls").join(name)
}

fn make_context(url: &str, deadline_seconds: f64) -> CheckContext {
    let now = Utc::now();
    let delta_ms = (deadline_seconds * 1000.0) as i64;
    CheckContext {
        site_id: 1,
        check_id: 1,
        check_type: CheckKey::Uptime,
        run_id: 1,
        claim_token: next_claim_token(),
        url: url.to_owned(),
        started_at: now,
        deadline: now + ChronoDuration::milliseconds(delta_ms),
        next_run_at: now + ChronoDuration::seconds(60),
        interval_seconds: 60,
        config: serde_json::json!({}),
        secrets: Vec::new(),
        crawler_headers: Vec::new(),
        previous: None,
        manual_run: false,
        confirms_alert: false,
        acceptance_revision: None,
        policy_refusals: Arc::new(PolicyRefusals::new()),
    }
}

#[derive(Clone)]
enum FakeAnswer {
    Ips(Vec<IpAddr>),
    DelayedIps(Vec<IpAddr>, Duration),
    DnsError(String),
}

#[derive(Default)]
struct FakeTargetResolver {
    responses: Mutex<HashMap<String, VecDeque<FakeAnswer>>>,
    lookups: Mutex<Vec<String>>,
}

impl FakeTargetResolver {
    fn new() -> Arc<Self> {
        Arc::new(Self::default())
    }

    fn respond_ips(self: &Arc<Self>, host: &str, ips: Vec<IpAddr>) -> &Arc<Self> {
        self.responses
            .lock()
            .unwrap()
            .entry(host.to_owned())
            .or_default()
            .push_back(FakeAnswer::Ips(ips));
        self
    }

    fn respond_delayed(
        self: &Arc<Self>,
        host: &str,
        ips: Vec<IpAddr>,
        delay: Duration,
    ) -> &Arc<Self> {
        self.responses
            .lock()
            .unwrap()
            .entry(host.to_owned())
            .or_default()
            .push_back(FakeAnswer::DelayedIps(ips, delay));
        self
    }

    fn respond_dns_error(self: &Arc<Self>, host: &str, msg: &str) -> &Arc<Self> {
        self.responses
            .lock()
            .unwrap()
            .entry(host.to_owned())
            .or_default()
            .push_back(FakeAnswer::DnsError(msg.to_owned()));
        self
    }

    fn lookup_log(&self) -> Vec<String> {
        self.lookups.lock().unwrap().clone()
    }
}

impl TargetResolver for FakeTargetResolver {
    fn resolve<'a>(&'a self, host: &'a str, deadline: Option<Instant>) -> ResolveFuture<'a> {
        let host_owned = host.to_owned();
        Box::pin(async move {
            if let Some(limit) = deadline
                && Instant::now() >= limit
            {
                return Err(ResolveError::Timeout);
            }
            self.lookups.lock().unwrap().push(host_owned.clone());

            let answer = {
                let mut map = self.responses.lock().unwrap();
                let queue = map.get_mut(&host_owned);
                match queue {
                    Some(q) if q.len() > 1 => q.pop_front(),
                    Some(q) => q.front().cloned(),
                    None => None,
                }
            };

            match answer {
                Some(FakeAnswer::Ips(ips)) => Ok(TargetResolution {
                    addresses: ips,
                    dns_seconds: 0.002,
                }),
                Some(FakeAnswer::DelayedIps(ips, delay)) => {
                    let started = Instant::now();
                    tokio::time::sleep(delay).await;
                    if let Some(limit) = deadline
                        && Instant::now() >= limit
                    {
                        return Err(ResolveError::Timeout);
                    }
                    Ok(TargetResolution {
                        addresses: ips,
                        dns_seconds: started.elapsed().as_secs_f64(),
                    })
                }
                Some(FakeAnswer::DnsError(msg)) => Err(ResolveError::DnsFailed(msg)),
                None => {
                    if let Ok(ip) = host_owned.parse::<IpAddr>() {
                        Ok(TargetResolution {
                            addresses: vec![ip],
                            dns_seconds: 0.0,
                        })
                    } else {
                        Err(ResolveError::DnsFailed(format!(
                            "unconfigured test host: {host_owned}"
                        )))
                    }
                }
            }
        })
    }
}

#[derive(Debug, Clone)]
struct RecordedHttpRequest {
    method: String,
    path: String,
    headers: HashMap<String, String>,
    /// Header names as sent, in their case.
    header_names: Vec<String>,
    body: Vec<u8>,
}

async fn read_http_request<S: tokio::io::AsyncRead + Unpin>(
    stream: &mut S,
) -> Option<RecordedHttpRequest> {
    let mut raw = Vec::new();
    let mut buf = [0u8; 4096];
    let header_end = loop {
        let n = stream.read(&mut buf).await.ok()?;
        if n == 0 {
            return None;
        }
        raw.extend_from_slice(&buf[..n]);
        if let Some(pos) = raw.windows(4).position(|w| w == b"\r\n\r\n") {
            break pos + 4;
        }
        if raw.len() > 65_536 {
            return None;
        }
    };

    let head_str = String::from_utf8_lossy(&raw[..header_end]);
    let mut lines = head_str.split("\r\n");
    let request_line = lines.next()?;
    let mut parts = request_line.split_whitespace();
    let method = parts.next()?.to_owned();
    let path = parts.next()?.to_owned();

    let mut headers = HashMap::new();
    let mut header_names = Vec::new();
    for line in lines {
        if let Some((k, v)) = line.split_once(':') {
            header_names.push(k.trim().to_owned());
            headers.insert(k.trim().to_ascii_lowercase(), v.trim().to_owned());
        }
    }

    let content_len: usize = headers
        .get("content-length")
        .and_then(|v| v.parse().ok())
        .unwrap_or(0);
    let mut body = raw[header_end..].to_vec();
    while body.len() < content_len {
        let n = stream.read(&mut buf).await.ok()?;
        if n == 0 {
            break;
        }
        body.extend_from_slice(&buf[..n]);
    }
    body.truncate(content_len);

    Some(RecordedHttpRequest {
        method,
        path,
        headers,
        header_names,
        body,
    })
}

async fn spawn_raw_http_server<F, Fut>(handler: F) -> (SocketAddr, tokio::task::JoinHandle<()>)
where
    F: Fn(RecordedHttpRequest, tokio::net::TcpStream) -> Fut + Send + Sync + 'static,
    Fut: std::future::Future<Output = ()> + Send + 'static,
{
    let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let addr = listener.local_addr().unwrap();
    let handler = Arc::new(handler);
    let handle = tokio::spawn(async move {
        while let Ok((mut stream, _)) = listener.accept().await {
            let h = Arc::clone(&handler);
            tokio::spawn(async move {
                if let Some(req) = read_http_request(&mut stream).await {
                    h(req, stream).await;
                }
            });
        }
    });
    (addr, handle)
}

async fn spawn_tls_server(
    cert_path: &Path,
    key_path: &Path,
    body_bytes: &'static [u8],
) -> (SocketAddr, tokio::task::JoinHandle<()>) {
    let cert_pem = std::fs::read(cert_path).unwrap();
    let key_pem = std::fs::read(key_path).unwrap();
    let certs: Vec<CertificateDer<'static>> = rustls_pemfile::certs(&mut Cursor::new(cert_pem))
        .collect::<Result<_, _>>()
        .unwrap();
    let key: PrivateKeyDer<'static> = rustls_pemfile::private_key(&mut Cursor::new(key_pem))
        .unwrap()
        .expect("private key");

    #[expect(deprecated, reason = "test server matches workspace ring provider")]
    let provider = Arc::new(rustls::crypto::ring::default_provider());
    let server_config = ServerConfig::builder_with_provider(provider)
        .with_safe_default_protocol_versions()
        .unwrap()
        .with_no_client_auth()
        .with_single_cert(certs, key)
        .unwrap();

    let acceptor = TlsAcceptor::from(Arc::new(server_config));
    let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let addr = listener.local_addr().unwrap();
    let handle = tokio::spawn(async move {
        while let Ok((stream, _)) = listener.accept().await {
            let acc = acceptor.clone();
            tokio::spawn(async move {
                if let Ok(mut tls_stream) = acc.accept(stream).await
                    && read_http_request(&mut tls_stream).await.is_some()
                {
                    let resp = format!(
                        "HTTP/1.1 200 OK\r\nContent-Length: {}\r\nConnection: close\r\n\r\n",
                        body_bytes.len()
                    );
                    let _ = tls_stream.write_all(resp.as_bytes()).await;
                    let _ = tls_stream.write_all(body_bytes).await;
                    let _ = tls_stream.shutdown().await;
                }
            });
        }
    });
    (addr, handle)
}

// =========================================================================
// 1. Policy parity tests: policy-cases.json + outbound-metadata.json
// =========================================================================

#[derive(Deserialize)]
#[serde(rename_all = "camelCase")]
struct PolicyCases {
    blocked: Vec<String>,
    allowed: Vec<String>,
    always_blocked: Vec<String>,
}

#[derive(Deserialize)]
struct MetadataFile {
    hosts: Vec<String>,
    addresses: Vec<String>,
}

#[test]
fn policy_matches_shared_policy_cases_and_metadata_byte_for_byte() {
    let policy = TargetAddressPolicy::from_embedded().unwrap();
    let cases_json =
        std::fs::read_to_string(repo_root().join("docker/lighthouse/proxy/policy-cases.json"))
            .unwrap();
    let cases: PolicyCases = serde_json::from_str(&cases_json).unwrap();

    let metadata_json =
        std::fs::read_to_string(repo_root().join("config/outbound-metadata.json")).unwrap();
    let metadata: MetadataFile = serde_json::from_str(&metadata_json).unwrap();

    assert_eq!(policy.metadata_hosts(), metadata.hosts.as_slice());

    for raw in &cases.allowed {
        let ip: IpAddr = raw.parse().unwrap();
        assert!(
            policy.assert_address_allowed(ip, false).is_ok(),
            "expected allowed (external): {raw}"
        );
        assert!(
            policy.assert_address_allowed(ip, true).is_ok(),
            "expected allowed (site host): {raw}"
        );
    }

    for raw in &cases.blocked {
        let ip: IpAddr = raw.parse().unwrap();
        let err = policy
            .assert_address_allowed(ip, false)
            .expect_err(&format!("expected blocked (external): {raw}"));
        assert_eq!(err.kind, FetchFailureKind::PrivateTarget);
        assert_eq!(err.target_class.as_deref(), Some("private_network"));
        assert_eq!(
            err.target_address.as_deref(),
            Some(TargetAddressPolicy::unmap(ip).to_string().as_str())
        );

        assert!(
            policy.assert_address_allowed(ip, true).is_ok(),
            "expected site-host override allowed: {raw}"
        );
    }

    for raw in &cases.always_blocked {
        let ip: IpAddr = raw.parse().unwrap();
        for permits_private in [false, true] {
            let err = policy
                .assert_address_allowed(ip, permits_private)
                .expect_err(&format!(
                    "expected alwaysBlocked (permits_private={permits_private}): {raw}"
                ));
            assert_eq!(err.kind, FetchFailureKind::PrivateTarget);
            let expected_class = match raw.as_str() {
                "169.254.169.254"
                | "::ffff:169.254.169.254"
                | "fd00:ec2::254"
                | "100.100.100.200"
                | "::ffff:100.100.100.200" => "cloud_metadata",
                "169.254.0.0" | "169.254.255.255" | "::ffff:a9fe:1" | "fe80::1"
                | "febf:ffff::1" => "link_local",
                "64:ff9b::a00:1" | "64:ff9b:1::a00:1" | "2002:0a00:0001::1" => "translation",
                other => panic!("unexpected alwaysBlocked case: {other}"),
            };
            assert_eq!(
                err.target_class.as_deref(),
                Some(expected_class),
                "wrong class for {raw}"
            );
        }
    }

    for host in &metadata.hosts {
        let normalized = TargetHost::normalize(host).unwrap();
        let err = policy
            .assert_host_allowed(&normalized)
            .expect_err(&format!("metadata host not blocked: {host}"));
        assert_eq!(err.kind, FetchFailureKind::PrivateTarget);
        assert_eq!(err.target_class.as_deref(), Some("cloud_metadata"));
    }

    for addr in &metadata.addresses {
        let ip: IpAddr = addr.parse().unwrap();
        let err = policy
            .assert_address_allowed(ip, true)
            .expect_err(&format!("metadata IP not always blocked: {addr}"));
        assert_eq!(err.target_class.as_deref(), Some("cloud_metadata"));
    }
}

#[test]
fn target_host_normalization_and_inet_aton_and_zone_id_rejection() {
    assert_eq!(
        TargetHost::normalize("INTERNAL.test.").unwrap(),
        "internal.test"
    );
    assert_eq!(
        TargetHost::normalize("bücher.test").unwrap(),
        "xn--bcher-kva.test"
    );
    assert_eq!(TargetHost::normalize("[::1]").unwrap(), "::1");
    assert_eq!(
        TargetHost::normalize("[::FFFF:127.0.0.1]").unwrap(),
        "::ffff:127.0.0.1"
    );

    // Legacy inet_aton forms must normalize to canonical dotted-quad IPv4.
    for alias in [
        "2130706433",
        "0177.0.0.1",
        "0x7f000001",
        "127.1",
        "127.0.1",
        "0x7f.0.0.1",
    ] {
        assert_eq!(
            TargetHost::normalize(alias).unwrap(),
            "127.0.0.1",
            "failed to normalize {alias}"
        );
    }
    assert_eq!(
        TargetHost::normalize("2852039166").unwrap(),
        "169.254.169.254"
    );
    assert_eq!(
        TargetHost::normalize("0251.0376.0251.0376").unwrap(),
        "169.254.169.254"
    );
    // Fullwidth Unicode digits normalized via IDNA UTS#46.
    assert_eq!(
        TargetHost::normalize("１２７。０。０。１").unwrap(),
        "127.0.0.1"
    );

    // IPv6 zone IDs and malformed hosts must be rejected.
    for invalid in [
        "fe80::1%eth0",
        "[fe80::1%eth0]",
        "::1%lo",
        "",
        "bad host",
        "a..b.test",
    ] {
        assert!(
            TargetHost::normalize(invalid).is_err(),
            "expected invalid host: {invalid}"
        );
    }
}

#[tokio::test]
async fn system_resolver_normalizes_inet_aton_without_dns_and_honors_expired_deadline() {
    let resolver = SystemTargetResolver::new();
    for alias in ["2130706433", "0177.0.0.1", "0x7f000001", "127.1"] {
        let res = resolver.resolve(alias, None).await.unwrap();
        assert_eq!(res.addresses, vec![IpAddr::V4(Ipv4Addr::LOCALHOST)]);
        assert_eq!(res.dns_seconds, 0.0);
    }

    let expired = Instant::now() - Duration::from_secs(1);
    let err = resolver
        .resolve("example.invalid", Some(expired))
        .await
        .unwrap_err();
    assert!(matches!(err, ResolveError::Timeout));
}

// =========================================================================
// 2. Scope, rebinding, mixed answers, changed_private (Go dial_test.go + PHP)
// =========================================================================

#[tokio::test]
async fn scope_rejects_mixed_public_and_private_in_either_order() {
    let policy = Arc::new(TargetAddressPolicy::from_embedded().unwrap());
    let public_ip: IpAddr = "8.8.8.8".parse().unwrap();
    let private_ip: IpAddr = "127.0.0.1".parse().unwrap();

    for ips in [vec![public_ip, private_ip], vec![private_ip, public_ip]] {
        let resolver = FakeTargetResolver::new();
        resolver.respond_ips("mixed.invalid", ips);
        let scope = TargetAddressScope::new();
        let err = scope
            .resolve_and_verify(
                "mixed.invalid",
                Some("site.test"),
                false,
                resolver.as_ref(),
                &policy,
                None,
            )
            .await
            .unwrap_err();
        match err {
            ScopeError::PolicyRefused(failure) => {
                assert_eq!(failure.kind, FetchFailureKind::PrivateTarget);
                assert_eq!(failure.target_address.as_deref(), Some("127.0.0.1"));
                assert_eq!(failure.target_class.as_deref(), Some("private_network"));
            }
            other => panic!("expected PolicyRefused, got {other:?}"),
        }
    }
}

#[tokio::test]
async fn scope_pins_positive_answers_never_caches_errors_and_detects_changed_private() {
    let policy = Arc::new(TargetAddressPolicy::from_embedded().unwrap());
    let resolver = FakeTargetResolver::new();
    resolver.respond_dns_error("flaky.test", "temporary NXDOMAIN");
    resolver.respond_ips("flaky.test", vec!["8.8.8.8".parse().unwrap()]);
    resolver.respond_ips("flaky.test", vec!["127.0.0.1".parse().unwrap()]);

    let scope = TargetAddressScope::new();
    // First attempt fails DNS; failure must NOT be cached.
    let err = scope
        .resolve_and_verify(
            "flaky.test",
            Some("site.test"),
            false,
            resolver.as_ref(),
            &policy,
            None,
        )
        .await
        .unwrap_err();
    assert!(matches!(
        err,
        ScopeError::Resolve(ResolveError::DnsFailed(_))
    ));

    // Second attempt succeeds with 8.8.8.8 and pins it.
    let first_ok = scope
        .resolve_and_verify(
            "flaky.test",
            Some("site.test"),
            false,
            resolver.as_ref(),
            &policy,
            None,
        )
        .await
        .unwrap();
    assert_eq!(
        first_ok.addresses,
        vec!["8.8.8.8".parse::<IpAddr>().unwrap()]
    );

    // Third attempt reuses pinned 8.8.8.8 (dns_seconds == 0.0, does not re-query DNS to get 127.0.0.1).
    let pinned_ok = scope
        .resolve_and_verify(
            "flaky.test",
            Some("site.test"),
            false,
            resolver.as_ref(),
            &policy,
            None,
        )
        .await
        .unwrap();
    assert_eq!(
        pinned_ok.addresses,
        vec!["8.8.8.8".parse::<IpAddr>().unwrap()]
    );
    assert_eq!(pinned_ok.dns_seconds, 0.0);
    assert_eq!(resolver.lookup_log().len(), 2);

    // Same-host private rebinding -> changed_private.
    let rebind_resolver = FakeTargetResolver::new();
    rebind_resolver.respond_ips("site.test", vec!["127.0.0.2".parse().unwrap()]);
    rebind_resolver.respond_ips("site.test", vec!["127.0.0.1".parse().unwrap()]);

    let site_scope = TargetAddressScope::new();
    let initial = site_scope
        .resolve_uncached_and_verify(
            "site.test",
            Some("site.test"),
            false,
            rebind_resolver.as_ref(),
            &policy,
            None,
        )
        .await
        .unwrap();
    assert_eq!(
        initial.addresses,
        vec!["127.0.0.2".parse::<IpAddr>().unwrap()]
    );
    assert_eq!(
        site_scope.initial_addresses("site.test"),
        Some(vec!["127.0.0.2".parse().unwrap()])
    );

    let rebind_err = site_scope
        .resolve_uncached_and_verify(
            "site.test",
            Some("site.test"),
            false,
            rebind_resolver.as_ref(),
            &policy,
            None,
        )
        .await
        .unwrap_err();
    match rebind_err {
        ScopeError::PolicyRefused(failure) => {
            assert_eq!(failure.kind, FetchFailureKind::PrivateTarget);
            assert_eq!(failure.target_address.as_deref(), Some("127.0.0.1"));
            assert_eq!(failure.target_class.as_deref(), Some("changed_private"));
            assert_eq!(failure.policy_summary().0, "checks.policy.changed_private");
        }
        other => panic!("expected changed_private, got {other:?}"),
    }
}

// =========================================================================
// 3. OutboundHttp tests: redirects, sticky stripping, compression, caps,
//    HEAD/204/304, headers, timeouts, timings, 999 status, TLS, proxy ignore
// =========================================================================

#[tokio::test]
async fn redirects_off_operator_limits_protocol_credentials_and_private_cross_host() {
    let policy = Arc::new(TargetAddressPolicy::from_embedded().unwrap());
    let resolver = FakeTargetResolver::new();
    resolver.respond_ips("site.test", vec![IpAddr::V4(Ipv4Addr::LOCALHOST)]);
    resolver.respond_ips("external.test", vec!["127.0.0.2".parse().unwrap()]);

    let (addr, server_handle) = spawn_raw_http_server(|req, mut stream| async move {
        let resp = match req.path.as_str() {
            "/start" => "HTTP/1.1 301 Moved Permanently\r\nLocation: /hop\r\nContent-Length: 0\r\n\r\n",
            "/hop" => "HTTP/1.1 302 Found\r\nLocation: /final\r\nContent-Length: 0\r\n\r\n",
            "/final" => "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok",
            "/loop" => "HTTP/1.1 302 Found\r\nLocation: /loop\r\nContent-Length: 0\r\n\r\n",
            "/protocol" => "HTTP/1.1 302 Found\r\nLocation: ftp://site.test/private-token\r\nContent-Length: 0\r\n\r\n",
            "/creds" => "HTTP/1.1 302 Found\r\nLocation: https://user:super-secret-sentinel@site.test/private\r\nContent-Length: 0\r\n\r\n",
            "/private-cross" => "HTTP/1.1 302 Found\r\nLocation: http://external.test/secret\r\nContent-Length: 0\r\n\r\n",
            _ => "HTTP/1.1 404 Not Found\r\nContent-Length: 0\r\n\r\n",
        };
        let _ = stream.write_all(resp.as_bytes()).await;
        let _ = stream.shutdown().await;
    })
    .await;

    let base = format!("http://site.test:{}", addr.port());
    let client = GuardedHttpClient::new(resolver, policy, GuardedHttpClientConfig::default());

    // Redirects off by default.
    let off = client
        .fetch(
            &FetchRequest::new(format!("{base}/start")),
            &make_context(&base, 10.0),
        )
        .await
        .unwrap();
    assert_eq!(off.status, Some(301));
    assert_eq!(
        off.failure.as_ref().unwrap().kind,
        FetchFailureKind::HttpStatus
    );
    assert!(off.body.is_empty());
    assert!(off.headers.is_empty());

    // Operator follows 2 hops to 200.
    let ok = client
        .fetch(
            &FetchRequest::new(format!("{base}/start"))
                .redirects(RedirectPolicy::Operator)
                .max_redirects(2),
            &make_context(&base, 10.0),
        )
        .await
        .unwrap();
    assert!(ok.is_ok());
    assert_eq!(ok.status, Some(200));
    assert_eq!(ok.body, b"ok");
    assert_eq!(ok.transfers.len(), 3);
    assert_eq!(
        ok.effective_url.as_deref(),
        Some(format!("{base}/final").as_str())
    );

    // Hop limit reached.
    let limited = client
        .fetch(
            &FetchRequest::new(format!("{base}/start"))
                .redirects(RedirectPolicy::Operator)
                .max_redirects(1),
            &make_context(&base, 10.0),
        )
        .await
        .unwrap();
    assert_eq!(
        limited.failure.as_ref().unwrap().kind,
        FetchFailureKind::TooManyRedirects
    );

    // Loop hits TooManyRedirects.
    let looped = client
        .fetch(
            &FetchRequest::new(format!("{base}/loop"))
                .redirects(RedirectPolicy::Operator)
                .max_redirects(2),
            &make_context(&base, 10.0),
        )
        .await
        .unwrap();
    assert_eq!(
        looped.failure.as_ref().unwrap().kind,
        FetchFailureKind::TooManyRedirects
    );

    // Non-HTTP(S) protocol redirect -> RedirectBlocked with HTTP 302.
    let ctx_proto = make_context(&base, 10.0);
    let proto = client
        .fetch(
            &FetchRequest::new(format!("{base}/protocol")).redirects(RedirectPolicy::Operator),
            &ctx_proto,
        )
        .await
        .unwrap();
    let proto_failure = proto.failure.as_ref().unwrap();
    assert_eq!(proto_failure.kind, FetchFailureKind::RedirectBlocked);
    assert_eq!(
        proto_failure.detail(),
        "Outbound HTTP failed: redirect_blocked (HTTP 302)."
    );
    assert!(!proto_failure.detail().contains("private-token"));
    assert_eq!(proto.transfers.len(), 1);
    assert!(ctx_proto.policy_refusals.first().is_some());

    // Credentials in redirect -> PrivateTarget(credentials, redirected=true), never leaks secret.
    let ctx_creds = make_context(&base, 10.0);
    let creds = client
        .fetch(
            &FetchRequest::new(format!("{base}/creds")).redirects(RedirectPolicy::Operator),
            &ctx_creds,
        )
        .await
        .unwrap();
    let creds_failure = creds.failure.as_ref().unwrap();
    assert_eq!(creds_failure.kind, FetchFailureKind::PrivateTarget);
    assert_eq!(creds_failure.target_class.as_deref(), Some("credentials"));
    assert!(creds_failure.redirected);
    assert_eq!(
        creds_failure.policy_summary().0,
        "checks.policy.redirect_credentials"
    );
    assert!(
        !serde_json::to_string(&creds)
            .unwrap()
            .contains("super-secret-sentinel")
    );

    // Cross-host private redirect refused + refusal_is_finding suppresses policy_refusals recording.
    let ctx_finding = make_context(&base, 10.0);
    let finding = client
        .fetch(
            &FetchRequest::new(format!("{base}/private-cross"))
                .redirects(RedirectPolicy::Untrusted)
                .site_host("site.test")
                .refusal_is_finding(true),
            &ctx_finding,
        )
        .await
        .unwrap();
    let f = finding.failure.as_ref().unwrap();
    assert_eq!(f.kind, FetchFailureKind::PrivateTarget);
    assert_eq!(f.target_address.as_deref(), Some("127.0.0.2"));
    assert_eq!(f.target_class.as_deref(), Some("private_network"));
    assert!(f.redirected);
    assert!(ctx_finding.policy_refusals.first().is_none());

    let ctx_recorded = make_context(&base, 10.0);
    let _ = client
        .fetch(
            &FetchRequest::new(format!("{base}/private-cross"))
                .redirects(RedirectPolicy::Untrusted)
                .site_host("site.test")
                .refusal_is_finding(false),
            &ctx_recorded,
        )
        .await
        .unwrap();
    assert!(ctx_recorded.policy_refusals.first().is_some());

    server_handle.abort();
}

#[tokio::test]
async fn sticky_cross_origin_header_stripping_a_to_b_to_a_and_same_origin_control() {
    let policy = Arc::new(TargetAddressPolicy::from_embedded().unwrap());
    let resolver = FakeTargetResolver::new();
    resolver.respond_ips("site.test", vec![IpAddr::V4(Ipv4Addr::LOCALHOST)]);

    let recorded_a = Arc::new(Mutex::new(Vec::<RecordedHttpRequest>::new()));
    let recorded_b = Arc::new(Mutex::new(Vec::<RecordedHttpRequest>::new()));

    let rec_b_clone = Arc::clone(&recorded_b);
    let port_a_holder = Arc::new(AtomicUsize::new(0));
    let port_a_for_b = Arc::clone(&port_a_holder);

    let (addr_b, handle_b) = spawn_raw_http_server(move |req, mut stream| {
        let rec = Arc::clone(&rec_b_clone);
        let port_a = port_a_for_b.load(Ordering::SeqCst);
        async move {
            rec.lock().unwrap().push(req);
            let resp = format!(
                "HTTP/1.1 302 Found\r\nLocation: http://site.test:{port_a}/final\r\nContent-Length: 0\r\n\r\n"
            );
            let _ = stream.write_all(resp.as_bytes()).await;
            let _ = stream.shutdown().await;
        }
    })
    .await;

    let rec_a_clone = Arc::clone(&recorded_a);
    let port_b = addr_b.port();
    let (addr_a, handle_a) = spawn_raw_http_server(move |req, mut stream| {
        let rec = Arc::clone(&rec_a_clone);
        async move {
            let path = req.path.clone();
            rec.lock().unwrap().push(req);
            let resp = match path.as_str() {
                "/return-origin" => format!(
                    "HTTP/1.1 302 Found\r\nLocation: http://site.test:{port_b}/hop\r\nContent-Length: 0\r\n\r\n"
                ),
                "/same-origin" => "HTTP/1.1 302 Found\r\nLocation: /final\r\nContent-Length: 0\r\n\r\n"
                    .to_owned(),
                "/final" => "HTTP/1.1 200 OK\r\nContent-Length: 4\r\n\r\ndone".to_owned(),
                _ => "HTTP/1.1 404 Not Found\r\nContent-Length: 0\r\n\r\n".to_owned(),
            };
            let _ = stream.write_all(resp.as_bytes()).await;
            let _ = stream.shutdown().await;
        }
    })
    .await;
    port_a_holder.store(addr_a.port() as usize, Ordering::SeqCst);

    let client = GuardedHttpClient::new(
        resolver,
        policy,
        GuardedHttpClientConfig {
            version: "1.2.3".to_owned(),
            ca_file: None,
        },
    );
    let base_a = format!("http://site.test:{}", addr_a.port());

    let req = FetchRequest::new(format!("{base_a}/return-origin"))
        .header("Authorization", "Bearer private-token")
        .header("X-Secret", "private-token")
        .header("User-Agent", "private-token")
        .header("Accept", "application/json")
        .redirects(RedirectPolicy::Operator);

    let res = client
        .fetch(&req, &make_context(&base_a, 10.0))
        .await
        .unwrap();
    assert!(res.is_ok());

    let expected_profile: HashMap<String, String> = PublicRequestProfile::headers("1.2.3")
        .into_iter()
        .map(|(k, v)| (k.to_ascii_lowercase(), v))
        .collect();

    {
        // Hop 2 (origin B) must be stripped.
        let b_reqs = recorded_b.lock().unwrap();
        assert_eq!(b_reqs.len(), 1);
        assert!(!b_reqs[0].headers.contains_key("authorization"));
        assert!(!b_reqs[0].headers.contains_key("x-secret"));
        assert_eq!(
            b_reqs[0].headers.get("user-agent"),
            expected_profile.get("user-agent")
        );
        assert_eq!(
            b_reqs[0].headers.get("accept"),
            expected_profile.get("accept")
        );

        // Hop 3 (returned to origin A!) must STILL be stripped (sticky).
        let a_reqs = recorded_a.lock().unwrap();
        assert_eq!(a_reqs.len(), 2);
        assert_eq!(
            a_reqs[0].headers.get("x-secret").map(String::as_str),
            Some("private-token")
        );
        assert!(!a_reqs[1].headers.contains_key("authorization"));
        assert!(!a_reqs[1].headers.contains_key("x-secret"));
        assert_eq!(
            a_reqs[1].headers.get("user-agent"),
            expected_profile.get("user-agent")
        );
        assert_eq!(
            a_reqs[1].headers.get("accept"),
            expected_profile.get("accept")
        );
    }

    // Control: same-origin redirect preserves caller headers.
    recorded_a.lock().unwrap().clear();
    let ctrl = FetchRequest::new(format!("{base_a}/same-origin"))
        .header("X-Secret", "private-token")
        .header("Accept", "application/json")
        .redirects(RedirectPolicy::Operator);
    let ctrl_res = client
        .fetch(&ctrl, &make_context(&base_a, 10.0))
        .await
        .unwrap();
    assert!(ctrl_res.is_ok());
    let a_reqs = recorded_a.lock().unwrap();
    assert_eq!(
        a_reqs[1].headers.get("x-secret").map(String::as_str),
        Some("private-token")
    );
    assert_eq!(
        a_reqs[1].headers.get("accept").map(String::as_str),
        Some("application/json")
    );

    handle_a.abort();
    handle_b.abort();
}

#[tokio::test]
async fn cross_origin_post_with_body_blocked_and_strict_redirects_behavior() {
    let policy = Arc::new(TargetAddressPolicy::from_embedded().unwrap());
    let resolver = FakeTargetResolver::new();
    resolver.respond_ips("site.test", vec![IpAddr::V4(Ipv4Addr::LOCALHOST)]);

    let (addr_b, handle_b) = spawn_raw_http_server(|_req, mut stream| async move {
        let _ = stream
            .write_all(b"HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok")
            .await;
        let _ = stream.shutdown().await;
    })
    .await;

    let observed_final = Arc::new(Mutex::new(Vec::<(String, Vec<u8>)>::new()));
    let obs_clone = Arc::clone(&observed_final);
    let port_b = addr_b.port();

    let (addr_a, handle_a) = spawn_raw_http_server(move |req, mut stream| {
        let obs = Arc::clone(&obs_clone);
        async move {
            let resp = if let Some(code) = req.path.strip_prefix("/cross/") {
                format!(
                    "HTTP/1.1 {code} Redirect\r\nLocation: http://site.test:{port_b}/target\r\nContent-Length: 0\r\n\r\n"
                )
            } else if let Some(code) = req.path.strip_prefix("/same/") {
                format!(
                    "HTTP/1.1 {code} Redirect\r\nLocation: /land\r\nContent-Length: 0\r\n\r\n"
                )
            } else {
                obs.lock().unwrap().push((req.method, req.body));
                "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok".to_owned()
            };
            let _ = stream.write_all(resp.as_bytes()).await;
            let _ = stream.shutdown().await;
        }
    })
    .await;

    let base_a = format!("http://site.test:{}", addr_a.port());
    let client = GuardedHttpClient::new(resolver, policy, GuardedHttpClientConfig::default());

    // Cross-origin with non-empty body blocked on ALL 3xx for both strict=true and strict=false.
    for status in [301, 302, 303, 307, 308] {
        for strict in [true, false] {
            let req = FetchRequest::new(format!("{base_a}/cross/{status}"))
                .method("POST")
                .body(b"private payload".to_vec())
                .redirects(RedirectPolicy::Operator)
                .strict_redirects(strict);
            let res = client
                .fetch(&req, &make_context(&base_a, 10.0))
                .await
                .unwrap();
            assert_eq!(
                res.failure.as_ref().map(|f| f.kind),
                Some(FetchFailureKind::RedirectBlocked),
                "expected RedirectBlocked on status={status} strict={strict}"
            );
            assert!(res.body.is_empty());
        }
    }

    // Same-origin non-strict rewrites 301/302/303 POST -> GET without body, preserves 307/308.
    for (status, expected_method, expected_body) in [
        (301, "GET", b"".as_slice()),
        (302, "GET", b"".as_slice()),
        (303, "GET", b"".as_slice()),
        (307, "POST", b"payload".as_slice()),
        (308, "POST", b"payload".as_slice()),
    ] {
        observed_final.lock().unwrap().clear();
        let req = FetchRequest::new(format!("{base_a}/same/{status}"))
            .method("POST")
            .body(b"payload".to_vec())
            .redirects(RedirectPolicy::Operator)
            .strict_redirects(false);
        let res = client
            .fetch(&req, &make_context(&base_a, 10.0))
            .await
            .unwrap();
        assert!(res.is_ok(), "status {status} failed: {:?}", res.failure);
        let log = observed_final.lock().unwrap();
        assert_eq!(log.len(), 1);
        assert_eq!(log[0].0, expected_method, "wrong method on status {status}");
        assert_eq!(
            log[0].1.as_slice(),
            expected_body,
            "wrong body on status {status}"
        );
    }

    handle_a.abort();
    handle_b.abort();
}

#[tokio::test]
async fn compression_layers_and_independent_wire_and_decoded_caps_and_head_204_304() {
    let policy = Arc::new(TargetAddressPolicy::from_embedded().unwrap());
    let resolver = FakeTargetResolver::new();
    resolver.respond_ips("site.test", vec![IpAddr::V4(Ipv4Addr::LOCALHOST)]);

    let big_plain = vec![b'X'; 200_000];

    let mut gz_enc = GzEncoder::new(Vec::new(), Compression::best());
    gz_enc.write_all(&big_plain).unwrap();
    let gzipped = Arc::new(gz_enc.finish().unwrap());

    let mut zlib_enc = ZlibEncoder::new(Vec::new(), Compression::best());
    zlib_enc.write_all(&big_plain).unwrap();
    let deflated_zlib = Arc::new(zlib_enc.finish().unwrap());

    let mut raw_enc = DeflateEncoder::new(Vec::new(), Compression::best());
    raw_enc.write_all(&big_plain).unwrap();
    let deflated_raw = Arc::new(raw_enc.finish().unwrap());

    let mut br_out = Vec::new();
    {
        let mut br_enc = brotli::CompressorWriter::new(&mut br_out, 4096, 6, 22);
        br_enc.write_all(&big_plain).unwrap();
    }
    let brotlied = Arc::new(br_out);

    // Multi-layer: gzip first, then brotli -> Content-Encoding: gzip, br.
    let mut multi_out = Vec::new();
    {
        let mut br_enc = brotli::CompressorWriter::new(&mut multi_out, 4096, 6, 22);
        br_enc.write_all(&gzipped).unwrap();
    }
    let multilayered = Arc::new(multi_out);

    let gz_c = Arc::clone(&gzipped);
    let zl_c = Arc::clone(&deflated_zlib);
    let rw_c = Arc::clone(&deflated_raw);
    let br_c = Arc::clone(&brotlied);
    let ml_c = Arc::clone(&multilayered);

    let (addr, handle) = spawn_raw_http_server(move |req, mut stream| {
        let gz = Arc::clone(&gz_c);
        let zl = Arc::clone(&zl_c);
        let rw = Arc::clone(&rw_c);
        let br = Arc::clone(&br_c);
        let ml = Arc::clone(&ml_c);
        async move {
            match req.path.as_str() {
                "/gzip" => {
                    let h = format!("HTTP/1.1 200 OK\r\nContent-Encoding: gzip\r\nContent-Length: {}\r\n\r\n", gz.len());
                    let _ = stream.write_all(h.as_bytes()).await;
                    let _ = stream.write_all(&gz).await;
                }
                "/gzip-503" => {
                    let h = format!("HTTP/1.1 503 Service Unavailable\r\nContent-Encoding: gzip\r\nContent-Length: {}\r\n\r\n", gz.len());
                    let _ = stream.write_all(h.as_bytes()).await;
                    let _ = stream.write_all(&gz).await;
                }
                "/deflate-zlib" => {
                    let h = format!("HTTP/1.1 200 OK\r\nContent-Encoding: deflate\r\nContent-Length: {}\r\n\r\n", zl.len());
                    let _ = stream.write_all(h.as_bytes()).await;
                    let _ = stream.write_all(&zl).await;
                }
                "/deflate-raw" => {
                    let h = format!("HTTP/1.1 200 OK\r\nContent-Encoding: deflate\r\nContent-Length: {}\r\n\r\n", rw.len());
                    let _ = stream.write_all(h.as_bytes()).await;
                    let _ = stream.write_all(&rw).await;
                }
                "/br" => {
                    let h = format!("HTTP/1.1 200 OK\r\nContent-Encoding: br\r\nContent-Length: {}\r\n\r\n", br.len());
                    let _ = stream.write_all(h.as_bytes()).await;
                    let _ = stream.write_all(&br).await;
                }
                "/multilayer" => {
                    let h = format!("HTTP/1.1 200 OK\r\nContent-Encoding: gzip, br\r\nContent-Length: {}\r\n\r\n", ml.len());
                    let _ = stream.write_all(h.as_bytes()).await;
                    let _ = stream.write_all(&ml).await;
                }
                "/chunked-wire" => {
                    let _ = stream.write_all(b"HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n").await;
                    let chunk = vec![b'Z'; 4096];
                    for _ in 0..10 {
                        let _ = stream.write_all(b"1000\r\n").await;
                        let _ = stream.write_all(&chunk).await;
                        let _ = stream.write_all(b"\r\n").await;
                    }
                    let _ = stream.write_all(b"0\r\n\r\n").await;
                }
                "/head" => {
                    let _ = stream.write_all(b"HTTP/1.1 200 OK\r\nContent-Length: 2097152\r\n\r\n").await;
                }
                "/not-modified" => {
                    let _ = stream.write_all(b"HTTP/1.1 304 Not Modified\r\nContent-Length: 2097152\r\n\r\n").await;
                }
                "/no-content" => {
                    let _ = stream.write_all(b"HTTP/1.1 204 No Content\r\nContent-Length: 2097152\r\n\r\n").await;
                }
                _ => {
                    let _ = stream.write_all(b"HTTP/1.1 404 Not Found\r\nContent-Length: 0\r\n\r\n").await;
                }
            }
            let _ = stream.shutdown().await;
        }
    })
    .await;

    let base = format!("http://site.test:{}", addr.port());
    let client = GuardedHttpClient::new(resolver, policy, GuardedHttpClientConfig::default());

    // All encodings decode cleanly when wire <= 4096 and decoded <= 250_000 (decoded > wire!).
    for path in [
        "/gzip",
        "/deflate-zlib",
        "/deflate-raw",
        "/br",
        "/multilayer",
    ] {
        let ok = client
            .fetch(
                &FetchRequest::new(format!("{base}{path}"))
                    .max_wire_bytes(4096)
                    .max_decoded_bytes(250_000),
                &make_context(&base, 10.0),
            )
            .await
            .unwrap();
        assert!(ok.is_ok(), "{path} failed: {:?}", ok.failure);
        assert_eq!(ok.body.len(), 200_000, "{path} wrong decoded len");
        assert!(ok.transfers[0].size_download < 4096);

        // Decoded limit overflow (wire fits, decoded exceeds!).
        let dec_over = client
            .fetch(
                &FetchRequest::new(format!("{base}{path}"))
                    .max_wire_bytes(4096)
                    .max_decoded_bytes(1024),
                &make_context(&base, 10.0),
            )
            .await
            .unwrap();
        assert_eq!(
            dec_over.failure.as_ref().map(|f| f.kind),
            Some(FetchFailureKind::TooLarge),
            "{path} should fail decoded cap"
        );
        assert_eq!(dec_over.status, Some(200));
        assert!(dec_over.body.is_empty());

        // Wire limit overflow (decoded fits, wire exceeds!).
        let wire_over = client
            .fetch(
                &FetchRequest::new(format!("{base}{path}"))
                    .max_wire_bytes(8)
                    .max_decoded_bytes(250_000),
                &make_context(&base, 10.0),
            )
            .await
            .unwrap();
        assert_eq!(
            wire_over.failure.as_ref().map(|f| f.kind),
            Some(FetchFailureKind::TooLarge),
            "{path} should fail wire cap"
        );
    }

    // Decoded overflow on 503 preserves status 503.
    let over_503 = client
        .fetch(
            &FetchRequest::new(format!("{base}/gzip-503"))
                .max_wire_bytes(4096)
                .max_decoded_bytes(1024),
            &make_context(&base, 10.0),
        )
        .await
        .unwrap();
    assert_eq!(
        over_503.failure.as_ref().map(|f| f.kind),
        Some(FetchFailureKind::TooLarge)
    );
    assert_eq!(over_503.status, Some(503));

    // Chunked wire-byte cap (no Content-Length header).
    let chunked = client
        .fetch(
            &FetchRequest::new(format!("{base}/chunked-wire"))
                .max_wire_bytes(8192)
                .max_decoded_bytes(250_000),
            &make_context(&base, 10.0),
        )
        .await
        .unwrap();
    assert_eq!(
        chunked.failure.as_ref().map(|f| f.kind),
        Some(FetchFailureKind::TooLarge)
    );

    // HEAD, 304, 204 ignore representation Content-Length.
    let head = client
        .fetch(
            &FetchRequest::new(format!("{base}/head"))
                .method("HEAD")
                .max_wire_bytes(1),
            &make_context(&base, 10.0),
        )
        .await
        .unwrap();
    assert!(head.is_ok());
    assert_eq!(head.status, Some(200));
    assert!(head.body.is_empty());

    let not_mod = client
        .fetch(
            &FetchRequest::new(format!("{base}/not-modified"))
                .max_wire_bytes(1)
                .accepted_statuses(vec![304]),
            &make_context(&base, 10.0),
        )
        .await
        .unwrap();
    assert!(not_mod.is_ok());
    assert_eq!(not_mod.status, Some(304));
    assert_eq!(
        not_mod.header_line("Content-Length").as_deref(),
        Some("2097152")
    );

    let no_content = client
        .fetch(
            &FetchRequest::new(format!("{base}/no-content"))
                .max_wire_bytes(1)
                .accepted_statuses(vec![204]),
            &make_context(&base, 10.0),
        )
        .await
        .unwrap();
    assert!(no_content.is_ok());
    assert_eq!(no_content.status, Some(204));

    handle.abort();
}

#[test]
fn header_validation_and_php_addcslashes_escaping() {
    assert_eq!(escape_and_truncate_header_name("X-Bad Name"), "X-Bad Name");
    assert_eq!(
        escape_and_truncate_header_name("X-Bad\r\né"),
        "X-Bad\\r\\n\\303\\251"
    );
    let long_name = format!("{}:", "A".repeat(150));
    let truncated_long_name = "A".repeat(128);
    assert_eq!(
        escape_and_truncate_header_name(&long_name),
        truncated_long_name
    );

    let cases = vec![
        (
            vec![
                ("Accept".into(), vec!["text/plain".into()]),
                ("X-Bad Name".into(), vec!["private-token".into()]),
            ],
            "X-Bad Name",
            1usize,
            None,
        ),
        (
            vec![
                ("Accept".into(), vec!["text/plain".into()]),
                ("Host".into(), vec!["fixtures.test".into()]),
            ],
            "Host",
            1,
            None,
        ),
        (
            vec![("X-Bad\r\né".into(), vec!["private-token".into()])],
            "X-Bad\\r\\n\\303\\251",
            0,
            None,
        ),
        (
            vec![(long_name, vec!["private-token".into()])],
            truncated_long_name.as_str(),
            0,
            None,
        ),
        (
            vec![
                ("Accept".into(), vec!["text/plain".into()]),
                ("X-Token".into(), vec![]),
            ],
            "X-Token",
            1,
            None,
        ),
        (
            vec![
                ("Accept".into(), vec!["text/plain".into()]),
                (
                    "X-Token".into(),
                    vec!["private-token\r\nInjected: value".into(), "safe".into()],
                ),
            ],
            "X-Token",
            1,
            Some(0),
        ),
        (
            vec![
                ("Accept".into(), vec!["text/plain".into()]),
                (
                    "X-Token".into(),
                    vec!["safe".into(), "private-token\tvalue".into()],
                ),
            ],
            "X-Token",
            1,
            Some(1),
        ),
    ];

    for (headers, expected_name, expected_pos, expected_val_pos) in cases {
        let failure = validate_configured_headers(&headers).unwrap_err();
        assert_eq!(failure.kind, FetchFailureKind::InvalidRequest);
        assert_eq!(failure.header_name.as_deref(), Some(expected_name));
        assert_eq!(failure.header_position, Some(expected_pos));
        assert_eq!(failure.header_value_position, expected_val_pos);
        assert!(
            !serde_json::to_string(&failure)
                .unwrap()
                .contains("private-token")
        );
    }
}

#[tokio::test]
async fn timeouts_truncated_reset_nonstandard_999_timings_and_inet_aton_refusal() {
    let policy = Arc::new(TargetAddressPolicy::from_embedded().unwrap());
    let resolver = FakeTargetResolver::new();
    resolver.respond_ips("site.test", vec![IpAddr::V4(Ipv4Addr::LOCALHOST)]);

    let (addr, handle) = spawn_raw_http_server(|req, mut stream| async move {
        match req.path.as_str() {
            "/ok" => {
                let _ = stream
                    .write_all(b"HTTP/1.1 200 OK\r\nContent-Length: 5\r\n\r\nhello")
                    .await;
            }
            "/drip" => {
                let _ = stream
                    .write_all(b"HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n")
                    .await;
                for _ in 0..20 {
                    tokio::time::sleep(Duration::from_millis(60)).await;
                    if stream.write_all(b"1\r\na\r\n").await.is_err() {
                        return;
                    }
                }
                let _ = stream.write_all(b"0\r\n\r\n").await;
            }
            "/truncated" => {
                let _ = stream
                    .write_all(
                        b"HTTP/1.1 503 Service Unavailable\r\nContent-Length: 1000\r\n\r\npartial",
                    )
                    .await;
            }
            "/status-999" => {
                let _ = stream
                    .write_all(b"HTTP/1.1 999 Request denied\r\nContent-Length: 6\r\n\r\nsecret")
                    .await;
            }
            _ => {}
        }
        let _ = stream.shutdown().await;
    })
    .await;

    let base = format!("http://site.test:{}", addr.port());
    let client = GuardedHttpClient::new(resolver, policy, GuardedHttpClientConfig::default());

    // < 1ms remaining -> Timeout with 0 transfers.
    let sub_ms = client
        .fetch(
            &FetchRequest::new(format!("{base}/ok")).timeout_seconds(0.0005),
            &make_context(&base, 10.0),
        )
        .await
        .unwrap();
    assert_eq!(
        sub_ms.failure.as_ref().map(|f| f.kind),
        Some(FetchFailureKind::Timeout)
    );
    assert!(sub_ms.transfers.is_empty());

    // Expired check budget -> Timeout with 0 transfers.
    let expired = client
        .fetch(
            &FetchRequest::new(format!("{base}/ok")),
            &make_context(&base, -1.0),
        )
        .await
        .unwrap();
    assert_eq!(
        expired.failure.as_ref().map(|f| f.kind),
        Some(FetchFailureKind::Timeout)
    );
    assert!(expired.transfers.is_empty());

    // Slow drip expires mid-body -> Timeout preserving status 200.
    let drip = client
        .fetch(
            &FetchRequest::new(format!("{base}/drip")).timeout_seconds(5.0),
            &make_context(&base, 0.25),
        )
        .await
        .unwrap();
    assert_eq!(
        drip.failure.as_ref().map(|f| f.kind),
        Some(FetchFailureKind::Timeout)
    );
    assert_eq!(drip.status, Some(200));
    assert!(drip.body.is_empty());

    // Truncated 503 -> Connect(Reset) preserving status 503.
    let trunc = client
        .fetch(
            &FetchRequest::new(format!("{base}/truncated")),
            &make_context(&base, 10.0),
        )
        .await
        .unwrap();
    let tf = trunc.failure.as_ref().unwrap();
    assert_eq!(tf.kind, FetchFailureKind::Connect);
    assert_eq!(tf.status, Some(503));
    assert_eq!(tf.connection_reason, Some(ConnectionFailureReason::Reset));
    assert!(trunc.body.is_empty());

    // Non-standard 999 status -> HttpStatus(999) with empty body/headers.
    let s999 = client
        .fetch(
            &FetchRequest::new(format!("{base}/status-999")),
            &make_context(&base, 10.0),
        )
        .await
        .unwrap();
    assert_eq!(s999.status, Some(999));
    assert_eq!(
        s999.failure.as_ref().map(|f| f.kind),
        Some(FetchFailureKind::HttpStatus)
    );
    assert!(s999.body.is_empty());
    assert!(s999.headers.is_empty());

    // Timing metrics on plain HTTP: appconnect_time == 0.0, monotonic phases.
    let ok = client
        .fetch(
            &FetchRequest::new(format!("{base}/ok")),
            &make_context(&base, 10.0),
        )
        .await
        .unwrap();
    assert!(ok.is_ok());
    let t = ok.transfers[0];
    assert_eq!(t.appconnect_time, 0.0);
    assert!(t.namelookup_time >= 0.0);
    assert!(t.connect_time >= t.namelookup_time);
    assert!(t.pretransfer_time >= t.connect_time);
    assert!(t.starttransfer_time >= t.pretransfer_time);
    assert!(t.total_time >= t.starttransfer_time);
    assert!(t.header_size > 0);
    assert_eq!(t.size_download, 5);
    assert!(t.speed_download > 0.0);

    // TransferTiming::with_dns_time preserves appconnect_time == 0.0 on plain HTTP.
    let shifted = TransferTiming {
        namelookup_time: 0.0,
        connect_time: 0.01,
        appconnect_time: 0.0,
        pretransfer_time: 0.012,
        starttransfer_time: 0.02,
        redirect_time: 0.0,
        total_time: 0.03,
        header_size: 40,
        size_download: 100,
        speed_download: 1000.0,
    }
    .with_dns_time(0.05);
    assert!((shifted.namelookup_time - 0.05).abs() < 1e-9);
    assert!((shifted.connect_time - 0.06).abs() < 1e-9);
    assert_eq!(shifted.appconnect_time, 0.0);
    assert!((shifted.total_time - 0.08).abs() < 1e-9);

    // Alternate inet_aton IP spellings refused on untrusted requests before transport.
    for host in ["2130706433", "0177.0.0.1", "0x7f000001", "127.1"] {
        let res = client
            .fetch(
                &FetchRequest::new(format!("http://{host}:{}/ok", addr.port()))
                    .redirects(RedirectPolicy::Untrusted)
                    .site_host("site.test"),
                &make_context(&base, 10.0),
            )
            .await
            .unwrap();
        let failure = res.failure.as_ref().unwrap();
        assert_eq!(failure.kind, FetchFailureKind::PrivateTarget);
        assert_eq!(failure.target_address.as_deref(), Some("127.0.0.1"));
        assert_eq!(failure.target_class.as_deref(), Some("private_network"));
        assert!(res.transfers.is_empty());
    }

    handle.abort();
}

#[tokio::test]
async fn malformed_ca_file_fails_loud_and_tls_verification_and_tls_fetcher_classify_reasons() {
    let policy = Arc::new(TargetAddressPolicy::from_embedded().unwrap());

    // Malformed CA file fails loud as HttpConfigError::InvalidCaFile.
    let bad_ca = std::env::temp_dir().join(format!(
        "heptapod-bad-ca-{}.pem",
        NEXT_TOKEN_ID.fetch_add(1, Ordering::SeqCst)
    ));
    std::fs::write(&bad_ca, b"not a PEM certificate").unwrap();
    let bad_client = GuardedHttpClient::new(
        FakeTargetResolver::new(),
        Arc::clone(&policy),
        GuardedHttpClientConfig {
            version: "0.1.0".to_owned(),
            ca_file: Some(bad_ca.clone()),
        },
    );
    let err = bad_client
        .fetch(
            &FetchRequest::new("https://fixtures.test/status/200"),
            &make_context("https://fixtures.test", 10.0),
        )
        .await
        .unwrap_err();
    let _ = std::fs::remove_file(&bad_ca);
    assert!(matches!(err, HttpConfigError::InvalidCaFile(_)));

    // Real TLS fixtures with local Tokio TLS servers!
    let ca_path = fixture_tls_path("ca.crt");
    let (valid_addr, valid_h) = spawn_tls_server(
        &fixture_tls_path("valid.crt"),
        &fixture_tls_path("valid.key"),
        b"tls-ok",
    )
    .await;
    let (expired_addr, expired_h) = spawn_tls_server(
        &fixture_tls_path("expired.crt"),
        &fixture_tls_path("expired.key"),
        b"x",
    )
    .await;
    let (not_yet_addr, not_yet_h) = spawn_tls_server(
        &fixture_tls_path("not-yet-valid.crt"),
        &fixture_tls_path("not-yet-valid.key"),
        b"x",
    )
    .await;
    let (self_signed_addr, self_signed_h) = spawn_tls_server(
        &fixture_tls_path("self-signed.crt"),
        &fixture_tls_path("self-signed.key"),
        b"x",
    )
    .await;
    let (wrong_host_addr, wrong_host_h) = spawn_tls_server(
        &fixture_tls_path("wrong-host.crt"),
        &fixture_tls_path("wrong-host.key"),
        b"x",
    )
    .await;
    let (incomplete_addr, incomplete_h) = spawn_tls_server(
        &fixture_tls_path("incomplete-chain.crt"),
        &fixture_tls_path("incomplete-chain.key"),
        b"x",
    )
    .await;

    let resolver = FakeTargetResolver::new();
    for h in [
        "fixtures.test",
        "expired.fixtures.test",
        "not-yet-valid.fixtures.test",
        "self-signed.fixtures.test",
        "wrong-host.fixtures.test",
        "incomplete-chain.fixtures.test",
    ] {
        resolver.respond_ips(h, vec![IpAddr::V4(Ipv4Addr::LOCALHOST)]);
    }

    let http = GuardedHttpClient::new(
        Arc::clone(&resolver) as Arc<dyn TargetResolver>,
        Arc::clone(&policy),
        GuardedHttpClientConfig {
            version: "0.1.0".to_owned(),
            ca_file: Some(ca_path.clone()),
        },
    );

    // Verified HTTPS fetch + CertificateInfo + positive appconnect_time.
    let valid_url = format!("https://fixtures.test:{}/", valid_addr.port());
    let ok = http
        .fetch(
            &FetchRequest::new(&valid_url).with_certificate_info(true),
            &make_context(&valid_url, 10.0),
        )
        .await
        .unwrap();
    assert!(ok.is_ok(), "valid TLS failed: {:?}", ok.failure);
    assert_eq!(ok.body, b"tls-ok");
    assert!(ok.transfers[0].appconnect_time > 0.0);
    let cert_info = ok.certificate.as_ref().expect("certificate info");
    assert_eq!(cert_info.issuer, "Heptapod offline fixture CA");
    assert_eq!(cert_info.subject, "fixtures.test");
    assert_eq!(cert_info.valid_to, "2046-01-01T00:00:00+00:00");
    assert!(ok.certificate_unavailable_reason.is_none());

    // GuardedTlsFetcher & GuardedHttpClient classify every TLS failure reason accurately.
    let tls_fetcher = GuardedTlsFetcher::new(
        Arc::clone(&resolver) as Arc<dyn TargetResolver>,
        Arc::clone(&policy),
        TlsFetchConfig {
            ca_file: Some(ca_path),
            timeout: Duration::from_secs(10),
        },
    );

    let verified_tls = tls_fetcher
        .fetch("fixtures.test", valid_addr.port(), Some("fixtures.test"))
        .await
        .unwrap();
    assert!(verified_tls.verified);
    assert!(verified_tls.failure_reason.is_none());
    assert!(!verified_tls.chain_pem.is_empty());
    assert_eq!(
        verified_tls.parsed_chain[0].subject_cn.as_deref(),
        Some("fixtures.test")
    );

    for (host, port, expected_reason) in [
        (
            "expired.fixtures.test",
            expired_addr.port(),
            TlsFailureReason::Expired,
        ),
        (
            "not-yet-valid.fixtures.test",
            not_yet_addr.port(),
            TlsFailureReason::NotYetValid,
        ),
        (
            "self-signed.fixtures.test",
            self_signed_addr.port(),
            TlsFailureReason::SelfSigned,
        ),
        (
            "wrong-host.fixtures.test",
            wrong_host_addr.port(),
            TlsFailureReason::NameMismatch,
        ),
        (
            "incomplete-chain.fixtures.test",
            incomplete_addr.port(),
            TlsFailureReason::IncompleteChain,
        ),
    ] {
        let url = format!("https://{host}:{port}/");
        let http_res = http
            .fetch(&FetchRequest::new(&url), &make_context(&url, 10.0))
            .await
            .unwrap();
        let failure = http_res.failure.as_ref().expect("expected TLS failure");
        assert_eq!(failure.kind, FetchFailureKind::Tls, "{host}");
        assert_eq!(
            failure.tls_reason,
            Some(expected_reason),
            "http TLS reason for {host}"
        );
        assert_eq!(
            failure.tls_target.as_deref(),
            Some(format!("https://{host}:{port}").as_str())
        );

        let tls_res = tls_fetcher.fetch(host, port, Some(host)).await.unwrap();
        assert!(!tls_res.verified, "{host} should not verify");
        assert_eq!(
            tls_res.failure_reason,
            Some(expected_reason),
            "GuardedTlsFetcher reason for {host}"
        );
        assert!(!tls_res.chain_pem.is_empty());
    }

    valid_h.abort();
    expired_h.abort();
    not_yet_h.abort();
    self_signed_h.abort();
    wrong_host_h.abort();
    incomplete_h.abort();
}

// =========================================================================
// 4. PacedHttpClient tests (PHP PacedHttpTest)
// =========================================================================

#[tokio::test]
async fn paced_client_validation_spacing_concurrency_budget_cutoff_and_redirect_priority() {
    let policy = Arc::new(TargetAddressPolicy::from_embedded().unwrap());
    let resolver = FakeTargetResolver::new();
    resolver.respond_ips("site.test", vec![IpAddr::V4(Ipv4Addr::LOCALHOST)]);
    let http = Arc::new(GuardedHttpClient::new(
        Arc::clone(&resolver) as Arc<dyn TargetResolver>,
        Arc::clone(&policy),
        GuardedHttpClientConfig::default(),
    ));

    // Delay validation.
    for delay in ALLOWED_ADDITIONAL_DELAYS_MS {
        let p = PacedHttpClient::new(
            Arc::clone(&http),
            make_context("http://site.test", 15.0),
            delay,
        )
        .unwrap();
        assert_eq!(p.interval(), Duration::from_millis(110 + delay));
    }
    for bad_delay in [1, 5, 15, 75, 200] {
        let err = PacedHttpClient::new(
            Arc::clone(&http),
            make_context("http://site.test", 15.0),
            bad_delay,
        )
        .err()
        .expect("invalid delay should fail");
        assert!(matches!(err, HttpConfigError::InvalidPacingDelay(d) if d == bad_delay));
    }

    // Batch > 500 rejected.
    let paced_limit =
        PacedHttpClient::new(Arc::clone(&http), make_context("http://site.test", 15.0), 0).unwrap();
    let too_many: Vec<FetchRequest> = (0..501)
        .map(|_| FetchRequest::new("http://site.test/"))
        .collect();
    assert!(matches!(
        paced_limit.fetch_many(too_many).await,
        Err(HttpConfigError::BatchTooLarge {
            count: 501,
            max: 500
        })
    ));

    // Per-host concurrency <= 4 and spacing after slow DNS lookup.
    let active_now = Arc::new(AtomicUsize::new(0));
    let peak_active = Arc::new(AtomicUsize::new(0));
    let arrivals = Arc::new(Mutex::new(Vec::<(String, Instant)>::new()));

    let act_c = Arc::clone(&active_now);
    let peak_c = Arc::clone(&peak_active);
    let arr_c = Arc::clone(&arrivals);

    let (addr, handle) = spawn_raw_http_server(move |req, mut stream| {
        let act = Arc::clone(&act_c);
        let peak = Arc::clone(&peak_c);
        let arr = Arc::clone(&arr_c);
        async move {
            let cur = act.fetch_add(1, Ordering::SeqCst) + 1;
            peak.fetch_max(cur, Ordering::SeqCst);
            arr.lock().unwrap().push((req.path.clone(), Instant::now()));

            if req.path == "/slow" {
                tokio::time::sleep(Duration::from_millis(250)).await;
                let _ = stream
                    .write_all(b"HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok")
                    .await;
            } else if req.path == "/redir" {
                let _ = stream
                    .write_all(
                        b"HTTP/1.1 302 Found\r\nLocation: /redir-end\r\nContent-Length: 0\r\n\r\n",
                    )
                    .await;
            } else {
                let _ = stream
                    .write_all(b"HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok")
                    .await;
            }
            let _ = stream.shutdown().await;
            act.fetch_sub(1, Ordering::SeqCst);
        }
    })
    .await;

    let base = format!("http://site.test:{}", addr.port());

    // Cutoff (< 1.5s remaining) returns None and dispatches 0 requests.
    let low_budget = PacedHttpClient::new(Arc::clone(&http), make_context(&base, 1.2), 0).unwrap();
    let withheld = low_budget
        .fetch(FetchRequest::new(format!("{base}/ok")))
        .await
        .unwrap();
    assert!(withheld.is_none());
    assert!(arrivals.lock().unwrap().is_empty());

    // Slow DNS lookup exhausting usable budget below 1.5s withholds dispatch -> [None, None].
    let slow_dns = FakeTargetResolver::new();
    slow_dns.respond_delayed(
        "site.test",
        vec![IpAddr::V4(Ipv4Addr::LOCALHOST)],
        Duration::from_millis(350),
    );
    let slow_http = Arc::new(GuardedHttpClient::new(
        slow_dns,
        Arc::clone(&policy),
        GuardedHttpClientConfig::default(),
    ));
    let paced_dns_cutoff =
        PacedHttpClient::new(Arc::clone(&slow_http), make_context(&base, 1.7), 0).unwrap();
    let res_cutoff = paced_dns_cutoff
        .fetch_many(vec![
            FetchRequest::new(format!("{base}/ok")),
            FetchRequest::new(format!("{base}/ok")),
        ])
        .await
        .unwrap();
    assert!(res_cutoff.iter().all(Option::is_none));
    assert!(arrivals.lock().unwrap().is_empty());

    // Spacing is stamped AFTER slow DNS guard lookup (200ms DNS -> still >= 100ms between request 1 and 2).
    let paced_dns_space =
        PacedHttpClient::new(Arc::clone(&slow_http), make_context(&base, 10.0), 0).unwrap();
    let spaced = paced_dns_space
        .fetch_many(vec![
            FetchRequest::new(format!("{base}/ok1")),
            FetchRequest::new(format!("{base}/ok2")),
        ])
        .await
        .unwrap();
    assert!(
        spaced
            .iter()
            .all(|r| r.as_ref().is_some_and(heptapod_http::FetchResult::is_ok))
    );
    {
        let log = arrivals.lock().unwrap();
        assert_eq!(log.len(), 2);
        assert!(
            log[1].1.duration_since(log[0].1) >= Duration::from_millis(95),
            "expected >= 110ms spacing after DNS lookup, got {:?}",
            log[1].1.duration_since(log[0].1)
        );
    }

    // Per-host concurrency capped at 4 across 6 slow requests.
    arrivals.lock().unwrap().clear();
    peak_active.store(0, Ordering::SeqCst);
    let paced_conc = PacedHttpClient::new(Arc::clone(&http), make_context(&base, 15.0), 0).unwrap();
    let slow_reqs: Vec<FetchRequest> = (0..6)
        .map(|_| FetchRequest::new(format!("{base}/slow")))
        .collect();
    let conc_res = paced_conc.fetch_many(slow_reqs).await.unwrap();
    assert!(
        conc_res
            .iter()
            .all(|r| r.as_ref().is_some_and(heptapod_http::FetchResult::is_ok))
    );
    assert!(peak_active.load(Ordering::SeqCst) <= 4);

    // Real per-request timeout while run time remains returns Some(Timeout), NOT None.
    let paced_to = PacedHttpClient::new(Arc::clone(&http), make_context(&base, 15.0), 0).unwrap();
    let to_res = paced_to
        .fetch(FetchRequest::new(format!("{base}/slow")).timeout_seconds(0.08))
        .await
        .unwrap()
        .expect("real request timeout must be Some, not None");
    assert_eq!(
        to_res.failure.as_ref().map(|f| f.kind),
        Some(FetchFailureKind::Timeout)
    );

    // Redirect priority: redirect hop finishes before unstarted request #3.
    arrivals.lock().unwrap().clear();
    let paced_prio = PacedHttpClient::new(Arc::clone(&http), make_context(&base, 15.0), 0).unwrap();
    let prio_res = paced_prio
        .fetch_many(vec![
            FetchRequest::new(format!("{base}/redir")).redirects(RedirectPolicy::Operator),
            FetchRequest::new(format!("{base}/queued-a")),
            FetchRequest::new(format!("{base}/queued-b")),
        ])
        .await
        .unwrap();
    assert!(
        prio_res
            .iter()
            .all(|r| r.as_ref().is_some_and(heptapod_http::FetchResult::is_ok))
    );
    let paths: Vec<String> = arrivals
        .lock()
        .unwrap()
        .iter()
        .map(|(p, _)| p.clone())
        .collect();
    let end_pos = paths.iter().position(|p| p == "/redir-end").unwrap();
    let last_pos = paths.iter().position(|p| p == "/queued-b").unwrap();
    assert!(
        end_pos < last_pos,
        "redirect hop should precede unstarted queued request: {paths:?}"
    );

    handle.abort();
}

// =========================================================================
// 5. WHOIS public-only policy & endpoint validation
// =========================================================================

#[tokio::test]
async fn whois_client_enforces_public_only_policy_and_direct_tcp_destination() {
    let policy = Arc::new(TargetAddressPolicy::from_embedded().unwrap());
    let resolver = FakeTargetResolver::new();
    resolver.respond_ips("private.whois.test", vec!["127.0.0.1".parse().unwrap()]);
    resolver.respond_ips(
        "linklocal.whois.test",
        vec!["169.254.169.254".parse().unwrap()],
    );

    let whois = BoundedWhoisClient::new(resolver, policy);

    for bad_dest in [
        "http://whois.example.test",
        "user:pass@whois.example.test",
        "whois.example.test:0",
        "",
    ] {
        let err = whois
            .query(bad_dest, "example.test", Duration::from_secs(2), None)
            .await
            .unwrap_err();
        assert!(
            matches!(err, WhoisError::InvalidDestination(_)),
            "expected InvalidDestination for {bad_dest}, got {err:?}"
        );
    }

    for blocked in [
        "127.0.0.1",
        "::1",
        "169.254.169.254",
        "metadata.google.internal",
        "private.whois.test",
        "linklocal.whois.test",
    ] {
        let err = whois
            .query(blocked, "example.test", Duration::from_secs(2), None)
            .await
            .unwrap_err();
        assert!(
            matches!(err, WhoisError::PolicyRefused(_)),
            "expected PolicyRefused for {blocked}, got {err:?}"
        );
    }
}

#[tokio::test]
async fn untrusted_initial_origin_stripping_shared_redirect_deadline_connect_refused_and_config_validation()
 {
    // FetchRequest config validation errors.
    assert!(matches!(
        FetchRequest::new("ftp://example.test/").validate(),
        Err(HttpConfigError::InvalidUrl(_))
    ));
    assert!(matches!(
        FetchRequest::new("https://user:pass@example.test/").validate(),
        Err(HttpConfigError::InvalidUrl(_))
    ));
    assert!(matches!(
        FetchRequest::new("https://example.test/")
            .max_wire_bytes(0)
            .validate(),
        Err(HttpConfigError::InvalidLimits(_))
    ));
    assert!(matches!(
        FetchRequest::new("https://example.test/")
            .timeout_seconds(0.0)
            .validate(),
        Err(HttpConfigError::InvalidLimits(_))
    ));
    assert!(matches!(
        FetchRequest::new("https://example.test/")
            .timeout_seconds(f64::NAN)
            .validate(),
        Err(HttpConfigError::InvalidLimits(_))
    ));
    assert!(matches!(
        FetchRequest::new("https://example.test/")
            .accepted_statuses(vec![999])
            .validate(),
        Err(HttpConfigError::InvalidAcceptedStatus(999))
    ));
    assert!(matches!(
        FetchRequest::new("https://example.test/")
            .redirects(RedirectPolicy::Untrusted)
            .validate(),
        Err(HttpConfigError::InvalidRedirectConfig(_))
    ));
    assert!(matches!(
        FetchRequest::new("https://example.test/")
            .redirects(RedirectPolicy::Untrusted)
            .site_host("example.test")
            .public_targets_only(true)
            .validate(),
        Err(HttpConfigError::InvalidRedirectConfig(_))
    ));
    assert!(matches!(
        FetchRequest::new("https://example.test/")
            .redirects(RedirectPolicy::Operator)
            .refusal_is_finding(true)
            .validate(),
        Err(HttpConfigError::InvalidRedirectConfig(_))
    ));

    let policy = Arc::new(TargetAddressPolicy::from_embedded().unwrap());
    let resolver = FakeTargetResolver::new();
    resolver.respond_ips("site.test", vec![IpAddr::V4(Ipv4Addr::LOCALHOST)]);

    let seen = Arc::new(Mutex::new(Vec::<RecordedHttpRequest>::new()));
    let seen_c = Arc::clone(&seen);
    let (addr, handle) = spawn_raw_http_server(move |req, mut stream| {
        let s = Arc::clone(&seen_c);
        async move {
            let path = req.path.clone();
            s.lock().unwrap().push(req);
            if path == "/slow-redir" {
                let _ = stream
                    .write_all(
                        b"HTTP/1.1 302 Found\r\nLocation: /slow-end\r\nContent-Length: 0\r\n\r\n",
                    )
                    .await;
            } else if path == "/slow-end" {
                // Hold the connection open without responding so the client's shared redirect
                // deadline always triggers deterministically without wall-clock sleeps.
                let mut sink = [0u8; 16];
                while matches!(stream.read(&mut sink).await, Ok(n) if n > 0) {}
            } else if path == "/ce-bomb" {
                let _ = stream
                    .write_all(
                        b"HTTP/1.1 200 OK\r\nContent-Encoding: br, br, br, br, br, br\r\nContent-Length: 0\r\n\r\n",
                    )
                    .await;
            } else if path == "/huge-redir" {
                let _ = stream
                    .write_all(
                        b"HTTP/1.1 302 Found\r\nLocation: /ok\r\nContent-Length: 99999999\r\n\r\n",
                    )
                    .await;
            } else {
                let _ = stream
                    .write_all(b"HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok")
                    .await;
            }
            let _ = stream.shutdown().await;
        }
    })
    .await;

    let client = Arc::new(GuardedHttpClient::new(
        Arc::clone(&resolver) as Arc<dyn TargetResolver>,
        Arc::clone(&policy),
        GuardedHttpClientConfig::default(),
    ));
    let base = format!("http://site.test:{}", addr.port());

    // Untrusted initial dispatch preserves headers on normalized context origin, strips on different port/origin.
    let same_origin_ctx = make_context(&format!("http://SITE.TEST.:{}", addr.port()), 10.0);
    let res_same = client
        .fetch(
            &FetchRequest::new(format!("{base}/ok"))
                .header("X-Site-Secret", "secret-val")
                .redirects(RedirectPolicy::Untrusted)
                .site_host("site.test")
                .with_certificate_info(true),
            &same_origin_ctx,
        )
        .await
        .unwrap();
    assert!(res_same.is_ok());
    assert!(res_same.certificate.is_none());
    assert_eq!(
        res_same.certificate_unavailable_reason.as_deref(),
        Some("not_https")
    );

    let diff_origin_ctx = make_context("http://site.test:1", 10.0);
    let res_diff = client
        .fetch(
            &FetchRequest::new(format!("{base}/ok"))
                .header("X-Site-Secret", "secret-val")
                .redirects(RedirectPolicy::Untrusted)
                .site_host("site.test"),
            &diff_origin_ctx,
        )
        .await
        .unwrap();
    assert!(res_diff.is_ok());
    {
        let reqs = seen.lock().unwrap();
        assert_eq!(reqs.len(), 2);
        assert_eq!(
            reqs[0].headers.get("x-site-secret").map(String::as_str),
            Some("secret-val")
        );
        assert!(!reqs[1].headers.contains_key("x-site-secret"));
    }

    // public_targets_only refuses private address even for site.test.
    let pub_only = client
        .fetch(
            &FetchRequest::new(format!("{base}/ok"))
                .redirects(RedirectPolicy::Untrusted)
                .public_targets_only(true),
            &make_context(&base, 10.0),
        )
        .await
        .unwrap();
    assert_eq!(
        pub_only.failure.as_ref().map(|f| f.kind),
        Some(FetchFailureKind::PrivateTarget)
    );

    // Oversized redirect retains Location on TooLarge when redirects are Off,
    // and follows directly from headers when redirects are enabled.
    let huge_off = client
        .fetch(
            &FetchRequest::new(format!("{base}/huge-redir"))
                .redirects(RedirectPolicy::Off)
                .max_wire_bytes(64),
            &make_context(&base, 10.0),
        )
        .await
        .unwrap();
    assert_eq!(
        huge_off.failure.as_ref().map(|f| f.kind),
        Some(FetchFailureKind::TooLarge)
    );
    assert_eq!(huge_off.header_line("location").as_deref(), Some("/ok"));

    let huge_follow = client
        .fetch(
            &FetchRequest::new(format!("{base}/huge-redir"))
                .redirects(RedirectPolicy::Operator)
                .max_wire_bytes(64),
            &make_context(&base, 10.0),
        )
        .await
        .unwrap();
    assert!(huge_follow.is_ok());
    assert_eq!(huge_follow.body, b"ok");

    // Excessive Content-Encoding decoder chaining (>5 layers) must be rejected before decoding.
    let ce_bomb = client
        .fetch(
            &FetchRequest::new(format!("{base}/ce-bomb")),
            &make_context(&base, 10.0),
        )
        .await
        .unwrap();
    assert_eq!(
        ce_bomb.failure.as_ref().map(|f| f.kind),
        Some(FetchFailureKind::Connect)
    );

    // Shared request ceiling across slow redirect chain (both ordinary and paced).
    let slow_ord = client
        .fetch(
            &FetchRequest::new(format!("{base}/slow-redir"))
                .redirects(RedirectPolicy::Operator)
                .timeout_seconds(0.05),
            &make_context(&base, 10.0),
        )
        .await
        .unwrap();
    assert_eq!(
        slow_ord.failure.as_ref().map(|f| f.kind),
        Some(FetchFailureKind::Timeout)
    );
    assert_eq!(slow_ord.transfers.len(), 1);

    let paced = PacedHttpClient::new(Arc::clone(&client), make_context(&base, 10.0), 0).unwrap();
    let slow_paced = paced
        .fetch(
            FetchRequest::new(format!("{base}/slow-redir"))
                .redirects(RedirectPolicy::Operator)
                .timeout_seconds(0.05),
        )
        .await
        .unwrap()
        .expect("redirect ceiling timeout must be Some(Timeout)");
    assert_eq!(
        slow_paced.failure.as_ref().map(|f| f.kind),
        Some(FetchFailureKind::Timeout)
    );
    assert_eq!(slow_paced.transfers.len(), 1);

    // Connection refused on unbound local port -> Connect(ConnectFailed).
    let unused_listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let closed_port = unused_listener.local_addr().unwrap().port();
    drop(unused_listener);
    let refused = client
        .fetch(
            &FetchRequest::new(format!("http://site.test:{closed_port}/")),
            &make_context(&base, 10.0),
        )
        .await
        .unwrap();
    let rf = refused.failure.as_ref().unwrap();
    assert_eq!(rf.kind, FetchFailureKind::Connect);
    assert_eq!(
        rf.connection_reason,
        Some(ConnectionFailureReason::ConnectFailed)
    );

    // GuardedTlsFetcher policy & endpoint validation.
    let tls_fetcher = GuardedTlsFetcher::new(resolver, policy, TlsFetchConfig::default());
    assert!(matches!(
        tls_fetcher.fetch("site.test", 0, Some("site.test")).await,
        Err(heptapod_http::TlsFetchError::InvalidEndpoint(_))
    ));
    assert!(matches!(
        tls_fetcher
            .fetch(
                "metadata.google.internal",
                443,
                Some("metadata.google.internal")
            )
            .await,
        Err(heptapod_http::TlsFetchError::PolicyRefused(_))
    ));
    assert!(matches!(
        tls_fetcher
            .fetch("site.test", 443, Some("other.test"))
            .await,
        Err(heptapod_http::TlsFetchError::PolicyRefused(_))
    ));

    handle.abort();
}

// =========================================================================
// Timing parity with PHP's Guzzle/cURL request
// =========================================================================

/// PHP's request on the wire (Guzzle with decode_content and no Accept-Encoding header, HTTP/1.1): Host plus the
/// public profile in cURL's title case, no encoding offer (servers would compress per request, inflating the measured
/// server time) and no Connection header; TLS offers only http/1.1 in ALPN.
#[tokio::test]
async fn requests_carry_php_headers_and_negotiate_http11() {
    const PHP_HEADER_NAMES: [&str; 4] = ["Accept", "Accept-Language", "Host", "User-Agent"];
    let policy = Arc::new(TargetAddressPolicy::from_embedded().unwrap());
    let resolver = FakeTargetResolver::new();
    resolver.respond_ips("fixtures.test", vec![IpAddr::V4(Ipv4Addr::LOCALHOST)]);

    let plain_seen = Arc::new(Mutex::new(Vec::<RecordedHttpRequest>::new()));
    let plain_record = Arc::clone(&plain_seen);
    let (plain_addr, plain_handle) = spawn_raw_http_server(move |req, mut stream| {
        plain_record.lock().unwrap().push(req);
        async move {
            let _ = stream
                .write_all(b"HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok")
                .await;
            let _ = stream.shutdown().await;
        }
    })
    .await;

    let cert_pem = std::fs::read(fixture_tls_path("valid.crt")).unwrap();
    let key_pem = std::fs::read(fixture_tls_path("valid.key")).unwrap();
    let certs: Vec<CertificateDer<'static>> = rustls_pemfile::certs(&mut Cursor::new(cert_pem))
        .collect::<Result<_, _>>()
        .unwrap();
    let key = rustls_pemfile::private_key(&mut Cursor::new(key_pem))
        .unwrap()
        .expect("private key");
    #[expect(deprecated, reason = "test server matches workspace ring provider")]
    let provider = Arc::new(rustls::crypto::ring::default_provider());
    let mut server_config = ServerConfig::builder_with_provider(provider)
        .with_safe_default_protocol_versions()
        .unwrap()
        .with_no_client_auth()
        .with_single_cert(certs, key)
        .unwrap();
    // The server prefers h2, so the client's offer decides the protocol.
    server_config.alpn_protocols = vec![b"h2".to_vec(), b"http/1.1".to_vec()];
    let acceptor = TlsAcceptor::from(Arc::new(server_config));
    let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let tls_addr = listener.local_addr().unwrap();
    let negotiated = Arc::new(Mutex::new(Vec::<Option<Vec<u8>>>::new()));
    let tls_seen = Arc::new(Mutex::new(Vec::<RecordedHttpRequest>::new()));
    let (negotiated_record, tls_record) = (Arc::clone(&negotiated), Arc::clone(&tls_seen));
    let tls_handle = tokio::spawn(async move {
        while let Ok((stream, _)) = listener.accept().await {
            let Ok(mut tls_stream) = acceptor.accept(stream).await else {
                continue;
            };
            negotiated_record
                .lock()
                .unwrap()
                .push(tls_stream.get_ref().1.alpn_protocol().map(<[u8]>::to_vec));
            if let Some(req) = read_http_request(&mut tls_stream).await {
                tls_record.lock().unwrap().push(req);
                let _ = tls_stream
                    .write_all(b"HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok")
                    .await;
            }
            let _ = tls_stream.shutdown().await;
        }
    });

    let client = GuardedHttpClient::new(
        resolver,
        policy,
        GuardedHttpClientConfig {
            version: "1.2.3".to_owned(),
            ca_file: Some(fixture_tls_path("ca.crt")),
        },
    );
    let header_names = |seen: &Mutex<Vec<RecordedHttpRequest>>| {
        let requests = seen.lock().unwrap();
        assert_eq!(requests.len(), 1);
        let mut names = requests[0].header_names.clone();
        names.sort_unstable();
        names
    };
    for (url, seen) in [
        (
            format!("http://fixtures.test:{}/", plain_addr.port()),
            &plain_seen,
        ),
        (
            format!("https://fixtures.test:{}/", tls_addr.port()),
            &tls_seen,
        ),
    ] {
        let result = client
            .fetch(&FetchRequest::new(&url), &make_context(&url, 10.0))
            .await
            .unwrap();
        assert!(result.is_ok(), "{url}: {:?}", result.failure);
        assert_eq!(header_names(seen), PHP_HEADER_NAMES, "{url}");
    }
    assert_eq!(
        negotiated.lock().unwrap().as_slice(),
        [Some(b"http/1.1".to_vec())]
    );

    plain_handle.abort();
    tls_handle.abort();
}

/// PHP times getaddrinfo alone. On a busy engine a lookup can wait for a free blocking thread first; that wait is not
/// DNS time and must not reach `namelookup_time`.
#[test]
fn dns_time_excludes_the_wait_for_a_blocking_thread() {
    let runtime = tokio::runtime::Builder::new_multi_thread()
        .worker_threads(1)
        .max_blocking_threads(1)
        .enable_all()
        .build()
        .unwrap();
    runtime.block_on(async {
        let (occupied_tx, occupied_rx) = std::sync::mpsc::channel();
        // Holds the only blocking thread, as other checks' lookups and file reads do.
        let occupant = tokio::task::spawn_blocking(move || {
            occupied_tx.send(()).unwrap();
            std::thread::sleep(Duration::from_millis(500));
        });
        occupied_rx.recv().unwrap();

        let queued_at = Instant::now();
        let resolution = SystemTargetResolver
            .resolve("localhost", None)
            .await
            .unwrap();
        assert!(queued_at.elapsed() >= Duration::from_millis(400));
        assert!(
            resolution.dns_seconds < 0.2,
            "dns_seconds {} includes the queue wait",
            resolution.dns_seconds
        );
        occupant.await.unwrap();
    });
}
