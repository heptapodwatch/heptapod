use ipnet::IpNet;
use serde::Deserialize;
use std::net::{IpAddr, Ipv4Addr, Ipv6Addr};
use std::sync::LazyLock;

const METADATA_JSON: &str = include_str!("../../../../config/outbound-metadata.json");

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct MetadataTargets {
    hosts: Vec<String>,
    addresses: Vec<String>,
}

struct CompiledMetadata {
    hosts: Vec<String>,
    addresses: Vec<IpAddr>,
}

static METADATA: LazyLock<CompiledMetadata> = LazyLock::new(|| {
    let parsed: MetadataTargets =
        serde_json::from_str(METADATA_JSON).expect("invalid outbound metadata policy JSON");
    if parsed.hosts.is_empty() || parsed.addresses.is_empty() {
        panic!("outbound metadata policy requires nonempty target lists");
    }
    for host in &parsed.hosts {
        let normalized = normalize_host(host).expect("invalid outbound metadata policy hostname");
        if &normalized != host {
            panic!("invalid outbound metadata policy hostname");
        }
    }
    let addresses = parsed
        .addresses
        .iter()
        .map(|addr| {
            addr.parse::<IpAddr>()
                .expect("invalid outbound metadata policy address")
        })
        .collect();
    CompiledMetadata {
        hosts: parsed.hosts,
        addresses,
    }
});

static TRANSLATED: LazyLock<Vec<IpNet>> = LazyLock::new(|| {
    ["64:ff9b::/96", "64:ff9b:1::/48", "2002::/16"]
        .into_iter()
        .map(|s| s.parse().unwrap())
        .collect()
});

// Match PHP 8.5 FILTER_FLAG_GLOBAL_RANGE | NO_PRIV_RANGE | NO_RES_RANGE and core's tunnel exclusions.
static DENIED: LazyLock<Vec<IpNet>> = LazyLock::new(|| {
    let mut nets: Vec<IpNet> = [
        "0.0.0.0/8",
        "10.0.0.0/8",
        "100.64.0.0/10",
        "127.0.0.0/8",
        "169.254.0.0/16",
        "172.16.0.0/12",
        "192.0.0.0/24",
        "192.0.2.0/24",
        "192.168.0.0/16",
        "198.18.0.0/15",
        "198.51.100.0/24",
        "203.0.113.0/24",
        "240.0.0.0/4",
        "::/128",
        "::1/128",
        "100::/64",
        "2001::/23",
        "2001:db8::/32",
        "fc00::/7",
        "fe80::/10",
    ]
    .into_iter()
    .map(|s| s.parse().unwrap())
    .collect();
    nets.extend(TRANSLATED.iter().copied());
    nets
});

pub fn normalize_host(host: &str) -> Result<String, &'static str> {
    let trimmed = host
        .trim_matches(|c| c == '[' || c == ']')
        .trim_end_matches('.');
    if trimmed.is_empty() {
        return Err("invalid host");
    }
    if let Ok(ip) = trimmed.parse::<IpAddr>() {
        return Ok(unmap_ip(ip).to_string());
    }
    idna::domain_to_ascii(trimmed)
        .map(|s| s.to_ascii_lowercase())
        .map_err(|_| "invalid host")
}

pub fn unmap_ip(ip: IpAddr) -> IpAddr {
    match ip {
        IpAddr::V6(v6) => match v6.to_ipv4_mapped() {
            Some(v4) => IpAddr::V4(v4),
            None => IpAddr::V6(v6),
        },
        v4 => v4,
    }
}

pub fn is_link_local_unicast(ip: IpAddr) -> bool {
    match unmap_ip(ip) {
        IpAddr::V4(v4) => v4.is_link_local(),
        IpAddr::V6(v6) => (v6.segments()[0] & 0xffc0) == 0xfe80,
    }
}

pub fn public_address(ip: IpAddr) -> bool {
    let ip = unmap_ip(ip);
    !DENIED.iter().any(|prefix| prefix.contains(&ip))
}

pub fn metadata_host(host: &str) -> bool {
    METADATA.hosts.iter().any(|blocked| blocked == host)
}

pub fn address_class(ip: IpAddr) -> &'static str {
    let ip = unmap_ip(ip);
    if ip == IpAddr::V4(Ipv4Addr::new(169, 254, 169, 254))
        || METADATA.addresses.contains(&ip)
    {
        return "cloud_metadata";
    }
    if is_link_local_unicast(ip) {
        return "link_local";
    }
    if TRANSLATED.iter().any(|prefix| prefix.contains(&ip)) {
        return "translation";
    }
    "private_network"
}

pub fn allowed_address(ip: IpAddr, host: &str, site_host: &str) -> bool {
    let ip = unmap_ip(ip);
    if metadata_host(host)
        || is_link_local_unicast(ip)
        || METADATA.addresses.contains(&ip)
        || TRANSLATED.iter().any(|prefix| prefix.contains(&ip))
    {
        return false;
    }
    host == site_host || public_address(ip)
}

pub fn is_unspecified_or_loopback(ip: IpAddr) -> bool {
    let ip = unmap_ip(ip);
    ip.is_loopback() || ip.is_unspecified()
}

pub fn parse_ip_literal(host: &str) -> Option<IpAddr> {
    if let Ok(ip) = host.parse::<IpAddr>() {
        return Some(ip);
    }
    if let Ok(v6) = host.parse::<Ipv6Addr>() {
        return Some(IpAddr::V6(v6));
    }
    None
}

#[cfg(test)]
mod tests {
    use super::*;

    #[derive(Deserialize)]
    #[serde(rename_all = "camelCase")]
    struct PolicyCases {
        blocked: Vec<String>,
        allowed: Vec<String>,
        always_blocked: Vec<String>,
    }

    #[test]
    fn matches_shared_policy_cases() {
        let raw = include_str!("../../proxy/policy-cases.json");
        let cases: PolicyCases = serde_json::from_str(raw).unwrap();

        for addr in &cases.blocked {
            let ip: IpAddr = addr.parse().unwrap();
            assert!(!public_address(ip), "expected blocked: {addr}");
            assert!(
                allowed_address(ip, "site.test", "site.test"),
                "expected allowed for same site_host: {addr}"
            );
            assert!(
                !allowed_address(ip, "other.test", "site.test"),
                "expected blocked for other host: {addr}"
            );
        }

        for addr in &cases.allowed {
            let ip: IpAddr = addr.parse().unwrap();
            assert!(public_address(ip), "expected public: {addr}");
            assert!(
                allowed_address(ip, "other.test", "site.test"),
                "expected allowed: {addr}"
            );
        }

        for addr in &cases.always_blocked {
            let ip: IpAddr = addr.parse().unwrap();
            assert!(!public_address(ip), "expected not public: {addr}");
            assert!(
                !allowed_address(ip, "site.test", "site.test"),
                "expected always blocked even for site_host: {addr}"
            );
        }
    }

    #[test]
    fn metadata_hosts_are_blocked() {
        assert!(!METADATA.hosts.is_empty());
        let ip: IpAddr = "8.8.8.8".parse().unwrap();
        for host in &METADATA.hosts {
            assert!(metadata_host(host), "expected metadata host: {host}");
            assert!(
                !allowed_address(ip, host, host),
                "metadata host admitted even as site_host: {host}"
            );
        }
        assert!(!metadata_host("example.com"));
    }
}
