use std::collections::{BTreeMap, HashMap, HashSet};

use heptapod_core::{
    AddonEvent, AvailabilityFailure, CheckContext, CheckError, CheckOutcome, NoResultReason,
    RunResult, SecretRedactor,
};
use heptapod_db::{DbError, RunOutcome};
use serde_json::{Map, Value, json};
use url::Url;

use crate::automated_block::AutomatedCheckBlockReason;
use crate::crawl::collector::{CollectorError, CrawlCollector, CrawlRunControl};
use crate::crawl::config::CrawlSettings;
use crate::crawl::persistence::{CrawlStorage, StageError, StageSnapshotInput};
use crate::crawl::policy::LinkClassificationPolicy;
use crate::crawl::types::{
    COMPARISON_LIMIT, CrawlArtifact, CrawlEvidence, CrawlFinding, CrawlMetrics,
    MixedContentFinding, NotCrawlableReason, PresentationPart, php_json_encode, sha256_hex,
};
use crate::crawl::url_hygiene::{BrowserUrl, CrawlWhitelist};

const ARTIFACT_TOO_LARGE_CLASS: &str = "Heptapod\\Addons\\Crawl\\CrawlArtifactTooLarge";
const START_REDIRECT_OFF_SITE_CLASS: &str = "Heptapod\\Addons\\Crawl\\CrawlStartRedirectOffSite";
const START_REDIRECT_ORIGIN_CLASS: &str =
    "Heptapod\\Addons\\Crawl\\CrawlStartRedirectOriginChanged";
const TARGET_UNAVAILABLE_CLASS: &str = "Heptapod\\Addons\\Crawl\\CrawlTargetUnavailable";

#[derive(Debug, thiserror::Error)]
pub enum CrawlError {
    #[error("check run cancelled or lease lost")]
    Cancelled,

    #[error("invalid crawl configuration: {0}")]
    InvalidConfig(String),

    #[error("HTTP configuration error: {0}")]
    HttpConfig(#[from] heptapod_http::HttpConfigError),

    #[error("database error: {0}")]
    Db(#[from] DbError),

    #[error("crawl site lock error: {0}")]
    Lock(String),

    #[error("{0}")]
    Logic(String),

    #[error("{0}")]
    Runtime(String),
}

pub struct CrawlEvaluation<'a> {
    collector: &'a CrawlCollector<'a>,
    storage: &'a dyn CrawlStorage,
}

impl<'a> CrawlEvaluation<'a> {
    pub fn new(collector: &'a CrawlCollector<'a>, storage: &'a dyn CrawlStorage) -> Self {
        Self { collector, storage }
    }

