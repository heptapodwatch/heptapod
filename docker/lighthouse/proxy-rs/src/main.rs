mod policy;

use base64::Engine;
use bytes::Bytes;
use http::{Request, Response, StatusCode};
use http_body_util::{BodyExt, Empty, Full};
use hyper::body::Incoming;
use hyper::server::conn::http1;
use hyper::service::service_fn;
use hyper_util::rt::TokioIo;
use rand::RngCore;
use serde::Deserialize;
use std::collections::HashMap;
use std::net::{IpAddr, SocketAddr};
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};
use tokio::net::{TcpListener, TcpStream};
use tokio::task::JoinHandle;

type BoxBody = http_body_util::combinators::BoxBody<Bytes, hyper::Error>;

fn full_body(s: &'static str) -> BoxBody {
    Full::new(Bytes::from_static(s.as_bytes()))
        .map_err(|never| match never {})
        .boxed()
}

fn empty_body() -> BoxBody {
    Empty::<Bytes>::new()
        .map_err(|never| match never {})
        .boxed()
}

fn percent_decode(input: &str) -> String {
    percent_encoding::percent_decode_str(input)
        .decode_utf8_lossy()
        .into_owned()
}

fn strip_hop_by_hop_headers(headers: &mut http::HeaderMap) {
    let mut connection_tokens: Vec<String> = Vec::new();
    for val in headers.get_all(http::header::CONNECTION) {
        if let Ok(s) = val.to_str() {
            for token in s.split(',') {
                let t = token.trim();
                if !t.is_empty() {
                    connection_tokens.push(t.to_ascii_lowercase());
                }
            }
        }
    }
    for name in connection_tokens {
        if let Ok(header_name) = http::header::HeaderName::from_bytes(name.as_bytes()) {
            headers.remove(&header_name);
        }
    }
    for name in [
        "connection",
        "proxy-connection",
        "keep-alive",
        "te",
        "trailer",
        "upgrade",
    ] {
        headers.remove(name);
    }
}

struct Scope {
    site_host: String,
    expires: Instant,
    initial_ips: Option<Vec<IpAddr>>,
    blocked_hosts: HashMap<String, bool>,
    blocked_classes: HashMap<String, String>,
    blocked_addresses: HashMap<String, String>,
    tasks: Vec<JoinHandle<()>>,
}

#[derive(Clone, Default)]
struct Broker {
    scopes: Arc<Mutex<HashMap<String, Scope>>>,
}

impl Broker {
    fn revoke(&self, token: &str) {
        let removed = self.scopes.lock().unwrap().remove(token);
        if let Some(scope) = removed {
            for handle in scope.tasks {
                handle.abort();
            }
        }
    }

    fn record_blocked(&self, token: &str, host: &str) {
        let mut scopes = self.scopes.lock().unwrap();
        let Some(s) = scopes.get_mut(token) else {
            return;
        };
        s.blocked_hosts.insert(host.to_string(), true);
        let mut class = "private_network";
        if policy::metadata_host(host) {
            class = "cloud_metadata";
        }
        if let Some(ip) = policy::parse_ip_literal(host) {
            class = policy::address_class(ip);
            s.blocked_addresses
                .insert(host.to_string(), policy::unmap_ip(ip).to_string());
        }
        s.blocked_classes
            .insert(host.to_string(), class.to_string());
    }
}

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
#[serde(rename_all = "camelCase")]
struct CreateScopeInput {
    site_host: String,
    #[allow(dead_code)]
    allow_private_external_targets: Option<bool>,
}

