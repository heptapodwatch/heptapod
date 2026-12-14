use std::sync::{Arc, Mutex};
use std::time::{Duration as StdDuration, Instant};

use chrono::{DateTime, Duration, Utc};
use heptapod_core::{
    CheckContext, CheckKey, CheckResult, CheckSchedule, ExecutionBudget, LaravelEncrypter,
    PolicyRefusals, PreviousResult,
};
use serde_json::{Value, json};
use sqlx::postgres::PgRow;
use sqlx::{FromRow, PgPool, Postgres, Row, Transaction};
use uuid::Uuid;

use crate::availability::CheckTypeAvailability;
use crate::error::DbError;
use crate::internal::{
    SiteAlertOverrides, awaits_confirming_run, decrypt_execution_secrets,
    load_instance_alert_settings, release_claim_tx,
};
use crate::live::{LiveRunPayload, LiveSignal, LiveSignalPublisher};
use crate::recorder::PersistenceFinalizer;

const OVERDUE_GAP_SECONDS: i64 = 300;
const MAXIMUM_CATCH_UP_WINDOW_SECONDS: i32 = 900;
const MAX_RE_SPREAD_PER_TICK: i64 = 500;

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct ClaimedCheck {
    pub check_id: i64,
    pub check_type: CheckKey,
    pub claim_token: Uuid,
    pub manual_run: bool,
}

#[derive(Debug, Clone)]
pub struct GapRecoveryState {
    pub max_id: i64,
    pub last_id: i64,
    pub cutoff: DateTime<Utc>,
}

pub struct DbClaimService {
    pool: PgPool,
    live: LiveSignalPublisher,
    availability: CheckTypeAvailability,
    gap_state: Mutex<Option<GapRecoveryState>>,
}

impl std::fmt::Debug for DbClaimService {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("DbClaimService").finish()
    }
}

impl DbClaimService {
    pub fn new(
        pool: PgPool,
        live: LiveSignalPublisher,
        availability: CheckTypeAvailability,
    ) -> Self {
        Self {
            pool,
            live,
            availability,
            gap_state: Mutex::new(None),
        }
    }

    pub fn with_defaults(pool: PgPool) -> Self {
        Self::new(
            pool,
            LiveSignalPublisher::noop(),
            CheckTypeAvailability::default(),
        )
    }

    pub fn pool(&self) -> &PgPool {
        &self.pool
    }

    /// Reads PostgreSQL's shared clock (`clock_timestamp()`).
    pub async fn db_now(pool: &PgPool) -> Result<DateTime<Utc>, DbError> {
        let now: DateTime<Utc> = sqlx::query_scalar("SELECT clock_timestamp()")
            .fetch_one(pool)
            .await?;
        Ok(now)
    }

    /// Upserts a dispatcher heartbeat row using PostgreSQL's shared clock.
    pub async fn record_heartbeat(pool: &PgPool, id: &str) -> Result<DateTime<Utc>, DbError> {
        let now = Self::db_now(pool).await?;
        sqlx::query(
            r#"
            INSERT INTO dispatcher_heartbeats (id, last_seen_at)
            VALUES ($1, $2)
            ON CONFLICT (id) DO UPDATE
            SET last_seen_at = EXCLUDED.last_seen_at
            "#,
        )
        .bind(id)
        .bind(now)
        .execute(pool)
        .await?;
        Ok(now)
    }

