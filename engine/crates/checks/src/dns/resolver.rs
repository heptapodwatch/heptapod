use std::collections::HashMap;
use std::net::{IpAddr, Ipv6Addr, SocketAddr};
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};

use heptapod_core::FetchFailure;
use heptapod_db::BoxFuture;
use heptapod_http::{ResolveError, TargetAddressPolicy, TargetHost, TargetResolver};
use hickory_proto::op::{Edns, Message, MessageType, OpCode, Query, ResponseCode};
use hickory_proto::rr::{DNSClass, Name, RData, Record, RecordType};
use serde_json::{Map, Value};
use tokio::net::UdpSocket;
use tokio::time::{Instant as TokioInstant, timeout_at};
use uuid::Uuid;

use crate::dns::model::{DNS_TYPES, DnsLookupResult, DnsRecordMap};

pub const DEFAULT_DNS_PORT: u16 = 53;
pub const SINGLE_QUERY_TIMEOUT: Duration = Duration::from_secs(5);
pub const ATTEMPT_TIMEOUT: Duration = Duration::from_secs(3);
pub const MAX_UDP_ATTEMPTS: usize = 2;
pub const MAX_SINGLE_RESPONSE_RAW_BYTES: usize = 131_072;
const EDNS_MAX_PAYLOAD: u16 = 4096;

#[derive(Debug, Clone, thiserror::Error)]
pub enum DnsResolveError {
    #[error("{0}")]
    Timeout(String),

    #[error("DNS resolver returned {0}.")]
    Status(String),

    #[error("DNS nameserver address is not public.")]
    NameserverRefused(Box<FetchFailure>),

    #[error("{0}")]
    Network(String),

    #[error("{0}")]
    InvalidArgument(String),
}

impl DnsResolveError {
    pub fn is_recoverable(&self) -> bool {
        matches!(self, Self::Timeout(_))
            || matches!(self, Self::Status(status) if status == "SERVFAIL")
    }

    pub fn is_timeout(&self) -> bool {
        matches!(self, Self::Timeout(_))
    }

    pub fn is_nameserver_refused(&self) -> bool {
        matches!(self, Self::NameserverRefused(_))
    }
}

pub trait DnsResolver: Send + Sync {
    fn resolve<'a>(
        &'a self,
        hostname: &'a str,
        record_type: &'a str,
        nameserver: Option<&'a str>,
    ) -> BoxFuture<'a, Result<DnsLookupResult, DnsResolveError>>;
}

pub struct HickoryDnsResolver {
    targets: Arc<dyn TargetResolver>,
    policy: Arc<TargetAddressPolicy>,
    configured_resolver: Option<String>,
    authoritative_port: u16,
    pinned: Mutex<HashMap<String, SocketAddr>>,
}

impl HickoryDnsResolver {
    pub fn new(
        targets: Arc<dyn TargetResolver>,
        policy: Arc<TargetAddressPolicy>,
        configured_resolver: Option<String>,
    ) -> Self {
        let configured_resolver = configured_resolver
            .map(|s| s.trim().to_owned())
            .filter(|s| !s.is_empty() && !s.eq_ignore_ascii_case("null"));
        Self {
            targets,
            policy,
            configured_resolver,
            authoritative_port: DEFAULT_DNS_PORT,
            pinned: Mutex::new(HashMap::new()),
        }
    }

    pub fn from_env(targets: Arc<dyn TargetResolver>, policy: Arc<TargetAddressPolicy>) -> Self {
        let resolver = std::env::var("DNS_RESOLVER").ok();
        Self::new(targets, policy, resolver)
    }

    pub fn with_authoritative_port(mut self, port: u16) -> Self {
        self.authoritative_port = port;
        self
    }

    async fn resolve_server_addr(
        &self,
        nameserver: Option<&str>,
    ) -> Result<SocketAddr, DnsResolveError> {
        match nameserver {
            None => self.recursive_server_addr().await,
            Some(ns) => self.authoritative_server_addr(ns).await,
        }
    }

