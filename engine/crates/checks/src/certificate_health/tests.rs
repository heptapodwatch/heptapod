use std::sync::{Arc, Mutex};

use chrono::{DateTime, Duration, Utc};
use heptapod_core::{
    CheckContext, CheckKey, FetchFailure, FetchFailureKind, FrozenClock, PolicyRefusals, RunResult,
    TlsFailureReason,
};
use heptapod_db::{BoxFuture, DbError};
use heptapod_http::{CertificateFetchResult, ParsedCertificate, TlsFetchError};
use serde_json::{Value, json};
use uuid::Uuid;

use super::*;

const VALID_CRT: &str = include_str!("../../../../../docker/fixtures/tls/valid.crt");
const CA_CRT: &str = include_str!("../../../../../docker/fixtures/tls/ca.crt");
const EXPIRED_CRT: &str = include_str!("../../../../../docker/fixtures/tls/expired.crt");
const WRONG_HOST_CRT: &str = include_str!("../../../../../docker/fixtures/tls/wrong-host.crt");
const NAMES_CRT: &str = include_str!("../../../../../docker/fixtures/tls/names.crt");
const PRIOR_CRT: &str =
    include_str!("../../../../../addons/certificate_health/tests/Fixtures/prior.crt");
const REPLACEMENT_CRT: &str =
    include_str!("../../../../../addons/certificate_health/tests/Fixtures/replacement.crt");

struct StubTlsFetcher {
    response: Mutex<Option<Result<CertificateFetchResult, TlsFetchError>>>,
    calls: Mutex<Vec<(String, u16, Option<String>)>>,
}

impl StubTlsFetcher {
    fn ok(result: CertificateFetchResult) -> Self {
        Self {
            response: Mutex::new(Some(Ok(result))),
            calls: Mutex::new(Vec::new()),
        }
    }

    fn err(error: TlsFetchError) -> Self {
        Self {
            response: Mutex::new(Some(Err(error))),
            calls: Mutex::new(Vec::new()),
        }
    }

    fn recorded_calls(&self) -> Vec<(String, u16, Option<String>)> {
        self.calls.lock().unwrap().clone()
    }
}

impl CertificateTlsFetcher for StubTlsFetcher {
    fn fetch<'a>(
        &'a self,
        hostname: &'a str,
        port: u16,
        site_host: Option<&'a str>,
    ) -> BoxFuture<'a, Result<CertificateFetchResult, TlsFetchError>> {
        self.calls.lock().unwrap().push((
            hostname.to_owned(),
            port,
            site_host.map(ToOwned::to_owned),
        ));
        let res = self
            .response
            .lock()
            .unwrap()
            .clone()
            .expect("stub fetcher response must be configured");
        Box::pin(async move { res })
    }
}

#[derive(Default)]
struct MemoryCertificateStore {
    baseline: Mutex<Option<CertificateBaseline>>,
    staged: Mutex<Vec<(i64, Uuid, CertificateSnapshot)>>,
}

impl MemoryCertificateStore {
    fn with_baseline(baseline: CertificateBaseline) -> Self {
        Self {
            baseline: Mutex::new(Some(baseline)),
            staged: Mutex::new(Vec::new()),
        }
    }

    fn staged_rows(&self) -> Vec<(i64, Uuid, CertificateSnapshot)> {
        self.staged.lock().unwrap().clone()
    }
}

impl CertificateStore for MemoryCertificateStore {
    fn latest_certificate(
        &self,
        _check_id: i64,
    ) -> BoxFuture<'_, Result<Option<CertificateBaseline>, DbError>> {
        let baseline = self.baseline.lock().unwrap().clone();
        Box::pin(async move { Ok(baseline) })
    }

    fn stage<'a>(
        &'a self,
        context: &'a CheckContext,
        snapshot: &'a CertificateSnapshot,
        _created_at: DateTime<Utc>,
    ) -> BoxFuture<'a, Result<(), DbError>> {
        self.staged
            .lock()
            .unwrap()
            .push((context.run_id, context.claim_token, snapshot.clone()));
        Box::pin(async { Ok(()) })
    }
}