    /// Exact parity with PHP `ClaimService::dispatchDue()` scoped to `owned_types`.
    pub async fn dispatch_due(
        &self,
        owned_types: &[CheckKey],
        limit: i64,
        now: Option<DateTime<Utc>>,
        finalizer: &dyn PersistenceFinalizer,
    ) -> Result<Vec<ClaimedCheck>, DbError> {
        if !(1..=1000).contains(&limit) {
            return Err(DbError::InvalidArgument(
                "dispatcher batch must contain 1..1000 checks".to_owned(),
            ));
        }
        if owned_types.is_empty() {
            return Ok(Vec::new());
        }

        let mut tx = self.pool.begin().await?;
        // PHP's Check::active(): no claim, gap recovery included, for a type that cannot run now.
        let owned_types = self
            .availability
            .available_types(&mut tx, owned_types)
            .await?;
        if owned_types.is_empty() {
            tx.rollback().await?;
            return Ok(Vec::new());
        }
        let type_names: Vec<&str> = owned_types.iter().map(|k| k.as_str()).collect();
        let initial_gap = self.gap_state.lock().ok().and_then(|guard| guard.clone());
        let at = match now {
            Some(ts) => ts,
            None => {
                sqlx::query_scalar("SELECT clock_timestamp()")
                    .fetch_one(&mut *tx)
                    .await?
            }
        };

        let last_heartbeat: Option<DateTime<Utc>> = sqlx::query_scalar(
            "SELECT last_seen_at FROM dispatcher_heartbeats WHERE id LIKE 'rust-engine:%' ORDER BY last_seen_at DESC LIMIT 1",
        )
        .fetch_optional(&mut *tx)
        .await?;

        let chunk_limit = limit.min(MAX_RE_SPREAD_PER_TICK);
        let (recovery_cutoff, next_gap_state) = continue_gap_recovery(
            &mut tx,
            &type_names,
            at,
            last_heartbeat,
            chunk_limit,
            initial_gap,
        )
        .await?;

        let due_rows: Vec<DueCheckRow> = sqlx::query_as(
            r#"
            SELECT c.id, c.site_id, s.client_id, c.type, c.interval_seconds,
                   c.next_run_at, c.claim_token, c.active_run_id,
                   c.last_loss_started_at, c.manual_run
            FROM checks c
            JOIN sites s ON s.id = c.site_id
            WHERE c.enabled = true
              AND s.paused_at IS NULL
              AND c.type = ANY($1)
              AND (
                  (
                      c.next_run_at <= $2
                      AND c.lease_expires_at IS NULL
                      AND (
                          $3::timestamptz IS NULL
                          OR c.type = 'uptime'
                          OR c.manual_run = true
                          OR c.next_run_at >= $3::timestamptz
                      )
                  )
                  OR (
                      c.claim_token IS NOT NULL
                      AND c.lease_expires_at < $2
                  )
              )
            ORDER BY CASE WHEN c.type = 'uptime' THEN 0 ELSE 1 END,
                     c.next_run_at ASC,
                     c.id ASC
            LIMIT $4
            FOR UPDATE OF c SKIP LOCKED
            "#,
        )
        .bind(&type_names)
        .bind(at)
        .bind(recovery_cutoff)
        .bind(limit)
        .fetch_all(&mut *tx)
        .await?;

        let mut claimed = Vec::with_capacity(due_rows.len());
        let mut post_commit_signals = Vec::new();
        let app_now = Utc::now();

        for row in due_rows {
            let check_key: CheckKey = row.check_type.parse().map_err(|_| {
                DbError::Invariant(format!("unknown check type: {}", row.check_type))
            })?;

            if let (Some(active_run_id), Some(old_token)) = (row.active_run_id, row.claim_token) {
                finalizer.discard(&mut tx, active_run_id, old_token).await?;
            }

            let mut lost: i32 = 0;
            let mut last_loss_started_at = row.last_loss_started_at;
            if let Some(old_token) = row.claim_token {
                let old_token_str = old_token.to_string();
                let replaced: Option<ReplacedAttemptRow> = sqlx::query_as(
                    r#"
                    SELECT a.id, a.phase, a.origin, a.started_at, u.name AS actor_name
                    FROM check_run_attempts a
                    LEFT JOIN users u ON u.id = a.actor_user_id
                    WHERE a.claim_token = $1
                    "#,
                )
                .bind(&old_token_str)
                .fetch_optional(&mut *tx)
                .await?;

                if let Some(rep) = replaced
                    && matches!(rep.phase.as_str(), "queued" | "running")
                {
                    lost = 1;
                    last_loss_started_at = rep.started_at;
                    sqlx::query(
                        "UPDATE check_run_attempts SET phase = 'skipped', finished_at = $2, note = 'lease_replaced' WHERE id = $1",
                    )
                    .bind(rep.id)
                    .bind(app_now)
                    .execute(&mut *tx)
                    .await?;

                    post_commit_signals.push(LiveSignal::for_run(
                        "run.finished",
                        row.site_id,
                        row.client_id,
                        row.id,
                        LiveRunPayload {
                            check_id: row.id,
                            phase: "finished".to_owned(),
                            queue_position: None,
                            progress_n: None,
                            progress_total: None,
                            started_at: rep
                                .started_at
                                .map(|s| s.format("%Y-%m-%dT%H:%M:%S+00:00").to_string()),
                            actor: rep.actor_name,
                            origin: rep.origin,
                            phase_label: None,
                            outcome: Some("skipped".to_owned()),
                            attempt_id: rep.id,
                            check_run_id: None,
                            ended_at: None,
                            result: None,
                        },
                        app_now,
                    ));
                }
            }

            let queue = check_key.queue();
            let lease_secs = ExecutionBudget::queued_lease_seconds(queue);
            let token = Uuid::new_v4();
            let lease_expires_at = at + Duration::seconds(lease_secs);
            let next_run_at = if row.next_run_at <= at {
                CheckSchedule::next_slot(row.id, row.interval_seconds, at)
            } else {
                row.next_run_at
            };

            sqlx::query(
                r#"
                UPDATE checks
                SET awaiting_result_since = COALESCE(awaiting_result_since, $2),
                    lost_attempts = lost_attempts + $3,
                    last_loss_started_at = $4,
                    claim_token = $5,
                    dispatched_at = $6,
                    lease_expires_at = $7,
                    manual_run = false,
                    run_started_at = NULL,
                    active_run_id = NULL,
                    run_headers = NULL,
                    next_run_at = $8,
                    updated_at = $2
                WHERE id = $1
                "#,
            )
            .bind(row.id)
            .bind(app_now)
            .bind(lost)
            .bind(last_loss_started_at)
            .bind(token)
            .bind(at)
            .bind(lease_expires_at)
            .bind(next_run_at)
            .execute(&mut *tx)
            .await?;

            let token_str = token.to_string();
            let due_at = row.next_run_at.min(app_now);
            let attempt_id: i64 = sqlx::query_scalar(
                r#"
                INSERT INTO check_run_attempts (
                    check_id, claim_token, phase, queue,
                    actor_user_id, actor_token_id, origin, requested_at, due_at
                )
                VALUES ($1, $2, 'queued', $3, NULL, NULL, 'scheduled', $4, $5)
                RETURNING id
                "#,
            )
            .bind(row.id)
            .bind(&token_str)
            .bind(queue)
            .bind(app_now)
            .bind(due_at)
            .fetch_one(&mut *tx)
            .await?;

            let queue_position: i64 = sqlx::query_scalar(
                "SELECT COUNT(*) FROM check_run_attempts WHERE queue = $1 AND phase = 'queued' AND id <= $2",
            )
            .bind(queue)
            .bind(attempt_id)
            .fetch_one(&mut *tx)
            .await?;

            post_commit_signals.push(LiveSignal::for_run(
                "run.queued",
                row.site_id,
                row.client_id,
                row.id,
                LiveRunPayload {
                    check_id: row.id,
                    phase: "queued".to_owned(),
                    queue_position: Some(queue_position),
                    progress_n: None,
                    progress_total: None,
                    started_at: None,
                    actor: None,
                    origin: "scheduled".to_owned(),
                    phase_label: None,
                    outcome: None,
                    attempt_id,
                    check_run_id: None,
                    ended_at: None,
                    result: None,
                },
                app_now,
            ));

            claimed.push(ClaimedCheck {
                check_id: row.id,
                check_type: check_key,
                claim_token: token,
                manual_run: false,
            });
        }

        tx.commit().await?;

        if let Ok(mut guard) = self.gap_state.lock() {
            *guard = next_gap_state;
        }

        self.live.publish_all_background(post_commit_signals);
        Ok(claimed)
    }

