use std::collections::BTreeMap;
use std::sync::Arc;

use heptapod_core::{
    CheckError, CheckKey, CheckOutcome, Clock, LaravelEncrypter, RunResult, SecretRedactor,
};
use heptapod_db::{
    AttemptControl, DbClaimService, DbError, DbResultRecorder, LiveSignalPublisher, NoopFinalizer,
    PersistenceFinalizer, RecordableRun, RecordedRun, RedisConfig, RunOutcome,
};
use heptapod_http::{GuardedHttpClient, GuardedTlsFetcher, TargetAddressPolicy, TargetResolver};
use serde_json::Value;
use sqlx::{AssertSqlSafe, PgPool};
use thiserror::Error;
use uuid::Uuid;

use crate::application_health::{
    ApplicationHealthError, ApplicationHealthPersistenceFinalizer, execute_application_health,
};
use crate::certificate_health::{
    CertificateHealthError, CertificatePersistenceFinalizer, execute_certificate_health,
};
use crate::crawl::{
    CrawlEngine, CrawlError, CrawlRuntimeConfig, execute_broken_links, execute_mixed_content,
};
use crate::cron::{
    CronError, CronPersistenceFinalizer, cron_current_revision, cron_current_revision_tx,
    cron_requires_serialization, execute_cron, execute_cron_in_tx,
};
use crate::dns::{DnsError, DnsPersistenceFinalizer, execute_dns};
use crate::domain::{DomainError, DomainPersistenceFinalizer, execute_domain};
use crate::lighthouse::{LighthouseError, LighthousePersistenceFinalizer, execute_lighthouse};
use crate::mail_delivery::{MailDeliveryError, execute_mail_delivery};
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
    redis_config: RedisConfig,
    live: LiveSignalPublisher,
    claim_service: Arc<DbClaimService>,
    recorder: Arc<DbResultRecorder>,
    http_client: Arc<GuardedHttpClient>,
    tls_fetcher: Arc<GuardedTlsFetcher>,
    target_resolver: Arc<dyn TargetResolver>,
    policy: Arc<TargetAddressPolicy>,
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
        tls_fetcher: Arc<GuardedTlsFetcher>,
        target_resolver: Arc<dyn TargetResolver>,
        policy: Arc<TargetAddressPolicy>,
        uptime: Arc<UptimeCheck>,
        performance: Arc<PerformanceCheck>,
        clock: Arc<dyn Clock>,
    ) -> Self {
        let crawl = Arc::new(CrawlEngine::production(
            pool.clone(),
            redis_config.clone(),
            http_client.clone(),
            encrypter.clone(),
            crawl_runtime,
            clock.clone(),
        ));
        Self {
            pool,
            encrypter,
            redis_config,
            live,
            claim_service,
            recorder,
            http_client,
            tls_fetcher,
            target_resolver,
            policy,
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
                | CheckKey::CertificateHealth
                | CheckKey::ApplicationHealth
                | CheckKey::Dns
                | CheckKey::Domain
                | CheckKey::Lighthouse
                | CheckKey::Cron
                | CheckKey::MailDelivery
        )
    }

    pub async fn execute_attempt(
        &self,
        check_id: i64,
        claim_token: Uuid,
    ) -> Result<Option<RecordedRun>, CheckRunnerError> {
        let Some(mut context) = self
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

        if context.check_type.guards_acceptance() {
            context.acceptance_revision = Some(cron_current_revision(&self.pool, check_id).await?);
        }

        // Match CheckExecutor.php:96-102 & SecretMinimum::tooShort(): refuse trimmed credential
        // values shorter than 4 chars before any outbound request (uptime payload & header names excluded).
        let has_short_secret = has_short_credential_in_config(&context.config)
            || context
                .crawler_headers
                .iter()
                .any(|h| is_short_secret(&h.value));
        if has_short_secret {
            self.http_client.evict_scope(&context);
            let mut outcome = CheckOutcome::new(
                RunResult::Errored,
                "checks.secret_too_short",
                BTreeMap::new(),
                None,
            );
            outcome.error = Some(CheckError::new(
                VALIDATION_EXCEPTION_CLASS,
                "Secrets must be at least 4 characters.",
            ));
            let recordable = RecordableRun {
                check_id,
                claim_token,
                started_at: context.started_at,
                ended_at: self.clock.now(),
                outcome: Some(RunOutcome::Completed(Box::new(outcome))),
                acceptance_revision: context.acceptance_revision,
            };
            let recorded = self.recorder.record(&recordable, &NoopFinalizer).await?;
            return Ok(Some(recorded));
        }

        if context.check_type == CheckKey::Cron
            && cron_requires_serialization(&self.pool, check_id).await?
        {
            self.http_client.evict_scope(&context);
            for attempt_no in 0..2 {
                let mut tx = self.pool.begin().await.map_err(DbError::from)?;
                sqlx::query("SELECT id FROM checks WHERE id = $1 FOR UPDATE")
                    .bind(check_id)
                    .fetch_optional(&mut *tx)
                    .await
                    .map_err(DbError::from)?;

                let mut iter_ctx = context.clone();
                iter_ctx.acceptance_revision =
                    Some(cron_current_revision_tx(&mut tx, check_id).await?);

                match execute_cron_in_tx(tx, &iter_ctx).await {
                    Ok((tx, run_outcome)) => {
                        let acceptance_revision = match &run_outcome {
                            RunOutcome::Completed(co) => {
                                co.acceptance_revision.or(iter_ctx.acceptance_revision)
                            }
                            RunOutcome::NoResult(_) => iter_ctx.acceptance_revision,
                        };
                        let recordable = RecordableRun {
                            check_id,
                            claim_token,
                            started_at: iter_ctx.started_at,
                            ended_at: self.clock.now(),
                            outcome: Some(run_outcome),
                            acceptance_revision,
                        };
                        match self
                            .recorder
                            .record_in_tx(tx, &recordable, &CronPersistenceFinalizer)
                            .await
                        {
                            Ok(recorded) => return Ok(Some(recorded)),
                            Err(err) if attempt_no == 0 && err.is_deadlock() => continue,
                            Err(err) => return Err(CheckRunnerError::Db(err)),
                        }
                    }
                    Err(CronError::Db(err)) if attempt_no == 0 && err.is_deadlock() => continue,
                    Err(CronError::Db(err)) => return Err(CheckRunnerError::Db(err)),
                    Err(CronError::StaleEvaluation) => {
                        let recordable = RecordableRun {
                            check_id,
                            claim_token,
                            started_at: iter_ctx.started_at,
                            ended_at: self.clock.now(),
                            outcome: None,
                            acceptance_revision: iter_ctx.acceptance_revision,
                        };
                        let recorded = self
                            .recorder
                            .record(&recordable, &CronPersistenceFinalizer)
                            .await?;
                        return Ok(Some(recorded));
                    }
                    Err(CronError::InvalidConfig(msg)) => {
                        let recordable = RecordableRun {
                            check_id,
                            claim_token,
                            started_at: iter_ctx.started_at,
                            ended_at: self.clock.now(),
                            outcome: Some(RunOutcome::Completed(Box::new(config_invalid_outcome(
                                &msg,
                                &iter_ctx.secrets,
                                std::slice::from_ref(&iter_ctx.url),
                            )))),
                            acceptance_revision: iter_ctx.acceptance_revision,
                        };
                        let recorded = self
                            .recorder
                            .record(&recordable, &CronPersistenceFinalizer)
                            .await?;
                        return Ok(Some(recorded));
                    }
                    Err(err) => {
                        let recordable = RecordableRun {
                            check_id,
                            claim_token,
                            started_at: iter_ctx.started_at,
                            ended_at: self.clock.now(),
                            outcome: Some(RunOutcome::Completed(Box::new(
                                generic_errored_outcome(
                                    RUNTIME_EXCEPTION_CLASS,
                                    &err.to_string(),
                                    &iter_ctx.secrets,
                                    std::slice::from_ref(&iter_ctx.url),
                                ),
                            ))),
                            acceptance_revision: iter_ctx.acceptance_revision,
                        };
                        let recorded = self
                            .recorder
                            .record(&recordable, &CronPersistenceFinalizer)
                            .await?;
                        return Ok(Some(recorded));
                    }
                }
            }
            return Err(CheckRunnerError::Db(DbError::Invariant(
                "serialized cron retry loop exhausted".to_owned(),
            )));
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
                            "OverflowException",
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
                CheckKey::CertificateHealth => match execute_certificate_health(
                    self.tls_fetcher.clone(),
                    self.pool.clone(),
                    &context,
                    self.clock.as_ref(),
                )
                .await
                {
                    Ok((run_outcome, fin)) => {
                        finalizer = fin;
                        Some(run_outcome)
                    }
                    Err(CertificateHealthError::InvalidConfig(msg)) => {
                        finalizer = Box::new(CertificatePersistenceFinalizer);
                        Some(RunOutcome::Completed(Box::new(config_invalid_outcome(
                            &msg,
                            &context.secrets,
                            std::slice::from_ref(&context.url),
                        ))))
                    }
                    Err(CertificateHealthError::PolicyRefused(failure)) => {
                        finalizer = Box::new(CertificatePersistenceFinalizer);
                        let (key, params) = failure.policy_summary();
                        let mut policy_outcome =
                            CheckOutcome::new(RunResult::Errored, key, params, None);
                        policy_outcome.error =
                            Some(CheckError::new(FETCH_EXCEPTION_CLASS, failure.detail()));
                        Some(RunOutcome::Completed(Box::new(policy_outcome)))
                    }
                    Err(CertificateHealthError::Db(err)) => {
                        self.http_client.evict_scope(&context);
                        return Err(CheckRunnerError::Db(err));
                    }
                    Err(err) => {
                        finalizer = Box::new(CertificatePersistenceFinalizer);
                        Some(RunOutcome::Completed(Box::new(generic_errored_outcome(
                            RUNTIME_EXCEPTION_CLASS,
                            &err.to_string(),
                            &context.secrets,
                            std::slice::from_ref(&context.url),
                        ))))
                    }
                },
                CheckKey::ApplicationHealth => match execute_application_health(
                    self.http_client.clone(),
                    self.pool.clone(),
                    &context,
                    self.clock.as_ref(),
                )
                .await
                {
                    Ok((run_outcome, fin)) => {
                        finalizer = fin;
                        Some(run_outcome)
                    }
                    Err(ApplicationHealthError::InvalidConfig(msg)) => {
                        finalizer = Box::new(ApplicationHealthPersistenceFinalizer);
                        Some(RunOutcome::Completed(Box::new(config_invalid_outcome(
                            &msg,
                            &context.secrets,
                            std::slice::from_ref(&context.url),
                        ))))
                    }
                    Err(ApplicationHealthError::Db(err)) => {
                        self.http_client.evict_scope(&context);
                        return Err(CheckRunnerError::Db(err));
                    }
                    Err(err) => {
                        finalizer = Box::new(ApplicationHealthPersistenceFinalizer);
                        Some(RunOutcome::Completed(Box::new(generic_errored_outcome(
                            RUNTIME_EXCEPTION_CLASS,
                            &err.to_string(),
                            &context.secrets,
                            std::slice::from_ref(&context.url),
                        ))))
                    }
                },
                CheckKey::Dns => match execute_dns(
                    self.pool.clone(),
                    self.target_resolver.clone(),
                    self.policy.clone(),
                    &context,
                    self.clock.as_ref(),
                )
                .await
                {
                    Ok((run_outcome, fin)) => {
                        finalizer = fin;
                        Some(run_outcome)
                    }
                    Err(DnsError::InvalidConfig(msg)) => {
                        finalizer = Box::new(DnsPersistenceFinalizer);
                        Some(RunOutcome::Completed(Box::new(config_invalid_outcome(
                            &msg,
                            &context.secrets,
                            std::slice::from_ref(&context.url),
                        ))))
                    }
                    Err(DnsError::Db(err)) => {
                        self.http_client.evict_scope(&context);
                        return Err(CheckRunnerError::Db(err));
                    }
                    Err(err) => {
                        finalizer = Box::new(DnsPersistenceFinalizer);
                        Some(RunOutcome::Completed(Box::new(generic_errored_outcome(
                            RUNTIME_EXCEPTION_CLASS,
                            &err.to_string(),
                            &context.secrets,
                            std::slice::from_ref(&context.url),
                        ))))
                    }
                },
                CheckKey::Domain => match execute_domain(
                    self.http_client.clone(),
                    self.pool.clone(),
                    Some(self.redis_config.clone()),
                    &context,
                    self.clock.as_ref(),
                )
                .await
                {
                    Ok((run_outcome, fin)) => {
                        finalizer = fin;
                        Some(run_outcome)
                    }
                    Err(DomainError::InvalidConfig(msg)) => {
                        finalizer = Box::new(DomainPersistenceFinalizer);
                        Some(RunOutcome::Completed(Box::new(config_invalid_outcome(
                            &msg,
                            &context.secrets,
                            std::slice::from_ref(&context.url),
                        ))))
                    }
                    Err(DomainError::Db(err)) => {
                        self.http_client.evict_scope(&context);
                        return Err(CheckRunnerError::Db(err));
                    }
                    Err(err) => {
                        finalizer = Box::new(DomainPersistenceFinalizer);
                        Some(RunOutcome::Completed(Box::new(generic_errored_outcome(
                            RUNTIME_EXCEPTION_CLASS,
                            &err.to_string(),
                            &context.secrets,
                            std::slice::from_ref(&context.url),
                        ))))
                    }
                },
                CheckKey::Lighthouse => match execute_lighthouse(
                    self.http_client.clone(),
                    Some(self.tls_fetcher.clone()),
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
                    Err(LighthouseError::Cancelled)
                    | Err(LighthouseError::Db(DbError::Cancelled)) => {
                        finalizer = Box::new(LighthousePersistenceFinalizer);
                        None
                    }
                    Err(LighthouseError::InvalidConfig(msg)) => {
                        finalizer = Box::new(LighthousePersistenceFinalizer);
                        Some(RunOutcome::Completed(Box::new(config_invalid_outcome(
                            &msg,
                            &context.secrets,
                            std::slice::from_ref(&context.url),
                        ))))
                    }
                    Err(LighthouseError::Db(err)) => {
                        self.http_client.evict_scope(&context);
                        return Err(CheckRunnerError::Db(err));
                    }
                    Err(err) => {
                        finalizer = Box::new(LighthousePersistenceFinalizer);
                        Some(RunOutcome::Completed(Box::new(generic_errored_outcome(
                            RUNTIME_EXCEPTION_CLASS,
                            &err.to_string(),
                            &context.secrets,
                            std::slice::from_ref(&context.url),
                        ))))
                    }
                },
                CheckKey::Cron => match execute_cron(self.pool.clone(), &context).await {
                    Ok((run_outcome, fin)) => {
                        finalizer = fin;
                        Some(run_outcome)
                    }
                    Err(CronError::StaleEvaluation) => {
                        finalizer = Box::new(CronPersistenceFinalizer);
                        None
                    }
                    Err(CronError::InvalidConfig(msg)) => {
                        finalizer = Box::new(CronPersistenceFinalizer);
                        Some(RunOutcome::Completed(Box::new(config_invalid_outcome(
                            &msg,
                            &context.secrets,
                            std::slice::from_ref(&context.url),
                        ))))
                    }
                    Err(CronError::Db(err)) => {
                        self.http_client.evict_scope(&context);
                        return Err(CheckRunnerError::Db(err));
                    }
                    Err(err) => {
                        finalizer = Box::new(CronPersistenceFinalizer);
                        Some(RunOutcome::Completed(Box::new(generic_errored_outcome(
                            RUNTIME_EXCEPTION_CLASS,
                            &err.to_string(),
                            &context.secrets,
                            std::slice::from_ref(&context.url),
                        ))))
                    }
                },
                CheckKey::MailDelivery => match execute_mail_delivery(&self.pool, &context).await {
                    Ok(run_outcome) => Some(run_outcome),
                    Err(MailDeliveryError::InvalidConfig(msg)) => {
                        Some(RunOutcome::Completed(Box::new(config_invalid_outcome(
                            &msg,
                            &context.secrets,
                            std::slice::from_ref(&context.url),
                        ))))
                    }
                    Err(MailDeliveryError::Db(err)) => {
                        self.http_client.evict_scope(&context);
                        return Err(CheckRunnerError::Db(err));
                    }
                },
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
        if !recorded.accepted {
            let mut tx = self.pool.begin().await.map_err(DbError::from)?;
            finalizer
                .discard(&mut tx, context.run_id, claim_token)
                .await?;
            tx.commit().await.map_err(DbError::from)?;
        }
        Ok(Some(recorded))
    }

    pub async fn record_infrastructure_error(
        &self,
        check_id: i64,
        claim_token: Uuid,
        message: &str,
    ) -> Result<Option<RecordedRun>, CheckRunnerError> {
        // PHP `CheckExecutor::failed` parity: only a started attempt of the current claim records, from its real start.
        let run_started_at: Option<chrono::DateTime<chrono::Utc>> = sqlx::query_scalar(
            "SELECT run_started_at FROM checks WHERE id = $1 AND claim_token = $2",
        )
        .bind(check_id)
        .bind(claim_token)
        .fetch_optional(&self.pool)
        .await
        .map_err(DbError::from)?
        .flatten();
        let Some(started_at) = run_started_at else {
            return Ok(None);
        };
        let now = self.clock.now();
        let outcome = generic_errored_outcome(RUNTIME_EXCEPTION_CLASS, message, &[], &[]);
        let recordable = RecordableRun {
            check_id,
            claim_token,
            started_at,
            ended_at: now,
            outcome: Some(RunOutcome::Completed(Box::new(outcome))),
            acceptance_revision: None,
        };
        let recorded = self
            .recorder
            .record(&recordable, &AllAddonsDiscardFinalizer)
            .await?;
        Ok(Some(recorded))
    }
}

