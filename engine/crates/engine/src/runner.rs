use std::collections::HashSet;
use std::path::PathBuf;
use std::sync::{Arc, Mutex};
use std::time::{Duration as StdDuration, Instant};

use anyhow::{Context, Result, bail};
use chrono::{DateTime, Duration, Utc};
use heptapod_checks::{
    AllAddonsDiscardFinalizer, CheckRunner, PerformanceCheck, PgPerformanceHistory,
    RedisMonitorOutageGuard, RedisRetryBudget, TokioChunkedSleeper, UptimeCheck,
};
use heptapod_core::{CheckKey, Clock, ExecutionBudget, FrozenClock, SystemClock};
use heptapod_db::{
    CheckDataMaintenance, CheckTypeAvailability, ClaimedCheck, DbClaimService, DbResultRecorder,
    EngineEnv, LiveSignalPublisher, RedisConfig, RetentionPolicy,
};
use heptapod_http::{
    GuardedHttpClient, GuardedHttpClientConfig, GuardedTlsFetcher, SystemTargetResolver,
    TargetAddressPolicy, TlsFetchConfig,
};
use serde_json::json;
use sqlx::PgPool;
use sqlx::postgres::PgListener;
use tokio::sync::{Notify, Semaphore, watch};
use tokio::task::JoinSet;
use uuid::Uuid;

use crate::telemetry::{MemorySnapshot, RunOnceReport};

const WAKE_CHANNEL: &str = "heptapod_engine_wake";
const DISPATCH_INTERVAL_SECONDS: u64 = 5;
/// Touched after every successful dispatcher tick; the container healthcheck requires it fresh.
const TICK_FILE: &str = "/tmp/heptapod-engine-tick";
/// Laravel's cache-driver maintenance flag (`APP_MAINTENANCE_DRIVER=cache`, `APP_MAINTENANCE_STORE=redis`).
pub(crate) const MAINTENANCE_CACHE_KEY: &str = "illuminate:foundation:down";

#[derive(Debug, Clone)]
pub struct DaemonConfig {
    pub owned_types: Vec<CheckKey>,
    pub fast_concurrency: usize,
    pub crawl_concurrency: usize,
    pub browser_concurrency: usize,
    pub batch_size: i64,
    pub enable_maintenance: bool,
    /// False only on a dev stack (HEPTAPOD_ENGINE_DISPATCH=false): heartbeat without claiming or running checks.
    pub claim_checks: bool,
}

#[derive(Debug, Clone)]
pub struct MaintainCheckDataConfig {
    pub from: Option<DateTime<Utc>>,
    pub until: Option<DateTime<Utc>>,
    pub clock: Option<DateTime<Utc>>,
}

#[derive(Debug, Clone)]
pub enum RunOnceTarget {
    AttemptId(i64),
    CheckId(i64),
}

#[derive(Debug, Clone)]
pub struct RunOnceConfig {
    pub target: RunOnceTarget,
    pub peak_out: Option<PathBuf>,
    pub clock: Option<DateTime<Utc>>,
}

#[derive(Debug, Clone)]
pub struct DispatchConfig {
    pub owned_types: Vec<CheckKey>,
    pub batch_size: i64,
}

struct EngineRuntime {
    pool: PgPool,
    claim_service: Arc<DbClaimService>,
    runner: Arc<CheckRunner>,
    clock: Arc<dyn Clock>,
    maintenance: MaintenanceFlag,
    deliveries: Arc<crate::notify::DeliverySender>,
    live: LiveSignalPublisher,
}

/// Reads `php artisan down`, as the PHP queue workers do: no new work while the app is down.
struct MaintenanceFlag {
    redis: RedisConfig,
    conn: tokio::sync::Mutex<Option<redis::aio::MultiplexedConnection>>,
}

