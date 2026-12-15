//! Notification delivery: PHP decides, the engine sends (docs/deploy/operations.md, "Notification delivery").
//!
//! - **Decide.** PHP sets the wake flag after it records an event; the engine sets it after it records one or a send
//!   outcome. While it is set, the engine runs `php artisan heptapod:dispatch-notifications --once`, at most every five
//!   seconds. That run completes the recorded outcomes, routes events, and approves every due delivery: it claims it, runs
//!   the send-time rules and stores the rendered content on the row. The scheduler runs the same command every minute.
//! - **Send.** The engine takes each approval once (`heptapod_db::deliveries`), sends it with `heptapod_notify` through
//!   the guarded HTTP client or the mail transport, and records the outcome on the claim.
//!
//! System alerts never come here: PHP sends them itself, so an alert about a stopped engine does not wait for it.

use std::sync::Arc;
use std::time::{Duration, Instant};

use anyhow::{Context, Result, anyhow};
use chrono::{DateTime, Duration as ChronoDuration, Utc};
use heptapod_core::{
    CheckContext, CheckKey, FetchFailure, FetchFailureKind, LaravelEncrypter, SecretRedactor,
};
use heptapod_db::deliveries::{SendOutcome, TakenSend, record_send_outcome, take_approved_sends};
use heptapod_db::live::NOTIFICATIONS_WAKE_KEY;
use heptapod_db::{LiveSignalPublisher, RedisConfig};
use heptapod_http::{
    FetchRequest, GuardedHttpClient, RedirectPolicy, ResolveError, ScopeError, TargetAddressScope,
    TargetHost,
};
use heptapod_notify::http::response::{Verdict, verdict};
use heptapod_notify::http::{SendAttempt, request};
use heptapod_notify::mail::{MailConfig, MailEnvelope, MailTransportError, compose, render};
use heptapod_notify::payload::{ApprovedSend, HttpSend, MailSend};
use redis::FromRedisValue;
use redis::aio::MultiplexedConnection;
use sqlx::PgPool;
use tokio::sync::{Notify, Semaphore, watch};
use tokio::task::JoinSet;
use url::Url;
use uuid::Uuid;

use crate::runner::MAINTENANCE_CACHE_KEY;

const WAKE_POLL: Duration = Duration::from_secs(1);
const DECIDE_DEBOUNCE: Duration = Duration::from_secs(5);
/// Above the command's wait for a running decide (60 s), its pass budget (45 s) and one last pass.
const DECIDE_TIMEOUT: Duration = Duration::from_secs(170);
const SEND_POLL: Duration = Duration::from_secs(2);
const SEND_BATCH: i64 = 20;
const SEND_CONCURRENCY: usize = 8;
/// Inside the claim's 90 s lease: an outcome always lands before PHP could reclaim the delivery.
const SEND_TIMEOUT: Duration = Duration::from_secs(75);
/// PHP `TransportChannel::http()`: 20 s for a whole channel request.
const HTTP_TIMEOUT_SECONDS: f64 = 20.0;

/// Runs the decide command while the wake flag is set, at most every five seconds; after each run the send loop looks
/// for approvals at once.
pub async fn run_decide_loop(
    redis: RedisConfig,
    approved: Arc<Notify>,
    mut shutdown: watch::Receiver<bool>,
) {
    let mut redis = CacheRedis::new(redis);
    let mut last_run: Option<Instant> = None;
    let mut poll = tokio::time::interval(WAKE_POLL);
    poll.set_missed_tick_behavior(tokio::time::MissedTickBehavior::Delay);
    loop {
        tokio::select! {
            biased;
            _ = shutdown.changed() => {
                if *shutdown.borrow() {
                    return;
                }
                continue;
            }
            _ = poll.tick() => {}
        }
        match redis.take_wake().await {
            Ok(true) => {}
            Ok(false) => continue,
            Err(err) => {
                tracing::error!(error = %err, "could not read the notification wake flag");
                continue;
            }
        }
        if let Some(wait) = last_run.map(|at| DECIDE_DEBOUNCE.saturating_sub(at.elapsed()))
            && !wait.is_zero()
        {
            tokio::select! {
                _ = shutdown.changed() => {
                    if *shutdown.borrow() {
                        return;
                    }
                }
                _ = tokio::time::sleep(wait) => {}
            }
        }
        last_run = Some(Instant::now());
        if let Err(err) = crate::php::run_artisan(
            &["heptapod:dispatch-notifications", "--once"],
            DECIDE_TIMEOUT,
            "notification_decide",
        )
        .await
        {
            tracing::error!(error = %err, "notification decide run failed");
        }
        approved.notify_one();
    }
}

/// One loop's connection to the Redis cache store, kept across polls; a failed command drops it and the next poll
/// connects again.
struct CacheRedis {
    config: RedisConfig,
    conn: Option<MultiplexedConnection>,
}