    async fn recursive_server_addr(&self) -> Result<SocketAddr, DnsResolveError> {
        if let Some(ref configured) = self.configured_resolver {
            let (host, port) = parse_resolver_endpoint(configured)?;
            if let Ok(ip) = host.parse::<IpAddr>() {
                return Ok(SocketAddr::new(ip, port));
            }
            let normalized = TargetHost::normalize(&host).map_err(|_| {
                DnsResolveError::InvalidArgument("Invalid DNS nameserver.".to_owned())
            })?;
            // Operator-configured DNS_RESOLVER may resolve to a private container/fixture address.
            let resolution = self
                .targets
                .resolve(&normalized, Some(Instant::now() + ATTEMPT_TIMEOUT))
                .await
                .map_err(|err| match err {
                    ResolveError::Timeout => {
                        DnsResolveError::Timeout("DNS query timed out.".to_owned())
                    }
                    ResolveError::DnsFailed(_) => {
                        DnsResolveError::Network("Target DNS lookup failed.".to_owned())
                    }
                })?;
            let ip = pick_preferred_ip(&resolution.addresses)
                .ok_or_else(|| DnsResolveError::Network("Target DNS lookup failed.".to_owned()))?;
            return Ok(SocketAddr::new(ip, port));
        }

        let resolv_conf = std::fs::read_to_string("/etc/resolv.conf").unwrap_or_default();
        parse_resolv_conf_first(&resolv_conf)
            .map(|ip| SocketAddr::new(ip, DEFAULT_DNS_PORT))
            .ok_or_else(|| DnsResolveError::Network("DNS query failed.".to_owned()))
    }

    /// Resolves a discovered authoritative nameserver once per run and pins it to a public IP
    /// so rebinding cannot redirect subsequent queries.
    async fn authoritative_server_addr(
        &self,
        nameserver: &str,
    ) -> Result<SocketAddr, DnsResolveError> {
        if let Ok(guard) = self.pinned.lock()
            && let Some(&addr) = guard.get(nameserver)
        {
            return Ok(addr);
        }

        let host = TargetHost::normalize(nameserver)
            .map_err(|_| DnsResolveError::InvalidArgument("Invalid DNS nameserver.".to_owned()))?;

        self.policy
            .assert_host_allowed(&host)
            .map_err(DnsResolveError::NameserverRefused)?;

        let resolution = self
            .targets
            .resolve(&host, Some(Instant::now() + ATTEMPT_TIMEOUT))
            .await
            .map_err(|err| match err {
                ResolveError::Timeout => {
                    DnsResolveError::Timeout("DNS query timed out.".to_owned())
                }
                ResolveError::DnsFailed(_) => {
                    DnsResolveError::Network("Target DNS lookup failed.".to_owned())
                }
            })?;

        for &ip in &resolution.addresses {
            self.policy
                .assert_address_allowed(ip, false)
                .map_err(DnsResolveError::NameserverRefused)?;
        }

        let ip = pick_preferred_ip(&resolution.addresses)
            .ok_or_else(|| DnsResolveError::Network("Target DNS lookup failed.".to_owned()))?;
        let pinned_addr = SocketAddr::new(ip, self.authoritative_port);

        if let Ok(mut guard) = self.pinned.lock() {
            guard.insert(nameserver.to_owned(), pinned_addr);
        }

        Ok(pinned_addr)
    }
}

impl DnsResolver for HickoryDnsResolver {
    fn resolve<'a>(
        &'a self,
        hostname: &'a str,
        record_type: &'a str,
        nameserver: Option<&'a str>,
    ) -> BoxFuture<'a, Result<DnsLookupResult, DnsResolveError>> {
        Box::pin(async move {
            if !DNS_TYPES.contains(&record_type) && record_type != "SOA" {
                return Err(DnsResolveError::InvalidArgument(
                    "Unsupported DNS record type.".to_owned(),
                ));
            }
            let rtype = parse_record_type(record_type)?;
            let addr = self.resolve_server_addr(nameserver).await?;
            let require_authoritative = nameserver.is_some();

            let response = query_udp(addr, hostname, rtype).await?;
            parse_dns_response(
                &response,
                record_type,
                rtype,
                require_authoritative,
                nameserver,
            )
        })
    }
}