impl MaintenanceFlag {
    async fn is_down(&self) -> Result<bool> {
        let mut guard = self.conn.lock().await;
        if guard.is_none() {
            let client = redis::Client::open(self.redis.cache_connection_info())?;
            let conn = tokio::time::timeout(
                StdDuration::from_secs(2),
                client.get_multiplexed_async_connection(),
            )
            .await
            .context("redis connect timeout")??;
            *guard = Some(conn);
        }
        let Some(conn) = guard.as_mut() else {
            bail!("redis connection unavailable");
        };
        let exists: Result<bool, redis::RedisError> = tokio::time::timeout(
            StdDuration::from_secs(2),
            redis::cmd("EXISTS")
                .arg(self.redis.cache_key(MAINTENANCE_CACHE_KEY))
                .query_async(conn),
        )
        .await
        .context("redis maintenance read timeout")?;
        if exists.is_err() {
            *guard = None;
        }
        Ok(exists?)
    }
}

async fn build_runtime(
    env: &EngineEnv,
    clock: Arc<dyn Clock>,
    retry_budget_cap: u64,
) -> Result<EngineRuntime> {
    let pool = env
        .db
        .connect_pool()
        .await
        .context("failed to connect to PostgreSQL")?;
    let encrypter = env.encrypter().context("invalid APP_KEY configuration")?;
    let live = LiveSignalPublisher::new(Some(env.redis.clone()), Some(env.reverb.clone()));

    let availability =
        CheckTypeAvailability::new(env.mail_delivery_enabled, env.browser_enabled, &encrypter);
    let claim_service = Arc::new(DbClaimService::new(
        pool.clone(),
        live.clone(),
        availability.clone(),
    ));
    let recorder = Arc::new(
        DbResultRecorder::new(
            pool.clone(),
            encrypter.clone(),
            env.raw_retention_days,
            live.clone(),
            availability,
        )
        .with_deploys_enabled(env.deploys_enabled),
    );

    let resolver = Arc::new(SystemTargetResolver);
    let policy = Arc::new(
        TargetAddressPolicy::from_embedded()
            .context("failed to load embedded outbound metadata policy")?,
    );
    let ca_file = env.certificate_health_ca_file.as_deref().map(PathBuf::from);

    let http_client = Arc::new(GuardedHttpClient::new(
        resolver.clone(),
        policy.clone(),
        GuardedHttpClientConfig {
            version: env.heptapod_version.clone(),
            ca_file: ca_file.clone(),
        },
    ));
    let tls_fetcher = Arc::new(GuardedTlsFetcher::new(
        resolver.clone(),
        policy.clone(),
        TlsFetchConfig {
            ca_file,
            ..TlsFetchConfig::default()
        },
    ));

    let deliveries = Arc::new(crate::notify::DeliverySender::new(
        pool.clone(),
        encrypter.clone(),
        http_client.clone(),
    ));

    let uptime = Arc::new(UptimeCheck::new(
        http_client.clone(),
        Some(tls_fetcher.clone()),
        Arc::new(TokioChunkedSleeper),
        Arc::new(RedisRetryBudget::new(env.redis.clone())),
        Arc::new(RedisMonitorOutageGuard::from_env(env.redis.clone())),
        clock.clone(),
        env.uptime_max_response_bytes,
        retry_budget_cap,
    ));
    let performance = Arc::new(PerformanceCheck::new(Arc::new(PgPerformanceHistory::new(
        pool.clone(),
    ))));

    let crawl_runtime = heptapod_checks::crawl::CrawlRuntimeConfig::from_env(&env.heptapod_version)
        .map_err(anyhow::Error::msg)
        .context("invalid crawl runtime configuration")?;
    let runner = Arc::new(CheckRunner::new(
        pool.clone(),
        encrypter,
        env.redis.clone(),
        crawl_runtime,
        live.clone(),
        claim_service.clone(),
        recorder,
        http_client,
        tls_fetcher,
        resolver,
        policy,
        uptime,
        performance,
        clock.clone(),
    ));

    Ok(EngineRuntime {
        pool,
        claim_service,
        runner,
        clock,
        maintenance: MaintenanceFlag {
            redis: env.redis.clone(),
            conn: tokio::sync::Mutex::new(None),
        },
        deliveries,
        live,
    })
}