async fn handle_control(
    broker: Broker,
    req: Request<Incoming>,
) -> Result<Response<BoxBody>, hyper::Error> {
    let method = req.method().clone();
    let path = req.uri().path().to_string();
    let query = req.uri().query().unwrap_or("").to_string();

    if method == http::Method::GET && path.starts_with("/scopes/") {
        let token = path.trim_start_matches("/scopes/");
        let host_param = query
            .split('&')
            .filter_map(|kv| kv.split_once('='))
            .find(|(k, _)| *k == "host")
            .map(|(_, v)| percent_decode(v))
            .unwrap_or_default();

        let scopes = broker.scopes.lock().unwrap();
        let Some(s) = scopes.get(token) else {
            return Ok(Response::builder()
                .status(StatusCode::NOT_FOUND)
                .body(empty_body())
                .unwrap());
        };
        if Instant::now() > s.expires {
            return Ok(Response::builder()
                .status(StatusCode::NOT_FOUND)
                .body(empty_body())
                .unwrap());
        }

        let (blocked, class, address) = if !host_param.is_empty() {
            let Ok(normalized) = policy::normalize_host(&host_param) else {
                return Ok(Response::builder()
                    .status(StatusCode::BAD_REQUEST)
                    .body(full_body("invalid host"))
                    .unwrap());
            };
            (
                *s.blocked_hosts.get(&normalized).unwrap_or(&false),
                s.blocked_classes.get(&normalized).cloned().unwrap_or_default(),
                s.blocked_addresses.get(&normalized).cloned().unwrap_or_default(),
            )
        } else {
            (!s.blocked_hosts.is_empty(), String::new(), String::new())
        };

        let body = serde_json::json!({
            "blockedTarget": blocked,
            "targetClass": class,
            "targetAddress": address,
        })
        .to_string();

        return Ok(Response::builder()
            .status(StatusCode::OK)
            .header(http::header::CONTENT_TYPE, "application/json")
            .body(Full::new(Bytes::from(body)).map_err(|never| match never {}).boxed())
            .unwrap());
    }

    if method == http::Method::DELETE && path.starts_with("/scopes/") {
        let token = path.trim_start_matches("/scopes/");
        broker.revoke(token);
        return Ok(Response::builder()
            .status(StatusCode::NO_CONTENT)
            .body(empty_body())
            .unwrap());
    }

    if method != http::Method::POST || path != "/scopes" {
        return Ok(Response::builder()
            .status(StatusCode::NOT_FOUND)
            .body(empty_body())
            .unwrap());
    }

    let mut body = req.into_body();
    let mut body_bytes = Vec::new();
    while let Some(frame_res) = body.frame().await {
        let Ok(frame) = frame_res else {
            return Ok(Response::builder()
                .status(StatusCode::BAD_REQUEST)
                .body(full_body("invalid policy"))
                .unwrap());
        };
        if let Some(data) = frame.data_ref() {
            if body_bytes.len() + data.len() > 4096 {
                return Ok(Response::builder()
                    .status(StatusCode::BAD_REQUEST)
                    .body(full_body("invalid policy"))
                    .unwrap());
            }
            body_bytes.extend_from_slice(data);
        }
    }

    let Ok(input) = serde_json::from_slice::<CreateScopeInput>(&body_bytes) else {
        return Ok(Response::builder()
            .status(StatusCode::BAD_REQUEST)
            .body(full_body("invalid policy"))
            .unwrap());
    };

    let Ok(site_host) = policy::normalize_host(&input.site_host) else {
        return Ok(Response::builder()
            .status(StatusCode::BAD_REQUEST)
            .body(full_body("invalid host"))
            .unwrap());
    };

    let mut raw_token = [0u8; 32];
    rand::rng().fill_bytes(&mut raw_token);
    let token: String = raw_token.iter().map(|b| format!("{b:02x}")).collect();

    {
        let mut scopes = broker.scopes.lock().unwrap();
        scopes.insert(
            token.clone(),
            Scope {
                site_host,
                expires: Instant::now() + Duration::from_secs(160),
                initial_ips: None,
                blocked_hosts: HashMap::new(),
                blocked_classes: HashMap::new(),
                blocked_addresses: HashMap::new(),
                tasks: Vec::new(),
            },
        );
    }

    let broker_clone = broker.clone();
    let token_clone = token.clone();
    tokio::spawn(async move {
        tokio::time::sleep(Duration::from_secs(160)).await;
        broker_clone.revoke(&token_clone);
    });

    let resp_body = serde_json::json!({ "token": token }).to_string();
    Ok(Response::builder()
        .status(StatusCode::OK)
        .header(http::header::CONTENT_TYPE, "application/json")
        .body(Full::new(Bytes::from(resp_body)).map_err(|never| match never {}).boxed())
        .unwrap())
}

