use std::net::{IpAddr, Ipv6Addr, SocketAddr};
use std::sync::Arc;
use std::time::{Duration, Instant};

use heptapod_core::FetchFailure;
use tokio::io::{AsyncRead, AsyncReadExt, AsyncWrite, AsyncWriteExt};
use tokio::net::TcpStream;
use tokio::time::{Instant as TokioInstant, timeout_at};

use crate::policy::{ResolveError, TargetAddressPolicy, TargetHost, TargetResolver};

pub const DEFAULT_WHOIS_PORT: u16 = 43;
pub const MAX_WHOIS_RESPONSE_BYTES: usize = 262_144;
pub const DEFAULT_WHOIS_TIMEOUT: Duration = Duration::from_secs(15);

#[derive(Debug, Clone, thiserror::Error)]
pub enum WhoisError {
    #[error("WHOIS requires a valid direct TCP registry destination: {0}")]
    InvalidDestination(String),
    #[error("WHOIS target refused by outbound policy")]
    PolicyRefused(Box<FetchFailure>),
    #[error("WHOIS target resolution failed: {0}")]
    DnsFailed(String),
    #[error("WHOIS operation timed out: {0}")]
    Timeout(String),
    #[error("WHOIS registry connection failed: {0}")]
    ConnectionFailed(String),
    #[error("WHOIS registry I/O failed: {0}")]
    IoFailed(String),
    #[error("WHOIS response exceeds 256 KiB")]
    ResponseTooLarge,
}

pub struct BoundedWhoisClient {
    resolver: Arc<dyn TargetResolver>,
    policy: Arc<TargetAddressPolicy>,
}

impl BoundedWhoisClient {
    pub fn new(resolver: Arc<dyn TargetResolver>, policy: Arc<TargetAddressPolicy>) -> Self {
        Self { resolver, policy }
    }

    pub async fn query(
        &self,
        server: &str,
        query: &str,
        timeout: Duration,
        query_format: Option<&str>,
    ) -> Result<String, WhoisError> {
        if timeout.is_zero() {
            return Err(WhoisError::Timeout(
                "WHOIS timeout must be positive".to_owned(),
            ));
        }

        let (raw_host, port) = parse_whois_endpoint(server)?;
        let deadline = Instant::now() + timeout;

        let host = TargetHost::normalize(&raw_host)
            .map_err(|err| WhoisError::InvalidDestination(err.to_string()))?;
        self.policy
            .assert_host_allowed(&host)
            .map_err(WhoisError::PolicyRefused)?;

        let resolution =
            self.resolver
                .resolve(&host, Some(deadline))
                .await
                .map_err(|err| match err {
                    ResolveError::Timeout => {
                        WhoisError::Timeout("WHOIS target resolution timed out".to_owned())
                    }
                    ResolveError::DnsFailed(msg) => WhoisError::DnsFailed(msg),
                })?;

        // WHOIS is strictly public-only: no operator intranet override applies.
        for &ip in &resolution.addresses {
            self.policy
                .assert_address_allowed(ip, false)
                .map_err(WhoisError::PolicyRefused)?;
        }

        let stream = connect_whois_tcp(&resolution.addresses, port, deadline).await?;
        let request_line = format_whois_query(query, query_format);

        execute_whois_session(stream, &request_line, deadline).await
    }
}