fn pick_preferred_ip(addresses: &[IpAddr]) -> Option<IpAddr> {
    addresses
        .iter()
        .copied()
        .find(IpAddr::is_ipv4)
        .or_else(|| addresses.first().copied())
}

pub fn parse_resolv_conf_first(contents: &str) -> Option<IpAddr> {
    for line in contents.lines() {
        let trimmed = line.trim();
        if trimmed.is_empty() || trimmed.starts_with('#') || trimmed.starts_with(';') {
            continue;
        }
        let mut parts = trimmed.split_whitespace();
        if parts.next() == Some("nameserver")
            && let Some(raw_ip) = parts.next()
            && let Ok(ip) = raw_ip.parse::<IpAddr>()
        {
            return Some(ip);
        }
    }
    None
}

pub fn parse_resolver_endpoint(raw: &str) -> Result<(String, u16), DnsResolveError> {
    let trimmed = raw.trim();
    if trimmed.is_empty()
        || !trimmed.bytes().all(|b| {
            b.is_ascii_alphanumeric() || matches!(b, b'.' | b':' | b'_' | b'-' | b'[' | b']')
        })
    {
        return Err(DnsResolveError::InvalidArgument(
            "Invalid DNS nameserver.".to_owned(),
        ));
    }

    if trimmed.parse::<Ipv6Addr>().is_ok() {
        return Ok((trimmed.to_owned(), DEFAULT_DNS_PORT));
    }

    if let Some(rest) = trimmed.strip_prefix('[') {
        let Some((addr, after)) = rest.split_once(']') else {
            return Err(DnsResolveError::InvalidArgument(
                "Invalid DNS nameserver.".to_owned(),
            ));
        };
        if addr.parse::<Ipv6Addr>().is_err() {
            return Err(DnsResolveError::InvalidArgument(
                "Invalid DNS nameserver.".to_owned(),
            ));
        }
        if after.is_empty() {
            return Ok((addr.to_owned(), DEFAULT_DNS_PORT));
        }
        let Some(port_str) = after.strip_prefix(':') else {
            return Err(DnsResolveError::InvalidArgument(
                "Invalid DNS nameserver.".to_owned(),
            ));
        };
        let port = parse_port(port_str)?;
        return Ok((addr.to_owned(), port));
    }

    if let Some((host, port_str)) = trimmed.rsplit_once(':') {
        if host.is_empty() || host.contains(':') {
            return Err(DnsResolveError::InvalidArgument(
                "Invalid DNS nameserver.".to_owned(),
            ));
        }
        let port = parse_port(port_str)?;
        return Ok((host.to_owned(), port));
    }

    Ok((trimmed.to_owned(), DEFAULT_DNS_PORT))
}

fn parse_port(port_str: &str) -> Result<u16, DnsResolveError> {
    let port: u16 = port_str
        .parse()
        .map_err(|_| DnsResolveError::InvalidArgument("Invalid DNS nameserver.".to_owned()))?;
    if port == 0 {
        return Err(DnsResolveError::InvalidArgument(
            "Invalid DNS nameserver.".to_owned(),
        ));
    }
    Ok(port)
}

fn parse_record_type(record_type: &str) -> Result<RecordType, DnsResolveError> {
    match record_type {
        "A" => Ok(RecordType::A),
        "AAAA" => Ok(RecordType::AAAA),
        "CNAME" => Ok(RecordType::CNAME),
        "MX" => Ok(RecordType::MX),
        "TXT" => Ok(RecordType::TXT),
        "NS" => Ok(RecordType::NS),
        "CAA" => Ok(RecordType::CAA),
        "SOA" => Ok(RecordType::SOA),
        _ => Err(DnsResolveError::InvalidArgument(
            "Unsupported DNS record type.".to_owned(),
        )),
    }
}