fn make_context(url: &str, config: Value, started_at: DateTime<Utc>) -> CheckContext {
    CheckContext {
        site_id: 10,
        check_id: 42,
        check_type: CheckKey::CertificateHealth,
        run_id: 101,
        claim_token: Uuid::new_v4(),
        url: url.to_owned(),
        started_at,
        deadline: started_at + Duration::seconds(30),
        next_run_at: started_at + Duration::seconds(3600),
        interval_seconds: 3600,
        config,
        secrets: Vec::new(),
        crawler_headers: Vec::new(),
        previous: None,
        manual_run: false,
        confirms_alert: false,
        acceptance_revision: None,
        policy_refusals: Arc::new(PolicyRefusals::new()),
    }
}

fn ts(rfc3339: &str) -> DateTime<Utc> {
    DateTime::parse_from_rfc3339(rfc3339)
        .unwrap()
        .with_timezone(&Utc)
}

#[test]
fn config_defaults_and_rejects_invalid_thresholds() {
    assert_eq!(
        CertificateHealthConfig::from_value(&json!({})).unwrap(),
        CertificateHealthConfig {
            expires_soon_threshold_in_days: 14
        }
    );
    assert_eq!(
        CertificateHealthConfig::from_value(&json!({"expires_soon_threshold_in_days": 0})).unwrap(),
        CertificateHealthConfig {
            expires_soon_threshold_in_days: 0
        }
    );
    assert_eq!(
        CertificateHealthConfig::from_value(&json!({"expires_soon_threshold_in_days": 20}))
            .unwrap(),
        CertificateHealthConfig {
            expires_soon_threshold_in_days: 20
        }
    );
    for invalid in [
        json!({"expires_soon_threshold_in_days": -1}),
        json!({"expires_soon_threshold_in_days": "14"}),
        json!({"expires_soon_threshold_in_days": 1.5}),
        json!({"expires_soon_threshold_in_days": true}),
    ] {
        assert!(matches!(
            CertificateHealthConfig::from_value(&invalid),
            Err(CertificateHealthError::InvalidConfig(_))
        ));
    }
}

#[test]
fn parses_fixture_pem_matching_spatie_ssl_certificate_fields() {
    let cert = ParsedDisplayCertificate::from_pem(VALID_CRT).unwrap();
    let details = cert.to_details(true);
    assert_eq!(details.issuer, "Heptapod offline fixture CA");
    assert_eq!(details.domain, "fixtures.test");
    assert_eq!(details.additional_domains, vec!["fixtures.test".to_owned()]);
    assert_eq!(details.signature_algorithm, "RSA-SHA256");
    assert_eq!(details.valid_from, "2020-01-01T00:00:00+00:00");
    assert_eq!(details.valid_until, "2046-01-01T00:00:00+00:00");
    assert_eq!(details.fingerprint.len(), 64);
    assert!(
        details
            .fingerprint
            .chars()
            .all(|c| c.is_ascii_hexdigit() && !c.is_ascii_uppercase())
    );
    assert!(details.is_valid);

    let names = ParsedDisplayCertificate::from_pem(NAMES_CRT).unwrap();
    assert_eq!(names.domain, "names.fixtures.test");
    assert_eq!(
        names.parsed.subject_alt_names,
        vec![
            "*.wildcard.fixtures.test".to_owned(),
            "alt.fixtures.test".to_owned(),
            "127.0.0.1".to_owned(),
        ]
    );
}

#[test]
fn maps_signature_algorithm_oids_to_openssl_short_names() {
    assert_eq!(
        oid_to_openssl_short_name("1.2.840.113549.1.1.11"),
        "RSA-SHA256"
    );
    assert_eq!(
        oid_to_openssl_short_name("1.2.840.113549.1.1.12"),
        "RSA-SHA384"
    );
    assert_eq!(
        oid_to_openssl_short_name("1.2.840.113549.1.1.13"),
        "RSA-SHA512"
    );
    assert_eq!(
        oid_to_openssl_short_name("1.2.840.10045.4.3.2"),
        "ecdsa-with-SHA256"
    );
    assert_eq!(oid_to_openssl_short_name("1.3.101.112"), "ED25519");
    assert_eq!(oid_to_openssl_short_name("1.2.3.4.5"), "1.2.3.4.5");
}