    /// Picks up checks already claimed (including PHP manual runs created by `RequestCheckRun`)
    /// that have not yet started execution (`run_started_at IS NULL`).
    pub async fn fetch_queued_for_rust(
        &self,
        owned_types: &[CheckKey],
        limit: i64,
    ) -> Result<Vec<ClaimedCheck>, DbError> {
        Self::fetch_queued_for_rust_on(&self.pool, owned_types, limit).await
    }

    pub async fn fetch_queued_for_rust_on(
        pool: &PgPool,
        owned_types: &[CheckKey],
        limit: i64,
    ) -> Result<Vec<ClaimedCheck>, DbError> {
        if owned_types.is_empty() || limit < 1 {
            return Ok(Vec::new());
        }
        let type_names: Vec<&str> = owned_types.iter().map(|k| k.as_str()).collect();
        let rows: Vec<(i64, String, Uuid, bool)> = sqlx::query_as(
            r#"
            SELECT c.id, c.type, c.claim_token, c.manual_run
            FROM checks c
            WHERE c.type = ANY($1)
              AND c.claim_token IS NOT NULL
              AND c.run_started_at IS NULL
            ORDER BY CASE WHEN c.type = 'uptime' THEN 0 ELSE 1 END,
                     c.dispatched_at ASC NULLS LAST,
                     c.id ASC
            LIMIT $2
            "#,
        )
        .bind(&type_names)
        .bind(limit)
        .fetch_all(pool)
        .await?;

        let mut out = Vec::with_capacity(rows.len());
        for (check_id, check_type_str, claim_token, manual_run) in rows {
            let check_type: CheckKey = check_type_str
                .parse()
                .map_err(|_| DbError::Invariant(format!("unknown check type: {check_type_str}")))?;
            out.push(ClaimedCheck {
                check_id,
                check_type,
                claim_token,
                manual_run,
            });
        }
        Ok(out)
    }