fn random_tx_id() -> u16 {
    let bytes = Uuid::new_v4().into_bytes();
    u16::from_be_bytes([bytes[0], bytes[1]])
}

async fn query_udp(
    addr: SocketAddr,
    hostname: &str,
    rtype: RecordType,
) -> Result<Message, DnsResolveError> {
    let fqdn = if hostname.ends_with('.') {
        hostname.to_owned()
    } else {
        format!("{hostname}.")
    };
    let name = Name::from_ascii(&fqdn)
        .map_err(|_| DnsResolveError::InvalidArgument("Invalid DNS hostname.".to_owned()))?;

    let overall_deadline = Instant::now() + SINGLE_QUERY_TIMEOUT;
    let bind_addr = if addr.is_ipv6() {
        "[::]:0"
    } else {
        "0.0.0.0:0"
    };

    for _attempt in 0..MAX_UDP_ATTEMPTS {
        let now = Instant::now();
        if now >= overall_deadline {
            return Err(DnsResolveError::Timeout(
                "DNS resolver did not respond.".to_owned(),
            ));
        }
        let attempt_deadline = overall_deadline.min(now + ATTEMPT_TIMEOUT);
        let tx_id = random_tx_id();

        let mut msg = Message::new(tx_id, MessageType::Query, OpCode::Query);
        msg.metadata.recursion_desired = true;
        msg.add_query(Query::query(name.clone(), rtype));
        let mut edns = Edns::new();
        edns.set_max_payload(EDNS_MAX_PAYLOAD);
        msg.set_edns(edns);

        let wire = msg
            .to_vec()
            .map_err(|_| DnsResolveError::Network("DNS query failed.".to_owned()))?;

        let socket = UdpSocket::bind(bind_addr)
            .await
            .map_err(|_| DnsResolveError::Network("DNS query failed.".to_owned()))?;
        socket
            .connect(addr)
            .await
            .map_err(|_| DnsResolveError::Network("DNS query failed.".to_owned()))?;
        socket
            .send(&wire)
            .await
            .map_err(|_| DnsResolveError::Network("DNS query failed.".to_owned()))?;

        let mut buf = vec![0u8; 65_535];
        let tokio_deadline = TokioInstant::from_std(attempt_deadline);

        loop {
            match timeout_at(tokio_deadline, socket.recv(&mut buf)).await {
                Ok(Ok(len)) => {
                    let parsed = Message::from_vec(&buf[..len]).map_err(|_| {
                        DnsResolveError::Network("Malformed DNS answer.".to_owned())
                    })?;
                    if parsed.id != tx_id || parsed.message_type != MessageType::Response {
                        continue;
                    }
                    if parsed.truncation
                        && let Ok(tcp_parsed) = query_tcp(addr, &wire, overall_deadline).await
                    {
                        return Ok(tcp_parsed);
                    }
                    return Ok(parsed);
                }
                Ok(Err(_)) => {
                    return Err(DnsResolveError::Network("DNS query failed.".to_owned()));
                }
                Err(_) => break,
            }
        }
    }

    Err(DnsResolveError::Timeout(
        "DNS resolver did not respond.".to_owned(),
    ))
}