pub async fn run_daemon(env: EngineEnv, cfg: DaemonConfig) -> Result<()> {
    let owned_types = resolve_owned_types(&cfg.owned_types);
    let unsupported: Vec<CheckKey> = owned_types
        .iter()
        .copied()
        .filter(|t| !CheckRunner::supports(*t))
        .collect();
    if !unsupported.is_empty() {
        bail!(
            "unsupported check types requested for Rust engine: {:?}",
            unsupported
        );
    }

    let fast_concurrency = cfg.fast_concurrency.max(1);
    let crawl_concurrency = cfg.crawl_concurrency.max(1);
    let browser_concurrency = cfg.browser_concurrency.max(1);

    let retry_cap = std::env::var("HEPTAPOD_FAST_CONCURRENCY")
        .ok()
        .and_then(|v| v.parse::<u64>().ok())
        .filter(|&v| v > 0)
        .unwrap_or(fast_concurrency as u64);

    let runtime = build_runtime(&env, Arc::new(SystemClock), retry_cap).await?;
    let heartbeat_id = format!("rust-engine:{}:{}", read_hostname(), std::process::id());

    tracing::info!(
        heartbeat_id = %heartbeat_id,
        owned_types = ?owned_types,
        fast_concurrency,
        crawl_concurrency,
        browser_concurrency,
        batch_size = cfg.batch_size,
        db_pool_max_connections = env.db.pool_max_connections,
        "heptapod-engine daemon starting"
    );

    let fast_sem = Arc::new(Semaphore::new(fast_concurrency));
    let crawl_sem = Arc::new(Semaphore::new(crawl_concurrency));
    let browser_sem = Arc::new(Semaphore::new(browser_concurrency));
    let in_flight: Arc<Mutex<HashSet<(i64, Uuid)>>> = Arc::new(Mutex::new(HashSet::new()));
    let wake_notify = Arc::new(Notify::new());

    let (shutdown_tx, mut shutdown_rx) = watch::channel(false);
    let signal_tx = shutdown_tx.clone();
    tokio::spawn(async move {
        wait_for_shutdown_signal().await;
        let _ = signal_tx.send(true);
    });

    let listener_pool = runtime.pool.clone();
    let listener_wake = wake_notify.clone();
    let listener_shutdown = shutdown_rx.clone();
    let listener_handle = tokio::spawn(async move {
        run_pg_wake_listener(listener_pool, listener_wake, listener_shutdown).await;
    });

    let maintenance_handle = if cfg.enable_maintenance {
        let maint_pool = runtime.pool.clone();
        let maint_redis = env.redis.clone();
        let maint_policy = RetentionPolicy::from_env(&env)
            .context("invalid monitoring retention policy for daemon maintenance")?;
        let maint_shutdown = shutdown_rx.clone();
        Some(tokio::spawn(async move {
            run_hourly_maintenance_loop(maint_pool, maint_redis, maint_policy, maint_shutdown)
                .await;
        }))
    } else {
        None
    };

    let watch_redis = env.redis.clone();
    let watch_shutdown = shutdown_rx.clone();
    let scheduler_watch_handle = tokio::spawn(async move {
        crate::scheduler_watch::run_scheduler_watch(watch_redis, watch_shutdown).await;
    });

    let approved = Arc::new(Notify::new());
    let decide_handle = tokio::spawn(crate::notify::run_decide_loop(
        env.redis.clone(),
        approved.clone(),
        shutdown_rx.clone(),
    ));
    let send_handle = tokio::spawn(crate::notify::run_send_loop(
        runtime.deliveries.clone(),
        runtime.live.clone(),
        env.redis.clone(),
        approved,
        shutdown_rx.clone(),
    ));

    let mut tasks: JoinSet<()> = JoinSet::new();
    let mut tick_interval =
        tokio::time::interval(StdDuration::from_secs(DISPATCH_INTERVAL_SECONDS));
    tick_interval.set_missed_tick_behavior(tokio::time::MissedTickBehavior::Delay);

    loop {
        while tasks.try_join_next().is_some() {}

        tokio::select! {
            biased;
            _ = shutdown_rx.changed() => {
                if *shutdown_rx.borrow() {
                    tracing::info!("shutdown signal received; stopping dispatch loop");
                    break;
                }
            }
            _ = tick_interval.tick() => {
                match dispatch_and_spawn(
                    &runtime,
                    &owned_types,
                    cfg.batch_size,
                    &heartbeat_id,
                    cfg.claim_checks,
                    &fast_sem,
                    &crawl_sem,
                    &browser_sem,
                    &in_flight,
                    &wake_notify,
                    &mut tasks,
                ).await {
                    Ok(()) => {
                        if let Err(err) = std::fs::write(TICK_FILE, b"") {
                            tracing::warn!(error = %err, path = TICK_FILE, "could not record the dispatcher tick");
                        }
                    }
                    Err(err) => tracing::error!(error = %err, "dispatcher tick failed"),
                }
            }
            _ = wake_notify.notified() => {
                if let Err(err) = dispatch_and_spawn(
                    &runtime,
                    &owned_types,
                    cfg.batch_size,
                    &heartbeat_id,
                    cfg.claim_checks,
                    &fast_sem,
                    &crawl_sem,
                    &browser_sem,
                    &in_flight,
                    &wake_notify,
                    &mut tasks,
                ).await {
                    tracing::error!(error = %err, "wake pickup failed");
                }
            }
        }
    }

    let _ = shutdown_tx.send(true);
    listener_handle.abort();
    // A fallback evaluation or decide run in flight is killed with its process; the scheduler or the next engine start
    // repeats it. Sends in flight finish and record their outcomes.
    scheduler_watch_handle.abort();
    decide_handle.abort();
    if let Err(err) = send_handle.await {
        tracing::error!(error = %err, "notification send loop panicked");
    }
    if let Some(handle) = maintenance_handle {
        let _ = handle.await;
    }

    let remaining = tasks.len();
    if remaining > 0 {
        tracing::info!(remaining, "draining in-flight check executions");
    }
    while let Some(res) = tasks.join_next().await {
        if let Err(err) = res {
            tracing::error!(error = %err, "check execution task panicked");
        }
    }
    tracing::info!("heptapod-engine daemon drained and exited cleanly");
    Ok(())
}

