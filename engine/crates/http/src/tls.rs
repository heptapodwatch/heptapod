use std::io::Cursor;
use std::net::{IpAddr, Ipv4Addr, Ipv6Addr, SocketAddr};
use std::path::{Path, PathBuf};
use std::sync::{Arc, Mutex, OnceLock};
use std::time::{Duration, Instant};

use chrono::{DateTime, Utc};
use heptapod_core::{FetchFailure, TlsFailureReason};
use rustls::client::WebPkiServerVerifier;
use rustls::client::danger::{HandshakeSignatureValid, ServerCertVerified, ServerCertVerifier};
use rustls::crypto::{CryptoProvider, verify_tls12_signature, verify_tls13_signature};
use rustls::{
    CertificateError, ClientConfig, DigitallySignedStruct, RootCertStore, SignatureScheme,
};
use rustls_pki_types::{CertificateDer, ServerName, UnixTime};
use serde::{Deserialize, Serialize};
use sha2::{Digest, Sha256};
use tokio::net::TcpStream;
use tokio::time::{Instant as TokioInstant, timeout_at};
use tokio_rustls::TlsConnector;
use x509_parser::extensions::GeneralName;
use x509_parser::prelude::*;

use crate::policy::{ResolveError, TargetAddressPolicy, TargetHost, TargetResolver};

pub const MAX_CHAIN_CERTS: usize = 20;
pub const MAX_CERT_PEM_BYTES: usize = 65_536;
pub const DEFAULT_TLS_TIMEOUT: Duration = Duration::from_secs(10);

#[derive(Debug, Clone, thiserror::Error)]
pub enum TlsConfigError {
    #[error("Invalid outbound HTTP CA file: {0}")]
    InvalidCaFile(String),
    #[error("TLS client configuration failed: {0}")]
    ConfigBuild(String),
}