fn local_address(ip: IpAddr) -> Result<bool, std::io::Error> {
    if policy::is_unspecified_or_loopback(ip) {
        return Ok(true);
    }
    let unmapped = policy::unmap_ip(ip);
    for iface in if_addrs::get_if_addrs()? {
        if policy::unmap_ip(iface.ip()) == unmapped {
            return Ok(true);
        }
    }
    Ok(false)
}

async fn dial_validated(
    broker: &Broker,
    token: &str,
    host: &str,
    port: u16,
) -> Result<TcpStream, &'static str> {
    let host = policy::normalize_host(host)?;
    if policy::metadata_host(&host) {
        broker.record_blocked(token, &host);
        return Err("blocked metadata hostname");
    }

    let deadline = tokio::time::Instant::now() + Duration::from_secs(10);
    let addrs: Vec<SocketAddr> = tokio::time::timeout_at(
        deadline,
        tokio::net::lookup_host((host.as_str(), port)),
    )
    .await
    .map_err(|_| "resolution timeout")?
    .map_err(|_| "resolution failed")?
    .collect();
    if addrs.is_empty() {
        return Err("resolution failed");
    }
    let ips: Vec<IpAddr> = addrs.iter().map(|a| a.ip()).collect();
    validate_resolved_ips(broker, token, &host, port, &ips)?;

    let mut last_err = "connection failed";
    for addr in addrs {
        if let Ok(Ok(stream)) = tokio::time::timeout_at(deadline, TcpStream::connect(addr)).await {
            return Ok(stream);
        }
        last_err = "connection failed";
    }

    Err(last_err)
}

fn validate_resolved_ips(
    broker: &Broker,
    token: &str,
    host: &str,
    port: u16,
    ips: &[IpAddr],
) -> Result<(), &'static str> {
    let (site_host, initial_ips) = {
        let mut scopes = broker.scopes.lock().unwrap();
        let Some(s) = scopes.get_mut(token) else {
            return Err("revoked scope");
        };
        if Instant::now() > s.expires {
            return Err("expired scope");
        }
        if host == s.site_host && s.initial_ips.is_none() {
            s.initial_ips = Some(ips.to_vec());
        }
        (s.site_host.clone(), s.initial_ips.clone().unwrap_or_default())
    };

    for &ip in ips {
        let trusted_ip = initial_ips
            .iter()
            .any(|initial| policy::unmap_ip(*initial) == policy::unmap_ip(ip));
        if !policy::allowed_address(ip, host, &site_host)
            || (host == site_host && !policy::public_address(ip) && !trusted_ip)
        {
            broker.record_blocked(token, host);
            let mut scopes = broker.scopes.lock().unwrap();
            if let Some(s) = scopes.get_mut(token) {
                let mut class = policy::address_class(ip);
                if host == site_host
                    && !policy::public_address(ip)
                    && !trusted_ip
                    && class == "private_network"
                {
                    class = "changed_private";
                }
                s.blocked_classes.insert(host.to_string(), class.to_string());
                s.blocked_addresses
                    .insert(host.to_string(), policy::unmap_ip(ip).to_string());
            }
            return Err("blocked target");
        }

        if (port == 3128 || port == 3129)
            && local_address(ip).map_err(|_| "local address check failed")?
        {
            broker.record_blocked(token, host);
            return Err("blocked proxy listener");
        }
    }

    Ok(())
}