#[expect(
    clippy::too_many_arguments,
    reason = "coordinates dispatcher tick, wake pickup, per-queue semaphores and task tracking"
)]
async fn dispatch_and_spawn(
    runtime: &EngineRuntime,
    owned_types: &[CheckKey],
    batch_size: i64,
    heartbeat_id: &str,
    claim_checks: bool,
    fast_sem: &Arc<Semaphore>,
    crawl_sem: &Arc<Semaphore>,
    browser_sem: &Arc<Semaphore>,
    in_flight: &Arc<Mutex<HashSet<(i64, Uuid)>>>,
    wake_notify: &Arc<Notify>,
    tasks: &mut JoinSet<()>,
) -> Result<()> {
    let mut to_spawn: Vec<ClaimedCheck> = Vec::new();
    // While the app is down for maintenance (an upgrade), claim nothing but keep advertising ownership, as PHP does.
    let maintenance = !owned_types.is_empty() && runtime.maintenance.is_down().await?;

    // Only admit checks whose queue semaphore currently has free capacity so claimed
    // Drain and dispatch per queue strictly bounded by that queue's free permit count so unused
    // fast permits cannot over-claim crawl or browser checks and leave them waiting until lease expiry.
    let queues: [(&str, &Arc<Semaphore>); 3] = [
        ("checks-fast", fast_sem),
        ("checks-crawl", crawl_sem),
        ("checks-browser", browser_sem),
    ];
    for (queue_name, sem) in queues {
        let queue_types: Vec<CheckKey> = owned_types
            .iter()
            .copied()
            .filter(|k| match k.queue() {
                "checks-crawl" => queue_name == "checks-crawl",
                "checks-browser" => queue_name == "checks-browser",
                _ => queue_name == "checks-fast",
            })
            .collect();
        let queue_batch = batch_size.min(sem.available_permits() as i64);
        if !claim_checks || maintenance || queue_types.is_empty() || queue_batch <= 0 {
            continue;
        }

        // Drain older already-queued claims first so manual/previously queued work isn't starved.
        let queued = runtime
            .claim_service
            .fetch_queued_for_rust(&queue_types, queue_batch)
            .await?;
        let queued_count = queued.len() as i64;
        to_spawn.extend(queued);

        let remaining_batch = (queue_batch - queued_count).max(0);
        if remaining_batch > 0 {
            let dispatched = runtime
                .claim_service
                .dispatch_due(
                    &queue_types,
                    remaining_batch,
                    None,
                    &AllAddonsDiscardFinalizer,
                )
                .await?;
            if !dispatched.is_empty() {
                tracing::debug!(
                    queue = queue_name,
                    count = dispatched.len(),
                    "dispatched due checks"
                );
            }
            to_spawn.extend(dispatched);
        }
    }
    if !owned_types.is_empty() {
        // One heartbeat per owned check type (`rust-engine:{type}:{instance}`); System health reads the newest.
        let instance_suffix = heartbeat_id
            .strip_prefix("rust-engine:")
            .unwrap_or(heartbeat_id);
        for check_type in owned_types {
            let typed_id = format!("rust-engine:{}:{instance_suffix}", check_type.as_str());
            DbClaimService::record_heartbeat(&runtime.pool, &typed_id).await?;
        }
    }

    for claim in to_spawn {
        if !CheckRunner::supports(claim.check_type) {
            tracing::warn!(
                check_id = claim.check_id,
                check_type = %claim.check_type,
                "skipping unsupported check type"
            );
            continue;
        }
        let sem = match claim.check_type.queue() {
            "checks-crawl" => crawl_sem.clone(),
            "checks-browser" => browser_sem.clone(),
            _ => fast_sem.clone(),
        };
        // Acquire permit before spawning so queued attempts never sit in-process past lease_expires_at.
        let Ok(permit) = sem.try_acquire_owned() else {
            continue;
        };
        let key = (claim.check_id, claim.claim_token);
        let inserted = in_flight
            .lock()
            .map(|mut guard| guard.insert(key))
            .unwrap_or(false);
        if !inserted {
            drop(permit);
            continue;
        }

        let runner = runtime.runner.clone();
        let in_flight_ref = in_flight.clone();
        let wake_ref = wake_notify.clone();

        tasks.spawn(async move {
            let _permit = permit;
            // Match PHP's hard-kill deadline (`timeout + 15s`), leaving 15s of running lease
            // headroom (`timeout + 30s`) to record the errored outcome before lease expiry.
            let hard_deadline =
                std::time::Duration::from_secs(claim.check_type.timeout_seconds() as u64 + 15);
            let outcome = tokio::time::timeout(
                hard_deadline,
                runner.execute_attempt(claim.check_id, claim.claim_token),
            )
            .await;
            match outcome {
                Ok(Ok(Some(recorded))) => {
                    tracing::debug!(
                        check_id = claim.check_id,
                        run_id = ?recorded.run_id,
                        accepted = recorded.accepted,
                        "check attempt recorded"
                    );
                }
                Ok(Ok(None)) => {
                    tracing::debug!(check_id = claim.check_id, "check attempt skipped or stale");
                }
                Ok(Err(err)) => {
                    tracing::error!(
                        check_id = claim.check_id,
                        claim_token = %claim.claim_token,
                        error = %err,
                        "check attempt execution error; recording errored outcome"
                    );
                    if let Err(rec_err) = runner
                        .record_infrastructure_error(
                            claim.check_id,
                            claim.claim_token,
                            &err.to_string(),
                        )
                        .await
                    {
                        tracing::error!(
                            check_id = claim.check_id,
                            claim_token = %claim.claim_token,
                            error = %rec_err,
                            "failed to record infrastructure error outcome"
                        );
                    }
                }
                Err(_) => {
                    tracing::error!(
                        check_id = claim.check_id,
                        claim_token = %claim.claim_token,
                        "check attempt hit hard task deadline; recording errored outcome"
                    );
                    if let Err(rec_err) = runner
                        .record_infrastructure_error(
                            claim.check_id,
                            claim.claim_token,
                            "Check execution exceeded its hard deadline.",
                        )
                        .await
                    {
                        tracing::error!(
                            check_id = claim.check_id,
                            claim_token = %claim.claim_token,
                            error = %rec_err,
                            "failed to record hard deadline error outcome"
                        );
                    }
                }
            }
            if let Ok(mut guard) = in_flight_ref.lock() {
                guard.remove(&key);
            }
            drop(_permit);
            wake_ref.notify_one();
        });
    }

    Ok(())
}