    /// Transitions a claimed check from `queued` to `running`, reserves `active_run_id` from
    /// `check_runs_id_seq`, decrypts secrets/headers, loads `PreviousResult`, checks
    /// `confirms_alert`, and returns the populated `CheckContext`.
    pub async fn start_attempt(
        &self,
        encrypter: &LaravelEncrypter,
        check_id: i64,
        claim_token: Uuid,
        app_now: DateTime<Utc>,
    ) -> Result<Option<CheckContext>, DbError> {
        let mut tx = self.pool.begin().await?;

        let check: Option<StartCheckRow> = sqlx::query_as(
            r#"
            SELECT id, site_id, type, config, config_secrets, run_headers,
                   enabled, interval_seconds, next_run_at,
                   claim_token, lease_expires_at, run_started_at,
                   latest_run_result, latest_run_id, latest_run_ended_at,
                   summary, manual_run, pending_reason
            FROM checks
            WHERE id = $1
            FOR UPDATE
            "#,
        )
        .bind(check_id)
        .fetch_optional(&mut *tx)
        .await?;

        let Some(check) = check else {
            tx.rollback().await?;
            return Ok(None);
        };

        if check.claim_token != Some(claim_token) || check.run_started_at.is_some() {
            tracing::info!(
                check_id,
                claim_token = %claim_token,
                "discarded stale or already started check attempt"
            );
            tx.rollback().await?;
            return Ok(None);
        }

        let site: StartSiteRow = sqlx::query_as(
            r#"
            SELECT id, client_id, url, crawler_headers, paused_at,
                   alert_after_minutes, alert_recovery_checks,
                   alert_confirms_other_checks, alert_reminders
            FROM sites
            WHERE id = $1
            "#,
        )
        .bind(check.site_id)
        .fetch_optional(&mut *tx)
        .await?
        .ok_or_else(|| DbError::Invariant(format!("claimed check {check_id} missing site")))?;

        let token_str = claim_token.to_string();
        let attempt: StartAttemptRow = sqlx::query_as(
            r#"
            SELECT a.id, a.origin, u.name AS actor_name
            FROM check_run_attempts a
            LEFT JOIN users u ON u.id = a.actor_user_id
            WHERE a.claim_token = $1
            "#,
        )
        .bind(&token_str)
        .fetch_optional(&mut *tx)
        .await?
        .ok_or_else(|| {
            DbError::Invariant(format!("attempt for claim_token {claim_token} not found"))
        })?;

        let check_key: CheckKey = check
            .check_type
            .parse()
            .map_err(|_| DbError::Invariant(format!("unknown check type: {}", check.check_type)))?;
        if !check.enabled
            || site.paused_at.is_some()
            || !self.availability.is_available(&mut tx, check_key).await?
        {
            sqlx::query(
                "UPDATE check_run_attempts SET phase = 'skipped', finished_at = $2, note = 'check_unavailable' WHERE id = $1",
            )
            .bind(attempt.id)
            .bind(app_now)
            .execute(&mut *tx)
            .await?;
            let cleared_pending = check.pending_reason.is_some();
            release_claim_tx(&mut tx, check.id, true, true, None, app_now).await?;
            tx.commit().await?;

            self.live
                .publish(&LiveSignal::for_run(
                    "run.finished",
                    site.id,
                    site.client_id,
                    check.id,
                    LiveRunPayload {
                        check_id: check.id,
                        phase: "finished".to_owned(),
                        queue_position: None,
                        progress_n: None,
                        progress_total: None,
                        started_at: None,
                        actor: attempt.actor_name,
                        origin: attempt.origin,
                        phase_label: None,
                        outcome: Some("skipped".to_owned()),
                        attempt_id: attempt.id,
                        check_run_id: None,
                        ended_at: None,
                        result: None,
                    },
                    app_now,
                ))
                .await;
            if cleared_pending {
                self.live
                    .publish(&LiveSignal::for_site(
                        site.id,
                        site.client_id,
                        Some(check.id),
                        app_now,
                    ))
                    .await;
            }
            return Ok(None);
        }

        if check.lease_expires_at.is_none() {
            return Err(DbError::Invariant(
                "a claimed check must have a queue lease".to_owned(),
            ));
        }

        let timeout_seconds = check_key.timeout_seconds();
        let running_lease = ExecutionBudget::running_lease_seconds(timeout_seconds);

        let run_id: i64 = sqlx::query_scalar("SELECT nextval('check_runs_id_seq')")
            .fetch_one(&mut *tx)
            .await?;
        let db_now: DateTime<Utc> = sqlx::query_scalar("SELECT clock_timestamp()")
            .fetch_one(&mut *tx)
            .await?;
        let new_lease = db_now + Duration::seconds(running_lease);

        sqlx::query(
            r#"
            UPDATE checks
            SET run_started_at = $2,
                active_run_id = $3,
                lease_expires_at = $4,
                updated_at = $2
            WHERE id = $1
            "#,
        )
        .bind(check.id)
        .bind(app_now)
        .bind(run_id)
        .bind(new_lease)
        .execute(&mut *tx)
        .await?;

        sqlx::query(
            "UPDATE check_run_attempts SET phase = 'running', started_at = $2 WHERE id = $1",
        )
        .bind(attempt.id)
        .bind(app_now)
        .execute(&mut *tx)
        .await?;

        let decrypted = decrypt_execution_secrets(
            encrypter,
            &check.config,
            check.config_secrets.as_deref(),
            check.run_headers.as_deref(),
            site.crawler_headers.as_deref(),
        )?;

        let previous = load_previous_result(&mut tx, &check).await?;

        let site_overrides = SiteAlertOverrides {
            alert_after_minutes: site.alert_after_minutes,
            alert_recovery_checks: site.alert_recovery_checks,
            alert_confirms_other_checks: site.alert_confirms_other_checks,
            alert_reminders: site.alert_reminders,
        };
        let settings = load_instance_alert_settings(&mut tx).await?;
        let confirms_alert =
            awaits_confirming_run(&mut tx, check.id, check_key, &site_overrides, &settings).await?;

        let acceptance_revision = if check_key.guards_acceptance() {
            let rev: i64 = sqlx::query_scalar(
                "SELECT COALESCE((SELECT revision FROM cron_definition_revisions WHERE check_id = $1), 0)",
            )
            .bind(check.id)
            .fetch_one(&mut *tx)
            .await?;
            Some(rev)
        } else {
            None
        };

        tx.commit().await?;

        self.live
            .publish(&LiveSignal::for_run(
                "run.started",
                site.id,
                site.client_id,
                check.id,
                LiveRunPayload {
                    check_id: check.id,
                    phase: "started".to_owned(),
                    queue_position: None,
                    progress_n: None,
                    progress_total: None,
                    started_at: Some(app_now.format("%Y-%m-%dT%H:%M:%S+00:00").to_string()),
                    actor: attempt.actor_name,
                    origin: attempt.origin,
                    phase_label: None,
                    outcome: None,
                    attempt_id: attempt.id,
                    check_run_id: None,
                    ended_at: None,
                    result: None,
                },
                app_now,
            ))
            .await;

        Ok(Some(CheckContext {
            site_id: site.id,
            check_id: check.id,
            check_type: check_key,
            run_id,
            claim_token,
            url: site.url,
            started_at: app_now,
            deadline: app_now + Duration::seconds(timeout_seconds),
            next_run_at: check.next_run_at,
            interval_seconds: check.interval_seconds,
            config: decrypted.merged_config,
            secrets: decrypted.secrets,
            crawler_headers: decrypted.crawler_headers,
            previous,
            manual_run: check.manual_run,
            confirms_alert,
            acceptance_revision,
            policy_refusals: Arc::new(PolicyRefusals::new()),
        }))
    }
}