async fn query_tcp(
    addr: SocketAddr,
    wire: &[u8],
    overall_deadline: Instant,
) -> Result<Message, DnsResolveError> {
    use tokio::io::{AsyncReadExt, AsyncWriteExt};
    let tokio_deadline = TokioInstant::from_std(overall_deadline);
    let mut stream = timeout_at(tokio_deadline, tokio::net::TcpStream::connect(addr))
        .await
        .map_err(|_| DnsResolveError::Timeout("DNS resolver did not respond.".to_owned()))?
        .map_err(|_| DnsResolveError::Network("DNS query failed.".to_owned()))?;

    let len_prefix = u16::try_from(wire.len())
        .map_err(|_| DnsResolveError::Network("DNS query failed.".to_owned()))?
        .to_be_bytes();
    timeout_at(tokio_deadline, async {
        stream.write_all(&len_prefix).await?;
        stream.write_all(wire).await?;
        let mut resp_len_buf = [0u8; 2];
        stream.read_exact(&mut resp_len_buf).await?;
        let resp_len = u16::from_be_bytes(resp_len_buf) as usize;
        let mut resp_buf = vec![0u8; resp_len];
        stream.read_exact(&mut resp_buf).await?;
        Ok::<Vec<u8>, std::io::Error>(resp_buf)
    })
    .await
    .map_err(|_| DnsResolveError::Timeout("DNS resolver did not respond.".to_owned()))?
    .map_err(|_| DnsResolveError::Network("DNS query failed.".to_owned()))
    .and_then(|resp_buf| {
        Message::from_vec(&resp_buf)
            .map_err(|_| DnsResolveError::Network("Malformed DNS answer.".to_owned()))
    })
}

pub fn parse_dns_response(
    response: &Message,
    expected_type_str: &str,
    expected_rtype: RecordType,
    require_authoritative: bool,
    nameserver: Option<&str>,
) -> Result<DnsLookupResult, DnsResolveError> {
    // Check TC before response code, matching CheckedDig.php.
    if response.truncation {
        return Err(DnsResolveError::Network(
            "DNS response was truncated.".to_owned(),
        ));
    }

    match response.response_code {
        ResponseCode::NoError | ResponseCode::NXDomain => {}
        ResponseCode::ServFail => return Err(DnsResolveError::Status("SERVFAIL".to_owned())),
        ResponseCode::Refused => return Err(DnsResolveError::Status("REFUSED".to_owned())),
        ResponseCode::FormErr => return Err(DnsResolveError::Status("FORMERR".to_owned())),
        ResponseCode::NotImp => return Err(DnsResolveError::Status("NOTIMP".to_owned())),
        _ => return Err(DnsResolveError::Status("an error status".to_owned())),
    }

    // Referrals and recursive replies are not observations from this zone's authority.
    if require_authoritative && !response.authoritative {
        return Err(DnsResolveError::Network(
            "DNS response is not authoritative.".to_owned(),
        ));
    }

    let mut records = Vec::new();
    let mut raw_lines = Vec::new();
    let mut raw_bytes = 0usize;

    for record in &response.answers {
        // A query for a type may also include the CNAME chain; its own query owns that set.
        if record.record_type() != expected_rtype {
            continue;
        }
        let (record_map, raw_line) = convert_record(record, expected_type_str)?;
        raw_bytes = raw_bytes.saturating_add(raw_line.len() + 1);
        if raw_bytes > MAX_SINGLE_RESPONSE_RAW_BYTES {
            return Err(DnsResolveError::Network(
                "DNS resolver output exceeded 128 KiB.".to_owned(),
            ));
        }
        records.push(record_map);
        raw_lines.push(raw_line);
    }

    Ok(DnsLookupResult {
        records,
        raw_lines,
        nameserver: nameserver.map(ToOwned::to_owned),
    })
}