async fn run_pg_wake_listener(
    pool: PgPool,
    wake_notify: Arc<Notify>,
    mut shutdown_rx: watch::Receiver<bool>,
) {
    loop {
        if *shutdown_rx.borrow() {
            return;
        }
        let mut listener = match PgListener::connect_with(&pool).await {
            Ok(l) => l,
            Err(err) => {
                tracing::warn!(error = %err, "failed to connect PgListener; retrying in 2s");
                tokio::select! {
                    _ = tokio::time::sleep(StdDuration::from_secs(2)) => continue,
                    _ = shutdown_rx.changed() => return,
                }
            }
        };
        if let Err(err) = listener.listen(WAKE_CHANNEL).await {
            tracing::warn!(error = %err, channel = WAKE_CHANNEL, "LISTEN failed; retrying in 2s");
            tokio::select! {
                _ = tokio::time::sleep(StdDuration::from_secs(2)) => continue,
                _ = shutdown_rx.changed() => return,
            }
        }
        tracing::info!(
            channel = WAKE_CHANNEL,
            "listening for PostgreSQL wake notifications"
        );
        wake_notify.notify_one();

        loop {
            tokio::select! {
                biased;
                _ = shutdown_rx.changed() => {
                    if *shutdown_rx.borrow() {
                        return;
                    }
                }
                recv = listener.recv() => {
                    match recv {
                        Ok(notification) => {
                            tracing::debug!(
                                channel = notification.channel(),
                                payload = notification.payload(),
                                "received wake notification"
                            );
                            wake_notify.notify_one();
                        }
                        Err(err) => {
                            tracing::warn!(error = %err, "PgListener disconnected; reconnecting");
                            break;
                        }
                    }
                }
            }
        }
    }
}