#[derive(Debug, Default)]
struct AttemptControlState {
    last_active_check: Option<Instant>,
    last_report: Option<Instant>,
    last_phase: Option<String>,
}

/// Throttled (1s) liveness fence and progress reporter matching `app/Checks/Execution/AttemptControl.php`.
pub struct AttemptControl {
    pool: PgPool,
    check_id: i64,
    claim_token: Uuid,
    live: LiveSignalPublisher,
    state: Mutex<AttemptControlState>,
}

impl std::fmt::Debug for AttemptControl {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("AttemptControl")
            .field("check_id", &self.check_id)
            .field("claim_token", &self.claim_token)
            .finish()
    }
}

impl AttemptControl {
    pub fn new(pool: PgPool, check_id: i64, claim_token: Uuid, live: LiveSignalPublisher) -> Self {
        Self {
            pool,
            check_id,
            claim_token,
            live,
            state: Mutex::new(AttemptControlState::default()),
        }
    }

    pub async fn assert_active(&self) -> Result<(), DbError> {
        self.check_active(false).await
    }

    async fn check_active(&self, force: bool) -> Result<(), DbError> {
        let now = Instant::now();
        if !force
            && let Ok(guard) = self.state.lock()
            && let Some(last) = guard.last_active_check
            && now.duration_since(last) < StdDuration::from_secs(1)
        {
            return Ok(());
        }

        let token_str = self.claim_token.to_string();
        let active: bool = sqlx::query_scalar(
            r#"
            SELECT EXISTS (
                SELECT 1
                FROM check_run_attempts AS attempt
                JOIN checks AS check_row ON check_row.id = attempt.check_id
                WHERE attempt.check_id = $1
                  AND attempt.claim_token = $2
                  AND attempt.phase = 'running'
                  AND attempt.cancel_requested_at IS NULL
                  AND check_row.claim_token = $3
            )
            "#,
        )
        .bind(self.check_id)
        .bind(&token_str)
        .bind(self.claim_token)
        .fetch_one(&self.pool)
        .await?;

        if let Ok(mut guard) = self.state.lock() {
            guard.last_active_check = Some(now);
        }

        if !active {
            return Err(DbError::Cancelled);
        }
        Ok(())
    }