fn convert_record(
    record: &Record,
    expected_type: &str,
) -> Result<(DnsRecordMap, String), DnsResolveError> {
    let host_fqdn = record.name.to_ascii();
    let host = host_fqdn.trim_end_matches('.').to_owned();
    let ttl = record.ttl;
    let class = match record.dns_class {
        DNSClass::IN => "IN".to_owned(),
        other => other.to_string(),
    };

    let mut map = Map::new();
    map.insert("host".to_owned(), Value::String(host));
    map.insert("ttl".to_owned(), Value::from(ttl));
    map.insert("class".to_owned(), Value::String(class.clone()));
    map.insert("type".to_owned(), Value::String(expected_type.to_owned()));

    let rdata_text = match &record.data {
        RData::A(a) if expected_type == "A" => {
            let ip = a.0.to_string();
            map.insert("ip".to_owned(), Value::String(ip.clone()));
            ip
        }
        RData::AAAA(aaaa) if expected_type == "AAAA" => {
            let ipv6 = aaaa.0.to_string().to_ascii_lowercase();
            map.insert("ipv6".to_owned(), Value::String(ipv6.clone()));
            ipv6
        }
        RData::CNAME(cname) if expected_type == "CNAME" => {
            let fqdn = cname.0.to_ascii();
            let target = fqdn.trim_end_matches('.').to_owned();
            map.insert("target".to_owned(), Value::String(target));
            fqdn
        }
        RData::NS(ns) if expected_type == "NS" => {
            let fqdn = ns.0.to_ascii();
            let target = fqdn.trim_end_matches('.').to_owned();
            map.insert("target".to_owned(), Value::String(target));
            fqdn
        }
        RData::MX(mx) if expected_type == "MX" => {
            let pri = mx.preference;
            let fqdn = mx.exchange.to_ascii();
            let target = fqdn.trim_end_matches('.').to_owned();
            map.insert("pri".to_owned(), Value::from(pri));
            map.insert("target".to_owned(), Value::String(target));
            format!("{pri} {fqdn}")
        }
        RData::TXT(txt) if expected_type == "TXT" => {
            let mut combined = String::new();
            let mut quoted_parts = Vec::with_capacity(txt.txt_data.len());
            for chunk in &txt.txt_data {
                let text = String::from_utf8_lossy(chunk);
                combined.push_str(&text);
                quoted_parts.push(format!("\"{}\"", text.replace('"', "\\\"")));
            }
            map.insert("txt".to_owned(), Value::String(combined));
            quoted_parts.join(" ")
        }
        RData::CAA(caa) if expected_type == "CAA" => {
            let flags = caa.flags();
            // hickory 0.26 keeps the wire case; 0.25 stored the known tags lowercase, so stored observations keep that.
            let tag = match caa.tag.to_ascii_lowercase().as_str() {
                known @ ("issue" | "issuewild" | "iodef") => known.to_owned(),
                _ => caa.tag.clone(),
            };
            let value = String::from_utf8_lossy(&caa.value).into_owned();
            map.insert("flags".to_owned(), Value::from(flags));
            map.insert("tag".to_owned(), Value::String(tag.clone()));
            map.insert("value".to_owned(), Value::String(value.clone()));
            format!("{flags} {tag} \"{value}\"")
        }
        RData::SOA(soa) if expected_type == "SOA" => {
            let mname_fqdn = soa.mname.to_ascii();
            let rname_fqdn = soa.rname.to_ascii();
            let mname = mname_fqdn.trim_end_matches('.').to_owned();
            let rname = rname_fqdn.trim_end_matches('.').to_owned();
            let serial = soa.serial;
            let refresh = soa.refresh;
            let retry = soa.retry;
            let expire = soa.expire;
            let minimum = soa.minimum;
            map.insert("mname".to_owned(), Value::String(mname));
            map.insert("rname".to_owned(), Value::String(rname));
            map.insert("serial".to_owned(), Value::from(serial));
            map.insert("refresh".to_owned(), Value::from(refresh));
            map.insert("retry".to_owned(), Value::from(retry));
            map.insert("expire".to_owned(), Value::from(expire));
            map.insert("minimum_ttl".to_owned(), Value::from(minimum));
            format!("{mname_fqdn} {rname_fqdn} {serial} {refresh} {retry} {expire} {minimum}")
        }
        _ => {
            return Err(DnsResolveError::Network("Malformed DNS answer.".to_owned()));
        }
    };

    // Match BIND dig's default 24-column owner-name tab alignment.
    let tabs = if host_fqdn.len() < 8 {
        "\t\t\t"
    } else if host_fqdn.len() < 16 {
        "\t\t"
    } else {
        "\t"
    };
    let raw_line = format!("{host_fqdn}{tabs}{ttl}\t{class}\t{expected_type}\t{rdata_text}");
    Ok((map, raw_line))
}
