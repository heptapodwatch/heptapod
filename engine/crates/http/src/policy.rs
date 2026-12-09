use std::collections::HashMap;
use std::future::Future;
use std::net::{IpAddr, Ipv4Addr, Ipv6Addr, ToSocketAddrs};
use std::pin::Pin;
use std::sync::Mutex;
use std::time::Instant;

use heptapod_core::{FetchFailure, FetchFailureKind};
use serde::Deserialize;
use tokio::time::{Instant as TokioInstant, timeout_at};

const EMBEDDED_METADATA_JSON: &str = include_str!("../../../../config/outbound-metadata.json");
const CLOUD_METADATA_IPV4: Ipv4Addr = Ipv4Addr::new(169, 254, 169, 254);

#[derive(Debug, Clone, thiserror::Error)]
pub enum PolicyError {
    #[error("invalid target hostname: {0}")]
    InvalidHost(String),
    #[error("target requires an absolute HTTP(S) URL: {0}")]
    InvalidUrl(String),
    #[error("invalid outbound metadata configuration: {0}")]
    InvalidMetadataConfig(String),
}

#[derive(Debug, Clone, thiserror::Error)]
pub enum ResolveError {
    #[error("target DNS lookup failed: {0}")]
    DnsFailed(String),
    #[error("target DNS lookup timed out")]
    Timeout,
}

#[derive(Debug, Clone, thiserror::Error)]
pub enum ScopeError {
    #[error(transparent)]
    Resolve(#[from] ResolveError),
    #[error("target refused by outbound policy")]
    PolicyRefused(Box<FetchFailure>),
}

#[derive(Debug, Clone, PartialEq)]
pub struct TargetResolution {
    pub addresses: Vec<IpAddr>,
    pub dns_seconds: f64,
}

pub type ResolveFuture<'a> =
    Pin<Box<dyn Future<Output = Result<TargetResolution, ResolveError>> + Send + 'a>>;

pub trait TargetResolver: Send + Sync {
    fn resolve<'a>(&'a self, host: &'a str, deadline: Option<Instant>) -> ResolveFuture<'a>;
}

#[derive(Debug, Default, Clone, Copy)]
pub struct SystemTargetResolver;

impl SystemTargetResolver {
    pub const fn new() -> Self {
        Self
    }
}

impl TargetResolver for SystemTargetResolver {
    fn resolve<'a>(&'a self, host: &'a str, deadline: Option<Instant>) -> ResolveFuture<'a> {
        let host = host.to_owned();
        Box::pin(async move {
            if let Some(limit) = deadline
                && Instant::now() >= limit
            {
                return Err(ResolveError::Timeout);
            }

            if let Ok(normalized) = TargetHost::normalize(&host)
                && let Ok(ip) = normalized.parse::<IpAddr>()
            {
                return Ok(TargetResolution {
                    addresses: vec![ip],
                    dns_seconds: 0.0,
                });
            }

            let lookup_host = host.clone();
            let task = tokio::task::spawn_blocking(move || {
                // Timed around getaddrinfo alone, as PHP times its lookup: a wait for a blocking thread or for the
                // runtime to resume this task is not DNS time.
                let started = Instant::now();
                // getaddrinfo honours system NSS (/etc/hosts as well as DNS).
                let addrs = (lookup_host.as_str(), 0u16)
                    .to_socket_addrs()
                    .map_err(|err| ResolveError::DnsFailed(err.to_string()))?;
                let dns_seconds = started.elapsed().as_secs_f64();
                let mut deduped = Vec::new();
                for socket_addr in addrs {
                    let ip = socket_addr.ip();
                    if !deduped.contains(&ip) {
                        deduped.push(ip);
                    }
                }
                if deduped.is_empty() {
                    return Err(ResolveError::DnsFailed(
                        "target lookup returned no addresses".to_owned(),
                    ));
                }
                Ok(TargetResolution {
                    addresses: deduped,
                    dns_seconds,
                })
            });

            let resolution = if let Some(limit) = deadline {
                let tokio_deadline = TokioInstant::from_std(limit);
                match timeout_at(tokio_deadline, task).await {
                    Ok(joined) => {
                        joined.map_err(|err| ResolveError::DnsFailed(err.to_string()))??
                    }
                    Err(_) => return Err(ResolveError::Timeout),
                }
            } else {
                task.await
                    .map_err(|err| ResolveError::DnsFailed(err.to_string()))??
            };

            if let Some(limit) = deadline
                && Instant::now() >= limit
            {
                return Err(ResolveError::Timeout);
            }

            Ok(resolution)
        })
    }
}

pub struct TargetHost;

impl TargetHost {
    pub fn normalize(host: &str) -> Result<String, PolicyError> {
        let stripped = host.trim_end_matches('.');
        let unbracketed =
            if let Some(inner) = stripped.strip_prefix('[').and_then(|s| s.strip_suffix(']')) {
                inner
            } else {
                stripped
            };
        let trimmed = unbracketed.trim_end_matches('.');

        if trimmed.is_empty() {
            return Err(PolicyError::InvalidHost("empty hostname".to_owned()));
        }

        if trimmed.bytes().any(|b| {
            b <= 0x20
                || b == 0x7F
                || matches!(b, b'%' | b'/' | b'\\' | b'?' | b'#' | b'@' | b'[' | b']')
        }) {
            return Err(PolicyError::InvalidHost(
                "hostname contains forbidden characters or zone identifier".to_owned(),
            ));
        }

        if let Ok(ip) = trimmed.parse::<IpAddr>() {
            return Ok(ip.to_string());
        }

        if let Some(ipv4) = parse_inet_aton(trimmed) {
            return Ok(ipv4.to_string());
        }

        if trimmed.contains(':') {
            return Err(PolicyError::InvalidHost(
                "invalid IPv6 literal or unexpected port separator".to_owned(),
            ));
        }

        let ascii = idna::domain_to_ascii(trimmed)
            .map_err(|_| PolicyError::InvalidHost("IDNA conversion failed".to_owned()))?;
        let ascii = ascii.trim_end_matches('.').to_ascii_lowercase();

        if ascii.is_empty()
            || ascii.starts_with('.')
            || ascii.contains("..")
            || ascii
                .bytes()
                .any(|b| b <= 0x20 || b == 0x7F || matches!(b, b'%' | b'/' | b'\\' | b':'))
        {
            return Err(PolicyError::InvalidHost(
                "invalid normalized hostname".to_owned(),
            ));
        }

        // Re-check numeric forms after UTS#46 mapping (e.g., fullwidth digits).
        if let Ok(ip) = ascii.parse::<IpAddr>() {
            return Ok(ip.to_string());
        }
        if let Some(ipv4) = parse_inet_aton(&ascii) {
            return Ok(ipv4.to_string());
        }

        Ok(ascii)
    }