impl CacheRedis {
    fn new(config: RedisConfig) -> Self {
        Self { config, conn: None }
    }

    async fn query<T: FromRedisValue>(&mut self, command: &redis::Cmd) -> Result<T> {
        let conn = match &mut self.conn {
            Some(conn) => conn,
            None => {
                let client = redis::Client::open(self.config.cache_connection_info())?;
                let conn = tokio::time::timeout(
                    Duration::from_secs(2),
                    client.get_multiplexed_async_connection(),
                )
                .await
                .context("redis connect timeout")??;
                self.conn.insert(conn)
            }
        };
        match tokio::time::timeout(Duration::from_secs(2), command.query_async(conn)).await {
            Ok(Ok(value)) => Ok(value),
            Ok(Err(err)) => {
                self.conn = None;
                Err(err.into())
            }
            Err(_) => {
                self.conn = None;
                Err(anyhow!("redis read timeout"))
            }
        }
    }

    /// `php artisan down` (every upgrade): no decide run and no send while it is set.
    async fn app_is_down(&mut self) -> Result<bool> {
        let key = self.config.cache_key(MAINTENANCE_CACHE_KEY);
        self.query(redis::cmd("EXISTS").arg(key)).await
    }

    /// Reads and clears the wake flag, unless the app is down for maintenance: then the flag waits.
    async fn take_wake(&mut self) -> Result<bool> {
        if self.app_is_down().await? {
            return Ok(false);
        }
        let key = self.config.cache_key(NOTIFICATIONS_WAKE_KEY);
        let woken: Option<String> = self.query(redis::cmd("GETDEL").arg(key)).await?;
        Ok(woken.is_some())
    }
}

pub struct DeliverySender {
    pool: PgPool,
    encrypter: LaravelEncrypter,
    http: Arc<GuardedHttpClient>,
    /// The `MAIL_*` transport; a setting the engine cannot send with fails each mail with its reason.
    mail: Result<MailConfig, String>,
}

impl DeliverySender {
    pub fn new(pool: PgPool, encrypter: LaravelEncrypter, http: Arc<GuardedHttpClient>) -> Self {
        let mail =
            MailConfig::from_env(|key| std::env::var(key).ok()).map_err(|err| err.to_string());
        if let Err(err) = &mail {
            tracing::error!(error = %err, "mail notifications cannot be sent with this mail configuration");
        }
        Self {
            pool,
            encrypter,
            http,
            mail,
        }
    }
}

/// Takes and sends approvals: when the decide run finished, and every two seconds for the scheduler's runs. A batch in
/// flight finishes before the loop stops, so every taken send records its outcome.
pub async fn run_send_loop(
    sender: Arc<DeliverySender>,
    live: LiveSignalPublisher,
    redis: RedisConfig,
    approved: Arc<Notify>,
    mut shutdown: watch::Receiver<bool>,
) {
    let mut redis = CacheRedis::new(redis);
    let permits = Arc::new(Semaphore::new(SEND_CONCURRENCY));
    loop {
        tokio::select! {
            biased;
            _ = shutdown.changed() => {
                if *shutdown.borrow() {
                    return;
                }
                continue;
            }
            _ = approved.notified() => {}
            _ = tokio::time::sleep(SEND_POLL) => {}
        }
        match redis.app_is_down().await {
            Ok(false) => {}
            Ok(true) => continue,
            Err(err) => {
                tracing::error!(error = %err, "could not read the maintenance flag; sending nothing");
                continue;
            }
        }
        loop {
            let taken = match take_approved_sends(&sender.pool, Utc::now(), SEND_BATCH).await {
                Ok(taken) => taken,
                Err(err) => {
                    tracing::error!(error = %err, "could not take approved notifications");
                    break;
                }
            };
            if taken.is_empty() {
                break;
            }
            let full = taken.len() as i64 == SEND_BATCH;
            let mut sends = JoinSet::new();
            for send in taken {
                let sender = sender.clone();
                let permits = permits.clone();
                sends.spawn(async move {
                    let _permit = permits.acquire_owned().await;
                    sender.send_and_record(send).await
                });
            }
            let mut recorded = false;
            while let Some(result) = sends.join_next().await {
                match result {
                    Ok(stored) => recorded |= stored,
                    Err(err) => tracing::error!(error = %err, "notification send task panicked"),
                }
            }
            // The next decide run completes the outcomes.
            if recorded {
                live.wake_notifications_background();
            }
            if !full {
                break;
            }
        }
    }
}

fn outcome(
    status: &'static str,
    reason: Option<&str>,
    diagnosis: Option<String>,
    provider_message_id: Option<String>,
) -> SendOutcome {
    SendOutcome {
        status,
        reason: reason.map(str::to_owned),
        diagnosis,
        provider_message_id,
        at: Utc::now(),
    }
}

