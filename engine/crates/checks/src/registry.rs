use std::collections::BTreeMap;
use std::sync::Arc;

use heptapod_core::{
    CheckError, CheckKey, CheckOutcome, Clock, LaravelEncrypter, RunResult, SecretRedactor,
};
use heptapod_db::{
    AttemptControl, DbClaimService, DbError, DbResultRecorder, LiveSignalPublisher, NoopFinalizer,
    PersistenceFinalizer, RecordableRun, RecordedRun, RedisConfig, RunOutcome,
};
use heptapod_http::GuardedHttpClient;
use serde_json::Value;
use sqlx::PgPool;
use thiserror::Error;
use uuid::Uuid;

use crate::crawl::{
    CrawlEngine, CrawlError, CrawlRuntimeConfig, execute_broken_links, execute_mixed_content,
};
use crate::performance::{PerformanceCheck, PerformanceError};
use crate::sitemap::{SitemapError, execute_sitemap};
use crate::uptime::{UptimeCheck, UptimeError};

const FETCH_EXCEPTION_CLASS: &str = "Heptapod\\Contracts\\Http\\FetchException";
const VALIDATION_EXCEPTION_CLASS: &str = "Illuminate\\Validation\\ValidationException";
const LOGIC_EXCEPTION_CLASS: &str = "LogicException";
const RUNTIME_EXCEPTION_CLASS: &str = "RuntimeException";

#[derive(Debug, Error)]
pub enum CheckRunnerError {
    #[error("check type '{0}' is not implemented in the Rust engine yet")]
    UnsupportedCheckType(CheckKey),

