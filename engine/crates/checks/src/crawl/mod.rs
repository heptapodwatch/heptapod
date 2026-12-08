pub mod collector;
pub mod config;
pub mod evaluation;
pub mod html;
pub mod persistence;
pub mod policy;
pub mod psl;
pub mod types;
pub mod url_hygiene;

#[cfg(test)]
mod tests;

use std::sync::Arc;

use heptapod_core::{CheckContext, Clock, LaravelEncrypter};
use heptapod_db::{PersistenceFinalizer, RedisConfig, RunOutcome};
use heptapod_http::GuardedHttpClient;
use sqlx::PgPool;

pub use collector::{
    CollectorError, CrawlCollector, CrawlHttpClient, CrawlRunControl, CrawlSleeper,
    NoopCrawlRunControl, NoopSiteLock, RedisSiteLock, SiteLockGuard, SiteLockProvider,
    TokioCrawlSleeper, parse_retry_after_seconds,
};
pub use config::{
    CrawlRuntimeConfig, CrawlSettings, DEFAULT_CONCURRENCY, DEFAULT_INTERVAL_SECONDS,
    DEFAULT_LOCK_WAIT_SECONDS, DEFAULT_MAX_DEPTH, DEFAULT_MAX_PAGES, DEFAULT_MAX_RESPONSE_BYTES,
    DEFAULT_MAX_STATUS_URLS, DEFAULT_REQUEST_TIMEOUT_SECONDS, DEFAULT_TIMEOUT_SECONDS,
    compute_config_fingerprint, compute_target_fingerprint,
};
pub use evaluation::{CrawlError, CrawlEvaluation};
pub use html::{
    ExtractedLink, PageRobots, extract_links, sanitize_invalid_url, scan_mixed_content,
    scan_mixed_content_with_limit,
};
pub use persistence::{
    CrawlBaseline, CrawlPersistenceFinalizer, CrawlStorage, PgCrawlStorage,
    SiteBrokenLinksSettings, StageError, StageSnapshotInput, format_iso_utc, validate_stage_input,
};
pub use policy::{HtmlPage, LinkClassificationPolicy};
pub use psl::is_same_site_policy;
pub use types::{
    COMPARISON_LIMIT, CrawlArtifact, CrawlDiscoveryReason, CrawlEvidence, CrawlFinding,
    CrawlMetrics, HTML_SCAN_VERSION, MAX_ARTIFACT_BYTES, MAX_LINK_TEXT_BYTES, MAX_URL_BYTES,
    MixedContentFinding, NotCrawlableReason, PresentationPart, ResourceKind, php_json_encode,
    sha256_hex,
};
pub use url_hygiene::{BrowserUrl, CrawlWhitelist, utf8_byte_cut};

/// Runtime dependencies required to execute `broken_links` and `mixed_content` crawl checks.
#[derive(Clone)]
pub struct CrawlEngine {
    pub http: Arc<dyn CrawlHttpClient>,
    pub storage: Arc<dyn CrawlStorage>,
    pub lock: Arc<dyn SiteLockProvider>,
    pub encrypter: LaravelEncrypter,
    pub runtime: CrawlRuntimeConfig,
    pub clock: Arc<dyn Clock>,
    pub sleeper: Arc<dyn CrawlSleeper>,
}

impl CrawlEngine {
    /// Constructs a production `CrawlEngine` backed by PostgreSQL, Redis, and `GuardedHttpClient`.
    pub fn production(
        pool: PgPool,
        redis_config: RedisConfig,
        http_client: Arc<GuardedHttpClient>,
        encrypter: LaravelEncrypter,
        runtime: CrawlRuntimeConfig,
        clock: Arc<dyn Clock>,
    ) -> Self {
        Self {
            http: http_client,
            storage: Arc::new(PgCrawlStorage::new(pool)),
            lock: Arc::new(RedisSiteLock::new(redis_config)),
            encrypter,
            runtime,
            clock,
            sleeper: Arc::new(TokioCrawlSleeper),
        }
    }

    pub async fn execute_broken_links(
        &self,
        context: &CheckContext,
        control: &dyn CrawlRunControl,
    ) -> Result<(RunOutcome, Box<dyn PersistenceFinalizer>), CrawlError> {
        execute_broken_links(self, context, control).await
    }

    pub async fn execute_mixed_content(
        &self,
        context: &CheckContext,
        control: &dyn CrawlRunControl,
    ) -> Result<(RunOutcome, Box<dyn PersistenceFinalizer>), CrawlError> {
        execute_mixed_content(self, context, control).await
    }
}

/// Executes a `broken_links` check run and returns its outcome paired with `CrawlPersistenceFinalizer`.
pub async fn execute_broken_links(
    engine: &CrawlEngine,
    context: &CheckContext,
    control: &dyn CrawlRunControl,
) -> Result<(RunOutcome, Box<dyn PersistenceFinalizer>), CrawlError> {
    let collector = CrawlCollector::new(
        engine.http.as_ref(),
        engine.storage.as_ref(),
        engine.lock.as_ref(),
        &engine.encrypter,
        &engine.runtime,
        engine.clock.as_ref(),
        engine.sleeper.as_ref(),
    );
    let evaluation = CrawlEvaluation::new(&collector, engine.storage.as_ref());
    let outcome = evaluation.execute(context, control, false).await?;
    Ok((outcome, Box::new(CrawlPersistenceFinalizer)))
}

/// Executes a `mixed_content` check run and returns its outcome paired with `CrawlPersistenceFinalizer`.
pub async fn execute_mixed_content(
    engine: &CrawlEngine,
    context: &CheckContext,
    control: &dyn CrawlRunControl,
) -> Result<(RunOutcome, Box<dyn PersistenceFinalizer>), CrawlError> {
    let collector = CrawlCollector::new(
        engine.http.as_ref(),
        engine.storage.as_ref(),
        engine.lock.as_ref(),
        &engine.encrypter,
        &engine.runtime,
        engine.clock.as_ref(),
        engine.sleeper.as_ref(),
    );
    let evaluation = CrawlEvaluation::new(&collector, engine.storage.as_ref());
    let outcome = evaluation.execute(context, control, true).await?;
    Ok((outcome, Box::new(CrawlPersistenceFinalizer)))
}