pub async fn run_once(env: EngineEnv, cfg: RunOnceConfig) -> Result<()> {
    let wall_start = Instant::now();
    let clock: Arc<dyn Clock> = match cfg.clock {
        Some(ts) => Arc::new(FrozenClock::new(ts)),
        None => Arc::new(SystemClock),
    };
    let retry_cap = std::env::var("HEPTAPOD_FAST_CONCURRENCY")
        .ok()
        .and_then(|v| v.parse::<u64>().ok())
        .filter(|&v| v > 0)
        .unwrap_or(2);
    let runtime = build_runtime(&env, clock, retry_cap).await?;

    let (check_id, claim_token, attempt_id) = match cfg.target {
        RunOnceTarget::AttemptId(aid) => {
            let row: Option<(i64, String)> = sqlx::query_as(
                "SELECT check_id, claim_token FROM check_run_attempts WHERE id = $1",
            )
            .bind(aid)
            .fetch_optional(&runtime.pool)
            .await?;
            let (cid, token_str) =
                row.with_context(|| format!("check_run_attempts row {aid} not found"))?;
            let token = Uuid::parse_str(&token_str)
                .with_context(|| format!("invalid claim_token on attempt {aid}"))?;
            (cid, token, Some(aid))
        }
        RunOnceTarget::CheckId(cid) => {
            resolve_or_claim_check(&runtime.pool, cid, runtime.clock.now()).await?
        }
    };

    let recorded = runtime
        .runner
        .execute_attempt(check_id, claim_token)
        .await?;
    let (accepted, run_id) = match recorded {
        Some(r) => (r.accepted, r.run_id),
        None => (false, None),
    };

    let mem = MemorySnapshot::capture();
    let report = RunOnceReport::new(
        check_id,
        attempt_id,
        run_id,
        accepted,
        wall_start.elapsed().as_secs_f64(),
        mem,
    );

    if let Some(peak_path) = &cfg.peak_out {
        report
            .write_to_path(peak_path)
            .with_context(|| format!("failed to write telemetry to {}", peak_path.display()))?;
    }
    let line = serde_json::to_string(&report)?;
    println!("{line}");
    Ok(())
}

struct CheckClaimRow {
    check_type: String,
    claim_token: Option<Uuid>,
    run_started_at: Option<DateTime<Utc>>,
    next_run_at: DateTime<Utc>,
}