async fn handle_proxy(
    broker: Broker,
    mut req: Request<Incoming>,
) -> Result<Response<BoxBody>, hyper::Error> {
    if req.method() == http::Method::GET
        && req.uri().path() == "/health"
        && req.uri().scheme().is_none()
        && req.uri().authority().is_none()
    {
        return Ok(Response::builder()
            .status(StatusCode::OK)
            .body(full_body("up"))
            .unwrap());
    }

    let auth_header = req
        .headers()
        .get(http::header::PROXY_AUTHORIZATION)
        .and_then(|v| v.to_str().ok())
        .unwrap_or("");
    let encoded = auth_header.strip_prefix("Basic ").unwrap_or("");
    let Ok(decoded) = base64::engine::general_purpose::STANDARD.decode(encoded) else {
        return Ok(Response::builder()
            .status(StatusCode::PROXY_AUTHENTICATION_REQUIRED)
            .body(full_body("invalid scope"))
            .unwrap());
    };
    let Ok(creds) = std::str::from_utf8(&decoded) else {
        return Ok(Response::builder()
            .status(StatusCode::PROXY_AUTHENTICATION_REQUIRED)
            .body(full_body("invalid scope"))
            .unwrap());
    };
    let Some((user, token)) = creds.split_once(':') else {
        return Ok(Response::builder()
            .status(StatusCode::PROXY_AUTHENTICATION_REQUIRED)
            .body(full_body("invalid scope"))
            .unwrap());
    };
    if user != "run" {
        return Ok(Response::builder()
            .status(StatusCode::PROXY_AUTHENTICATION_REQUIRED)
            .body(full_body("invalid scope"))
            .unwrap());
    }
    let token = token.to_string();

    let site_host = {
        let scopes = broker.scopes.lock().unwrap();
        match scopes.get(&token) {
            Some(s) if Instant::now() < s.expires => s.site_host.clone(),
            _ => {
                return Ok(Response::builder()
                    .status(StatusCode::PROXY_AUTHENTICATION_REQUIRED)
                    .body(full_body("invalid scope"))
                    .unwrap());
            }
        }
    };

    req.headers_mut().remove(http::header::PROXY_AUTHORIZATION);

    let host_raw = req.uri().host().unwrap_or("").to_string();
    if let Ok(host) = policy::normalize_host(&host_raw) {
        let blocked_ip = policy::parse_ip_literal(&host)
            .is_some_and(|ip| !policy::allowed_address(ip, &host, &site_host));
        if policy::metadata_host(&host) || blocked_ip {
            broker.record_blocked(&token, &host);
            return Ok(Response::builder()
                .status(StatusCode::FORBIDDEN)
                .body(full_body("Blocked target"))
                .unwrap());
        }
    }

    if req.method() == http::Method::CONNECT {
        let port = req.uri().port_u16().unwrap_or(443);
        let stream = match dial_validated(&broker, &token, &host_raw, port).await {
            Ok(s) => s,
            Err(_) => {
                return Ok(Response::builder()
                    .status(StatusCode::BAD_GATEWAY)
                    .body(full_body("Proxy request failed"))
                    .unwrap());
            }
        };

        let mut scopes = broker.scopes.lock().unwrap();
        let Some(s) = scopes.get_mut(&token) else {
            return Ok(Response::builder()
                .status(StatusCode::BAD_GATEWAY)
                .body(full_body("Proxy request failed"))
                .unwrap());
        };
        if Instant::now() > s.expires {
            return Ok(Response::builder()
                .status(StatusCode::BAD_GATEWAY)
                .body(full_body("Proxy request failed"))
                .unwrap());
        }
        let handle = tokio::spawn(async move {
            if let Ok(upgraded) = hyper::upgrade::on(req).await {
                let mut upgraded = TokioIo::new(upgraded);
                let mut target = stream;
                let _ = tokio::time::timeout(
                    Duration::from_secs(165),
                    tokio::io::copy_bidirectional(&mut upgraded, &mut target),
                )
                .await;
            }
        });
        s.tasks.push(handle);

        return Ok(Response::builder()
            .status(StatusCode::OK)
            .body(empty_body())
            .unwrap());
    }

    // Plain HTTP proxy request
    let port = req.uri().port_u16().unwrap_or(80);
    let stream = match dial_validated(&broker, &token, &host_raw, port).await {
        Ok(s) => s,
        Err(_) => {
            return Ok(Response::builder()
                .status(StatusCode::BAD_GATEWAY)
                .body(full_body("Proxy request failed"))
                .unwrap());
        }
    };

    let io = TokioIo::new(stream);
    let Ok((mut sender, conn)) = hyper::client::conn::http1::handshake(io).await else {
        return Ok(Response::builder()
            .status(StatusCode::BAD_GATEWAY)
            .body(full_body("Proxy request failed"))
            .unwrap());
    };
    let conn_handle = tokio::spawn(async move {
        let _ = conn.await;
    });
    if let Some(s) = broker.scopes.lock().unwrap().get_mut(&token) {
        s.tasks.push(conn_handle);
    }

    let path_and_query = req
        .uri()
        .path_and_query()
        .map(|pq| pq.as_str())
        .unwrap_or("/");
    *req.uri_mut() = path_and_query.parse().unwrap_or_else(|_| "/".parse().unwrap());
    strip_hop_by_hop_headers(req.headers_mut());

    match sender.send_request(req).await {
        Ok(resp) => Ok(resp.map(|b| b.boxed())),
        Err(_) => Ok(Response::builder()
            .status(StatusCode::BAD_GATEWAY)
            .body(full_body("Proxy request failed"))
            .unwrap()),
    }
}

