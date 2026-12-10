use chrono::{DateTime, Utc};
use heptapod_http::{MAX_CERT_PEM_BYTES, ParsedCertificate};
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct CertificateDetails {
    pub fingerprint: String,
    pub issuer: String,
    /// Absent in snapshots from before the issuer organization was retained.
    #[serde(default)]
    pub issuer_organization: Option<String>,
    pub domain: String,
    pub additional_domains: Vec<String>,
    pub valid_from: String,
    pub valid_until: String,
    pub signature_algorithm: String,
    pub is_valid: bool,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct CertificateCheckItem {
    #[serde(rename = "type")]
    pub check_type: String,
    pub passed: bool,
    pub label: String,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct CertificateSnapshot {
    pub certificate_details: Option<CertificateDetails>,
    pub certificate_checks: Vec<CertificateCheckItem>,
    pub certificate_chain_issuers: Vec<String>,
}

impl CertificateSnapshot {
    /// JSON stored in `certificate_health_snapshots.snapshot` (validated snapshot fields only).
    pub fn to_staged_snapshot_value(&self) -> Result<Value, serde_json::Error> {
        serde_json::to_value(self)
    }

    /// JSON stored in `check_runs.evidence` (mirrors `CertificateSnapshot extends CheckDetailData`).
    pub fn to_evidence_value(&self) -> Value {
        json!({
            "check_type": "certificate_health",
            "certificate_details": self.certificate_details,
            "certificate_checks": self.certificate_checks,
            "certificate_chain_issuers": self.certificate_chain_issuers,
        })
    }
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct CertificateMetrics {
    pub issuer: Option<String>,
    pub fingerprint: Option<String>,
    pub is_valid: bool,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct CertificateBaselineRecord {
    pub fingerprint: String,
    pub issuer: String,
    pub valid_to: String,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct CertificateBaseline {
    pub run_id: i64,
    pub certificate: CertificateBaselineRecord,
    pub issuer_organization: Option<String>,
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct ParsedDisplayCertificate {
    pub parsed: ParsedCertificate,
    pub issuer: String,
    pub domain: String,
    pub signature_algorithm: String,
}

impl ParsedDisplayCertificate {
    pub fn from_pem(pem: &str) -> Option<Self> {
        if pem.len() > MAX_CERT_PEM_BYTES {
            return None;
        }
        let der = pem_to_der(pem)?;
        let parsed = ParsedCertificate::from_der(&der)?;
        let signature_algorithm = extract_signature_algorithm_from_der(&der).unwrap_or_default();
        let issuer = parsed
            .issuer_cn
            .clone()
            .or_else(|| extract_rdn_attr(&parsed.issuer_raw, "O"))
            .unwrap_or_default();
        let domain = parsed.subject_cn.clone().unwrap_or_default();

        Some(Self {
            parsed,
            issuer,
            domain,
            signature_algorithm,
        })
    }

    pub fn to_details(&self, is_valid: bool) -> CertificateDetails {
        CertificateDetails {
            fingerprint: self.parsed.sha256_fingerprint.clone(),
            issuer: self.issuer.clone(),
            issuer_organization: self.parsed.issuer_organization.clone(),
            domain: self.domain.clone(),
            additional_domains: self.parsed.subject_alt_names.clone(),
            valid_from: format_iso8601_utc(self.parsed.valid_from),
            valid_until: format_iso8601_utc(self.parsed.valid_to),
            signature_algorithm: self.signature_algorithm.clone(),
            is_valid,
        }
    }
}

pub fn format_iso8601_utc(dt: DateTime<Utc>) -> String {
    dt.format("%Y-%m-%dT%H:%M:%S+00:00").to_string()
}

/// Decodes the first PEM `CERTIFICATE` block into raw DER bytes.
pub fn pem_to_der(pem: &str) -> Option<Vec<u8>> {
    const BEGIN: &str = "-----BEGIN CERTIFICATE-----";
    const END: &str = "-----END CERTIFICATE-----";

    let start = pem.find(BEGIN)? + BEGIN.len();
    let rest = &pem[start..];
    let end = rest.find(END)?;
    let body = &rest[..end];

    let mut clean = Vec::with_capacity(body.len());
    for b in body.bytes() {
        if !b.is_ascii_whitespace() {
            clean.push(b);
        }
    }
    if clean.is_empty() || !clean.len().is_multiple_of(4) {
        return None;
    }

    let (chunks, remainder) = clean.as_chunks::<4>();
    if !remainder.is_empty() {
        return None;
    }

    let mut out = Vec::with_capacity(chunks.len() * 3);
    for (idx, chunk) in chunks.iter().enumerate() {
        let is_last = idx + 1 == chunks.len();
        let a = decode_b64_byte(chunk[0])?;
        let b = decode_b64_byte(chunk[1])?;
        out.push((a << 2) | (b >> 4));

        if chunk[2] == b'=' {
            if chunk[3] != b'=' || !is_last {
                return None;
            }
            break;
        }
        let c = decode_b64_byte(chunk[2])?;
        out.push((b << 4) | (c >> 2));

        if chunk[3] == b'=' {
            if !is_last {
                return None;
            }
            break;
        }
        let d = decode_b64_byte(chunk[3])?;
        out.push((c << 6) | d);
    }

    Some(out)
}

fn decode_b64_byte(b: u8) -> Option<u8> {
    match b {
        b'A'..=b'Z' => Some(b - b'A'),
        b'a'..=b'z' => Some(b - b'a' + 26),
        b'0'..=b'9' => Some(b - b'0' + 52),
        b'+' => Some(62),
        b'/' => Some(63),
        _ => None,
    }
}

/// Extracts OpenSSL-compatible `signatureTypeSN` from a DER-encoded X.509 certificate.
pub fn extract_signature_algorithm_from_der(der: &[u8]) -> Option<String> {
    // Certificate ::= SEQUENCE { tbsCertificate, signatureAlgorithm, signatureValue }
    let (cert_tag, cert_content, _) = read_der_tlv(der)?;
    if cert_tag != 0x30 {
        return None;
    }
    // Skip tbsCertificate SEQUENCE.
    let (tbs_tag, _, after_tbs) = read_der_tlv(cert_content)?;
    if tbs_tag != 0x30 {
        return None;
    }
    // Read signatureAlgorithm AlgorithmIdentifier SEQUENCE.
    let (alg_tag, alg_content, _) = read_der_tlv(after_tbs)?;
    if alg_tag != 0x30 {
        return None;
    }
    // Read algorithm OBJECT IDENTIFIER.
    let (oid_tag, oid_bytes, _) = read_der_tlv(alg_content)?;
    if oid_tag != 0x06 {
        return None;
    }
    let oid = decode_der_oid(oid_bytes)?;
    Some(oid_to_openssl_short_name(&oid).to_owned())
}

fn read_der_tlv(input: &[u8]) -> Option<(u8, &[u8], &[u8])> {
    let &tag = input.first()?;
    let &len_byte = input.get(1)?;
    let (len, header_len) = if len_byte < 0x80 {
        (usize::from(len_byte), 2usize)
    } else {
        let count = usize::from(len_byte & 0x7f);
        if count == 0 || count > 4 {
            return None;
        }
        let len_slice = input.get(2..2 + count)?;
        let mut len = 0usize;
        for &b in len_slice {
            len = (len << 8) | usize::from(b);
        }
        (len, 2 + count)
    };
    let end = header_len.checked_add(len)?;
    let content = input.get(header_len..end)?;
    let rest = input.get(end..)?;
    Some((tag, content, rest))
}

fn decode_der_oid(bytes: &[u8]) -> Option<String> {
    let &first = bytes.first()?;
    let mut arcs = Vec::with_capacity(bytes.len() + 1);
    if first < 80 {
        arcs.push(u64::from(first / 40));
        arcs.push(u64::from(first % 40));
    } else {
        arcs.push(2);
        arcs.push(u64::from(first - 80));
    }

    let mut acc: u64 = 0;
    let mut in_arc = false;
    for &b in &bytes[1..] {
        acc = acc.checked_shl(7)?.checked_add(u64::from(b & 0x7f))?;
        in_arc = true;
        if (b & 0x80) == 0 {
            arcs.push(acc);
            acc = 0;
            in_arc = false;
        }
    }
    if in_arc {
        return None;
    }

    Some(
        arcs.into_iter()
            .map(|n| n.to_string())
            .collect::<Vec<_>>()
            .join("."),
    )
}

/// Maps standard X.509 signature algorithm OIDs to OpenSSL's `signatureTypeSN` short names
/// (matching `Spatie\SslCertificate\SslCertificate::getSignatureAlgorithm()`).
pub fn oid_to_openssl_short_name(oid: &str) -> &str {
    match oid {
        "1.2.840.113549.1.1.4" => "RSA-MD5",
        "1.2.840.113549.1.1.5" => "RSA-SHA1",
        "1.2.840.113549.1.1.10" => "RSASSA-PSS",
        "1.2.840.113549.1.1.11" => "RSA-SHA256",
        "1.2.840.113549.1.1.12" => "RSA-SHA384",
        "1.2.840.113549.1.1.13" => "RSA-SHA512",
        "1.2.840.113549.1.1.14" => "RSA-SHA224",
        "1.2.840.10045.4.1" => "ecdsa-with-SHA1",
        "1.2.840.10045.4.3.1" => "ecdsa-with-SHA224",
        "1.2.840.10045.4.3.2" => "ecdsa-with-SHA256",
        "1.2.840.10045.4.3.3" => "ecdsa-with-SHA384",
        "1.2.840.10045.4.3.4" => "ecdsa-with-SHA512",
        "1.3.101.112" => "ED25519",
        "1.3.101.113" => "ED448",
        "1.2.840.10040.4.3" => "DSA-SHA1",
        "2.16.840.1.101.3.4.3.1" => "dsa_with_SHA224",
        "2.16.840.1.101.3.4.3.2" => "dsa_with_SHA256",
        other => other,
    }
}

fn extract_rdn_attr(dn: &str, key: &str) -> Option<String> {
    let prefix = format!("{key}=");
    for part in dn.split(',') {
        let trimmed = part.trim();
        if let Some(val) = trimmed.strip_prefix(&prefix) {
            return Some(val.to_owned());
        }
    }
    None
}