impl<'r> sqlx::FromRow<'r, sqlx::postgres::PgRow> for CheckClaimRow {
    fn from_row(row: &'r sqlx::postgres::PgRow) -> std::result::Result<Self, sqlx::Error> {
        use sqlx::Row;
        Ok(Self {
            check_type: row.try_get("type")?,
            claim_token: row.try_get("claim_token")?,
            run_started_at: row.try_get("run_started_at")?,
            next_run_at: row.try_get("next_run_at")?,
        })
    }
}

async fn resolve_or_claim_check(
    pool: &PgPool,
    check_id: i64,
    app_now: DateTime<Utc>,
) -> Result<(i64, Uuid, Option<i64>)> {
    let mut tx = pool.begin().await?;
    let row: Option<CheckClaimRow> = sqlx::query_as(
        "SELECT type, claim_token, run_started_at, next_run_at FROM checks WHERE id = $1 FOR UPDATE",
    )
    .bind(check_id)
    .fetch_optional(&mut *tx)
    .await?;

    let CheckClaimRow {
        check_type: check_type_str,
        claim_token: existing_token,
        run_started_at,
        next_run_at,
    } = row.with_context(|| format!("check {check_id} not found"))?;
    let check_type: CheckKey = check_type_str
        .parse()
        .with_context(|| format!("unknown check type: {check_type_str}"))?;

    if let Some(token) = existing_token
        && run_started_at.is_none()
    {
        let token_str = token.to_string();
        let aid: Option<i64> =
            sqlx::query_scalar("SELECT id FROM check_run_attempts WHERE claim_token = $1 LIMIT 1")
                .bind(&token_str)
                .fetch_optional(&mut *tx)
                .await?;
        tx.commit().await?;
        return Ok((check_id, token, aid));
    }

    let db_now: DateTime<Utc> = sqlx::query_scalar("SELECT clock_timestamp()")
        .fetch_one(&mut *tx)
        .await?;
    let queue = check_type.queue();
    let lease_secs = ExecutionBudget::queued_lease_seconds(queue);
    let token = Uuid::new_v4();
    let lease_expires_at = db_now + Duration::seconds(lease_secs);

    if let Some(old_token) = existing_token {
        let old_str = old_token.to_string();
        sqlx::query(
            r#"
            UPDATE check_run_attempts
            SET phase = 'skipped', finished_at = $2, note = 'lease_replaced'
            WHERE claim_token = $1 AND phase IN ('queued', 'running')
            "#,
        )
        .bind(&old_str)
        .bind(app_now)
        .execute(&mut *tx)
        .await?;
    }

    sqlx::query(
        r#"
        UPDATE checks
        SET awaiting_result_since = COALESCE(awaiting_result_since, $2),
            claim_token = $3,
            dispatched_at = $4,
            lease_expires_at = $5,
            manual_run = true,
            run_started_at = NULL,
            active_run_id = NULL,
            updated_at = $2
        WHERE id = $1
        "#,
    )
    .bind(check_id)
    .bind(app_now)
    .bind(token)
    .bind(db_now)
    .bind(lease_expires_at)
    .execute(&mut *tx)
    .await?;

    let token_str = token.to_string();
    let due_at = next_run_at.min(app_now);
    let attempt_id: i64 = sqlx::query_scalar(
        r#"
        INSERT INTO check_run_attempts (
            check_id, claim_token, phase, queue,
            actor_user_id, actor_token_id, origin, requested_at, due_at
        )
        VALUES ($1, $2, 'queued', $3, NULL, NULL, 'system', $4, $5)
        RETURNING id
        "#,
    )
    .bind(check_id)
    .bind(&token_str)
    .bind(queue)
    .bind(app_now)
    .bind(due_at)
    .fetch_one(&mut *tx)
    .await?;

    tx.commit().await?;
    Ok((check_id, token, Some(attempt_id)))
}