    pub async fn report_progress(
        &self,
        done: i32,
        total: i32,
        phase_label: &str,
    ) -> Result<(), DbError> {
        if done < 0 || total < 1 || done > total || phase_label.len() > 64 {
            return Err(DbError::InvalidArgument("invalid run progress".to_owned()));
        }

        self.assert_active().await?;

        let now = Instant::now();
        // A new phase shows immediately; counters within the same phase are throttled to 1s.
        if let Ok(guard) = self.state.lock()
            && guard.last_phase.as_deref() == Some(phase_label)
            && let Some(last) = guard.last_report
            && now.duration_since(last) < StdDuration::from_secs(1)
        {
            return Ok(());
        }

        let token_str = self.claim_token.to_string();
        let res = sqlx::query(
            r#"
            UPDATE check_run_attempts
            SET progress_done = $3,
                progress_total = $4,
                phase_label = $5
            WHERE check_id = $1
              AND claim_token = $2
              AND phase = 'running'
              AND cancel_requested_at IS NULL
              AND EXISTS (
                  SELECT 1 FROM checks
                  WHERE id = $1 AND claim_token = $6
              )
            "#,
        )
        .bind(self.check_id)
        .bind(&token_str)
        .bind(done)
        .bind(total)
        .bind(phase_label)
        .bind(self.claim_token)
        .execute(&self.pool)
        .await?;

        if res.rows_affected() == 0 {
            self.check_active(true).await?;
            return Ok(());
        }

        if let Ok(mut guard) = self.state.lock() {
            guard.last_report = Some(now);
            guard.last_phase = Some(phase_label.to_owned());
        }

        let info: Option<ProgressSignalRow> = sqlx::query_as(
            r#"
            SELECT a.id AS attempt_id, a.origin, a.started_at, u.name AS actor_name,
                   s.id AS site_id, s.client_id
            FROM check_run_attempts a
            JOIN checks c ON c.id = a.check_id
            JOIN sites s ON s.id = c.site_id
            LEFT JOIN users u ON u.id = a.actor_user_id
            WHERE a.check_id = $1 AND a.claim_token = $2
            "#,
        )
        .bind(self.check_id)
        .bind(&token_str)
        .fetch_optional(&self.pool)
        .await?;

        if let Some(row) = info {
            self.live
                .publish(&LiveSignal::for_run(
                    "run.progress",
                    row.site_id,
                    row.client_id,
                    self.check_id,
                    LiveRunPayload {
                        check_id: self.check_id,
                        phase: "progress".to_owned(),
                        queue_position: None,
                        progress_n: Some(done),
                        progress_total: Some(total),
                        started_at: row
                            .started_at
                            .map(|s| s.format("%Y-%m-%dT%H:%M:%S+00:00").to_string()),
                        actor: row.actor_name,
                        origin: row.origin,
                        phase_label: Some(phase_label.to_owned()),
                        outcome: None,
                        attempt_id: row.attempt_id,
                        check_run_id: None,
                        ended_at: None,
                        result: None,
                    },
                    Utc::now(),
                ))
                .await;
        }

        Ok(())
    }
}