#[tokio::test]
async fn non_https_url_fails_without_calling_fetcher_and_stages_snapshot() {
    let fetcher = StubTlsFetcher::err(TlsFetchError::ConnectFailed("must not call".to_owned()));
    let store = MemoryCertificateStore::default();
    let now = ts("2026-10-05T12:00:00Z");
    let clock = FrozenClock::new(now);
    let ctx = make_context("http://fixtures.test", json!({}), now);

    let outcome = CertificateHealthCheck
        .execute_with(&fetcher, &store, &ctx, &clock)
        .await
        .unwrap();

    assert!(fetcher.recorded_calls().is_empty());
    assert_eq!(outcome.result, RunResult::Failed);
    assert_eq!(outcome.summary, "certificate_health.not_https");
    assert!(outcome.summary_params.is_empty());
    assert_eq!(
        outcome.metrics.unwrap(),
        json!({"issuer": null, "fingerprint": null, "is_valid": false})
    );
    let evidence = outcome.evidence.unwrap();
    assert_eq!(evidence["check_type"], json!("certificate_health"));
    assert_eq!(evidence["certificate_details"], Value::Null);
    assert_eq!(
        evidence["certificate_checks"],
        json!([{"type": "https", "passed": false, "label": "certificate_health.check.https"}])
    );
    assert_eq!(evidence["certificate_chain_issuers"], json!([]));
    assert_eq!(store.staged_rows().len(), 1);
    assert!(outcome.events.is_empty());
}

#[tokio::test]
async fn valid_certificate_succeeds_and_records_chain_issuers_and_custom_port() {
    let fetcher = StubTlsFetcher::ok(CertificateFetchResult {
        chain_pem: vec![VALID_CRT.to_owned(), CA_CRT.to_owned()],
        parsed_chain: Vec::new(),
        hostname: "fixtures.test".to_owned(),
        port: 8443,
        verified: true,
        failure_reason: None,
        explains_only: false,
    });
    let store = MemoryCertificateStore::default();
    let now = ts("2026-10-05T12:00:00Z");
    let clock = FrozenClock::new(now);
    let ctx = make_context("https://fixtures.test:8443", json!({}), now);

    let outcome = CertificateHealthCheck
        .execute_with(&fetcher, &store, &ctx, &clock)
        .await
        .unwrap();

    assert_eq!(
        fetcher.recorded_calls(),
        vec![(
            "fixtures.test".to_owned(),
            8443,
            Some("fixtures.test".to_owned())
        )]
    );
    assert_eq!(outcome.result, RunResult::Succeeded);
    assert_eq!(outcome.summary, "certificate_health.valid");
    assert!(outcome.events.is_empty());

    let metrics = outcome.metrics.unwrap();
    assert_eq!(metrics["issuer"], json!("Heptapod offline fixture CA"));
    assert_eq!(metrics["is_valid"], json!(true));
    assert_eq!(metrics["fingerprint"].as_str().unwrap().len(), 64);

    let evidence = outcome.evidence.unwrap();
    assert_eq!(evidence["check_type"], json!("certificate_health"));
    assert_eq!(
        evidence["certificate_checks"],
        json!([{
            "type": "native_verification",
            "passed": true,
            "label": "certificate_health.check.native_verification",
        }])
    );
    assert_eq!(
        evidence["certificate_chain_issuers"],
        json!(["Heptapod offline fixture CA", "Heptapod offline fixture CA"])
    );
    assert_eq!(store.staged_rows().len(), 1);
}