fn parse_whois_endpoint(server: &str) -> Result<(String, u16), WhoisError> {
    if server.is_empty()
        || server.contains("://")
        || server
            .bytes()
            .any(|b| b <= 0x20 || b == 0x7F || matches!(b, b'@' | b'/' | b'?' | b'#'))
    {
        return Err(WhoisError::InvalidDestination(
            "destination must be a direct host or host:port".to_owned(),
        ));
    }

    // Bare IPv6 address (e.g., 2001:4860::1) without brackets or port.
    if server.parse::<Ipv6Addr>().is_ok() {
        return Ok((server.to_owned(), DEFAULT_WHOIS_PORT));
    }

    // Bracketed IPv6: [addr] or [addr]:port.
    if let Some(rest) = server.strip_prefix('[') {
        let Some((addr, after)) = rest.split_once(']') else {
            return Err(WhoisError::InvalidDestination(
                "unclosed IPv6 bracket".to_owned(),
            ));
        };
        if addr.parse::<Ipv6Addr>().is_err() {
            return Err(WhoisError::InvalidDestination(
                "invalid IPv6 literal".to_owned(),
            ));
        }
        if after.is_empty() {
            return Ok((addr.to_owned(), DEFAULT_WHOIS_PORT));
        }
        let Some(port_str) = after.strip_prefix(':') else {
            return Err(WhoisError::InvalidDestination(
                "invalid port separator".to_owned(),
            ));
        };
        let port = parse_port(port_str)?;
        return Ok((addr.to_owned(), port));
    }

    if let Some((host, port_str)) = server.rsplit_once(':') {
        if host.is_empty() || host.contains(':') {
            return Err(WhoisError::InvalidDestination(
                "invalid host or port".to_owned(),
            ));
        }
        let port = parse_port(port_str)?;
        return Ok((host.to_owned(), port));
    }

    Ok((server.to_owned(), DEFAULT_WHOIS_PORT))
}

fn parse_port(port_str: &str) -> Result<u16, WhoisError> {
    let port: u16 = port_str
        .parse()
        .map_err(|_| WhoisError::InvalidDestination("invalid TCP port".to_owned()))?;
    if port == 0 {
        return Err(WhoisError::InvalidDestination(
            "TCP port must be >= 1".to_owned(),
        ));
    }
    Ok(port)
}

fn format_whois_query(query: &str, query_format: Option<&str>) -> String {
    match query_format {
        Some(fmt) => format!("{}\r\n", fmt.replacen("%s", query, 1)),
        None => format!("{query}\r\n"),
    }
}

async fn connect_whois_tcp(
    addresses: &[IpAddr],
    port: u16,
    deadline: Instant,
) -> Result<TcpStream, WhoisError> {
    let mut last_err = None;
    for &ip in addresses {
        if Instant::now() >= deadline {
            return Err(WhoisError::Timeout(
                "WHOIS registry connection timed out".to_owned(),
            ));
        }
        let addr = SocketAddr::new(ip, port);
        match timeout_at(TokioInstant::from_std(deadline), TcpStream::connect(addr)).await {
            Ok(Ok(stream)) => return Ok(stream),
            Ok(Err(err)) => last_err = Some(err.to_string()),
            Err(_) => {
                return Err(WhoisError::Timeout(
                    "WHOIS registry connection timed out".to_owned(),
                ));
            }
        }
    }
    Err(WhoisError::ConnectionFailed(
        last_err.unwrap_or_else(|| "no addresses available".to_owned()),
    ))
}