async fn continue_gap_recovery(
    tx: &mut Transaction<'_, Postgres>,
    owned_types: &[&str],
    at: DateTime<Utc>,
    last_heartbeat: Option<DateTime<Utc>>,
    chunk_limit: i64,
    mut state: Option<GapRecoveryState>,
) -> Result<(Option<DateTime<Utc>>, Option<GapRecoveryState>), DbError> {
    if let Some(hb) = last_heartbeat
        && hb < at - Duration::seconds(OVERDUE_GAP_SECONDS)
    {
        let max_id: i64 = sqlx::query_scalar("SELECT COALESCE(MAX(id), 0) FROM checks")
            .fetch_one(&mut **tx)
            .await?;
        state = Some(GapRecoveryState {
            max_id,
            last_id: 0,
            cutoff: at - Duration::seconds(OVERDUE_GAP_SECONDS),
        });
    }

    let Some(mut active) = state else {
        return Ok((None, None));
    };

    let rows: Vec<(i64, i32)> = sqlx::query_as(
        r#"
        SELECT c.id, c.interval_seconds
        FROM checks c
        JOIN sites s ON s.id = c.site_id
        WHERE c.enabled = true
          AND s.paused_at IS NULL
          AND c.type = ANY($1)
          AND c.type <> 'uptime'
          AND c.id > $2
          AND c.id <= $3
          AND c.claim_token IS NULL
          AND c.lease_expires_at IS NULL
          AND c.manual_run = false
          AND c.next_run_at < $4
        ORDER BY c.id ASC
        LIMIT $5
        FOR UPDATE OF c SKIP LOCKED
        "#,
    )
    .bind(owned_types)
    .bind(active.last_id)
    .bind(active.max_id)
    .bind(active.cutoff)
    .bind(chunk_limit)
    .fetch_all(&mut **tx)
    .await?;

    let mut last_id = active.last_id;
    let count = rows.len() as i64;
    for (id, interval_seconds) in rows {
        let window = interval_seconds.min(MAXIMUM_CATCH_UP_WINDOW_SECONDS);
        let next = CheckSchedule::next_slot(id, window, at);
        sqlx::query("UPDATE checks SET next_run_at = $2 WHERE id = $1")
            .bind(id)
            .bind(next)
            .execute(&mut **tx)
            .await?;
        last_id = id;
    }

    let has_more = count == chunk_limit;
    if has_more {
        active.last_id = last_id;
        let cutoff = active.cutoff;
        Ok((Some(cutoff), Some(active)))
    } else {
        Ok((None, None))
    }
}

async fn load_previous_result(
    tx: &mut Transaction<'_, Postgres>,
    check: &StartCheckRow,
) -> Result<Option<PreviousResult>, DbError> {
    let result: CheckResult = check
        .latest_run_result
        .parse()
        .unwrap_or(CheckResult::Pending);
    if result == CheckResult::Pending {
        return Ok(None);
    }

    let (Some(run_id), Some(ended_at), Some(summary)) = (
        check.latest_run_id,
        check.latest_run_ended_at,
        &check.summary,
    ) else {
        return Err(DbError::Invariant(
            "completed check snapshot is missing its run identity or summary".to_owned(),
        ));
    };

    let run_row: Option<(Option<Value>, Value)> = sqlx::query_as(
        "SELECT metrics, evidence FROM check_runs WHERE id = $1 AND ended_at = $2 LIMIT 1",
    )
    .bind(run_id)
    .bind(ended_at)
    .fetch_optional(&mut **tx)
    .await?;

    let (metrics, evidence) = match run_row {
        Some((m, e)) => (m, e),
        None => (None, json!({})),
    };

    Ok(Some(PreviousResult {
        result,
        run_id: Some(run_id),
        ended_at: Some(ended_at),
        metrics,
        evidence,
        summary: Some(summary.clone()),
    }))
}

#[derive(Debug)]
struct DueCheckRow {
    id: i64,
    site_id: i64,
    client_id: i64,
    check_type: String,
    interval_seconds: i32,
    next_run_at: DateTime<Utc>,
    claim_token: Option<Uuid>,
    active_run_id: Option<i64>,
    last_loss_started_at: Option<DateTime<Utc>>,
}

impl<'r> FromRow<'r, PgRow> for DueCheckRow {
    fn from_row(row: &'r PgRow) -> Result<Self, sqlx::Error> {
        Ok(Self {
            id: row.try_get("id")?,
            site_id: row.try_get("site_id")?,
            client_id: row.try_get("client_id")?,
            check_type: row.try_get("type")?,
            interval_seconds: row.try_get("interval_seconds")?,
            next_run_at: row.try_get("next_run_at")?,
            claim_token: row.try_get("claim_token")?,
            active_run_id: row.try_get("active_run_id")?,
            last_loss_started_at: row.try_get("last_loss_started_at")?,
        })
    }
}

#[derive(Debug)]
struct ReplacedAttemptRow {
    id: i64,
    phase: String,
    origin: String,
    started_at: Option<DateTime<Utc>>,
    actor_name: Option<String>,
}