#[tokio::test]
async fn expiry_threshold_is_inclusive_and_computes_direct_days() {
    let cases = [
        (
            "2045-12-18T00:00:00Z",
            json!({}),
            RunResult::Warning,
            Some(14),
        ),
        (
            "2045-12-17T00:00:00Z",
            json!({}),
            RunResult::Succeeded,
            None,
        ),
        (
            "2045-12-17T00:00:00Z",
            json!({"expires_soon_threshold_in_days": 20}),
            RunResult::Warning,
            Some(15),
        ),
        (
            "2026-10-02T23:59:59Z",
            json!({"expires_soon_threshold_in_days": 10000}),
            RunResult::Warning,
            Some(7030),
        ),
    ];

    for (started, cfg, expected_result, expected_days) in cases {
        let now = ts(started);
        let clock = FrozenClock::new(now);
        let fetcher = StubTlsFetcher::ok(CertificateFetchResult {
            chain_pem: vec![VALID_CRT.to_owned()],
            parsed_chain: Vec::new(),
            hostname: "fixtures.test".to_owned(),
            port: 443,
            verified: true,
            failure_reason: None,
            explains_only: false,
        });
        let store = MemoryCertificateStore::default();
        let ctx = make_context("https://fixtures.test", cfg, now);

        let outcome = CertificateHealthCheck
            .execute_with(&fetcher, &store, &ctx, &clock)
            .await
            .unwrap();

        assert_eq!(outcome.result, expected_result, "case {started}");
        if let Some(days) = expected_days {
            assert_eq!(outcome.summary, "causes.certificate_expiry");
            assert_eq!(outcome.summary_params.get("days"), Some(&json!(days)));
            assert_eq!(
                outcome.summary_params.get("presentation"),
                Some(&json!("direct"))
            );
        } else {
            assert_eq!(outcome.summary, "certificate_health.valid");
        }
    }
}

#[tokio::test]
async fn issuer_change_warns_and_emits_certificate_changed_event() {
    let prior = ParsedDisplayCertificate::from_pem(PRIOR_CRT).unwrap();
    let current = ParsedDisplayCertificate::from_pem(VALID_CRT).unwrap();
    let baseline = CertificateBaseline {
        run_id: 77,
        certificate: CertificateBaselineRecord {
            fingerprint: prior.parsed.sha256_fingerprint.clone(),
            issuer: prior.issuer.clone(),
            valid_to: format_iso8601_utc(prior.parsed.valid_to),
        },
        issuer_organization: None,
    };
    let store = MemoryCertificateStore::with_baseline(baseline.clone());
    let fetcher = StubTlsFetcher::ok(CertificateFetchResult {
        chain_pem: vec![VALID_CRT.to_owned()],
        parsed_chain: Vec::new(),
        hostname: "fixtures.test".to_owned(),
        port: 443,
        verified: true,
        failure_reason: None,
        explains_only: false,
    });
    let now = ts("2026-10-05T12:00:00Z");
    let clock = FrozenClock::new(now);
    let ctx = make_context("https://fixtures.test", json!({}), now);

    let outcome = CertificateHealthCheck
        .execute_with(&fetcher, &store, &ctx, &clock)
        .await
        .unwrap();

    assert_eq!(outcome.result, RunResult::Warning);
    assert_eq!(outcome.summary, "certificate_health.issuer_changed");
    assert_eq!(outcome.events.len(), 1);
    let ev = &outcome.events[0];
    assert_eq!(ev.event_type, "certificate_health.certificate_changed");
    assert_eq!(
        ev.dedupe_key,
        format!(
            "certificate_health:42:77:{}",
            current.parsed.sha256_fingerprint
        )
    );
    assert_eq!(ev.payload_version, 1);
    assert_eq!(ev.presentation_params, Some(json!([])));
    assert_eq!(ev.subject, None);
    assert_eq!(
        ev.payload,
        json!({
            "old": {
                "fingerprint": baseline.certificate.fingerprint,
                "issuer": baseline.certificate.issuer,
                "valid_to": baseline.certificate.valid_to,
            },
            "new": {
                "fingerprint": current.parsed.sha256_fingerprint,
                "issuer": current.issuer,
                "valid_to": format_iso8601_utc(current.parsed.valid_to),
            }
        })
    );
}

const ISSUER_R1_CRT: &str =
    include_str!("../../../../../addons/certificate_health/tests/Fixtures/issuer-r1.crt");
const ISSUER_R2_CRT: &str =
    include_str!("../../../../../addons/certificate_health/tests/Fixtures/issuer-r2.crt");
const ISSUER_OTHER_CRT: &str =
    include_str!("../../../../../addons/certificate_health/tests/Fixtures/issuer-other.crt");
const ISSUER_MULTI_O_CRT: &str =
    include_str!("../../../../../addons/certificate_health/tests/Fixtures/issuer-multi-o.crt");