pub async fn dispatch_once(env: EngineEnv, cfg: DispatchConfig) -> Result<()> {
    let owned_types = resolve_owned_types(&cfg.owned_types);
    let pool = env.db.connect_pool().await?;
    let live = LiveSignalPublisher::new(Some(env.redis.clone()), Some(env.reverb.clone()));
    let availability = CheckTypeAvailability::new(
        env.mail_delivery_enabled,
        env.browser_enabled,
        &env.encrypter().context("invalid APP_KEY configuration")?,
    );
    let claim_service = DbClaimService::new(pool, live, availability);

    // A debug claim must not advertise ownership: PHP would give these types up for 60 s with no daemon running them.
    let claimed = claim_service
        .dispatch_due(
            &owned_types,
            cfg.batch_size,
            None,
            &AllAddonsDiscardFinalizer,
        )
        .await?;

    let summary = json!({
        "claimed": claimed.len(),
        "checks": claimed.iter().map(|c| json!({
            "check_id": c.check_id,
            "check_type": c.check_type.as_str(),
            "claim_token": c.claim_token.to_string(),
        })).collect::<Vec<_>>(),
    });
    println!("{}", serde_json::to_string(&summary)?);
    Ok(())
}

pub async fn maintain_check_data(env: EngineEnv, cfg: MaintainCheckDataConfig) -> Result<()> {
    let policy = RetentionPolicy::from_env(&env).context("invalid retention policy")?;
    let pool = env.db.connect_pool().await?;
    let maintenance = CheckDataMaintenance::new(pool, Some(env.redis.clone()));
    let at = cfg.clock.unwrap_or_else(Utc::now);
    let report = maintenance
        .maintain(at, cfg.from, cfg.until, policy)
        .await
        .context("check data maintenance failed")?;
    for skipped in &report.skipped {
        tracing::warn!(
            partition = %skipped.partition,
            missing_buckets = skipped.missing_buckets,
            "Check run retention skipped an unfinalised partition."
        );
    }
    println!("{}", serde_json::to_string(&report)?);
    Ok(())
}

async fn run_hourly_maintenance_loop(
    pool: PgPool,
    redis: heptapod_db::RedisConfig,
    policy: RetentionPolicy,
    mut shutdown_rx: watch::Receiver<bool>,
) {
    let maintenance = CheckDataMaintenance::new(pool, Some(redis));
    loop {
        if *shutdown_rx.borrow() {
            return;
        }
        let now = Utc::now();
        let secs_into_hour = now.timestamp().rem_euclid(3600);
        let wait_secs = u64::try_from((3600 - secs_into_hour).max(1)).unwrap_or(3600);
        tokio::select! {
            biased;
            _ = shutdown_rx.changed() => {
                if *shutdown_rx.borrow() {
                    return;
                }
            }
            _ = tokio::time::sleep(StdDuration::from_secs(wait_secs)) => {}
        }
        if *shutdown_rx.borrow() {
            return;
        }
        let started_at = Utc::now();
        match maintenance.maintain(started_at, None, None, policy).await {
            Ok(report) => {
                tracing::info!(
                    created = report.created_partitions.len(),
                    dropped = report.dropped_partitions.len(),
                    skipped = report.skipped.len(),
                    duration_seconds = report.duration_seconds,
                    "hourly check data maintenance completed"
                );
            }
            Err(err) => {
                tracing::error!(error = %err, "hourly check data maintenance failed");
            }
        }
    }
}

/// The engine runs every check type; `--types` narrows it for a manual run.
fn resolve_owned_types(cli_types: &[CheckKey]) -> Vec<CheckKey> {
    if cli_types.is_empty() {
        CheckKey::ALL_ENGINE.to_vec()
    } else {
        cli_types.to_vec()
    }
}

fn read_hostname() -> String {
    if let Ok(h) = std::fs::read_to_string("/etc/hostname") {
        let trimmed = h.trim();
        if !trimmed.is_empty() {
            return trimmed.to_owned();
        }
    }
    std::env::var("HOSTNAME")
        .ok()
        .filter(|s| !s.trim().is_empty())
        .unwrap_or_else(|| "heptapod-engine".to_owned())
}

async fn wait_for_shutdown_signal() {
    #[cfg(unix)]
    {
        use tokio::signal::unix::{SignalKind, signal};
        let mut sigterm = signal(SignalKind::terminate()).ok();
        let ctrl_c = tokio::signal::ctrl_c();
        tokio::select! {
            _ = ctrl_c => {}
            _ = async {
                if let Some(ref mut s) = sigterm {
                    let _ = s.recv().await;
                } else {
                    std::future::pending::<()>().await;
                }
            } => {}
        }
    }
    #[cfg(not(unix))]
    {
        let _ = tokio::signal::ctrl_c().await;
    }
}