    pub fn from_url(raw_url: &str) -> Result<String, PolicyError> {
        let parsed =
            url::Url::parse(raw_url).map_err(|err| PolicyError::InvalidUrl(err.to_string()))?;
        if !matches!(parsed.scheme(), "http" | "https") {
            return Err(PolicyError::InvalidUrl(
                "only http and https schemes are supported".to_owned(),
            ));
        }
        let host = parsed
            .host_str()
            .ok_or_else(|| PolicyError::InvalidUrl("URL is missing a host".to_owned()))?;
        Self::normalize(host)
    }
}

fn parse_inet_aton(input: &str) -> Option<Ipv4Addr> {
    if input.is_empty() || input.contains(':') {
        return None;
    }
    let parts: Vec<&str> = input.split('.').collect();
    if parts.is_empty() || parts.len() > 4 {
        return None;
    }

    let mut values = Vec::with_capacity(parts.len());
    for part in parts {
        values.push(parse_inet_aton_part(part)?);
    }

    let combined = match values.as_slice() {
        [a] => *a,
        [a, b] if *a <= 0xff && *b <= 0x00ff_ffff => (*a << 24) | *b,
        [a, b, c] if *a <= 0xff && *b <= 0xff && *c <= 0xffff => (*a << 24) | (*b << 16) | *c,
        [a, b, c, d] if *a <= 0xff && *b <= 0xff && *c <= 0xff && *d <= 0xff => {
            (*a << 24) | (*b << 16) | (*c << 8) | *d
        }
        _ => return None,
    };

    Some(Ipv4Addr::from(combined))
}

fn parse_inet_aton_part(part: &str) -> Option<u32> {
    if part.is_empty() {
        return None;
    }
    if let Some(hex) = part.strip_prefix("0x").or_else(|| part.strip_prefix("0X")) {
        if hex.is_empty() || !hex.bytes().all(|b| b.is_ascii_hexdigit()) {
            return None;
        }
        return u32::from_str_radix(hex, 16).ok();
    }
    if part.starts_with('0') && part.len() > 1 {
        if !part.bytes().all(|b| matches!(b, b'0'..=b'7')) {
            return None;
        }
        return u32::from_str_radix(part, 8).ok();
    }
    if !part.bytes().all(|b| b.is_ascii_digit()) {
        return None;
    }
    part.parse::<u32>().ok()
}

#[derive(Debug, Deserialize)]
#[serde(deny_unknown_fields)]
struct MetadataTargetsJson {
    hosts: Vec<String>,
    addresses: Vec<String>,
}

#[derive(Debug, Clone)]
pub struct TargetAddressPolicy {
    metadata_hosts: Vec<String>,
    metadata_addresses: Vec<IpAddr>,
}

impl TargetAddressPolicy {
    pub fn from_embedded() -> Result<Self, PolicyError> {
        Self::from_json(EMBEDDED_METADATA_JSON)
    }

