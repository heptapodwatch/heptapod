use std::collections::HashMap;

use heptapod_core::{CheckContext, FetchFailure, FetchFailureKind};
use heptapod_db::BoxFuture;
use heptapod_http::{
    FetchRequest, FetchResult, HttpConfigError, PacedHttpClient, RedirectPolicy, TargetHost,
};
use url::Url;

use crate::automated_block::{AutomatedCheckBlock, BODY_PREFIX_BYTES};
use crate::sitemap::SitemapError;
use crate::sitemap::model::{SitemapIssue, public_url};

pub const MAX_REACHABILITY_BATCH_SIZE: usize = 100;

/// Abstraction over `PacedHttpClient` allowing deterministic unit tests without network I/O.
pub trait SitemapPacedFetcher: Send + Sync {
    fn fetch<'a>(
        &'a self,
        request: FetchRequest,
    ) -> BoxFuture<'a, Result<Option<FetchResult>, HttpConfigError>>;

    fn fetch_many<'a>(
        &'a self,
        requests: Vec<FetchRequest>,
    ) -> BoxFuture<'a, Result<Vec<Option<FetchResult>>, HttpConfigError>>;
}

impl SitemapPacedFetcher for PacedHttpClient {
    fn fetch<'a>(
        &'a self,
        request: FetchRequest,
    ) -> BoxFuture<'a, Result<Option<FetchResult>, HttpConfigError>> {
        Box::pin(PacedHttpClient::fetch(self, request))
    }

    fn fetch_many<'a>(
        &'a self,
        requests: Vec<FetchRequest>,
    ) -> BoxFuture<'a, Result<Vec<Option<FetchResult>>, HttpConfigError>> {
        Box::pin(PacedHttpClient::fetch_many(self, requests))
    }
}

pub fn normalized_origin(raw: &str) -> Result<(String, String, u16), SitemapError> {
    let parsed =
        Url::parse(raw).map_err(|_| SitemapError::InvalidConfig(format!("Invalid URL: {raw}")))?;
    let host = parsed
        .host_str()
        .ok_or_else(|| SitemapError::InvalidConfig("Sitemap URL needs a host.".to_owned()))?;
    let normalized_host = TargetHost::normalize(host)
        .map_err(|_| SitemapError::InvalidConfig("Sitemap URL host is invalid.".to_owned()))?;
    let scheme = parsed.scheme().to_ascii_lowercase();
    let port = parsed
        .port_or_known_default()
        .unwrap_or(if scheme == "https" { 443 } else { 80 });
    Ok((scheme, normalized_host, port))
}

pub fn is_same_origin(a: &str, b: &str) -> bool {
    match (normalized_origin(a), normalized_origin(b)) {
        (Ok(oa), Ok(ob)) => oa == ob,
        _ => false,
    }
}

pub fn build_sitemap_request(
    context: &CheckContext,
    method: &str,
    url: &str,
    max_bytes: usize,
    operator: bool,
) -> Result<FetchRequest, SitemapError> {
    let site_origin = normalized_origin(&context.url)?;
    let target_origin = normalized_origin(url)?;

    let mut req = FetchRequest::new(url)
        .method(method)
        .max_wire_bytes(max_bytes)
        .max_decoded_bytes(max_bytes)
        .redirects(if operator {
            RedirectPolicy::Operator
        } else {
            RedirectPolicy::Untrusted
        })
        .site_host(site_origin.1.clone())
        .timeout_seconds(10.0)
        .accepted_statuses((200..=599).collect())
        .refusal_is_finding(!operator);

    if target_origin == site_origin {
        let mut grouped: Vec<(String, Vec<String>)> = Vec::new();
        let mut positions: HashMap<String, usize> = HashMap::new();
        for pair in &context.crawler_headers {
            let lower = pair.name.to_ascii_lowercase();
            if let Some(&idx) = positions.get(&lower) {
                grouped[idx].1.push(pair.value.clone());
            } else {
                positions.insert(lower.clone(), grouped.len());
                grouped.push((lower, vec![pair.value.clone()]));
            }
        }
        req.headers = grouped;
    }

    Ok(req)
}

/// Preserves explicit bot/rate-limit block evidence while converting ordinary non-200 statuses into `HttpStatus` failures.
pub fn classify_response(response: FetchResult) -> FetchResult {
    if response.failure.is_some() || response.status == Some(200) {
        return response;
    }
    let prefix_len = response.body.len().min(BODY_PREFIX_BYTES);
    if AutomatedCheckBlock::reason(
        response.status,
        &response.headers,
        &response.body[..prefix_len],
    )
    .is_some()
    {
        return response;
    }

    let mut failure = FetchFailure::new(FetchFailureKind::HttpStatus);
    failure.status = response.status;
    FetchResult {
        status: response.status,
        body: Vec::new(),
        headers: Vec::new(),
        failure: Some(failure),
        transfers: response.transfers,
        effective_url: None,
        certificate: None,
        certificate_unavailable_reason: None,
    }
}