#[tokio::test]
async fn issuer_change_follows_the_issuing_organization_not_the_intermediate() {
    assert_eq!(
        ParsedDisplayCertificate::from_pem(ISSUER_MULTI_O_CRT)
            .unwrap()
            .parsed
            .issuer_organization
            .as_deref(),
        Some("Example Trust")
    );
    // (baseline, current, expected): one CA's intermediates rotate; another CA with the same CN is a change.
    for (baseline_pem, current_pem, expected) in [
        (ISSUER_R1_CRT, ISSUER_R2_CRT, "certificate_health.valid"),
        // Several O values: the first counts, as in PHP.
        (
            ISSUER_R1_CRT,
            ISSUER_MULTI_O_CRT,
            "certificate_health.valid",
        ),
        (
            ISSUER_R1_CRT,
            ISSUER_OTHER_CRT,
            "certificate_health.issuer_changed",
        ),
    ] {
        let prior = ParsedDisplayCertificate::from_pem(baseline_pem).unwrap();
        let details = prior.to_details(true);
        let store = MemoryCertificateStore::with_baseline(CertificateBaseline {
            run_id: 5,
            certificate: CertificateBaselineRecord {
                fingerprint: details.fingerprint,
                issuer: details.issuer,
                valid_to: details.valid_until,
            },
            issuer_organization: details.issuer_organization,
        });
        let fetcher = StubTlsFetcher::ok(CertificateFetchResult {
            chain_pem: vec![current_pem.to_owned()],
            parsed_chain: Vec::new(),
            hostname: "fixtures.test".to_owned(),
            port: 443,
            verified: true,
            failure_reason: None,
            explains_only: false,
        });
        let now = ts("2026-10-05T12:00:00Z");
        let ctx = make_context("https://fixtures.test", json!({}), now);

        let outcome = CertificateHealthCheck
            .execute_with(&fetcher, &store, &ctx, &FrozenClock::new(now))
            .await
            .unwrap();

        assert_eq!(outcome.summary, expected);
        assert_eq!(outcome.events.len(), 1);
        assert_eq!(
            outcome.events[0].event_type,
            "certificate_health.certificate_changed"
        );
        assert_eq!(
            outcome.evidence.unwrap()["certificate_details"]["issuer_organization"],
            json!(
                ParsedDisplayCertificate::from_pem(current_pem)
                    .unwrap()
                    .parsed
                    .issuer_organization
            )
        );
    }
}

#[tokio::test]
async fn same_issuer_new_fingerprint_succeeds_and_still_emits_certificate_changed() {
    let valid = ParsedDisplayCertificate::from_pem(VALID_CRT).unwrap();
    let replacement = ParsedDisplayCertificate::from_pem(REPLACEMENT_CRT).unwrap();
    let baseline = CertificateBaseline {
        run_id: 55,
        certificate: CertificateBaselineRecord {
            fingerprint: valid.parsed.sha256_fingerprint.clone(),
            issuer: replacement.issuer.clone(),
            valid_to: format_iso8601_utc(valid.parsed.valid_to),
        },
        issuer_organization: None,
    };
    let store = MemoryCertificateStore::with_baseline(baseline);
    let fetcher = StubTlsFetcher::ok(CertificateFetchResult {
        chain_pem: vec![REPLACEMENT_CRT.to_owned()],
        parsed_chain: Vec::new(),
        hostname: "fixtures.test".to_owned(),
        port: 443,
        verified: true,
        failure_reason: None,
        explains_only: false,
    });
    let now = ts("2026-10-05T12:00:00Z");
    let clock = FrozenClock::new(now);
    let ctx = make_context("https://fixtures.test", json!({}), now);

    let outcome = CertificateHealthCheck
        .execute_with(&fetcher, &store, &ctx, &clock)
        .await
        .unwrap();

    assert_eq!(outcome.result, RunResult::Succeeded);
    assert_eq!(outcome.summary, "certificate_health.valid");
    assert_eq!(outcome.events.len(), 1);
    assert_eq!(
        outcome.events[0].event_type,
        "certificate_health.certificate_changed"
    );
}