    pub fn from_json(json: &str) -> Result<Self, PolicyError> {
        let parsed: MetadataTargetsJson = serde_json::from_str(json)
            .map_err(|err| PolicyError::InvalidMetadataConfig(err.to_string()))?;

        if parsed.hosts.is_empty() || parsed.addresses.is_empty() {
            return Err(PolicyError::InvalidMetadataConfig(
                "outbound metadata policy requires nonempty target lists".to_owned(),
            ));
        }

        let mut metadata_hosts = Vec::with_capacity(parsed.hosts.len());
        for host in parsed.hosts {
            let normalized = TargetHost::normalize(&host)?;
            if normalized != host {
                return Err(PolicyError::InvalidMetadataConfig(format!(
                    "metadata hostname must already be normalized: {host}"
                )));
            }
            metadata_hosts.push(normalized);
        }

        let mut metadata_addresses = Vec::with_capacity(parsed.addresses.len());
        for raw_addr in parsed.addresses {
            if raw_addr.contains('%') {
                return Err(PolicyError::InvalidMetadataConfig(
                    "metadata address cannot contain a zone identifier".to_owned(),
                ));
            }
            let ip: IpAddr = raw_addr.parse().map_err(|_| {
                PolicyError::InvalidMetadataConfig(format!("invalid metadata IP: {raw_addr}"))
            })?;
            metadata_addresses.push(Self::unmap(ip));
        }

        Ok(Self {
            metadata_hosts,
            metadata_addresses,
        })
    }

    pub fn metadata_hosts(&self) -> &[String] {
        &self.metadata_hosts
    }

    pub fn metadata_addresses(&self) -> &[IpAddr] {
        &self.metadata_addresses
    }

    pub fn is_metadata_host(&self, normalized_host: &str) -> bool {
        self.metadata_hosts.iter().any(|h| h == normalized_host)
    }

    /// Unmaps only IPv4-mapped IPv6 addresses (`::ffff:0:0/96`) to their embedded IPv4 address.
    pub const fn unmap(ip: IpAddr) -> IpAddr {
        match ip {
            IpAddr::V4(v4) => IpAddr::V4(v4),
            IpAddr::V6(v6) => match v6.to_ipv4_mapped() {
                Some(v4) => IpAddr::V4(v4),
                None => IpAddr::V6(v6),
            },
        }
    }

    /// Returns true if the address uses an IPv6 translation/tunnel prefix that can conceal private IPv4 targets.
    pub const fn is_translated(ip: IpAddr) -> bool {
        match ip {
            IpAddr::V4(_) => false,
            IpAddr::V6(v6) => {
                let s = v6.segments();
                // 64:ff9b::/96 (NAT64 well-known prefix)
                let nat64_well_known = s[0] == 0x0064
                    && s[1] == 0xff9b
                    && s[2] == 0
                    && s[3] == 0
                    && s[4] == 0
                    && s[5] == 0;
                // 64:ff9b:1::/48 (NAT64 local-use prefix)
                let nat64_local = s[0] == 0x0064 && s[1] == 0xff9b && s[2] == 0x0001;
                // 2002::/16 (6to4)
                let six_to_four = s[0] == 0x2002;
                nat64_well_known || nat64_local || six_to_four
            }
        }
    }

    pub const fn is_link_local(ip: IpAddr) -> bool {
        match Self::unmap(ip) {
            IpAddr::V4(v4) => {
                let o = v4.octets();
                o[0] == 169 && o[1] == 254
            }
            IpAddr::V6(v6) => {
                let s = v6.segments();
                (s[0] & 0xffc0) == 0xfe80
            }
        }
    }