    #[error("database error: {0}")]
    Db(#[from] DbError),
}

pub struct CheckRunner {
    pool: PgPool,
    encrypter: LaravelEncrypter,
    live: LiveSignalPublisher,
    claim_service: Arc<DbClaimService>,
    recorder: Arc<DbResultRecorder>,
    http_client: Arc<GuardedHttpClient>,
    uptime: Arc<UptimeCheck>,
    performance: Arc<PerformanceCheck>,
    crawl: Arc<CrawlEngine>,
    clock: Arc<dyn Clock>,
}

impl CheckRunner {
    #[expect(
        clippy::too_many_arguments,
        reason = "wires shared engine runtime services into the check orchestrator"
    )]
    pub fn new(
        pool: PgPool,
        encrypter: LaravelEncrypter,
        redis_config: RedisConfig,
        crawl_runtime: CrawlRuntimeConfig,
        live: LiveSignalPublisher,
        claim_service: Arc<DbClaimService>,
        recorder: Arc<DbResultRecorder>,
        http_client: Arc<GuardedHttpClient>,
        uptime: Arc<UptimeCheck>,
        performance: Arc<PerformanceCheck>,
        clock: Arc<dyn Clock>,
    ) -> Self {
        let crawl = Arc::new(CrawlEngine::production(
            pool.clone(),
            redis_config,
            http_client.clone(),
            encrypter.clone(),
            crawl_runtime,
            clock.clone(),
        ));
        Self {
            pool,
            encrypter,
            live,
            claim_service,
            recorder,
            http_client,
            uptime,
            performance,
            crawl,
            clock,
        }
    }

    pub const fn supports(check_type: CheckKey) -> bool {
        matches!(
            check_type,
            CheckKey::Uptime
                | CheckKey::Performance
                | CheckKey::BrokenLinks
                | CheckKey::MixedContent
                | CheckKey::Sitemap
        )
    }

    pub async fn execute_attempt(
        &self,
        check_id: i64,
        claim_token: Uuid,
    ) -> Result<Option<RecordedRun>, CheckRunnerError> {
        let Some(context) = self
            .claim_service
            .start_attempt(&self.encrypter, check_id, claim_token, self.clock.now())
            .await?
        else {
            return Ok(None);
        };

        if !Self::supports(context.check_type) {
            self.http_client.evict_scope(&context);
            return Err(CheckRunnerError::UnsupportedCheckType(context.check_type));
        }

        let control =
            AttemptControl::new(self.pool.clone(), check_id, claim_token, self.live.clone());

        let mut finalizer: Box<dyn PersistenceFinalizer> = Box::new(NoopFinalizer);
        let mut outcome: Option<RunOutcome> = match control.assert_active().await {
            Err(DbError::Cancelled) => None,
            Err(err) => {
                self.http_client.evict_scope(&context);
                return Err(CheckRunnerError::Db(err));
            }
            Ok(()) => match context.check_type {
                CheckKey::Uptime => match self.uptime.execute(&context, &control).await {
                    Ok(check_outcome) => Some(RunOutcome::Completed(Box::new(check_outcome))),
                    Err(UptimeError::Cancelled) | Err(UptimeError::Db(DbError::Cancelled)) => None,
                    Err(UptimeError::InvalidConfig(msg)) => {
                        Some(RunOutcome::Completed(Box::new(config_invalid_outcome(
                            &msg,
                            &context.secrets,
                            std::slice::from_ref(&context.url),
                        ))))
                    }
                    Err(UptimeError::InvalidHttpStatus) => {
                        let msg = "HTTP summary requires a valid integer status.";
                        let mut params = BTreeMap::new();
                        params.insert("message".to_owned(), Value::String(msg.to_owned()));
                        let mut err_outcome =
                            CheckOutcome::new(RunResult::Errored, "causes.error", params, None);
                        err_outcome.error = Some(CheckError::new(LOGIC_EXCEPTION_CLASS, msg));
                        Some(RunOutcome::Completed(Box::new(err_outcome)))
                    }
                    Err(UptimeError::HttpConfig(err)) => {
                        Some(RunOutcome::Completed(Box::new(generic_errored_outcome(
                            RUNTIME_EXCEPTION_CLASS,
                            &err.to_string(),
                            &context.secrets,
                            std::slice::from_ref(&context.url),
                        ))))
                    }
                    Err(UptimeError::Db(err)) => {
                        self.http_client.evict_scope(&context);
                        return Err(CheckRunnerError::Db(err));
                    }
                },
                CheckKey::Performance => match self.performance.execute(&context).await {
                    Ok(run_outcome) => Some(run_outcome),
                    Err(PerformanceError::InvalidConfig(msg)) => {
                        Some(RunOutcome::Completed(Box::new(config_invalid_outcome(
                            &msg,
                            &context.secrets,
                            std::slice::from_ref(&context.url),
                        ))))
                    }
                    Err(PerformanceError::Db(err @ DbError::HistoryOverflow { .. })) => {
                        Some(RunOutcome::Completed(Box::new(generic_errored_outcome(
                            RUNTIME_EXCEPTION_CLASS,
                            &err.to_string(),
                            &context.secrets,
                            std::slice::from_ref(&context.url),
                        ))))
                    }
                    Err(PerformanceError::Db(err)) => {
                        self.http_client.evict_scope(&context);
                        return Err(CheckRunnerError::Db(err));
                    }
                },
                CheckKey::BrokenLinks => {
                    match execute_broken_links(&self.crawl, &context, &control).await {
                        Ok((run_outcome, fin)) => {
                            finalizer = fin;
                            Some(run_outcome)
                        }
                        Err(CrawlError::Cancelled) | Err(CrawlError::Db(DbError::Cancelled)) => {
                            finalizer = Box::new(crate::crawl::CrawlPersistenceFinalizer);
                            None
                        }
                        Err(CrawlError::InvalidConfig(msg)) => {
                            finalizer = Box::new(crate::crawl::CrawlPersistenceFinalizer);
                            Some(RunOutcome::Completed(Box::new(config_invalid_outcome(
                                &msg,
                                &context.secrets,
                                std::slice::from_ref(&context.url),
                            ))))
                        }
                        Err(CrawlError::Db(err)) => {
                            self.http_client.evict_scope(&context);
                            return Err(CheckRunnerError::Db(err));
                        }
                        Err(err) => {
                            finalizer = Box::new(crate::crawl::CrawlPersistenceFinalizer);
                            Some(RunOutcome::Completed(Box::new(generic_errored_outcome(
                                RUNTIME_EXCEPTION_CLASS,
                                &err.to_string(),
                                &context.secrets,
                                std::slice::from_ref(&context.url),
                            ))))
                        }
                    }
                }
                CheckKey::MixedContent => {
                    match execute_mixed_content(&self.crawl, &context, &control).await {
                        Ok((run_outcome, fin)) => {
                            finalizer = fin;
                            Some(run_outcome)
                        }
                        Err(CrawlError::Cancelled) | Err(CrawlError::Db(DbError::Cancelled)) => {
                            finalizer = Box::new(crate::crawl::CrawlPersistenceFinalizer);
                            None
                        }
                        Err(CrawlError::InvalidConfig(msg)) => {
                            finalizer = Box::new(crate::crawl::CrawlPersistenceFinalizer);
                            Some(RunOutcome::Completed(Box::new(config_invalid_outcome(
                                &msg,
                                &context.secrets,
                                std::slice::from_ref(&context.url),
                            ))))
                        }
                        Err(CrawlError::Db(err)) => {
                            self.http_client.evict_scope(&context);
                            return Err(CheckRunnerError::Db(err));
                        }
                        Err(err) => {
                            finalizer = Box::new(crate::crawl::CrawlPersistenceFinalizer);
                            Some(RunOutcome::Completed(Box::new(generic_errored_outcome(
                                RUNTIME_EXCEPTION_CLASS,
                                &err.to_string(),
                                &context.secrets,
                                std::slice::from_ref(&context.url),
                            ))))
                        }
                    }
                }
                CheckKey::Sitemap => match execute_sitemap(
                    self.http_client.clone(),
                    self.pool.clone(),
                    &context,
                    Some(&control),
                    self.clock.as_ref(),
                )
                .await
                {
                    Ok((run_outcome, fin)) => {
                        finalizer = fin;
                        Some(run_outcome)
                    }
                    Err(SitemapError::Cancelled) | Err(SitemapError::Db(DbError::Cancelled)) => {
                        finalizer = Box::new(crate::sitemap::SitemapPersistenceFinalizer);
                        None
                    }
                    Err(SitemapError::InvalidConfig(msg)) => {
                        finalizer = Box::new(crate::sitemap::SitemapPersistenceFinalizer);
                        Some(RunOutcome::Completed(Box::new(config_invalid_outcome(
                            &msg,
                            &context.secrets,
                            std::slice::from_ref(&context.url),
                        ))))
                    }
                    Err(SitemapError::Db(err)) => {
                        self.http_client.evict_scope(&context);
                        return Err(CheckRunnerError::Db(err));
                    }
                    Err(err) => {
                        finalizer = Box::new(crate::sitemap::SitemapPersistenceFinalizer);
                        Some(RunOutcome::Completed(Box::new(generic_errored_outcome(
                            RUNTIME_EXCEPTION_CLASS,
                            &err.to_string(),
                            &context.secrets,
                            std::slice::from_ref(&context.url),
                        ))))
                    }
                },
                other => {
                    self.http_client.evict_scope(&context);
                    return Err(CheckRunnerError::UnsupportedCheckType(other));
                }
            },
        };

        if let Some(refused) = context.policy_refusals.first()
            && let Some(RunOutcome::Completed(prev)) = outcome
        {
            // One boundary owns policy refusal classification, matching CheckExecutor.php.
            let (key, params) = refused.policy_summary();
            let mut policy_outcome = CheckOutcome::new(RunResult::Errored, key, params, None);
            policy_outcome.evidence = prev.evidence;
            policy_outcome.error = Some(CheckError::new(FETCH_EXCEPTION_CLASS, refused.detail()));
            outcome = Some(RunOutcome::Completed(Box::new(policy_outcome)));
        }

        self.http_client.evict_scope(&context);

        let recordable = RecordableRun {
            check_id,
            claim_token,
            started_at: context.started_at,
            ended_at: self.clock.now(),
            outcome,
            acceptance_revision: context.acceptance_revision,
        };
        let recorded = self
            .recorder
            .record(&recordable, finalizer.as_ref())
            .await?;
        Ok(Some(recorded))
    }
}

fn config_invalid_outcome(message: &str, secrets: &[String], urls: &[String]) -> CheckOutcome {
    let redacted = truncate_error(&SecretRedactor::redact(message, secrets, urls));
    let mut outcome = CheckOutcome::new(
        RunResult::Errored,
        "checks.engine.config_invalid",
        BTreeMap::new(),
        None,
    );
    outcome.error = Some(CheckError::new(VALIDATION_EXCEPTION_CLASS, redacted));
    outcome
}

fn generic_errored_outcome(
    class: &str,
    message: &str,
    secrets: &[String],
    urls: &[String],
) -> CheckOutcome {
    let redacted = truncate_error(&SecretRedactor::redact(message, secrets, urls));
    let mut outcome = CheckOutcome::new(
        RunResult::Errored,
        "checks.engine.errored",
        BTreeMap::new(),
        None,
    );
    outcome.error = Some(CheckError::new(class, redacted));
    outcome
}

fn truncate_error(msg: &str) -> String {
    if msg.is_empty() {
        return "Check execution did not complete.".to_owned();
    }
    msg.chars().take(2048).collect()
}