#[derive(Debug, Clone, thiserror::Error)]
pub enum TlsFetchError {
    #[error("Invalid TLS endpoint: {0}")]
    InvalidEndpoint(String),
    #[error(transparent)]
    Config(#[from] TlsConfigError),
    #[error("TLS target refused by outbound policy")]
    PolicyRefused(Box<FetchFailure>),
    #[error("TLS target resolution failed: {0}")]
    DnsFailed(String),
    #[error("TLS operation timed out: {0}")]
    Timeout(String),
    #[error("TLS connection failed: {0}")]
    ConnectFailed(String),
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct CertificateInfo {
    pub issuer: String,
    pub subject: String,
    pub subject_alternative_names: Option<String>,
    pub valid_from: String,
    pub valid_to: String,
}

impl CertificateInfo {
    pub fn from_der(der: &[u8]) -> Option<Self> {
        let pem = der_to_pem(der);
        if pem.len() > MAX_CERT_PEM_BYTES {
            return None;
        }
        let (_, cert) = parse_x509_certificate(der).ok()?;
        let issuer = cert
            .issuer()
            .iter_common_name()
            .next()
            .and_then(|attr| attr.as_str().ok())?
            .to_owned();
        let subject = cert
            .subject()
            .iter_common_name()
            .next()
            .and_then(|attr| attr.as_str().ok())?
            .to_owned();
        let from_dt = DateTime::<Utc>::from_timestamp(cert.validity().not_before.timestamp(), 0)?;
        let to_dt = DateTime::<Utc>::from_timestamp(cert.validity().not_after.timestamp(), 0)?;
        let san_list = extract_san_entries(&cert);
        let subject_alternative_names = if san_list.is_empty() {
            None
        } else {
            Some(san_list.join(", "))
        };
        Some(Self {
            issuer,
            subject,
            subject_alternative_names,
            valid_from: from_dt.format("%Y-%m-%dT%H:%M:%S+00:00").to_string(),
            valid_to: to_dt.format("%Y-%m-%dT%H:%M:%S+00:00").to_string(),
        })
    }
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct ParsedCertificate {
    pub pem: String,
    pub subject_cn: Option<String>,
    pub issuer_cn: Option<String>,
    pub issuer_organization: Option<String>,
    pub subject_raw: String,
    pub issuer_raw: String,
    pub subject_alt_names: Vec<String>,
    pub valid_from: DateTime<Utc>,
    pub valid_to: DateTime<Utc>,
    pub serial_number: String,
    pub sha256_fingerprint: String,
    pub is_self_signed: bool,
}

impl ParsedCertificate {
    pub fn from_der(der: &[u8]) -> Option<Self> {
        let pem = der_to_pem(der);
        if pem.len() > MAX_CERT_PEM_BYTES {
            return None;
        }
        let (_, cert) = parse_x509_certificate(der).ok()?;
        let subject_cn = cert
            .subject()
            .iter_common_name()
            .next()
            .and_then(|attr| attr.as_str().ok())
            .map(ToOwned::to_owned);
        let issuer_cn = cert
            .issuer()
            .iter_common_name()
            .next()
            .and_then(|attr| attr.as_str().ok())
            .map(ToOwned::to_owned);
        let issuer_organization = cert
            .issuer()
            .iter_organization()
            .next()
            .and_then(|attr| attr.as_str().ok())
            .filter(|organization| !organization.is_empty())
            .map(ToOwned::to_owned);
        let valid_from =
            DateTime::<Utc>::from_timestamp(cert.validity().not_before.timestamp(), 0)?;
        let valid_to = DateTime::<Utc>::from_timestamp(cert.validity().not_after.timestamp(), 0)?;
        let subject_alt_names = extract_san_names(&cert);
        let serial_number = hex::encode_upper(cert.raw_serial());
        let sha256_fingerprint = hex::encode(Sha256::digest(der));
        let is_self_signed = cert.issuer() == cert.subject();

        Some(Self {
            pem,
            subject_cn,
            issuer_cn,
            issuer_organization,
            subject_raw: cert.subject().to_string(),
            issuer_raw: cert.issuer().to_string(),
            subject_alt_names,
            valid_from,
            valid_to,
            serial_number,
            sha256_fingerprint,
            is_self_signed,
        })
    }
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct CertificateFetchResult {
    pub chain_pem: Vec<String>,
    pub parsed_chain: Vec<ParsedCertificate>,
    pub hostname: String,
    pub port: u16,
    pub verified: bool,
    pub failure_reason: Option<TlsFailureReason>,
    pub explains_only: bool,
}

#[derive(Debug, Clone)]
pub struct TlsFetchConfig {
    pub ca_file: Option<PathBuf>,
    pub timeout: Duration,
}

impl Default for TlsFetchConfig {
    fn default() -> Self {
        Self {
            ca_file: None,
            timeout: DEFAULT_TLS_TIMEOUT,
        }
    }
}

pub struct GuardedTlsFetcher {
    resolver: Arc<dyn TargetResolver>,
    policy: Arc<TargetAddressPolicy>,
    config: TlsFetchConfig,
    /// Loaded on the first fetch, not per fetch: parsing the CA bundle blocks a runtime thread and would delay
    /// the timed I/O of every other check in flight.
    root_store: OnceLock<Result<Arc<RootCertStore>, TlsConfigError>>,
}

impl GuardedTlsFetcher {
    pub fn new(
        resolver: Arc<dyn TargetResolver>,
        policy: Arc<TargetAddressPolicy>,
        config: TlsFetchConfig,
    ) -> Self {
        Self {
            resolver,
            policy,
            config,
            root_store: OnceLock::new(),
        }
    }

    pub async fn fetch(
        &self,
        hostname: &str,
        port: u16,
        site_host: Option<&str>,
    ) -> Result<CertificateFetchResult, TlsFetchError> {
        if hostname.is_empty()
            || hostname
                .bytes()
                .any(|b| b.is_ascii_whitespace() || b == 0 || b == b'/')
            || port == 0
        {
            return Err(TlsFetchError::InvalidEndpoint(
                "invalid hostname or port".to_owned(),
            ));
        }

        let deadline = Instant::now() + self.config.timeout;
        let host = TargetHost::normalize(hostname)
            .map_err(|err| TlsFetchError::InvalidEndpoint(err.to_string()))?;
        self.policy
            .assert_host_allowed(&host)
            .map_err(TlsFetchError::PolicyRefused)?;

        let root_store = self
            .root_store
            .get_or_init(|| load_root_store(self.config.ca_file.as_deref()))
            .clone()?;

        let resolution =
            self.resolver
                .resolve(&host, Some(deadline))
                .await
                .map_err(|err| match err {
                    ResolveError::Timeout => {
                        TlsFetchError::Timeout("TLS target resolution timed out".to_owned())
                    }
                    ResolveError::DnsFailed(msg) => TlsFetchError::DnsFailed(msg),
                })?;

        let normalized_site_host = site_host.and_then(|s| TargetHost::normalize(s).ok());
        let permits_private = normalized_site_host.as_deref() == Some(host.as_str());
        for &ip in &resolution.addresses {
            self.policy
                .assert_address_allowed(ip, permits_private)
                .map_err(TlsFetchError::PolicyRefused)?;
        }

        let (stream, connected_ip) = connect_first(&resolution.addresses, port, deadline).await?;
        let sni_host = hostname.trim_matches(['[', ']']);
        let server_name = ServerName::try_from(sni_host.to_owned())
            .map_err(|_| TlsFetchError::InvalidEndpoint("invalid TLS server name".to_owned()))?;

        let (verified_config, captured_verified) =
            build_verified_tls_config(root_store.clone(), Vec::new())?;
        let connector = TlsConnector::from(verified_config);

        let tokio_deadline = TokioInstant::from_std(deadline);
        let handshake_result = timeout_at(
            tokio_deadline,
            connector.connect(server_name.clone(), stream),
        )
        .await
        .map_err(|_| TlsFetchError::Timeout("TLS verification timed out".to_owned()))?;

        let (verified, mut captured_chain, native_rustls_err) = match handshake_result {
            Ok(_tls_stream) => {
                let chain = captured_verified
                    .lock()
                    .map(|g| g.clone())
                    .unwrap_or_default();
                (true, chain, None)
            }
            Err(io_err) => {
                let rustls_err = io_err
                    .get_ref()
                    .and_then(|inner| inner.downcast_ref::<rustls::Error>())
                    .cloned();
                let chain = captured_verified
                    .lock()
                    .map(|g| g.clone())
                    .unwrap_or_default();
                (false, chain, rustls_err)
            }
        };

        if !verified && captured_chain.is_empty() {
            // Pin the explanation capture to the exact same IP that answered handshake 1.
            if let Ok(explain_chain) =
                capture_unverified_pinned(connected_ip, port, server_name, deadline).await
            {
                captured_chain = explain_chain;
            }
        }

        let now = Utc::now();
        let failure_reason = if verified {
            None
        } else {
            let reason = match native_rustls_err.as_ref() {
                Some(err) => classify_rustls_error(err, &captured_chain, now),
                None => classify_rejected_chain(
                    &captured_chain,
                    TlsFailureReason::Handshake,
                    false,
                    now,
                ),
            };
            Some(reason)
        };

        // Match StreamCertificateFetcher: OpenSSL captures the peer chain on a name mismatch
        // (chain & dates valid) while chain/date rejections only explain the failure.
        let explains_only =
            !verified && !matches!(failure_reason, Some(TlsFailureReason::NameMismatch));

        let (chain_pem, parsed_chain) = bounded_chain_export(&captured_chain);

        Ok(CertificateFetchResult {
            chain_pem,
            parsed_chain,
            hostname: hostname.to_owned(),
            port,
            verified,
            failure_reason,
            explains_only,
        })
    }
}

async fn connect_first(
    addresses: &[IpAddr],
    port: u16,
    deadline: Instant,
) -> Result<(TcpStream, IpAddr), TlsFetchError> {
    let mut last_err = None;
    for &ip in addresses {
        if Instant::now() >= deadline {
            return Err(TlsFetchError::Timeout(
                "TLS connection timed out".to_owned(),
            ));
        }
        let addr = SocketAddr::new(ip, port);
        match timeout_at(TokioInstant::from_std(deadline), TcpStream::connect(addr)).await {
            Ok(Ok(stream)) => {
                // As the HTTP client and cURL: Nagle would hold the handshake's last flight behind an ACK.
                stream
                    .set_nodelay(true)
                    .map_err(|err| TlsFetchError::ConnectFailed(err.to_string()))?;
                return Ok((stream, ip));
            }
            Ok(Err(err)) => last_err = Some(err.to_string()),
            Err(_) => {
                return Err(TlsFetchError::Timeout(
                    "TLS connection timed out".to_owned(),
                ));
            }
        }
    }
    Err(TlsFetchError::ConnectFailed(
        last_err.unwrap_or_else(|| "no addresses available".to_owned()),
    ))
}

async fn capture_unverified_pinned(
    ip: IpAddr,
    port: u16,
    server_name: ServerName<'static>,
    deadline: Instant,
) -> Result<Vec<CertificateDer<'static>>, TlsFetchError> {
    if Instant::now() >= deadline {
        return Err(TlsFetchError::Timeout(
            "TLS explanation capture timed out".to_owned(),
        ));
    }
    let addr = SocketAddr::new(ip, port);
    let stream = timeout_at(TokioInstant::from_std(deadline), TcpStream::connect(addr))
        .await
        .map_err(|_| TlsFetchError::Timeout("TLS explanation connect timed out".to_owned()))?
        .map_err(|err| TlsFetchError::ConnectFailed(err.to_string()))?;

    let (unverified_config, captured) = build_unverified_capture_config()?;
    let connector = TlsConnector::from(unverified_config);
    let _ = timeout_at(
        TokioInstant::from_std(deadline),
        connector.connect(server_name, stream),
    )
    .await
    .map_err(|_| TlsFetchError::Timeout("TLS explanation handshake timed out".to_owned()))?
    .map_err(|err| TlsFetchError::ConnectFailed(err.to_string()))?;

    Ok(captured.lock().map(|g| g.clone()).unwrap_or_default())
}

fn bounded_chain_export(chain: &[CertificateDer<'_>]) -> (Vec<String>, Vec<ParsedCertificate>) {
    let mut pems = Vec::new();
    let mut parsed = Vec::new();
    for der in chain.iter().take(MAX_CHAIN_CERTS) {
        let pem = der_to_pem(der.as_ref());
        if pem.len() > MAX_CERT_PEM_BYTES {
            break;
        }
        if let Some(info) = ParsedCertificate::from_der(der.as_ref()) {
            parsed.push(info);
        }
        pems.push(pem);
    }
    (pems, parsed)
}

pub fn load_root_store(ca_file: Option<&Path>) -> Result<Arc<RootCertStore>, TlsConfigError> {
    let mut store = RootCertStore::empty();
    let native = rustls_native_certs::load_native_certs();
    for cert in native.certs {
        let _ = store.add(cert);
    }

    if let Some(path) = ca_file {
        let metadata = std::fs::metadata(path)
            .map_err(|err| TlsConfigError::InvalidCaFile(err.to_string()))?;
        if !metadata.is_file() {
            return Err(TlsConfigError::InvalidCaFile(
                "CA path is not a regular file".to_owned(),
            ));
        }
        let bytes =
            std::fs::read(path).map_err(|err| TlsConfigError::InvalidCaFile(err.to_string()))?;
        let mut cursor = Cursor::new(bytes.as_slice());
        let mut count = 0usize;
        for cert_res in rustls_pemfile::certs(&mut cursor) {
            let cert = cert_res.map_err(|err| TlsConfigError::InvalidCaFile(err.to_string()))?;
            store
                .add(cert)
                .map_err(|err| TlsConfigError::InvalidCaFile(err.to_string()))?;
            count += 1;
        }
        if count == 0 {
            return Err(TlsConfigError::InvalidCaFile(
                "CA file contains no PEM certificates".to_owned(),
            ));
        }
    }

    Ok(Arc::new(store))
}

#[derive(Debug)]
struct CapturingServerCertVerifier {
    inner: Arc<WebPkiServerVerifier>,
    captured: Arc<Mutex<Vec<CertificateDer<'static>>>>,
}

impl ServerCertVerifier for CapturingServerCertVerifier {
    fn verify_server_cert(
        &self,
        end_entity: &CertificateDer<'_>,
        intermediates: &[CertificateDer<'_>],
        server_name: &ServerName<'_>,
        ocsp_response: &[u8],
        now: UnixTime,
    ) -> Result<ServerCertVerified, rustls::Error> {
        if let Ok(mut guard) = self.captured.lock() {
            guard.clear();
            guard.push(end_entity.clone().into_owned());
            for cert in intermediates.iter().take(MAX_CHAIN_CERTS.saturating_sub(1)) {
                guard.push(cert.clone().into_owned());
            }
        }
        // Delegate chain/date/signature verification to WebPkiServerVerifier; match OpenSSL's
        // CN-only fallback when a trusted, time-valid leaf has no SAN extension.
        match self.inner.verify_server_cert(
            end_entity,
            intermediates,
            server_name,
            ocsp_response,
            now,
        ) {
            Ok(verified) => Ok(verified),
            Err(
                ref err @ rustls::Error::InvalidCertificate(
                    CertificateError::NotValidForName
                    | CertificateError::NotValidForNameContext { .. },
                ),
            ) if matches_openssl_cn_fallback(end_entity, server_name) => {
                let _ = err;
                Ok(ServerCertVerified::assertion())
            }
            Err(err) => Err(err),
        }
    }

    fn verify_tls12_signature(
        &self,
        message: &[u8],
        cert: &CertificateDer<'_>,
        dss: &DigitallySignedStruct,
    ) -> Result<HandshakeSignatureValid, rustls::Error> {
        self.inner.verify_tls12_signature(message, cert, dss)
    }

    fn verify_tls13_signature(
        &self,
        message: &[u8],
        cert: &CertificateDer<'_>,
        dss: &DigitallySignedStruct,
    ) -> Result<HandshakeSignatureValid, rustls::Error> {
        self.inner.verify_tls13_signature(message, cert, dss)
    }

    fn supported_verify_schemes(&self) -> Vec<SignatureScheme> {
        self.inner.supported_verify_schemes()
    }
}

fn matches_openssl_cn_fallback(
    end_entity: &CertificateDer<'_>,
    server_name: &ServerName<'_>,
) -> bool {
    let ServerName::DnsName(dns) = server_name else {
        return false;
    };
    let host = dns.as_ref().to_ascii_lowercase();
    let Ok((_, cert)) = parse_x509_certificate(end_entity.as_ref()) else {
        return false;
    };
    // Match libcurl's ossl_verifyhost: any DNS or IP SAN disables subject CN fallback;
    // URI/OtherName-only SANs or absent SAN allow CN fallback.
    if let Ok(Some(san)) = cert.subject_alternative_name() {
        let has_host_or_ip_san = san
            .value
            .general_names
            .iter()
            .any(|gn| matches!(gn, GeneralName::DNSName(_) | GeneralName::IPAddress(_)));
        if has_host_or_ip_san {
            return false;
        }
    }
    cert.subject().iter_common_name().any(|cn| {
        let Ok(raw_cn) = cn.as_str() else {
            return false;
        };
        let pattern = raw_cn.trim().to_ascii_lowercase();
        if pattern == host {
            return true;
        }
        if let Some(suffix) = pattern.strip_prefix("*.") {
            // Single-label wildcard match (RFC 6125 / OpenSSL default).
            if let Some(prefix) = host.strip_suffix(suffix)
                && let Some(label) = prefix.strip_suffix('.')
            {
                return !label.is_empty() && !label.contains('.');
            }
        }
        false
    })
}

#[derive(Debug)]
struct UnverifiedCaptureVerifier {
    captured: Arc<Mutex<Vec<CertificateDer<'static>>>>,
}

#[expect(
    deprecated,
    reason = "workspace pins rustls ring backend without aws-lc-rs"
)]
fn ring_provider() -> CryptoProvider {
    use rustls::crypto::ring::kx_group::{SECP256R1, SECP384R1, X25519};
    let mut provider = rustls::crypto::ring::default_provider();
    // X25519 first, as cURL/OpenSSL offer it: ring's default leads with P-384, which most servers answer with a
    // HelloRetryRequest, one more round trip in every TLS handshake.
    provider.kx_groups = vec![X25519, SECP256R1, SECP384R1];
    provider
}

impl ServerCertVerifier for UnverifiedCaptureVerifier {
    fn verify_server_cert(
        &self,
        end_entity: &CertificateDer<'_>,
        intermediates: &[CertificateDer<'_>],
        _server_name: &ServerName<'_>,
        _ocsp_response: &[u8],
        _now: UnixTime,
    ) -> Result<ServerCertVerified, rustls::Error> {
        if let Ok(mut guard) = self.captured.lock() {
            guard.clear();
            guard.push(end_entity.clone().into_owned());
            for cert in intermediates.iter().take(MAX_CHAIN_CERTS.saturating_sub(1)) {
                guard.push(cert.clone().into_owned());
            }
        }
        Ok(ServerCertVerified::assertion())
    }

    fn verify_tls12_signature(
        &self,
        message: &[u8],
        cert: &CertificateDer<'_>,
        dss: &DigitallySignedStruct,
    ) -> Result<HandshakeSignatureValid, rustls::Error> {
        verify_tls12_signature(
            message,
            cert,
            dss,
            &ring_provider().signature_verification_algorithms,
        )
    }

    fn verify_tls13_signature(
        &self,
        message: &[u8],
        cert: &CertificateDer<'_>,
        dss: &DigitallySignedStruct,
    ) -> Result<HandshakeSignatureValid, rustls::Error> {
        verify_tls13_signature(
            message,
            cert,
            dss,
            &ring_provider().signature_verification_algorithms,
        )
    }

    fn supported_verify_schemes(&self) -> Vec<SignatureScheme> {
        ring_provider()
            .signature_verification_algorithms
            .supported_schemes()
    }
}

pub type CapturedChain = Arc<Mutex<Vec<CertificateDer<'static>>>>;

pub fn build_verified_tls_config(
    root_store: Arc<RootCertStore>,
    alpn_protocols: Vec<Vec<u8>>,
) -> Result<(Arc<ClientConfig>, CapturedChain), TlsConfigError> {
    let provider = Arc::new(ring_provider());
    let inner = WebPkiServerVerifier::builder_with_provider(root_store, provider.clone())
        .build()
        .map_err(|err| TlsConfigError::ConfigBuild(err.to_string()))?;
    let captured = Arc::new(Mutex::new(Vec::new()));
    let verifier = Arc::new(CapturingServerCertVerifier {
        inner,
        captured: captured.clone(),
    });
    let mut config = ClientConfig::builder_with_provider(provider)
        .with_safe_default_protocol_versions()
        .map_err(|err| TlsConfigError::ConfigBuild(err.to_string()))?
        .dangerous()
        .with_custom_certificate_verifier(verifier)
        .with_no_client_auth();
    config.alpn_protocols = alpn_protocols;
    Ok((Arc::new(config), captured))
}

fn build_unverified_capture_config() -> Result<(Arc<ClientConfig>, CapturedChain), TlsConfigError> {
    let provider = Arc::new(ring_provider());
    let captured = Arc::new(Mutex::new(Vec::new()));
    let verifier = Arc::new(UnverifiedCaptureVerifier {
        captured: captured.clone(),
    });
    let config = ClientConfig::builder_with_provider(provider)
        .with_safe_default_protocol_versions()
        .map_err(|err| TlsConfigError::ConfigBuild(err.to_string()))?
        .dangerous()
        .with_custom_certificate_verifier(verifier)
        .with_no_client_auth();
    Ok((Arc::new(config), captured))
}

pub fn classify_rustls_error(
    err: &rustls::Error,
    captured_chain: &[CertificateDer<'_>],
    now: DateTime<Utc>,
) -> TlsFailureReason {
    match err {
        rustls::Error::InvalidCertificate(cert_err) => match cert_err {
            CertificateError::Expired | CertificateError::ExpiredContext { .. } => {
                TlsFailureReason::Expired
            }
            CertificateError::NotValidYet | CertificateError::NotValidYetContext { .. } => {
                TlsFailureReason::NotYetValid
            }
            CertificateError::NotValidForName | CertificateError::NotValidForNameContext { .. } => {
                classify_rejected_chain(captured_chain, TlsFailureReason::NameMismatch, true, now)
            }
            CertificateError::UnknownIssuer => classify_rejected_chain(
                captured_chain,
                TlsFailureReason::IncompleteChain,
                false,
                now,
            ),
            _ => classify_rejected_chain(captured_chain, TlsFailureReason::Handshake, false, now),
        },
        _ => TlsFailureReason::Handshake,
    }
}

fn classify_rejected_chain(
    captured_chain: &[CertificateDer<'_>],
    native_reason: TlsFailureReason,
    chain_trusted: bool,
    now: DateTime<Utc>,
) -> TlsFailureReason {
    let Some(leaf_der) = captured_chain.first() else {
        return native_reason;
    };
    let Ok((_, leaf)) = parse_x509_certificate(leaf_der.as_ref()) else {
        return native_reason;
    };
    let now_ts = now.timestamp();
    if leaf.validity().not_after.timestamp() < now_ts {
        return TlsFailureReason::Expired;
    }
    if leaf.validity().not_before.timestamp() > now_ts {
        return TlsFailureReason::NotYetValid;
    }
    if native_reason == TlsFailureReason::NameMismatch {
        return TlsFailureReason::NameMismatch;
    }
    if !chain_trusted && leaf.issuer() == leaf.subject() {
        return TlsFailureReason::SelfSigned;
    }
    if !chain_trusted {
        return TlsFailureReason::IncompleteChain;
    }
    TlsFailureReason::Handshake
}

fn extract_san_entries(cert: &X509Certificate<'_>) -> Vec<String> {
    let Ok(Some(san)) = cert.subject_alternative_name() else {
        return Vec::new();
    };
    san.value
        .general_names
        .iter()
        .filter_map(|gn| match gn {
            GeneralName::DNSName(name) => Some(format!("DNS:{name}")),
            GeneralName::IPAddress(bytes) => {
                format_ip_bytes(bytes).map(|ip| format!("IP Address:{ip}"))
            }
            GeneralName::URI(uri) => Some(format!("URI:{uri}")),
            GeneralName::RFC822Name(email) => Some(format!("email:{email}")),
            _ => None,
        })
        .collect()
}

fn extract_san_names(cert: &X509Certificate<'_>) -> Vec<String> {
    let Ok(Some(san)) = cert.subject_alternative_name() else {
        return Vec::new();
    };
    san.value
        .general_names
        .iter()
        .filter_map(|gn| match gn {
            GeneralName::DNSName(name) => Some((*name).to_owned()),
            GeneralName::IPAddress(bytes) => format_ip_bytes(bytes),
            GeneralName::URI(uri) => Some((*uri).to_owned()),
            GeneralName::RFC822Name(email) => Some((*email).to_owned()),
            _ => None,
        })
        .collect()
}

fn format_ip_bytes(bytes: &[u8]) -> Option<String> {
    if bytes.len() == 4 {
        let arr: [u8; 4] = bytes.try_into().ok()?;
        Some(Ipv4Addr::from(arr).to_string())
    } else if bytes.len() == 16 {
        let arr: [u8; 16] = bytes.try_into().ok()?;
        Some(Ipv6Addr::from(arr).to_string())
    } else {
        None
    }
}

pub fn der_to_pem(der: &[u8]) -> String {
    const TABLE: &[u8; 64] = b"ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/";
    let mut b64 = String::with_capacity(der.len().div_ceil(3) * 4);
    for chunk in der.chunks(3) {
        let b0 = u32::from(chunk[0]);
        let b1 = if chunk.len() > 1 {
            u32::from(chunk[1])
        } else {
            0
        };
        let b2 = if chunk.len() > 2 {
            u32::from(chunk[2])
        } else {
            0
        };
        let triple = (b0 << 16) | (b1 << 8) | b2;
        b64.push(TABLE[((triple >> 18) & 0x3f) as usize] as char);
        b64.push(TABLE[((triple >> 12) & 0x3f) as usize] as char);
        if chunk.len() > 1 {
            b64.push(TABLE[((triple >> 6) & 0x3f) as usize] as char);
        } else {
            b64.push('=');
        }
        if chunk.len() > 2 {
            b64.push(TABLE[(triple & 0x3f) as usize] as char);
        } else {
            b64.push('=');
        }
    }

    let mut pem = String::with_capacity(b64.len() + b64.len() / 64 + 64);
    pem.push_str("-----BEGIN CERTIFICATE-----\n");
    for line in b64.as_bytes().chunks(64) {
        if let Ok(s) = std::str::from_utf8(line) {
            pem.push_str(s);
            pem.push('\n');
        }
    }
    pem.push_str("-----END CERTIFICATE-----\n");
    pem
}