impl<'r> FromRow<'r, PgRow> for ReplacedAttemptRow {
    fn from_row(row: &'r PgRow) -> Result<Self, sqlx::Error> {
        Ok(Self {
            id: row.try_get("id")?,
            phase: row.try_get("phase")?,
            origin: row.try_get("origin")?,
            started_at: row.try_get("started_at")?,
            actor_name: row.try_get("actor_name")?,
        })
    }
}

#[derive(Debug)]
struct StartCheckRow {
    id: i64,
    site_id: i64,
    check_type: String,
    config: Value,
    config_secrets: Option<String>,
    run_headers: Option<String>,
    enabled: bool,
    interval_seconds: i32,
    next_run_at: DateTime<Utc>,
    claim_token: Option<Uuid>,
    lease_expires_at: Option<DateTime<Utc>>,
    run_started_at: Option<DateTime<Utc>>,
    latest_run_result: String,
    latest_run_id: Option<i64>,
    latest_run_ended_at: Option<DateTime<Utc>>,
    summary: Option<String>,
    manual_run: bool,
    pending_reason: Option<String>,
}

impl<'r> FromRow<'r, PgRow> for StartCheckRow {
    fn from_row(row: &'r PgRow) -> Result<Self, sqlx::Error> {
        Ok(Self {
            id: row.try_get("id")?,
            site_id: row.try_get("site_id")?,
            check_type: row.try_get("type")?,
            config: row.try_get("config")?,
            config_secrets: row.try_get("config_secrets")?,
            run_headers: row.try_get("run_headers")?,
            enabled: row.try_get("enabled")?,
            interval_seconds: row.try_get("interval_seconds")?,
            next_run_at: row.try_get("next_run_at")?,
            claim_token: row.try_get("claim_token")?,
            lease_expires_at: row.try_get("lease_expires_at")?,
            run_started_at: row.try_get("run_started_at")?,
            latest_run_result: row.try_get("latest_run_result")?,
            latest_run_id: row.try_get("latest_run_id")?,
            latest_run_ended_at: row.try_get("latest_run_ended_at")?,
            summary: row.try_get("summary")?,
            manual_run: row.try_get("manual_run")?,
            pending_reason: row.try_get("pending_reason")?,
        })
    }
}

#[derive(Debug)]
struct StartSiteRow {
    id: i64,
    client_id: i64,
    url: String,
    crawler_headers: Option<String>,
    paused_at: Option<DateTime<Utc>>,
    alert_after_minutes: Option<i16>,
    alert_recovery_checks: Option<i16>,
    alert_confirms_other_checks: Option<bool>,
    alert_reminders: Option<String>,
}

impl<'r> FromRow<'r, PgRow> for StartSiteRow {
    fn from_row(row: &'r PgRow) -> Result<Self, sqlx::Error> {
        Ok(Self {
            id: row.try_get("id")?,
            client_id: row.try_get("client_id")?,
            url: row.try_get("url")?,
            crawler_headers: row.try_get("crawler_headers")?,
            paused_at: row.try_get("paused_at")?,
            alert_after_minutes: row.try_get("alert_after_minutes")?,
            alert_recovery_checks: row.try_get("alert_recovery_checks")?,
            alert_confirms_other_checks: row.try_get("alert_confirms_other_checks")?,
            alert_reminders: row.try_get("alert_reminders")?,
        })
    }
}

#[derive(Debug)]
struct StartAttemptRow {
    id: i64,
    origin: String,
    actor_name: Option<String>,
}

impl<'r> FromRow<'r, PgRow> for StartAttemptRow {
    fn from_row(row: &'r PgRow) -> Result<Self, sqlx::Error> {
        Ok(Self {
            id: row.try_get("id")?,
            origin: row.try_get("origin")?,
            actor_name: row.try_get("actor_name")?,
        })
    }
}

#[derive(Debug)]
struct ProgressSignalRow {
    attempt_id: i64,
    origin: String,
    started_at: Option<DateTime<Utc>>,
    actor_name: Option<String>,
    site_id: i64,
    client_id: i64,
}

impl<'r> FromRow<'r, PgRow> for ProgressSignalRow {
    fn from_row(row: &'r PgRow) -> Result<Self, sqlx::Error> {
        Ok(Self {
            attempt_id: row.try_get("attempt_id")?,
            origin: row.try_get("origin")?,
            started_at: row.try_get("started_at")?,
            actor_name: row.try_get("actor_name")?,
            site_id: row.try_get("site_id")?,
            client_id: row.try_get("client_id")?,
        })
    }
}