fn transport_failed(diagnosis: String) -> SendOutcome {
    outcome(
        "failed",
        Some("notifications.transport_failed"),
        Some(diagnosis),
        None,
    )
}

impl DeliverySender {
    /// Sends one taken approval and records its outcome; true when the outcome was stored. A send that cannot be built
    /// (an undecryptable or invalid payload, a rendering limit) records nothing: its lease runs out and PHP approves it
    /// again, as an exception in PHP's own send did.
    async fn send_and_record(&self, taken: TakenSend) -> bool {
        let delivery_id = taken.delivery_id;
        let outcome = match tokio::time::timeout(
            SEND_TIMEOUT,
            self.send(&taken.payload, delivery_id),
        )
        .await
        {
            Ok(Ok(outcome)) => outcome,
            Ok(Err(err)) => {
                tracing::error!(delivery_id, error = %err, "approved notification could not be sent");
                return false;
            }
            Err(_) => transport_failed(format!(
                "TransportException — no answer within {} seconds",
                SEND_TIMEOUT.as_secs()
            )),
        };
        match record_send_outcome(&self.pool, delivery_id, taken.claim_token, &outcome).await {
            Ok(true) => true,
            Ok(false) => {
                tracing::warn!(
                    delivery_id,
                    status = outcome.status,
                    "notification outcome dropped: its claim was released"
                );
                false
            }
            Err(err) => {
                tracing::error!(delivery_id, error = %err, "could not record a notification outcome");
                false
            }
        }
    }

    async fn send(&self, payload: &str, delivery_id: i64) -> Result<SendOutcome> {
        let approved: ApprovedSend = serde_json::from_str(&self.encrypter.decrypt_string(payload)?)
            .context("approved notification payload")?;
        match approved {
            ApprovedSend::Http(send) => self.send_http(*send).await,
            ApprovedSend::Mail(send) => self.send_mail(*send, delivery_id).await,
        }
    }

    async fn send_http(&self, send: HttpSend) -> Result<SendOutcome> {
        let destination = send.destination().context("destination configuration")?;
        // Guzzle draws a random multipart boundary per request.
        let boundary = Uuid::new_v4().simple().to_string();
        let channel_request = request(
            &send.alert,
            &destination,
            SendAttempt {
                destination_id: send.destination_id,
                idempotency_key: &send.idempotency_key,
                timestamp: Utc::now().timestamp(),
                multipart_boundary: &boundary,
            },
        )?;
        let url =
            Url::parse(&channel_request.url).map_err(|_| anyhow!("the channel URL is invalid"))?;
        let host = TargetHost::normalize(
            url.host_str()
                .ok_or_else(|| anyhow!("the channel URL has no host"))?,
        )?;
        // PHP `GuardedDeliveryHttp`: a private address only for a host the Owner lists, and only at its first resolution.
        let private_allowed = send.private_hosts.contains(&host);
        let deadline =
            Utc::now() + ChronoDuration::milliseconds((HTTP_TIMEOUT_SECONDS * 1000.0) as i64);
        let scope = TargetAddressScope::new();
        if send.plain_http_private_only && url.scheme() == "http" {
            let resolved = scope
                .resolve_and_verify(
                    &host,
                    private_allowed.then_some(host.as_str()),
                    !private_allowed,
                    self.http.resolver().as_ref(),
                    self.http.policy(),
                    Some(Instant::now() + Duration::from_secs_f64(HTTP_TIMEOUT_SECONDS)),
                )
                .await;
            let refusal = match resolved {
                Ok(resolution) => resolution
                    .addresses
                    .into_iter()
                    .find_map(|ip| self.http.policy().assert_private_address(ip).err()),
                Err(ScopeError::PolicyRefused(failure)) => Some(failure),
                Err(ScopeError::Resolve(ResolveError::Timeout)) => {
                    Some(Box::new(FetchFailure::new(FetchFailureKind::Timeout)))
                }
                Err(ScopeError::Resolve(ResolveError::DnsFailed(_))) => {
                    Some(Box::new(FetchFailure::new(FetchFailureKind::Dns)))
                }
            };
            if let Some(failure) = refusal {
                return Ok(fetch_failure(&send, &failure));
            }
        }
        let mut fetch = FetchRequest::new(channel_request.url.clone())
            .method(channel_request.method)
            .body(channel_request.body.into_bytes())
            .timeout_seconds(HTTP_TIMEOUT_SECONDS)
            // Every answer is read here: a refusal's body holds the provider's error.
            .accepted_statuses((100..=599).collect())
            .public_profile(false);
        for (name, value) in channel_request.headers {
            fetch = fetch.header(name, value);
        }
        fetch = if private_allowed {
            fetch.redirects(RedirectPolicy::Off)
        } else {
            fetch
                .redirects(RedirectPolicy::Untrusted)
                .max_redirects(0)
                .public_targets_only(true)
        };
        let result = self
            .http
            .fetch_with_scope(
                &fetch,
                &delivery_context(&channel_request.url, deadline),
                &scope,
            )
            .await?;
        if let Some(failure) = &result.failure {
            return Ok(fetch_failure(&send, failure));
        }
        let status = result
            .status
            .ok_or_else(|| anyhow!("a delivery response without a status"))?;
        Ok(
            match verdict(&destination, status, &result.body, &send.secrets) {
                Verdict::Sent {
                    provider_message_id,
                } => outcome("sent", None, None, provider_message_id),
                Verdict::Failed {
                    diagnosis,
                    provider_error,
                } => {
                    let redact = |text: &str| SecretRedactor::redact(text, &send.secrets, &[]);
                    tracing::warn!(
                        destination_id = send.destination_id,
                        channel = %send.channel,
                        http_status = status,
                        provider_error = provider_error.as_deref().map(redact),
                        diagnosis = %redact(&diagnosis),
                        "Notification transport failed."
                    );
                    transport_failed(diagnosis)
                }
            },
        )
    }