#[tokio::test]
async fn unverified_explains_only_shapes_summary_without_recording_details_or_event() {
    let valid = ParsedDisplayCertificate::from_pem(VALID_CRT).unwrap();
    let baseline = CertificateBaseline {
        run_id: 10,
        certificate: CertificateBaselineRecord {
            fingerprint: valid.parsed.sha256_fingerprint,
            issuer: valid.issuer,
            valid_to: format_iso8601_utc(valid.parsed.valid_to),
        },
        issuer_organization: None,
    };
    let store = MemoryCertificateStore::with_baseline(baseline);
    let fetcher = StubTlsFetcher::ok(CertificateFetchResult {
        chain_pem: vec![EXPIRED_CRT.to_owned()],
        parsed_chain: Vec::new(),
        hostname: "expired.fixtures.test".to_owned(),
        port: 443,
        verified: false,
        failure_reason: Some(TlsFailureReason::Expired),
        explains_only: true,
    });
    let now = ts("2026-10-05T12:00:00Z");
    let clock = FrozenClock::new(now);
    let ctx = make_context("https://expired.fixtures.test", json!({}), now);

    let outcome = CertificateHealthCheck
        .execute_with(&fetcher, &store, &ctx, &clock)
        .await
        .unwrap();

    assert_eq!(outcome.result, RunResult::Failed);
    assert_eq!(outcome.summary, "causes.tls.expired_date");
    assert_eq!(
        outcome.summary_params.get("date"),
        Some(&json!("2020-01-02T00:00:00+00:00"))
    );
    assert_eq!(
        outcome.evidence.unwrap()["certificate_details"],
        Value::Null
    );
    assert_eq!(
        outcome.metrics.unwrap(),
        json!({"issuer": null, "fingerprint": null, "is_valid": false})
    );
    assert!(outcome.events.is_empty());
}

#[tokio::test]
async fn unverified_name_mismatch_captures_subject_and_host_and_details() {
    let store = MemoryCertificateStore::default();
    let fetcher = StubTlsFetcher::ok(CertificateFetchResult {
        chain_pem: vec![WRONG_HOST_CRT.to_owned()],
        parsed_chain: Vec::new(),
        hostname: "wrong-host.fixtures.test".to_owned(),
        port: 443,
        verified: false,
        failure_reason: Some(TlsFailureReason::NameMismatch),
        explains_only: false,
    });
    let now = ts("2026-10-05T12:00:00Z");
    let clock = FrozenClock::new(now);
    let ctx = make_context("https://wrong-host.fixtures.test", json!({}), now);

    let outcome = CertificateHealthCheck
        .execute_with(&fetcher, &store, &ctx, &clock)
        .await
        .unwrap();

    assert_eq!(outcome.result, RunResult::Failed);
    assert_eq!(outcome.summary, "causes.tls.name_mismatch_subject");
    assert_eq!(
        outcome.summary_params.get("subject"),
        Some(&json!("unrelated.fixtures.test"))
    );
    assert_eq!(
        outcome.summary_params.get("host"),
        Some(&json!("wrong-host.fixtures.test"))
    );
    let details = &outcome.evidence.unwrap()["certificate_details"];
    assert_eq!(details["domain"], json!("unrelated.fixtures.test"));
    assert_eq!(details["is_valid"], json!(false));
}

#[tokio::test]
async fn unverified_name_mismatch_with_more_than_three_dns_sans_uses_more_suffix() {
    let store = MemoryCertificateStore::default();
    let mut parsed = ParsedCertificate::from_der(&pem_to_der(VALID_CRT).unwrap()).unwrap();
    parsed.subject_alt_names = vec![
        "a.example.test".to_owned(),
        "b.example.test".to_owned(),
        "c.example.test".to_owned(),
        "d.example.test".to_owned(),
        "e.example.test".to_owned(),
    ];
    let fetcher = StubTlsFetcher::ok(CertificateFetchResult {
        chain_pem: Vec::new(),
        parsed_chain: vec![parsed],
        hostname: "other.example.test".to_owned(),
        port: 443,
        verified: false,
        failure_reason: Some(TlsFailureReason::NameMismatch),
        explains_only: true,
    });
    let now = ts("2026-10-05T12:00:00Z");
    let clock = FrozenClock::new(now);
    let ctx = make_context("https://other.example.test", json!({}), now);

    let outcome = CertificateHealthCheck
        .execute_with(&fetcher, &store, &ctx, &clock)
        .await
        .unwrap();

    assert_eq!(outcome.summary, "causes.tls.name_mismatch_subject_more");
    assert_eq!(
        outcome.summary_params.get("subject"),
        Some(&json!("a.example.test, b.example.test, c.example.test"))
    );
    assert_eq!(outcome.summary_params.get("more"), Some(&json!("2")));
}