    pub fn is_metadata_address(&self, ip: IpAddr) -> bool {
        let canonical = Self::unmap(ip);
        canonical == IpAddr::V4(CLOUD_METADATA_IPV4) || self.metadata_addresses.contains(&canonical)
    }

    /// Matches PHP 8.5 `FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE`
    /// plus translation exclusions. Never uses `IpAddr::is_global()`.
    pub const fn is_public(ip: IpAddr) -> bool {
        if Self::is_translated(ip) {
            return false;
        }
        match Self::unmap(ip) {
            IpAddr::V4(v4) => !is_denied_ipv4(v4),
            IpAddr::V6(v6) => !is_denied_ipv6(v6),
        }
    }

    pub fn address_class(&self, ip: IpAddr) -> &'static str {
        if self.is_metadata_address(ip) {
            "cloud_metadata"
        } else if Self::is_link_local(ip) {
            "link_local"
        } else if Self::is_translated(ip) {
            "translation"
        } else {
            "private_network"
        }
    }

    pub fn assert_host_allowed(&self, normalized_host: &str) -> Result<(), Box<FetchFailure>> {
        if self.is_metadata_host(normalized_host) {
            let mut failure = FetchFailure::new(FetchFailureKind::PrivateTarget);
            failure.target_class = Some("cloud_metadata".to_owned());
            return Err(Box::new(failure));
        }
        Ok(())
    }

    pub fn assert_address_allowed(
        &self,
        ip: IpAddr,
        permits_private: bool,
    ) -> Result<(), Box<FetchFailure>> {
        let canonical = Self::unmap(ip);
        let metadata = self.is_metadata_address(ip);
        let link_local = Self::is_link_local(ip);
        let translated = Self::is_translated(ip);

        if metadata || link_local || translated || (!permits_private && !Self::is_public(ip)) {
            let mut failure = FetchFailure::new(FetchFailureKind::PrivateTarget);
            failure.target_address = Some(canonical.to_string());
            failure.target_class = Some(self.address_class(ip).to_owned());
            return Err(Box::new(failure));
        }

        Ok(())
    }

    pub fn assert_private_address(&self, ip: IpAddr) -> Result<(), Box<FetchFailure>> {
        let canonical = Self::unmap(ip);
        if Self::is_public(ip) {
            let mut failure = FetchFailure::new(FetchFailureKind::PrivateTarget);
            failure.target_address = Some(canonical.to_string());
            failure.target_class = Some("unsupported_scheme".to_owned());
            return Err(Box::new(failure));
        }
        Ok(())
    }
}

const fn is_denied_ipv4(v4: Ipv4Addr) -> bool {
    let [a, b, c, _] = v4.octets();
    // 0.0.0.0/8
    a == 0
        // 10.0.0.0/8
        || a == 10
        // 100.64.0.0/10
        || (a == 100 && (b & 0xc0) == 64)
        // 127.0.0.0/8
        || a == 127
        // 169.254.0.0/16
        || (a == 169 && b == 254)
        // 172.16.0.0/12
        || (a == 172 && (b & 0xf0) == 16)
        // 192.0.0.0/24
        || (a == 192 && b == 0 && c == 0)
        // 192.0.2.0/24
        || (a == 192 && b == 0 && c == 2)
        // 192.168.0.0/16
        || (a == 192 && b == 168)
        // 198.18.0.0/15
        || (a == 198 && (b & 0xfe) == 18)
        // 198.51.100.0/24
        || (a == 198 && b == 51 && c == 100)
        // 203.0.113.0/24
        || (a == 203 && b == 0 && c == 113)
        // 240.0.0.0/4
        || (a & 0xf0) == 240
}

const fn is_denied_ipv6(v6: Ipv6Addr) -> bool {
    let s = v6.segments();
    let bits = v6.to_bits();
    // ::/128 or ::1/128
    bits == 0
        || bits == 1
        // 100::/64
        || (s[0] == 0x0100 && s[1] == 0 && s[2] == 0 && s[3] == 0)
        // 2001::/23
        || (s[0] == 0x2001 && (s[1] & 0xfe00) == 0)
        // 2001:db8::/32
        || (s[0] == 0x2001 && s[1] == 0x0db8)
        // fc00::/7
        || (s[0] & 0xfe00) == 0xfc00
        // fe80::/10
        || (s[0] & 0xffc0) == 0xfe80
}