fn is_short_secret(raw: &str) -> bool {
    !raw.is_empty() && raw.trim().chars().count() < 4
}

fn has_short_credential_in_config(config: &Value) -> bool {
    let Some(obj) = config.as_object() else {
        return false;
    };
    for key in ["secret", "expected_final_redirect_url"] {
        if let Some(val) = obj.get(key).and_then(Value::as_str)
            && is_short_secret(val)
        {
            return true;
        }
    }
    for key in ["headers", "run_headers", "http_client_headers"] {
        if let Some(arr) = obj.get(key).and_then(Value::as_array) {
            for item in arr {
                if let Some(val) = item.get("value").and_then(Value::as_str)
                    && is_short_secret(val)
                {
                    return true;
                }
            }
        }
    }
    false
}

/// Discards staged addon rows when an expired lease is replaced during dispatch.
#[derive(Debug, Default, Clone, Copy)]
pub struct AllAddonsDiscardFinalizer;

impl PersistenceFinalizer for AllAddonsDiscardFinalizer {
    fn finalize<'a>(
        &'a self,
        _tx: &'a mut sqlx::Transaction<'_, sqlx::Postgres>,
        _run: heptapod_core::RunReference,
        _claim_token: Uuid,
    ) -> heptapod_db::BoxFuture<'a, Result<(), DbError>> {
        Box::pin(async { Ok(()) })
    }

    fn discard<'a>(
        &'a self,
        tx: &'a mut sqlx::Transaction<'_, sqlx::Postgres>,
        run_id: i64,
        claim_token: Uuid,
    ) -> heptapod_db::BoxFuture<'a, Result<(), DbError>> {
        Box::pin(async move {
            for table in [
                "crawl_snapshots",
                "sitemap_snapshots",
                "dns_observations",
                "domain_snapshots",
                "certificate_health_snapshots",
                "application_health_snapshots",
                "lighthouse_reports",
            ] {
                let sql = format!(
                    "DELETE FROM {table} WHERE run_id = $1 AND claim_token = $2 AND run_ended_at IS NULL"
                );
                sqlx::query(AssertSqlSafe(sql.as_str()))
                    .bind(run_id)
                    .bind(claim_token)
                    .execute(&mut **tx)
                    .await?;
            }
            sqlx::query("DELETE FROM cron_run_tasks WHERE run_id = $1 AND run_ended_at IS NULL")
                .bind(run_id)
                .execute(&mut **tx)
                .await?;
            Ok(())
        })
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