#[tokio::test]
async fn malformed_pem_and_chain_over_20_are_bounded_without_overriding_verdict() {
    let now = ts("2026-10-05T12:00:00Z");
    let clock = FrozenClock::new(now);

    let malformed_fetcher = StubTlsFetcher::ok(CertificateFetchResult {
        chain_pem: vec!["not a PEM certificate".to_owned()],
        parsed_chain: Vec::new(),
        hostname: "fixtures.test".to_owned(),
        port: 443,
        verified: false,
        failure_reason: None,
        explains_only: false,
    });
    let store = MemoryCertificateStore::default();
    let ctx = make_context("https://fixtures.test", json!({}), now);
    let outcome = CertificateHealthCheck
        .execute_with(&malformed_fetcher, &store, &ctx, &clock)
        .await
        .unwrap();
    assert_eq!(outcome.result, RunResult::Failed);
    assert_eq!(outcome.summary, "causes.tls.handshake");
    assert_eq!(
        outcome.evidence.unwrap()["certificate_details"],
        Value::Null
    );

    let oversized_chain_fetcher = StubTlsFetcher::ok(CertificateFetchResult {
        chain_pem: vec![VALID_CRT.to_owned(); 25],
        parsed_chain: Vec::new(),
        hostname: "fixtures.test".to_owned(),
        port: 443,
        verified: true,
        failure_reason: None,
        explains_only: false,
    });
    let store2 = MemoryCertificateStore::default();
    let outcome2 = CertificateHealthCheck
        .execute_with(&oversized_chain_fetcher, &store2, &ctx, &clock)
        .await
        .unwrap();
    assert_eq!(outcome2.result, RunResult::Succeeded);
    assert_eq!(
        outcome2.evidence.unwrap()["certificate_chain_issuers"]
            .as_array()
            .unwrap()
            .len(),
        20
    );
}

#[tokio::test]
async fn transport_and_policy_errors_propagate_without_staging() {
    let now = ts("2026-10-05T12:00:00Z");
    let clock = FrozenClock::new(now);

    let timeout_fetcher = StubTlsFetcher::err(TlsFetchError::Timeout("timed out".to_owned()));
    let store = MemoryCertificateStore::default();
    let ctx = make_context("https://fixtures.test", json!({}), now);
    let err = CertificateHealthCheck
        .execute_with(&timeout_fetcher, &store, &ctx, &clock)
        .await
        .unwrap_err();
    assert!(matches!(err, CertificateHealthError::Timeout(_)));
    assert!(store.staged_rows().is_empty());

    let mut refusal = FetchFailure::new(FetchFailureKind::PrivateTarget);
    refusal.target_class = Some("loopback".to_owned());
    let policy_fetcher = StubTlsFetcher::err(TlsFetchError::PolicyRefused(Box::new(refusal)));
    let ctx2 = make_context("https://fixtures.test", json!({}), now);
    let err2 = CertificateHealthCheck
        .execute_with(&policy_fetcher, &store, &ctx2, &clock)
        .await
        .unwrap_err();
    assert!(matches!(err2, CertificateHealthError::PolicyRefused(_)));
    assert!(ctx2.policy_refusals.first().is_some());
    assert!(store.staged_rows().is_empty());
}

#[tokio::test]
async fn endpoint_mismatch_returns_error_without_staging() {
    let now = ts("2026-10-05T12:00:00Z");
    let clock = FrozenClock::new(now);
    let fetcher = StubTlsFetcher::ok(CertificateFetchResult {
        chain_pem: vec![VALID_CRT.to_owned()],
        parsed_chain: Vec::new(),
        hostname: "other.test".to_owned(),
        port: 443,
        verified: true,
        failure_reason: None,
        explains_only: false,
    });
    let store = MemoryCertificateStore::default();
    let ctx = make_context("https://fixtures.test", json!({}), now);

    let err = CertificateHealthCheck
        .execute_with(&fetcher, &store, &ctx, &clock)
        .await
        .unwrap_err();
    assert!(matches!(
        err,
        CertificateHealthError::EndpointMismatch { .. }
    ));
    assert!(store.staged_rows().is_empty());
}