pub async fn fetch_document<F: SitemapPacedFetcher + ?Sized>(
    fetcher: &F,
    context: &CheckContext,
    method: &str,
    url: &str,
    max_bytes: usize,
    operator: bool,
) -> Result<Option<FetchResult>, SitemapError> {
    let request = build_sitemap_request(context, method, url, max_bytes, operator)?;
    let Some(mut result) = fetcher.fetch(request).await? else {
        return Ok(None);
    };

    if let Some(ref failure) = result.failure {
        if failure.kind == FetchFailureKind::InvalidRequest
            && (operator || failure.header_name.is_some() || failure.header_position.is_some())
        {
            return Err(SitemapError::FetchFailed(Box::new(failure.clone())));
        }
        if failure.kind == FetchFailureKind::TooLarge
            && let Some(status) = failure.status
            && !(200..=299).contains(&status)
        {
            let mut status_failure = FetchFailure::new(FetchFailureKind::HttpStatus);
            status_failure.status = Some(status);
            result = FetchResult {
                status: Some(status),
                body: Vec::new(),
                headers: Vec::new(),
                failure: Some(status_failure),
                transfers: result.transfers,
                effective_url: None,
                certificate: None,
                certificate_unavailable_reason: None,
            };
        }
    }

    Ok(Some(classify_response(result)))
}

/// Fetches probe requests in bounded chunks of 100 and trims retained bodies to 16 KiB.
pub async fn fetch_probe_batches<F, C, Fut>(
    fetcher: &F,
    requests: Vec<(String, FetchRequest)>,
    mut after_chunk: Option<C>,
) -> Result<Vec<(String, Option<FetchResult>)>, SitemapError>
where
    F: SitemapPacedFetcher + ?Sized,
    C: FnMut(&[(String, Option<FetchResult>)]) -> Fut,
    Fut: std::future::Future<Output = Result<(), SitemapError>>,
{
    let mut results: Vec<(String, Option<FetchResult>)> = Vec::with_capacity(requests.len());
    let mut iter = requests.into_iter().peekable();

    while iter.peek().is_some() {
        if !results.is_empty()
            && let Some(cb) = after_chunk.as_mut()
        {
            cb(&results).await?;
        }

        let mut targets = Vec::with_capacity(MAX_REACHABILITY_BATCH_SIZE);
        let mut batch_reqs = Vec::with_capacity(MAX_REACHABILITY_BATCH_SIZE);
        for _ in 0..MAX_REACHABILITY_BATCH_SIZE {
            let Some((target, req)) = iter.next() else {
                break;
            };
            targets.push(target);
            batch_reqs.push(req);
        }

        let responses = fetcher.fetch_many(batch_reqs).await?;
        for (target, maybe_resp) in targets.into_iter().zip(responses) {
            let mapped = maybe_resp.map(|resp| {
                let mut classified = classify_response(resp);
                if classified.body.len() > BODY_PREFIX_BYTES {
                    classified.body.truncate(BODY_PREFIX_BYTES);
                }
                classified
            });
            results.push((target, mapped));
        }
    }

    Ok(results)
}

pub fn answered(results: &[(String, Option<FetchResult>)], head_only: bool) -> usize {
    results
        .iter()
        .filter(|(_, res)| {
            res.as_ref().is_some_and(|r| {
                !head_only
                    || r.failure
                        .as_ref()
                        .is_none_or(|f| f.kind != FetchFailureKind::HttpStatus)
            })
        })
        .count()
}

pub fn reachability_issues(
    url: &str,
    response: &FetchResult,
    secrets: &[String],
    legacy_check_url: Option<&str>,
) -> Result<Vec<SitemapIssue>, SitemapError> {
    let Some(ref failure) = response.failure else {
        return Ok(Vec::new());
    };
    if failure.kind == FetchFailureKind::InvalidRequest
        && (failure.header_name.is_some() || failure.header_position.is_some())
    {
        return Err(SitemapError::FetchFailed(Box::new(failure.clone())));
    }
    if failure.kind == FetchFailureKind::TooLarge && failure.status == Some(200) {
        return Ok(Vec::new());
    }
    Ok(vec![SitemapIssue::from_failure(
        public_url(url, secrets, legacy_check_url),
        failure,
    )])
}