    async fn send_mail(&self, send: MailSend, delivery_id: i64) -> Result<SendOutcome> {
        let config = match &self.mail {
            Ok(config) => config,
            Err(err) => return Ok(transport_failed(format!("TransportException — {err}"))),
        };
        let mail = render(&send.model, &send.branding)?;
        let envelope = MailEnvelope {
            to: send.to,
            reply_to: send.reply_to.map(|reply| (reply.address, reply.name)),
            sender_name: send.branding.sender_name.clone(),
        };
        let message = compose(&mail, &envelope, &config.from, &send.attachments)?;
        match heptapod_notify::mail::send(&config.transport, message).await {
            Ok(sent) => Ok(outcome(
                if sent.logged { "logged" } else { "sent" },
                None,
                None,
                Some(sent.message_id),
            )),
            Err(MailTransportError::Transport(diagnosis)) => {
                tracing::warn!(delivery_id, channel = "mail", diagnosis = %diagnosis, "Notification transport failed.");
                Ok(transport_failed(diagnosis))
            }
            Err(err) => Err(err.into()),
        }
    }
}

/// PHP `TransportChannel::send()`'s exception path: a refused address names itself, a DNS failure is the channel's to fix,
/// a response over the size limit says so, and every other transport error is a failed connection.
fn fetch_failure(send: &HttpSend, failure: &FetchFailure) -> SendOutcome {
    if failure.is_policy_refusal() {
        tracing::warn!(
            destination_id = send.destination_id,
            channel = %send.channel,
            target_class = failure.target_class.as_deref(),
            target_address = failure.target_address.as_deref(),
            "Notification destination refused."
        );
        if failure.target_class.as_deref() == Some("unsupported_scheme") {
            // Plain HTTP to a listed host that resolved to a public address.
            return outcome(
                "failed",
                Some("notifications.needs_https"),
                Some(send.diagnoses.needs_https.clone()),
                None,
            );
        }
        let diagnosis = match &failure.target_address {
            Some(address) => send
                .diagnoses
                .destination_refused_address
                .replace(":address", address),
            None => send.diagnoses.destination_refused.clone(),
        };
        return outcome(
            "failed",
            Some("notifications.destination_refused"),
            Some(diagnosis),
            None,
        );
    }
    let diagnosis = match failure.kind {
        FetchFailureKind::Dns => send.diagnoses.dns_failed.clone(),
        FetchFailureKind::TooLarge => failure.detail(),
        _ => "ConnectionException".to_owned(),
    };
    tracing::warn!(
        destination_id = send.destination_id,
        channel = %send.channel,
        failure = failure.kind.as_str(),
        diagnosis = %diagnosis,
        "Notification transport failed."
    );
    transport_failed(diagnosis)
}

/// The guarded client measures every request against a check's context; a delivery is one request with its own deadline
/// and no check.
fn delivery_context(url: &str, deadline: DateTime<Utc>) -> CheckContext {
    let now = Utc::now();
    CheckContext {
        site_id: 0,
        check_id: 0,
        check_type: CheckKey::Uptime,
        run_id: 0,
        claim_token: Uuid::new_v4(),
        url: url.to_owned(),
        started_at: now,
        deadline,
        next_run_at: now,
        interval_seconds: 0,
        config: serde_json::Value::Null,
        secrets: Vec::new(),
        crawler_headers: Vec::new(),
        previous: None,
        manual_run: false,
        confirms_alert: false,
        acceptance_revision: None,
        policy_refusals: Default::default(),
    }
}