async fn execute_whois_session<S>(
    mut stream: S,
    request_line: &str,
    deadline: Instant,
) -> Result<String, WhoisError>
where
    S: AsyncRead + AsyncWrite + Unpin,
{
    let tokio_deadline = TokioInstant::from_std(deadline);
    timeout_at(tokio_deadline, stream.write_all(request_line.as_bytes()))
        .await
        .map_err(|_| WhoisError::Timeout("WHOIS query write timed out".to_owned()))?
        .map_err(|err| WhoisError::IoFailed(err.to_string()))?;

    let mut raw = Vec::new();
    let mut buf = [0u8; 8192];

    loop {
        if Instant::now() >= deadline {
            return Err(WhoisError::Timeout(
                "WHOIS registry read timed out".to_owned(),
            ));
        }
        let read_res = timeout_at(tokio_deadline, stream.read(&mut buf))
            .await
            .map_err(|_| WhoisError::Timeout("WHOIS registry read timed out".to_owned()))?;
        let n = read_res.map_err(|err| WhoisError::IoFailed(err.to_string()))?;
        if n == 0 {
            break;
        }
        if raw.len().saturating_add(n) > MAX_WHOIS_RESPONSE_BYTES {
            return Err(WhoisError::ResponseTooLarge);
        }
        raw.extend_from_slice(&buf[..n]);
    }

    match String::from_utf8(raw) {
        Ok(text) => Ok(text),
        Err(err) => {
            let bytes = err.into_bytes();
            let decoded: String = bytes.into_iter().map(char::from).collect();
            if decoded.len() > MAX_WHOIS_RESPONSE_BYTES {
                return Err(WhoisError::ResponseTooLarge);
            }
            Ok(decoded)
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use tokio::io::{AsyncReadExt, AsyncWriteExt, duplex};

    #[tokio::test]
    async fn decodes_utf8_and_iso8859_1_fallback() {
        let (client, mut server) = duplex(1024);
        let server_task = tokio::spawn(async move {
            let mut req = [0u8; 64];
            let n = server.read(&mut req).await.unwrap();
            assert_eq!(&req[..n], b"example.test\r\n");
            // "M\xFCnchen" in ISO-8859-1 (invalid UTF-8)
            server.write_all(b"City: M\xfcnchen\r\n").await.unwrap();
            server.shutdown().await.unwrap();
        });

        let out = execute_whois_session(
            client,
            "example.test\r\n",
            Instant::now() + Duration::from_secs(2),
        )
        .await
        .unwrap();
        server_task.await.unwrap();
        assert_eq!(out, "City: München\r\n");
    }

    #[tokio::test]
    async fn enforces_raw_256kib_cap() {
        let (client, mut server) = duplex(65_536);
        let server_task = tokio::spawn(async move {
            let mut req = [0u8; 64];
            let _ = server.read(&mut req).await;
            let chunk = vec![b'A'; 16_384];
            for _ in 0..20 {
                if server.write_all(&chunk).await.is_err() {
                    break;
                }
            }
        });

        let err = execute_whois_session(
            client,
            "big.test\r\n",
            Instant::now() + Duration::from_secs(2),
        )
        .await
        .unwrap_err();
        let _ = server_task.await;
        assert!(matches!(err, WhoisError::ResponseTooLarge));
    }

    #[tokio::test]
    async fn enforces_decoded_256kib_cap_for_iso8859_1() {
        let (client, mut server) = duplex(65_536);
        // 200 KiB of 0xFC (each expands to 2 UTF-8 bytes => 400 KiB > 256 KiB).
        let server_task = tokio::spawn(async move {
            let mut req = [0u8; 64];
            let _ = server.read(&mut req).await;
            let payload = vec![0xFCu8; 200_000];
            let _ = server.write_all(&payload).await;
            let _ = server.shutdown().await;
        });

        let err = execute_whois_session(
            client,
            "latin1.test\r\n",
            Instant::now() + Duration::from_secs(2),
        )
        .await
        .unwrap_err();
        let _ = server_task.await;
        assert!(matches!(err, WhoisError::ResponseTooLarge));
    }

    #[tokio::test]
    async fn enforces_monotonic_total_timeout_on_slow_drip() {
        let (client, mut server) = duplex(1024);
        let server_task = tokio::spawn(async move {
            let mut req = [0u8; 64];
            let _ = server.read(&mut req).await;
            for _ in 0..20 {
                tokio::time::sleep(Duration::from_millis(50)).await;
                if server.write_all(b"chunk\n").await.is_err() {
                    break;
                }
            }
        });

        let err = execute_whois_session(
            client,
            "drip.test\r\n",
            Instant::now() + Duration::from_millis(180),
        )
        .await
        .unwrap_err();
        server_task.abort();
        assert!(matches!(err, WhoisError::Timeout(_)));
    }
}