#[tokio::main]
async fn main() {
    let broker = Broker::default();

    let control_listener = TcpListener::bind("lighthouse-proxy-control:3129")
        .await
        .expect("failed to bind control listener");
    let proxy_listener = match TcpListener::bind("[::]:3128").await {
        Ok(l) => l,
        Err(_) => TcpListener::bind("0.0.0.0:3128")
            .await
            .expect("failed to bind proxy listener"),
    };

    let control_broker = broker.clone();
    tokio::spawn(async move {
        loop {
            let stream = match control_listener.accept().await {
                Ok((stream, _)) => stream,
                Err(_) => {
                    tokio::time::sleep(Duration::from_millis(10)).await;
                    continue;
                }
            };
            let b = control_broker.clone();
            tokio::spawn(async move {
                let _ = http1::Builder::new()
                    .timer(hyper_util::rt::TokioTimer::new())
                    .header_read_timeout(Duration::from_secs(5))
                    .serve_connection(
                        TokioIo::new(stream),
                        service_fn(move |req| handle_control(b.clone(), req)),
                    )
                    .await;
            });
        }
    });

    let proxy_broker = broker.clone();
    tokio::spawn(async move {
        loop {
            let stream = match proxy_listener.accept().await {
                Ok((stream, _)) => stream,
                Err(_) => {
                    tokio::time::sleep(Duration::from_millis(10)).await;
                    continue;
                }
            };
            let b = proxy_broker.clone();
            tokio::spawn(async move {
                let _ = http1::Builder::new()
                    .timer(hyper_util::rt::TokioTimer::new())
                    .header_read_timeout(Duration::from_secs(5))
                    .serve_connection(
                        TokioIo::new(stream),
                        service_fn(move |req| handle_proxy(b.clone(), req)),
                    )
                    .with_upgrades()
                    .await;
            });
        }
    });

    #[cfg(unix)]
    {
        let mut sigterm =
            tokio::signal::unix::signal(tokio::signal::unix::SignalKind::terminate())
                .expect("failed to install SIGTERM handler");
        tokio::select! {
            _ = tokio::signal::ctrl_c() => {}
            _ = sigterm.recv() => {}
        }
    }
    #[cfg(not(unix))]
    {
        let _ = tokio::signal::ctrl_c().await;
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use tokio::io::{AsyncReadExt, AsyncWriteExt};

    async fn spawn_test_servers() -> (SocketAddr, SocketAddr, Broker) {
        let broker = Broker::default();
        let control_listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let control_addr = control_listener.local_addr().unwrap();
        let proxy_listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let proxy_addr = proxy_listener.local_addr().unwrap();

        let cb = broker.clone();
        tokio::spawn(async move {
            while let Ok((stream, _)) = control_listener.accept().await {
                let b = cb.clone();
                tokio::spawn(async move {
                    let _ = http1::Builder::new()
                        .timer(hyper_util::rt::TokioTimer::new())
                        .header_read_timeout(Duration::from_secs(5))
                        .serve_connection(
                            TokioIo::new(stream),
                            service_fn(move |req| handle_control(b.clone(), req)),
                        )
                        .await;
                });
            }
        });

        let pb = broker.clone();
        tokio::spawn(async move {
            while let Ok((stream, _)) = proxy_listener.accept().await {
                let b = pb.clone();
                tokio::spawn(async move {
                    let _ = http1::Builder::new()
                        .timer(hyper_util::rt::TokioTimer::new())
                        .header_read_timeout(Duration::from_secs(5))
                        .serve_connection(
                            TokioIo::new(stream),
                            service_fn(move |req| handle_proxy(b.clone(), req)),
                        )
                        .with_upgrades()
                        .await;
                });
            }
        });

        (control_addr, proxy_addr, broker)
    }

    async fn raw_http(addr: SocketAddr, req: &str) -> String {
        let mut stream = TcpStream::connect(addr).await.unwrap();
        stream.write_all(req.as_bytes()).await.unwrap();
        stream.shutdown().await.unwrap();
        let mut buf = Vec::new();
        let _ = stream.read_to_end(&mut buf).await;
        String::from_utf8_lossy(&buf).into_owned()
    }

    #[tokio::test]
    async fn health_and_auth_and_legacy_flag() {
        let (control_addr, proxy_addr, _) = spawn_test_servers().await;

        let health = raw_http(proxy_addr, "GET /health HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n").await;
        assert!(health.starts_with("HTTP/1.1 200 OK"), "health failed: {health}");
        assert!(health.ends_with("up"));

        let unauth = raw_http(proxy_addr, "GET http://example.com/ HTTP/1.1\r\nHost: example.com\r\nConnection: close\r\n\r\n").await;
        assert!(unauth.starts_with("HTTP/1.1 407"), "expected 407: {unauth}");

        let body = r#"{"siteHost":"localhost","allowPrivateExternalTargets":true}"#;
        let create_req = format!(
            "POST /scopes HTTP/1.1\r\nHost: localhost\r\nContent-Type: application/json\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{}",
            body.len(),
            body
        );
        let create_resp = raw_http(control_addr, &create_req).await;
        assert!(create_resp.starts_with("HTTP/1.1 200 OK"), "create failed: {create_resp}");
        let json_part = create_resp.split("\r\n\r\n").nth(1).unwrap();
        let v: serde_json::Value = serde_json::from_str(json_part).unwrap();
        let token = v["token"].as_str().unwrap();

        let auth = base64::engine::general_purpose::STANDARD.encode(format!("run:{token}"));
        let blocked_req = format!(
            "GET http://0.0.0.0/ HTTP/1.1\r\nHost: 0.0.0.0\r\nProxy-Authorization: Basic {auth}\r\nConnection: close\r\n\r\n"
        );
        let blocked_resp = raw_http(proxy_addr, &blocked_req).await;
        assert!(blocked_resp.starts_with("HTTP/1.1 403"), "expected 403: {blocked_resp}");

        let verdict_req = format!(
            "GET /scopes/{token}?host=0.0.0.0 HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n"
        );
        let verdict_resp = raw_http(control_addr, &verdict_req).await;
        let verdict_json: serde_json::Value = serde_json::from_str(verdict_resp.split("\r\n\r\n").nth(1).unwrap()).unwrap();
        assert_eq!(verdict_json["blockedTarget"], true);

        let oversized = "x".repeat(5000);
        let big_req = format!(
            "POST /scopes HTTP/1.1\r\nHost: localhost\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{}",
            oversized.len(),
            oversized
        );
        let big_resp = raw_http(control_addr, &big_req).await;
        assert!(big_resp.starts_with("HTTP/1.1 400"), "expected 400: {big_resp}");
    }

    #[tokio::test]
    async fn revocation_closes_live_tunnel() {
        let (control_addr, proxy_addr, _) = spawn_test_servers().await;
        let target = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let target_port = target.local_addr().unwrap().port();
        tokio::spawn(async move {
            if let Ok((mut s, _)) = target.accept().await {
                let mut buf = [0u8; 16];
                let _ = s.read(&mut buf).await;
            }
        });

        let body = r#"{"siteHost":"127.0.0.1"}"#;
        let create_req = format!(
            "POST /scopes HTTP/1.1\r\nHost: localhost\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{}",
            body.len(),
            body
        );
        let create_resp = raw_http(control_addr, &create_req).await;
        let token = serde_json::from_str::<serde_json::Value>(create_resp.split("\r\n\r\n").nth(1).unwrap()).unwrap()["token"]
            .as_str()
            .unwrap()
            .to_string();

        let auth = base64::engine::general_purpose::STANDARD.encode(format!("run:{token}"));
        let mut tunnel = TcpStream::connect(proxy_addr).await.unwrap();
        let connect_req = format!(
            "CONNECT 127.0.0.1:{target_port} HTTP/1.1\r\nHost: 127.0.0.1:{target_port}\r\nProxy-Authorization: Basic {auth}\r\n\r\n"
        );
        tunnel.write_all(connect_req.as_bytes()).await.unwrap();
        let mut resp_buf = [0u8; 128];
        let n = tunnel.read(&mut resp_buf).await.unwrap();
        assert!(String::from_utf8_lossy(&resp_buf[..n]).starts_with("HTTP/1.1 200"));

        let del_req = format!("DELETE /scopes/{token} HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
        let del_resp = raw_http(control_addr, &del_req).await;
        assert!(del_resp.starts_with("HTTP/1.1 204"));

        let mut eof_buf = [0u8; 16];
        let read_res = tokio::time::timeout(Duration::from_secs(2), tunnel.read(&mut eof_buf)).await;
        assert!(matches!(read_res, Ok(Ok(0)) | Ok(Err(_))), "tunnel should close on revoke");
    }

    #[tokio::test]
    async fn connect_time_resolution_and_rebinding() {
        let (control_addr, _, broker) = spawn_test_servers().await;
        let body = r#"{"siteHost":"intranet.test"}"#;
        let create_req = format!(
            "POST /scopes HTTP/1.1\r\nHost: localhost\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{}",
            body.len(),
            body
        );
        let create_resp = raw_http(control_addr, &create_req).await;
        let token = serde_json::from_str::<serde_json::Value>(create_resp.split("\r\n\r\n").nth(1).unwrap()).unwrap()["token"]
            .as_str()
            .unwrap()
            .to_string();

        // First resolution pins intranet.test -> 10.0.0.1
        assert!(validate_resolved_ips(&broker, &token, "intranet.test", 443, &["10.0.0.1".parse().unwrap()]).is_ok());
        // Rebinding intranet.test -> 10.0.0.2 is rejected as changed_private
        assert_eq!(
            validate_resolved_ips(&broker, &token, "intranet.test", 443, &["10.0.0.2".parse().unwrap()]),
            Err("blocked target")
        );
        // Mixed public + private on another host is rejected
        assert_eq!(
            validate_resolved_ips(
                &broker,
                &token,
                "other.test",
                443,
                &["8.8.8.8".parse().unwrap(), "10.0.0.1".parse().unwrap()]
            ),
            Err("blocked target")
        );
        // Own listener port 3128/3129 on loopback is refused (with a fresh scope pinned to 127.0.0.1)
        let body2 = r#"{"siteHost":"localhost"}"#;
        let create_req2 = format!(
            "POST /scopes HTTP/1.1\r\nHost: localhost\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{}",
            body2.len(),
            body2
        );
        let create_resp2 = raw_http(control_addr, &create_req2).await;
        let token2 = serde_json::from_str::<serde_json::Value>(create_resp2.split("\r\n\r\n").nth(1).unwrap()).unwrap()["token"]
            .as_str()
            .unwrap()
            .to_string();
        assert_eq!(
            validate_resolved_ips(&broker, &token2, "localhost", 3128, &["127.0.0.1".parse().unwrap()]),
            Err("blocked proxy listener")
        );
    }
}