    pub async fn execute(
        &self,
        context: &CheckContext,
        control: &dyn CrawlRunControl,
        mixed: bool,
    ) -> Result<RunOutcome, CrawlError> {
        let secrets: Vec<String> = context
            .crawler_headers
            .iter()
            .map(|h| h.value.clone())
            .collect();
        let operator_urls = [context.url.clone()];

        let raw_artifact = match self.collector.ensure_fresh(context, control).await {
            Ok(artifact) => artifact,
            Err(CollectorError::ArtifactTooLarge { bytes, page_cap }) => {
                return Ok(RunOutcome::Completed(Box::new(storage_limit_outcome(
                    mixed, bytes, page_cap,
                ))));
            }
            Err(CollectorError::StartRedirectOffSite { target_url }) => {
                let target = BrowserUrl::bounded_evidence_url(&SecretRedactor::redact(
                    &target_url,
                    &secrets,
                    &operator_urls,
                ));
                let mut params = BTreeMap::new();
                params.insert(
                    "start_redirect_target_url".to_owned(),
                    Value::String(target),
                );
                let mut outcome = CheckOutcome::new(
                    RunResult::Errored,
                    "crawl.start_redirect_off_site",
                    params,
                    None,
                );
                outcome.error = Some(CheckError::new(
                    START_REDIRECT_OFF_SITE_CLASS,
                    "Crawl start URL redirects off-site.",
                ));
                return Ok(RunOutcome::Completed(Box::new(outcome)));
            }
            Err(CollectorError::StartRedirectOriginChanged { target_url }) => {
                let target = BrowserUrl::bounded_evidence_url(&SecretRedactor::redact(
                    &target_url,
                    &secrets,
                    &operator_urls,
                ));
                let mut params = BTreeMap::new();
                params.insert(
                    "start_redirect_target_url".to_owned(),
                    Value::String(target),
                );
                let mut outcome = CheckOutcome::new(
                    RunResult::Errored,
                    "crawl.start_redirect_credentials_origin",
                    params,
                    None,
                );
                outcome.error = Some(CheckError::new(
                    START_REDIRECT_ORIGIN_CLASS,
                    "Crawl start redirect changes the crawler credentials origin.",
                ));
                return Ok(RunOutcome::Completed(Box::new(outcome)));
            }
            Err(CollectorError::TargetUnavailable { failure }) => {
                let detail = format!("Crawl start page unavailable. {}", failure.detail());
                if !context.crawler_headers.is_empty() && matches!(failure.status, Some(401 | 403))
                {
                    let mut params = BTreeMap::new();
                    if let Some(st) = failure.status {
                        params.insert("status".to_owned(), Value::from(st));
                    }
                    let mut outcome = CheckOutcome::new(
                        RunResult::Errored,
                        "crawl.credentials_rejected",
                        params,
                        None,
                    );
                    outcome.error = Some(CheckError::new(TARGET_UNAVAILABLE_CLASS, detail));
                    return Ok(RunOutcome::Completed(Box::new(outcome)));
                }
                if failure.is_policy_refusal() {
                    let (key, params) = failure.policy_summary();
                    let mut outcome = CheckOutcome::new(RunResult::Errored, key, params, None);
                    outcome.error = Some(CheckError::new(TARGET_UNAVAILABLE_CLASS, detail));
                    return Ok(RunOutcome::Completed(Box::new(outcome)));
                }
                let mut params = BTreeMap::new();
                if let Some(st) = failure.status {
                    params.insert("status".to_owned(), Value::from(st));
                }
                let mut outcome = CheckOutcome::new(
                    RunResult::Errored,
                    format!("crawl.start_page_unreachable.{}", failure.kind.as_str()),
                    params,
                    None,
                );
                outcome.error = Some(CheckError::new(TARGET_UNAVAILABLE_CLASS, detail));
                outcome.availability_failure = AvailabilityFailure::from_status(failure.status)
                    .or_else(|| AvailabilityFailure::from_failure_kind(failure.kind));
                return Ok(RunOutcome::Completed(Box::new(outcome)));
            }
            Err(CollectorError::Cancelled) => return Err(CrawlError::Cancelled),
            Err(CollectorError::InvalidConfig(m)) => return Err(CrawlError::InvalidConfig(m)),
            Err(CollectorError::HttpConfig(e)) => return Err(CrawlError::HttpConfig(e)),
            Err(CollectorError::Db(e)) => return Err(CrawlError::Db(e)),
            Err(CollectorError::Lock(m)) => return Err(CrawlError::Lock(m)),
            Err(CollectorError::Runtime(m)) => return Err(CrawlError::Runtime(m)),
        };

        let mut artifact = raw_artifact
            .redact(&secrets, &operator_urls)
            .under_current_policy()
            .map_err(CrawlError::Logic)?;

        if mixed && artifact.start_page_too_large && artifact.start_page_final_url.is_none() {
            return Ok(RunOutcome::NoResult(
                NoResultReason::MixedContentStartPageNotScanned,
            ));
        }
        if mixed
            && artifact.start_page_final_url.is_none()
            && !matches!(
                artifact.not_crawlable_reason,
                Some(NotCrawlableReason::RobotsDisallowed | NotCrawlableReason::StartUrlExcluded)
            )
            && (!artifact.time_limit_reached || !artifact.urls.is_empty())
        {
            return Err(CrawlError::Logic(
                "A collected start response must retain its final URL.".to_owned(),
            ));
        }

        if mixed {
            let effective_start = artifact
                .start_page_final_url
                .as_deref()
                .unwrap_or(&artifact.site_url);
            let scheme = Url::parse(effective_start)
                .ok()
                .map(|u| u.scheme().to_owned());
            if scheme.as_deref() != Some("https") {
                let outcome = CheckOutcome::new(
                    RunResult::Failed,
                    "mixed_content.not_https",
                    BTreeMap::new(),
                    Some(CrawlMetrics::ZERO.to_value()),
                );
                return Ok(RunOutcome::Completed(Box::new(outcome)));
            }
        }

        // A nofollow root still provides a scanned page for mixed content, but no checked links.
        if let Some(reason) = artifact.not_crawlable_reason
            && (!mixed || reason != NotCrawlableReason::Nofollow)
        {
            let mut summary = format!("crawl.not_crawlable.{}", reason.as_str());
            if context.previous.is_none() {
                summary.push_str(".not_checked");
            }
            let page_cap = artifact.max_pages().map_err(CrawlError::Logic)?;
            let mut notes: Vec<PresentationPart> = artifact
                .notes
                .iter()
                .filter(|n| n.key == "crawl.collection_reused")
                .cloned()
                .collect();
            notes.push(PresentationPart::new(summary.clone()));
            let not_verifiable_count = usize::from(matches!(
                reason,
                NotCrawlableReason::BotProtection | NotCrawlableReason::RateLimited
            ));
            let evidence = CrawlEvidence {
                finding_ids: Vec::new(),
                truncated: false,
                unchecked_count: 0,
                discovery_complete: false,
                crawl_truncated: false,
                page_cap,
                observed_pages: 0,
                observed_urls: 0,
                discovered_urls: 0,
                page_cap_reached: false,
                time_limit_reached: false,
                resource_cap_reached: false,
                comparison_limit_reached: false,
                notes,
                not_verifiable_count,
                external_not_verifiable_count: 0,
                external_not_verifiable_reason: None,
                external_refused_count: 0,
                external_refused_reason: None,
                not_verifiable_reasons: BTreeMap::new(),
            };
            let mut outcome = CheckOutcome::new(
                RunResult::Succeeded,
                summary,
                BTreeMap::new(),
                Some(CrawlMetrics::ZERO.to_value()),
            );
            outcome.evidence = Some(evidence.to_value());
            outcome.incomplete = true;
            outcome.verified_nothing = true;
            return Ok(RunOutcome::Completed(Box::new(outcome)));
        }

        if mixed
            && !artifact.time_limit_reached
            && !artifact.observed_pages.contains(&artifact.site_url)
        {
            return Ok(RunOutcome::NoResult(
                NoResultReason::MixedContentStartPageNotScanned,
            ));
        }

        for finding in &mut artifact.urls {
            finding.carried_forward = Some(false);
        }
        for finding in &mut artifact.mixed_content {
            finding.carried_forward = Some(false);
        }

        let mut previous = self
            .storage
            .baseline_for_evaluation(context.check_id)
            .await?;

        // #223 3-day external host persistence streak evaluation.
        let mut streaks: HashMap<String, String> = HashMap::new();
        for finding in &mut artifact.urls {
            let prev_entry = previous
                .as_ref()
                .and_then(|p| p.failing.get(&finding.crawled_url))
                .map(|(lbl, since)| (lbl.as_str(), since.as_str()));
            let (new_label, failing_since, failing_days) = LinkClassificationPolicy::failure_streak(
                finding.internal,
                finding.error_message.as_deref(),
                prev_entry,
                &artifact.collected_at,
            );
            finding.error_message = new_label;
            finding.failing_since = failing_since.clone();
            finding.failing_days = failing_days;
            if let Some(since) = failing_since {
                streaks.insert(finding.crawled_url.clone(), since);
            }
        }

        let mut visible = artifact.clone();
        let discovered: HashSet<String> = artifact.discovered_urls.iter().cloned().collect();
        let nofollow_set: HashSet<String> = artifact.nofollow_pages.iter().cloned().collect();
        let link_pages: HashSet<String> = artifact
            .observed_pages
            .iter()
            .filter(|p| !nofollow_set.contains(p.as_str()))
            .map(|p| BrowserUrl::page_key(p))
            .collect();
        let source_unread = |page: &str| -> bool {
            page.contains("[redacted]") || !link_pages.contains(&BrowserUrl::page_key(page))
        };

        let mut previous_internal_accepted = false;
        let mut merged: HashSet<String> = HashSet::new();
        let mut retained_mixed_findings = false;

        if let Some(ref mut prev) = previous {
            let previous_ids: HashSet<String> = prev.finding_ids.iter().cloned().collect();
            let mut accepted_ids: HashSet<String> = HashSet::new();
            let mut known_urls: HashSet<String> = HashSet::new();
            let mut unconfirmed_urls: HashMap<String, Option<String>> = HashMap::new();
            let mut broken_urls: HashSet<String> = HashSet::new();
            let observed_urls_set: HashSet<&str> =
                artifact.observed_urls.iter().map(String::as_str).collect();

            for finding in &artifact.urls {
                known_urls.insert(finding.crawled_url.clone());
                if finding.broken() {
                    broken_urls.insert(finding.crawled_url.clone());
                }
                let lbl = finding.error_message.as_deref();
                if LinkClassificationPolicy::unchecked(lbl)
                    || matches!(lbl, Some("bot_protection" | "rate_limited"))
                    || LinkClassificationPolicy::not_verifiable(lbl, finding.internal)
                {
                    unconfirmed_urls
                        .insert(finding.crawled_url.clone(), finding.error_message.clone());
                }
            }

            let mut retained_findings: Vec<CrawlFinding> = Vec::new();
            for mut prev_finding in prev.urls.clone() {
                let accepted = !mixed && previous_ids.contains(&prev_finding.identity());
                prev_finding.redact(&secrets, &operator_urls);
                if accepted {
                    accepted_ids.insert(prev_finding.identity());
                    previous_internal_accepted =
                        previous_internal_accepted || prev_finding.internal;
                }
                let url = prev_finding.crawled_url.clone();
                let unchecked =
                    !known_urls.contains(&url) && !observed_urls_set.contains(url.as_str());
                let unconfirmed = unconfirmed_urls.contains_key(&url);
                let source_page = prev_finding.found_on_url.as_deref().unwrap_or(&url);
                let should_carry = prev_finding.broken()
                    && ((artifact.time_limit_reached && !broken_urls.contains(&url))
                        || (discovered.contains(&url) && (unconfirmed || unchecked))
                        || (!artifact.discovery_complete
                            && (unconfirmed || (unchecked && source_unread(source_page)))));
                if should_carry {
                    prev_finding.carried_forward = Some(true);
                    prev_finding.current_error_message =
                        unconfirmed_urls.get(&url).cloned().flatten();
                    prev_finding.current_failing_since = streaks.get(&url).cloned();
                    if prev_finding.current_error_message.is_some() {
                        merged.insert(url);
                    }
                    retained_findings.push(prev_finding);
                }
            }

            // One record per link: retained confirmed failure replaces current unconfirmed row.
            artifact
                .urls
                .retain(|finding| !merged.contains(&finding.crawled_url));
            artifact.urls.extend(retained_findings);

            let known_mixed: HashSet<String> = artifact
                .mixed_content
                .iter()
                .map(MixedContentFinding::identity)
                .collect();
            let observed_pages_set: HashSet<&str> =
                artifact.observed_pages.iter().map(String::as_str).collect();

            for mut prev_mixed in prev.mixed_content.clone() {
                let accepted = mixed && previous_ids.contains(&prev_mixed.identity());
                prev_mixed.redact(&secrets, &operator_urls);
                if accepted {
                    accepted_ids.insert(prev_mixed.identity());
                }
                let should_carry = !known_mixed.contains(&prev_mixed.identity())
                    && (artifact.time_limit_reached
                        || (!observed_pages_set.contains(prev_mixed.source_url.as_str())
                            && (!artifact.discovery_complete
                                || discovered.contains(&prev_mixed.source_url))));
                if should_carry {
                    prev_mixed.carried_forward = Some(true);
                    artifact.mixed_content.push(prev_mixed);
                    retained_mixed_findings = true;
                }
            }

            let mut sorted_accepted: Vec<String> = accepted_ids.into_iter().collect();
            sorted_accepted.sort();
            prev.finding_ids = sorted_accepted;
        }

        let max_len = [
            artifact.urls.len(),
            artifact.mixed_content.len(),
            artifact.observed_urls.len(),
            artifact.observed_pages.len(),
            artifact.discovered_urls.len(),
        ]
        .into_iter()
        .max()
        .unwrap_or(0);
        let overflow = max_len > COMPARISON_LIMIT;
        if overflow {
            artifact = visible.clone();
            artifact.urls.truncate(COMPARISON_LIMIT);
            artifact.mixed_content.truncate(COMPARISON_LIMIT);
        }

        let internal_count = artifact.urls.iter().filter(|u| u.internal).count();

        let eval_settings_map: Map<String, Value> = if mixed {
            artifact.settings.clone()
        } else {
            let parsed = CrawlSettings::from_config_value(&context.config)
                .map_err(CrawlError::InvalidConfig)?;
            let mut full = parsed.to_full_map();
            let redacted_wl =
                CrawlWhitelist::redact(&parsed.whitelisted_urls, &secrets, &context.url);
            full.insert("whitelisted_urls".to_owned(), json!(redacted_wl));
            full
        };

        let whitelisted_urls: Vec<String> = eval_settings_map
            .get("whitelisted_urls")
            .and_then(Value::as_array)
            .map(|arr| {
                arr.iter()
                    .filter_map(Value::as_str)
                    .map(str::to_owned)
                    .collect()
            })
            .unwrap_or_default();
        let check_include_external = eval_settings_map
            .get("check_include_external_links")
            .and_then(Value::as_bool)
            .unwrap_or(true);
        let whitelist = CrawlWhitelist::new(&whitelisted_urls);

        let broken: Vec<&CrawlFinding> = artifact
            .urls
            .iter()
            .filter(|u| {
                if !u.broken() || is_ignored(u, &whitelist, &artifact.site_url) {
                    return false;
                }
                u.internal
                    || check_include_external
                    || u.error_message.as_deref() == Some("invalid URL")
            })
            .collect();

        let is_reported =
            |f: &CrawlFinding| -> bool { mixed || !is_ignored(f, &whitelist, &artifact.site_url) };

        let broken_internal = broken.iter().filter(|u| u.internal).count();
        let metrics = CrawlMetrics {
            total: artifact.urls.len(),
            internal: internal_count,
            external: artifact.urls.len() - internal_count,
            broken_internal,
            broken_external: broken.len() - broken_internal,
            mixed_content: artifact.mixed_content.len(),
        };

        let identities = compute_identities(&artifact, mixed, &broken);
        let mut events: Vec<AddonEvent> = Vec::new();
        if !overflow
            && !artifact.time_limit_reached
            && let Some(ref prev) = previous
        {
            let prev_set: HashSet<&str> = prev.finding_ids.iter().map(String::as_str).collect();
            let reclass_set: HashSet<&str> =
                prev.reclassified_ids.iter().map(String::as_str).collect();
            let new_ids: Vec<String> = identities
                .iter()
                .filter(|id| !prev_set.contains(id.as_str()) && !reclass_set.contains(id.as_str()))
                .cloned()
                .collect();
            if !new_ids.is_empty() {
                let event_type = if mixed {
                    "mixed_content.new_finding"
                } else {
                    "broken_links.new_broken_found"
                };
                let dedupe_key = format!(
                    "{event_type}:{}:{}:{}",
                    context.check_id,
                    prev.run_id,
                    sha256_hex(&identities.join("|"))
                );
                let top_ids: Vec<&String> = new_ids.iter().take(10).collect();
                let payload = json!({
                    "count": new_ids.len(),
                    "finding_ids": top_ids,
                    "truncated": new_ids.len() > 10,
                });
                let presentation_params = if mixed {
                    None
                } else {
                    Some(json!({ "count": new_ids.len() }))
                };
                events.push(AddonEvent {
                    event_type: event_type.to_owned(),
                    dedupe_key,
                    payload_version: 1,
                    payload,
                    subject: None,
                    presentation_params,
                });
            }
        }

        let not_verifiable_count = artifact
            .urls
            .iter()
            .filter(|f| {
                (!mixed || (f.internal && f.resource_type == "link"))
                    && LinkClassificationPolicy::not_verifiable(
                        f.error_message.as_deref(),
                        f.internal,
                    )
                    && is_reported(f)
            })
            .count();

        let mut not_verifiable_reasons: BTreeMap<String, usize> = BTreeMap::new();
        if !mixed {
            for f in &artifact.urls {
                if let Some(ref lbl) = f.error_message
                    && LinkClassificationPolicy::not_verifiable(Some(lbl), f.internal)
                    && is_reported(f)
                {
                    *not_verifiable_reasons.entry(lbl.clone()).or_insert(0) += 1;
                }
            }
        }

        let external_not_verifiable: Vec<&CrawlFinding> = if mixed {
            Vec::new()
        } else {
            artifact
                .urls
                .iter()
                .filter(|f| {
                    !f.internal
                        && LinkClassificationPolicy::not_verifiable(
                            f.error_message.as_deref(),
                            false,
                        )
                        && is_reported(f)
                })
                .collect()
        };
        let external_refused: Vec<&CrawlFinding> = external_not_verifiable
            .iter()
            .copied()
            .filter(|f| LinkClassificationPolicy::is_refusal(f.error_message.as_deref()))
            .collect();
        let external_unverified: Vec<&CrawlFinding> = external_not_verifiable
            .iter()
            .copied()
            .filter(|f| !LinkClassificationPolicy::is_refusal(f.error_message.as_deref()))
            .collect();

        let unchecked_count = artifact
            .urls
            .iter()
            .filter(|f| {
                LinkClassificationPolicy::unchecked(f.error_message.as_deref()) && is_reported(f)
            })
            .count();

        let rate_limited_urls: HashSet<&str> = visible
            .urls
            .iter()
            .filter(|f| {
                f.error_message.as_deref() == Some(AutomatedCheckBlockReason::RateLimited.as_str())
                    && is_reported(f)
            })
            .map(|f| f.crawled_url.as_str())
            .collect();
        let rate_limited_count = rate_limited_urls.len();
        let rate_limited = rate_limited_count > 0;

        let incomplete = overflow
            || artifact.truncated
            || visible.urls.iter().any(|f| {
                f.error_message.as_deref() == Some(AutomatedCheckBlockReason::RateLimited.as_str())
                    && is_reported(f)
                    && (f.internal || merged.contains(&f.crawled_url))
            });
        artifact.truncated = artifact.truncated || rate_limited;
        visible.truncated = artifact.truncated;

        let mut result = if mixed {
            if metrics.mixed_content > 0 {
                RunResult::Failed
            } else {
                RunResult::Succeeded
            }
        } else if broken_internal > 0 {
            RunResult::Failed
        } else if !broken.is_empty() || unchecked_count > 0 || rate_limited {
            RunResult::Warning
        } else {
            RunResult::Succeeded
        };

        if overflow && previous.as_ref().is_some_and(|p| !p.finding_ids.is_empty()) {
            if mixed || previous_internal_accepted {
                result = RunResult::Failed;
            } else if result == RunResult::Succeeded {
                result = RunResult::Warning;
            }
        }

        let page_cap = artifact.max_pages().map_err(CrawlError::Logic)?;
        let cap_reached = artifact.page_cap_reached;
        let prefix = if mixed {
            "mixed_content."
        } else {
            "broken_links."
        };
        let suffix = if artifact.time_limit_reached {
            "incomplete_time_limit"
        } else if overflow {
            "comparison_limit"
        } else if cap_reached {
            "incomplete"
        } else if artifact.resource_cap_reached {
            "incomplete_resources"
        } else if artifact.truncated {
            if rate_limited {
                "incomplete_rate_limited_urls"
            } else {
                "incomplete_other"
            }
        } else {
            result.as_str()
        };
        let mut summary = format!("{prefix}{suffix}");
        let mut summary_params: BTreeMap<String, Value> = BTreeMap::new();
        if overflow {
            summary_params.insert("limit".to_owned(), Value::from(COMPARISON_LIMIT));
        } else if cap_reached {
            summary_params.insert("cap".to_owned(), Value::from(page_cap));
        }
        if summary.ends_with(".incomplete_rate_limited_urls") {
            summary_params.clear();
            summary_params.insert("count".to_owned(), Value::from(rate_limited_count));
        }
        if mixed
            && artifact.not_crawlable_reason == Some(NotCrawlableReason::Nofollow)
            && !artifact.truncated
            && !overflow
        {
            let nf_suffix = if retained_mixed_findings {
                if !visible.mixed_content.is_empty() {
                    "failed_unverified"
                } else {
                    "unverified"
                }
            } else {
                result.as_str()
            };
            summary = format!("mixed_content.nofollow.{nf_suffix}");
        }
        if mixed
            && metrics.mixed_content == 0
            && not_verifiable_count > 0
            && !artifact.truncated
            && !overflow
        {
            summary = "mixed_content.readable_only".to_owned();
            summary_params.clear();
            summary_params.insert("count".to_owned(), Value::from(not_verifiable_count));
        }

        let observed_pages_count = if mixed {
            artifact.observed_pages.len()
        } else {
            let current_nofollow: HashSet<&str> =
                artifact.nofollow_pages.iter().map(String::as_str).collect();
            artifact
                .observed_pages
                .iter()
                .filter(|p| !current_nofollow.contains(p.as_str()))
                .count()
        };

        let verified_nothing = incomplete
            && if mixed {
                observed_pages_count == 0
            } else {
                !visible.urls.iter().any(|f| {
                    f.status_code.is_some()
                        && !LinkClassificationPolicy::not_verifiable(
                            f.error_message.as_deref(),
                            f.internal,
                        )
                })
            };

        let confirmed_incomplete_failure = incomplete
            && !artifact.time_limit_reached
            && !overflow
            && result == RunResult::Failed
            && !verified_nothing;

        let reclassified_finding_ids = carried_reclassified_ids(
            previous
                .as_ref()
                .map(|p| p.reclassified_ids.as_slice())
                .unwrap_or(&[]),
            &visible,
            &identities,
        );

        let comparison_payload = Value::Array(vec![
            Value::String(artifact.target_fingerprint.clone()),
            artifact
                .config_fingerprint
                .clone()
                .map(Value::String)
                .unwrap_or(Value::Null),
            Value::Object(eval_settings_map),
        ]);
        let comparison_key = sha256_hex(
            &php_json_encode(&comparison_payload)
                .map_err(|e| CrawlError::Runtime(e.to_string()))?,
        );

        if !overflow {
            let stage_input = StageSnapshotInput {
                site_id: context.site_id,
                check_id: context.check_id,
                run_id: context.run_id,
                claim_token: context.claim_token,
                artifact: artifact.clone(),
                evaluated_finding_ids: identities.clone(),
                reclassified_finding_ids,
                comparison_key,
            };
            if let Err(err) = self.storage.stage_snapshot(&stage_input).await {
                match err {
                    StageError::ArtifactTooLarge { bytes, page_cap } => {
                        return Ok(RunOutcome::Completed(Box::new(storage_limit_outcome(
                            mixed, bytes, page_cap,
                        ))));
                    }
                    StageError::Invariant(msg) => return Err(CrawlError::Logic(msg)),
                    StageError::Db(db_err) => return Err(CrawlError::Db(db_err)),
                }
            }
        }

        let mut notes = artifact.notes.clone();
        if !mixed && whitelist.ignored_invalid {
            notes.push(PresentationPart::new(
                "broken_links.whitelist_entry_ignored_invalid",
            ));
        }

        let evidence = CrawlEvidence {
            finding_ids: identities.iter().take(10).cloned().collect(),
            truncated: identities.len() > 10,
            unchecked_count,
            discovery_complete: artifact.discovery_complete,
            crawl_truncated: artifact.truncated,
            page_cap,
            observed_pages: observed_pages_count,
            observed_urls: artifact.observed_urls.len(),
            discovered_urls: artifact.discovered_urls.len(),
            page_cap_reached: cap_reached,
            time_limit_reached: artifact.time_limit_reached,
            resource_cap_reached: artifact.resource_cap_reached,
            comparison_limit_reached: overflow,
            notes,
            not_verifiable_count,
            external_not_verifiable_count: external_unverified.len(),
            external_not_verifiable_reason: shared_reason(&external_unverified)?,
            external_refused_count: external_refused.len(),
            external_refused_reason: shared_reason(&external_refused)?,
            not_verifiable_reasons,
        };

        let mut outcome =
            CheckOutcome::new(result, summary, summary_params, Some(metrics.to_value()));
        outcome.evidence = Some(evidence.to_value());
        outcome.events = events;
        outcome.incomplete = incomplete;
        outcome.confirmed_incomplete_failure = confirmed_incomplete_failure;
        outcome.verified_nothing = verified_nothing;

        Ok(RunOutcome::Completed(Box::new(outcome)))
    }
}

fn storage_limit_outcome(mixed: bool, bytes: usize, page_cap: usize) -> CheckOutcome {
    let summary = format!(
        "{}incomplete_resources",
        if mixed {
            "mixed_content."
        } else {
            "broken_links."
        }
    );
    let evidence = CrawlEvidence {
        finding_ids: Vec::new(),
        truncated: false,
        unchecked_count: 0,
        discovery_complete: false,
        crawl_truncated: true,
        page_cap,
        observed_pages: 0,
        observed_urls: 0,
        discovered_urls: 0,
        page_cap_reached: false,
        time_limit_reached: false,
        resource_cap_reached: true,
        comparison_limit_reached: false,
        notes: vec![PresentationPart::new("crawl.coverage.storage_limit")],
        not_verifiable_count: 0,
        external_not_verifiable_count: 0,
        external_not_verifiable_reason: None,
        external_refused_count: 0,
        external_refused_reason: None,
        not_verifiable_reasons: BTreeMap::new(),
    };
    let mut outcome = CheckOutcome::new(RunResult::Errored, summary, BTreeMap::new(), None);
    outcome.evidence = Some(evidence.to_value());
    outcome.error = Some(CheckError::new(
        ARTIFACT_TOO_LARGE_CLASS,
        format!(
            "Crawl artifact exceeds the maximum byte limit ({bytes} > {}).",
            crate::crawl::types::MAX_ARTIFACT_BYTES
        ),
    ));
    outcome.incomplete = true;
    outcome.verified_nothing = true;
    outcome
}

fn shared_reason(findings: &[&CrawlFinding]) -> Result<Option<String>, CrawlError> {
    let mut reasons: Vec<&str> = Vec::new();
    for f in findings {
        let lbl = f.error_message.as_deref().ok_or_else(|| {
            CrawlError::Logic("Not-verifiable finding without a label.".to_owned())
        })?;
        if !reasons.contains(&lbl) {
            reasons.push(lbl);
        }
    }
    Ok(match reasons.len() {
        0 => None,
        1 => Some(reasons[0].to_owned()),
        _ => Some("mixed".to_owned()),
    })
}

fn is_ignored(finding: &CrawlFinding, whitelist: &CrawlWhitelist, site_url: &str) -> bool {
    finding.error_message.as_deref() != Some("invalid URL")
        && (whitelist.matches(&BrowserUrl::comparable_redacted(&finding.crawled_url))
            || BrowserUrl::is_email_protection(&finding.crawled_url, site_url))
}

fn compute_identities(
    artifact: &CrawlArtifact,
    mixed: bool,
    broken: &[&CrawlFinding],
) -> Vec<String> {
    let mut ids: Vec<String> = if mixed {
        artifact
            .mixed_content
            .iter()
            .map(crate::crawl::types::MixedContentFinding::identity)
            .collect()
    } else {
        broken.iter().map(|f| f.identity()).collect()
    };
    ids.sort();
    ids.dedup();
    ids
}

fn carried_reclassified_ids(
    reclassified: &[String],
    crawl: &CrawlArtifact,
    identities: &[String],
) -> Option<Vec<String>> {
    if reclassified.is_empty() {
        return None;
    }
    let counted: HashSet<&str> = identities.iter().map(String::as_str).collect();
    let mut not_verifiable: HashSet<String> = HashSet::new();
    for finding in &crawl.urls {
        let lbl = finding.error_message.as_deref();
        if LinkClassificationPolicy::not_verifiable(lbl, finding.internal)
            || LinkClassificationPolicy::unchecked(lbl)
            || lbl == Some(AutomatedCheckBlockReason::RateLimited.as_str())
        {
            not_verifiable.insert(finding.identity());
        }
    }
    let observed: HashSet<String> = crawl.observed_urls.iter().map(|u| sha256_hex(u)).collect();
    let complete = !crawl.truncated && !crawl.time_limit_reached && crawl.discovery_complete;
    let carried: Vec<String> = reclassified
        .iter()
        .filter(|id| {
            !counted.contains(id.as_str())
                && (not_verifiable.contains(*id) || (!observed.contains(*id) && !complete))
        })
        .cloned()
        .collect();
    if carried.is_empty() {
        None
    } else {
        Some(carried)
    }
}