#[derive(Debug, Default)]
struct ScopeState {
    /// Positive-only DNS cache for the check execution; failures are never cached.
    cached: HashMap<String, Vec<IpAddr>>,
    /// First-resolution addresses recorded for the operator site host.
    initial_addresses: HashMap<String, Vec<IpAddr>>,
}

/// Per-execution positive DNS pin cache and first-resolution trust tracker.
#[derive(Debug, Default)]
pub struct TargetAddressScope {
    state: Mutex<ScopeState>,
}

impl TargetAddressScope {
    pub fn new() -> Self {
        Self::default()
    }

    pub fn initial_addresses(&self, normalized_host: &str) -> Option<Vec<IpAddr>> {
        self.state
            .lock()
            .ok()
            .and_then(|s| s.initial_addresses.get(normalized_host).cloned())
    }

    /// Resolves `normalized_host` once per execution (positive-only cache), records `site_host`'s
    /// first resolution, and verifies every resolved address against `policy`.
    pub async fn resolve_and_verify(
        &self,
        normalized_host: &str,
        site_host: Option<&str>,
        public_targets_only: bool,
        resolver: &dyn TargetResolver,
        policy: &TargetAddressPolicy,
        deadline: Option<Instant>,
    ) -> Result<TargetResolution, ScopeError> {
        let cached = self
            .state
            .lock()
            .ok()
            .and_then(|s| s.cached.get(normalized_host).cloned());

        let resolution = match cached {
            Some(addresses) => TargetResolution {
                addresses,
                dns_seconds: 0.0,
            },
            None => {
                let fresh = resolver.resolve(normalized_host, deadline).await?;
                if let Ok(mut guard) = self.state.lock() {
                    guard
                        .cached
                        .entry(normalized_host.to_owned())
                        .or_insert_with(|| fresh.addresses.clone());
                }
                fresh
            }
        };

        self.verify_addresses(
            normalized_host,
            &resolution.addresses,
            site_host,
            public_targets_only,
            policy,
        )
        .map_err(ScopeError::PolicyRefused)?;

        Ok(resolution)
    }

    /// Resolves `normalized_host` without reading the execution cache, enforcing first-resolution
    /// trust and `changed_private` if `site_host` rebinds to a different private address.
    pub async fn resolve_uncached_and_verify(
        &self,
        normalized_host: &str,
        site_host: Option<&str>,
        public_targets_only: bool,
        resolver: &dyn TargetResolver,
        policy: &TargetAddressPolicy,
        deadline: Option<Instant>,
    ) -> Result<TargetResolution, ScopeError> {
        let fresh = resolver.resolve(normalized_host, deadline).await?;
        self.verify_addresses(
            normalized_host,
            &fresh.addresses,
            site_host,
            public_targets_only,
            policy,
        )
        .map_err(ScopeError::PolicyRefused)?;
        Ok(fresh)
    }

    /// Verifies every address in `addresses` against `policy` and records `site_host`'s first
    /// resolution if not yet captured.
    pub fn verify_addresses(
        &self,
        normalized_host: &str,
        addresses: &[IpAddr],
        site_host: Option<&str>,
        public_targets_only: bool,
        policy: &TargetAddressPolicy,
    ) -> Result<(), Box<FetchFailure>> {
        let is_site_host = site_host == Some(normalized_host);
        let initial_for_site: Vec<IpAddr> = if is_site_host {
            if let Ok(mut guard) = self.state.lock() {
                guard
                    .initial_addresses
                    .entry(normalized_host.to_owned())
                    .or_insert_with(|| addresses.to_vec())
                    .clone()
            } else {
                addresses.to_vec()
            }
        } else {
            Vec::new()
        };

        for &ip in addresses {
            let unmapped = TargetAddressPolicy::unmap(ip);
            let trusted_initial = is_site_host
                && initial_for_site
                    .iter()
                    .any(|&init| TargetAddressPolicy::unmap(init) == unmapped);
            let permits_private = !public_targets_only && is_site_host && trusted_initial;

            if let Err(mut failure) = policy.assert_address_allowed(ip, permits_private) {
                if !public_targets_only
                    && is_site_host
                    && !trusted_initial
                    && failure.target_class.as_deref() == Some("private_network")
                {
                    failure.target_class = Some("changed_private".to_owned());
                }
                return Err(failure);
            }
        }

        Ok(())
    }
}
