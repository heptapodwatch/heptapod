use std::collections::BTreeMap;
use std::future::Future;
use std::pin::Pin;

use chrono::{DateTime, Duration, Utc};
use heptapod_core::{
    CheckKey, CheckOutcome, CheckResult, CheckSchedule, LaravelEncrypter, NoResultReason,
    RedactionContext, RunReference, RunResult, SecretRedactor, SuppressionSubject,
};
use serde_json::{Map, Value, json};
use sqlx::postgres::PgRow;
use sqlx::{FromRow, PgPool, Postgres, Row, Transaction};
use uuid::Uuid;

use crate::availability::CheckTypeAvailability;
use crate::error::DbError;
use crate::incidents::{
    IncidentApplyContext, apply_incident_transitions, dependent_check_ids, incident_is_grouped,
};
use crate::internal::{
    EffectiveAlertSensitivity, SiteAlertOverrides, awaits_catch_up_run, collect_http_url_leaves,
    decrypt_execution_secrets, load_instance_alert_settings, release_claim_tx, site_display_name,
};
use crate::live::{LiveRunPayload, LiveSignal, LiveSignalPublisher, format_iso_micros};
use crate::outbox::{
    EventSiteSnapshot, OutboxRecordParams, record_outbox_event, redact_string_leaves,
};

pub type BoxFuture<'a, T> = Pin<Box<dyn Future<Output = T> + Send + 'a>>;

/// Hook allowing stateful check addons (crawl, sitemap, DNS, certificate, domain, lighthouse, cron,
/// application health) to finalize or discard staged rows inside the recording transaction.
pub trait PersistenceFinalizer: Send + Sync {
    fn finalize<'a>(
        &'a self,
        tx: &'a mut Transaction<'_, Postgres>,
        run: RunReference,
        claim_token: Uuid,
    ) -> BoxFuture<'a, Result<(), DbError>>;

    fn discard<'a>(
        &'a self,
        tx: &'a mut Transaction<'_, Postgres>,
        run_id: i64,
        claim_token: Uuid,
    ) -> BoxFuture<'a, Result<(), DbError>>;
}

#[derive(Debug, Default, Clone, Copy)]
pub struct NoopFinalizer;

impl PersistenceFinalizer for NoopFinalizer {
    fn finalize<'a>(
        &'a self,
        _tx: &'a mut Transaction<'_, Postgres>,
        _run: RunReference,
        _claim_token: Uuid,
    ) -> BoxFuture<'a, Result<(), DbError>> {
        Box::pin(async { Ok(()) })
    }

    fn discard<'a>(
        &'a self,
        _tx: &'a mut Transaction<'_, Postgres>,
        _run_id: i64,
        _claim_token: Uuid,
    ) -> BoxFuture<'a, Result<(), DbError>> {
        Box::pin(async { Ok(()) })
    }
}

#[derive(Debug, Clone)]
pub enum RunOutcome {
    Completed(Box<CheckOutcome>),
    NoResult(NoResultReason),
}

#[derive(Debug, Clone)]
pub struct RecordableRun {
    pub check_id: i64,
    pub claim_token: Uuid,
    pub started_at: DateTime<Utc>,
    pub ended_at: DateTime<Utc>,
    pub outcome: Option<RunOutcome>,
    pub acceptance_revision: Option<i64>,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct RecordedRun {
    pub accepted: bool,
    pub run_id: Option<i64>,
}

#[derive(Clone)]
pub struct DbResultRecorder {
    pool: PgPool,
    encrypter: LaravelEncrypter,
    raw_retention_days: i64,
    live: LiveSignalPublisher,
    availability: CheckTypeAvailability,
    /// `HEPTAPOD_DEPLOYS_ENABLED`: below the Owner toggle (`settings` features.deploys), as `InstanceFeature::Deploys`.
    deploys_enabled: bool,
}

impl std::fmt::Debug for DbResultRecorder {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("DbResultRecorder")
            .field("raw_retention_days", &self.raw_retention_days)
            .finish()
    }
}

impl DbResultRecorder {
    pub fn new(
        pool: PgPool,
        encrypter: LaravelEncrypter,
        raw_retention_days: i64,
        live: LiveSignalPublisher,
        availability: CheckTypeAvailability,
    ) -> Self {
        Self {
            pool,
            encrypter,
            raw_retention_days: raw_retention_days.max(1),
            live,
            availability,
            deploys_enabled: false,
        }
    }

    /// Lets a passing uptime run end the site's start-only deploys ([`end_deploys_from_checks`]).
    #[must_use]
    pub fn with_deploys_enabled(mut self, enabled: bool) -> Self {
        self.deploys_enabled = enabled;
        self
    }

    pub fn with_defaults(pool: PgPool, encrypter: LaravelEncrypter) -> Self {
        Self::new(
            pool,
            encrypter,
            30,
            LiveSignalPublisher::noop(),
            CheckTypeAvailability::default(),
        )
    }

    /// Records a check execution result inside a single PostgreSQL transaction, retrying once on
    /// deadlock (`40P01`). The claim token fences the retry so a committed recording cannot run twice.
    pub async fn record(
        &self,
        run: &RecordableRun,
        finalizer: &dyn PersistenceFinalizer,
    ) -> Result<RecordedRun, DbError> {
        for attempt in 0..2 {
            match self.record_once(run, finalizer).await {
                Ok(recorded) => return Ok(recorded),
                Err(err) if attempt == 0 && err.is_deadlock() => {
                    tracing::warn!(
                        check_id = run.check_id,
                        claim_token = %run.claim_token,
                        "retrying check result recording after postgres deadlock (40P01)"
                    );
                    continue;
                }
                Err(err) => return Err(err),
            }
        }
        Err(DbError::Invariant(
            "deadlock retry loop exhausted".to_owned(),
        ))
    }

    pub async fn record_in_tx(
        &self,
        tx: Transaction<'_, Postgres>,
        run: &RecordableRun,
        finalizer: &dyn PersistenceFinalizer,
    ) -> Result<RecordedRun, DbError> {
        self.record_with_tx(tx, run, finalizer, &[]).await
    }

    async fn record_once(
        &self,
        run: &RecordableRun,
        finalizer: &dyn PersistenceFinalizer,
    ) -> Result<RecordedRun, DbError> {
        // NotificationLocks: unlocked PK lookup to find dependent checks, then lock checks in
        // ascending id order (FOR KEY SHARE on dependents, FOR UPDATE on target check), then site.
        let subject: Option<(i64, String)> =
            sqlx::query_as("SELECT site_id, type FROM checks WHERE id = $1")
                .bind(run.check_id)
                .fetch_optional(&self.pool)
                .await?;
        let Some((subject_site_id, subject_type)) = subject else {
            tracing::info!(
                check_id = run.check_id,
                claim_token = %run.claim_token,
                "discarded stale check result: check not found"
            );
            return Ok(RecordedRun {
                accepted: false,
                run_id: None,
            });
        };

        let dep_ids = if subject_type == "uptime" {
            dependent_check_ids(&self.pool, subject_site_id).await?
        } else {
            Vec::new()
        };

        let tx = self.pool.begin().await?;
        self.record_with_tx(tx, run, finalizer, &dep_ids).await
    }

    async fn record_with_tx(
        &self,
        mut tx: Transaction<'_, Postgres>,
        run: &RecordableRun,
        finalizer: &dyn PersistenceFinalizer,
        dep_ids: &[i64],
    ) -> Result<RecordedRun, DbError> {
        let check = lock_check_with_dependents(&mut tx, run.check_id, dep_ids).await?;
        let Some(check) = check else {
            tx.rollback().await?;
            return Ok(RecordedRun {
                accepted: false,
                run_id: None,
            });
        };

        if check.claim_token != Some(run.claim_token) {
            tracing::info!(
                check_id = run.check_id,
                claim_token = %run.claim_token,
                "discarded stale check result: claim token mismatch"
            );
            tx.rollback().await?;
            return Ok(RecordedRun {
                accepted: false,
                run_id: None,
            });
        }

        let site = lock_site_for_no_key_update(&mut tx, check.site_id).await?;
        let attempt = load_attempt_by_token(&mut tx, run.claim_token).await?;
        let check_key: CheckKey = check
            .check_type
            .parse()
            .map_err(|_| DbError::Invariant(format!("unknown check type: {}", check.check_type)))?;
        let db_now: DateTime<Utc> = sqlx::query_scalar("SELECT clock_timestamp()")
            .fetch_one(&mut *tx)
            .await?;

        // 1. Cancel check.
        if attempt.cancel_requested_at.is_some() {
            if let Some(active_run_id) = check.active_run_id {
                finalizer
                    .discard(&mut tx, active_run_id, run.claim_token)
                    .await?;
            }
            sqlx::query(
                "UPDATE check_run_attempts SET phase = 'cancelled', finished_at = $2, note = 'cancelled' WHERE id = $1",
            )
            .bind(attempt.id)
            .bind(run.ended_at)
            .execute(&mut *tx)
            .await?;
            let cleared_pending = check.pending_reason.is_some();
            release_claim_tx(&mut tx, check.id, true, true, None, run.ended_at).await?;
            tx.commit().await?;

            self.emit_finished_signal(
                &site,
                check.id,
                &attempt,
                Some(run.started_at),
                "cancelled",
                None,
                cleared_pending,
            )
            .await;
            return Ok(RecordedRun {
                accepted: true,
                run_id: None,
            });
        }

        // 2. Definition-revision check (cron).
        if check_key.guards_acceptance()
            && let Some(expected_rev) = run.acceptance_revision
        {
            let current_rev: i64 = sqlx::query_scalar(
                "SELECT COALESCE((SELECT revision FROM cron_definition_revisions WHERE check_id = $1), 0)",
            )
            .bind(check.id)
            .fetch_one(&mut *tx)
            .await?;

            if current_rev != expected_rev {
                if let Some(active_run_id) = check.active_run_id {
                    finalizer
                        .discard(&mut tx, active_run_id, run.claim_token)
                        .await?;
                }
                set_cron_serialized_retry(&mut tx, check.id, true).await?;
                let cleared_pending = check.pending_reason.is_some();
                let next_at = CheckSchedule::next_slot(
                    check.id,
                    check.interval_seconds,
                    db_now.max(run.ended_at) + Duration::seconds(i64::from(check.interval_seconds)),
                );
                release_claim_tx(&mut tx, check.id, true, true, Some(next_at), run.ended_at)
                    .await?;
                sqlx::query(
                    "UPDATE check_run_attempts SET phase = 'skipped', finished_at = $2, note = 'definition_changed' WHERE id = $1",
                )
                .bind(attempt.id)
                .bind(run.ended_at)
                .execute(&mut *tx)
                .await?;
                tx.commit().await?;

                self.emit_finished_signal(
                    &site,
                    check.id,
                    &attempt,
                    Some(run.started_at),
                    "skipped",
                    None,
                    cleared_pending,
                )
                .await;
                return Ok(RecordedRun {
                    accepted: false,
                    run_id: None,
                });
            }
        }

        // 3. Inactive check (Check::isActive(), the type's availability included).
        if !check.enabled
            || site.paused_at.is_some()
            || !self.availability.is_available(&mut tx, check_key).await?
        {
            if let Some(active_run_id) = check.active_run_id {
                finalizer
                    .discard(&mut tx, active_run_id, run.claim_token)
                    .await?;
            }
            let cleared_pending = check.pending_reason.is_some();
            release_claim_tx(&mut tx, check.id, true, true, None, run.ended_at).await?;
            sqlx::query(
                "UPDATE check_run_attempts SET phase = 'skipped', finished_at = $2, note = 'check_unavailable' WHERE id = $1",
            )
            .bind(attempt.id)
            .bind(run.ended_at)
            .execute(&mut *tx)
            .await?;
            tx.commit().await?;

            self.emit_finished_signal(
                &site,
                check.id,
                &attempt,
                Some(run.started_at),
                "skipped",
                None,
                cleared_pending,
            )
            .await;
            return Ok(RecordedRun {
                accepted: false,
                run_id: None,
            });
        }

        if check_key.guards_acceptance() {
            set_cron_serialized_retry(&mut tx, check.id, false).await?;
        }

        // 4. NoResultReason handling.
        let outcome = match &run.outcome {
            None => {
                return Err(DbError::Invariant(
                    "a no-result attempt must carry a classified reason".to_owned(),
                ));
            }
            Some(RunOutcome::NoResult(reason)) => {
                if let Some(active_run_id) = check.active_run_id {
                    finalizer
                        .discard(&mut tx, active_run_id, run.claim_token)
                        .await?;
                }
                // Match NoResultFreshness::classify(): only CronTasksPending and
                // MailDeliveryAwaitingFirstMail reset freshness.
                let reset_freshness = matches!(
                    reason,
                    NoResultReason::CronTasksPending
                        | NoResultReason::MailDeliveryAwaitingFirstMail
                );
                let next_run_at = compute_cleared_next_run_at(&check, db_now, run.ended_at);
                let cleared_pending = check.pending_reason.is_some();
                release_claim_tx(
                    &mut tx,
                    check.id,
                    reset_freshness,
                    true,
                    next_run_at,
                    run.ended_at,
                )
                .await?;
                let note = format!("no_result:{}", reason.as_str());
                sqlx::query(
                    "UPDATE check_run_attempts SET phase = 'skipped', finished_at = $2, note = $3 WHERE id = $1",
                )
                .bind(attempt.id)
                .bind(run.ended_at)
                .bind(&note)
                .execute(&mut *tx)
                .await?;
                tx.commit().await?;

                self.emit_finished_signal(
                    &site,
                    check.id,
                    &attempt,
                    Some(run.started_at),
                    "skipped",
                    None,
                    cleared_pending,
                )
                .await;
                return Ok(RecordedRun {
                    accepted: true,
                    run_id: None,
                });
            }
            Some(RunOutcome::Completed(o)) => o,
        };

        // 5. Build evidence, project & redact summary/evidence, insert check_runs BEFORE attempt update.
        let mut presentation_events = Map::new();
        for ev in &outcome.events {
            if let Some(ref pres) = ev.presentation_params {
                if presentation_events.contains_key(&ev.event_type) {
                    return Err(DbError::Invariant(
                        "an aggregate presentation event must be unique per run".to_owned(),
                    ));
                }
                presentation_events.insert(ev.event_type.clone(), pres.clone());
            }
        }

        let mut raw_evidence_map = match &outcome.evidence {
            Some(Value::Object(m)) => m.clone(),
            _ => Map::new(),
        };
        if !presentation_events.is_empty() {
            raw_evidence_map.insert(
                "presentation_events".to_owned(),
                Value::Object(presentation_events.clone()),
            );
        }
        if let Some(avail) = outcome.availability_failure {
            raw_evidence_map.insert(
                "availability_failure".to_owned(),
                Value::String(avail.as_str().to_owned()),
            );
        }
        let raw_evidence = Value::Object(raw_evidence_map);

        let decrypted = decrypt_execution_secrets(
            &self.encrypter,
            &check.config,
            check.config_secrets.as_deref(),
            check.run_headers.as_deref(),
            site.crawler_headers.as_deref(),
        )?;
        let mut urls = vec![site.url.clone()];
        collect_http_url_leaves(&decrypted.merged_config, &mut urls);
        collect_http_url_leaves(&raw_evidence, &mut urls);
        let redaction = RedactionContext::new(decrypted.secrets, urls);

        let error_json = outcome.error.as_ref().map(|err| {
            json!({
                "class": err.exception_class,
                "message": err.message,
            })
            .to_string()
        });

        let (summary_key, summary_params_value) = project_summary(
            &outcome.summary,
            &outcome.summary_params,
            error_json.as_deref(),
            &redaction,
        )?;

        let mut redacted_evidence_map = Map::new();
        if let Value::Object(ref map) = raw_evidence {
            for (field, val) in map {
                // Preserve top-level evidence keys; redact nested values (matching PHP recorder).
                redacted_evidence_map.insert(
                    field.clone(),
                    SecretRedactor::redact_value(val, &redaction.secrets, &redaction.urls, false),
                );
            }
        }
        if let Some(avail) = outcome.availability_failure {
            redacted_evidence_map.insert(
                "availability_failure".to_owned(),
                Value::String(avail.as_str().to_owned()),
            );
        }
        redacted_evidence_map.insert(
            "verified_nothing".to_owned(),
            Value::Bool(outcome.verified_nothing),
        );
        let redacted_evidence = Value::Object(redacted_evidence_map);

        // check_runs_check1 requires metrics IS NOT NULL unless result = 'errored-or-timed-out'.
        let metrics_to_store = match (&outcome.metrics, outcome.result) {
            (Some(m), _) => Some(m.clone()),
            (None, RunResult::Errored) => None,
            (None, _) => Some(json!({})),
        };

        let stored_id: i64 = if let Some(reserved_id) = check.active_run_id {
            sqlx::query_scalar(
                r#"
                INSERT INTO check_runs (
                    id, check_id, check_type, result, started_at, ended_at,
                    summary, summary_params, metrics, evidence, error
                )
                VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, $10, $11)
                RETURNING id
                "#,
            )
            .bind(reserved_id)
            .bind(check.id)
            .bind(check_key.as_str())
            .bind(outcome.result.as_str())
            .bind(run.started_at)
            .bind(run.ended_at)
            .bind(&summary_key)
            .bind(&summary_params_value)
            .bind(&metrics_to_store)
            .bind(&redacted_evidence)
            .bind(error_json.as_deref())
            .fetch_one(&mut *tx)
            .await?
        } else {
            sqlx::query_scalar(
                r#"
                INSERT INTO check_runs (
                    check_id, check_type, result, started_at, ended_at,
                    summary, summary_params, metrics, evidence, error
                )
                VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, $10)
                RETURNING id
                "#,
            )
            .bind(check.id)
            .bind(check_key.as_str())
            .bind(outcome.result.as_str())
            .bind(run.started_at)
            .bind(run.ended_at)
            .bind(&summary_key)
            .bind(&summary_params_value)
            .bind(&metrics_to_store)
            .bind(&redacted_evidence)
            .bind(error_json.as_deref())
            .fetch_one(&mut *tx)
            .await?
        };

        if outcome.result == RunResult::Errored {
            finalizer
                .discard(&mut tx, stored_id, run.claim_token)
                .await?;
        } else {
            finalizer
                .finalize(
                    &mut tx,
                    RunReference {
                        id: stored_id,
                        ended_at: run.ended_at,
                    },
                    run.claim_token,
                )
                .await?;
        }

        // 6. Update checks snapshot & run IncidentTransitions.
        let from_result: CheckResult = check
            .latest_run_result
            .parse()
            .unwrap_or(CheckResult::Pending);
        let to_result = CheckResult::from(outcome.result);

        let site_snapshot = EventSiteSnapshot {
            site_id: site.id,
            site_name: site_display_name(site.friendly_name.as_deref(), &site.url),
            site_url_redacted: SecretRedactor::redact(
                &site.url,
                &[],
                std::slice::from_ref(&site.url),
            ),
            client_id: site.client_id,
            client_name: site.client_name.clone(),
        };
        let site_overrides = SiteAlertOverrides {
            alert_after_minutes: site.alert_after_minutes,
            alert_recovery_checks: site.alert_recovery_checks,
            alert_confirms_other_checks: site.alert_confirms_other_checks,
            alert_reminders: site.alert_reminders.clone(),
        };
        let settings = load_instance_alert_settings(&mut tx).await?;

        let mut monitor_side_resolved = false;
        let (mut current_latest_result, incident_outcome) = if outcome.monitor_outage {
            let mut open_inc: Option<(i64, String, Value)> = sqlx::query_as(
                "SELECT id, cause, evidence FROM incidents WHERE check_id = $1 AND resolved_at IS NULL LIMIT 1",
            )
            .bind(check.id)
            .fetch_optional(&mut *tx)
            .await?;

            // A Check error incident this same monitor-side condition opened before it stopped opening incidents (a
            // Lighthouse audit over its budget) ends quietly when the condition repeats: it never was a site failure.
            if let Some((inc_id, cause, evidence)) = &open_inc
                && cause == "errored"
                && evidence.get("summary").and_then(Value::as_str) == Some(summary_key.as_str())
            {
                sqlx::query("UPDATE incidents SET resolved_at = $2, updated_at = $2 WHERE id = $1")
                    .bind(inc_id)
                    .bind(run.ended_at)
                    .execute(&mut *tx)
                    .await?;
                record_outbox_event(
                    &mut tx,
                    OutboxRecordParams {
                        site: &site_snapshot,
                        check_id: check.id,
                        check_type: check_key,
                        occurred_at: run.ended_at,
                        event_type: "incident.resolved",
                        from_result,
                        to_result,
                        payload: json!({
                            "run_id": stored_id,
                            "run_ended_at": format_iso_micros(run.ended_at),
                            "summary": &summary_key,
                            "summary_params": &summary_params_value,
                        }),
                        incident_id: Some(*inc_id),
                        incident_is_grouped: incident_is_grouped(evidence),
                        cause: Some(cause.as_str()),
                        dedupe_key: None,
                        payload_version: 1,
                        subject: SuppressionSubject::whole_check(check.id),
                        explicit_suppression_reason: Some("monitor_side"),
                        redaction: &redaction,
                        raw_retention_days: self.raw_retention_days,
                    },
                )
                .await?;
                monitor_side_resolved = true;
                open_inc = None;
            }

            if open_inc.is_none() {
                sqlx::query(
                    r#"
                    UPDATE checks
                    SET latest_run_result = $2,
                        latest_run_id = $3,
                        latest_run_started_at = $4,
                        latest_run_ended_at = $5,
                        summary = $6,
                        summary_params = $7,
                        failing_since = NULL,
                        consecutive_failures = 0,
                        updated_at = $5
                    WHERE id = $1
                    "#,
                )
                .bind(check.id)
                .bind(to_result.as_str())
                .bind(stored_id)
                .bind(run.started_at)
                .bind(run.ended_at)
                .bind(&summary_key)
                .bind(&summary_params_value)
                .execute(&mut *tx)
                .await?;
            } else {
                sqlx::query(
                    r#"
                    UPDATE checks
                    SET latest_run_result = $2,
                        latest_run_id = $3,
                        latest_run_started_at = $4,
                        latest_run_ended_at = $5,
                        summary = $6,
                        summary_params = $7,
                        updated_at = $5
                    WHERE id = $1
                    "#,
                )
                .bind(check.id)
                .bind(to_result.as_str())
                .bind(stored_id)
                .bind(run.started_at)
                .bind(run.ended_at)
                .bind(&summary_key)
                .bind(&summary_params_value)
                .execute(&mut *tx)
                .await?;
            }

            let inc_row = open_inc.map(|(id, cause, evidence)| crate::incidents::IncidentRow {
                id,
                check_id: check.id,
                site_id: check.site_id,
                cause,
                opened_at: run.ended_at,
                resolved_at: None,
                evidence,
                alert_episode_started_at: None,
                alert_after_minutes: None,
                alert_recovery_checks: None,
            });
            (
                to_result,
                crate::incidents::IncidentTransitionOutcome {
                    incident: inc_row,
                    opened: false,
                    cause_changed: false,
                },
            )
        } else {
            let failing = outcome.result.is_failing();
            let count_failure = !outcome.incomplete || outcome.confirmed_incomplete_failure;
            let new_first_result_at = if outcome.result == RunResult::Errored {
                check.first_result_at
            } else {
                check.first_result_at.or(Some(run.ended_at))
            };
            let new_failing_since = if count_failure {
                if failing {
                    check.failing_since.or(Some(run.started_at))
                } else {
                    None
                }
            } else {
                check.failing_since
            };
            let new_latest_result = if count_failure {
                to_result
            } else {
                from_result
            };
            let new_consecutive = if count_failure {
                if failing {
                    check.consecutive_failures + 1
                } else {
                    0
                }
            } else {
                check.consecutive_failures
            };

            sqlx::query(
                r#"
                UPDATE checks
                SET first_result_at = $2,
                    failing_since = $3,
                    latest_run_result = $4,
                    latest_run_id = $5,
                    latest_run_started_at = $6,
                    latest_run_ended_at = $7,
                    summary = $8,
                    summary_params = $9,
                    consecutive_failures = $10,
                    updated_at = $7
                WHERE id = $1
                "#,
            )
            .bind(check.id)
            .bind(new_first_result_at)
            .bind(new_failing_since)
            .bind(new_latest_result.as_str())
            .bind(stored_id)
            .bind(run.started_at)
            .bind(run.ended_at)
            .bind(&summary_key)
            .bind(&summary_params_value)
            .bind(new_consecutive)
            .execute(&mut *tx)
            .await?;

            let inc_ctx = IncidentApplyContext {
                site: &site_snapshot,
                site_overrides: &site_overrides,
                settings: &settings,
                check_id: check.id,
                check_type: check_key,
                consecutive_failures: new_consecutive,
                failure_threshold: check.failure_threshold,
                failing_since: new_failing_since,
                run_id: stored_id,
                run_result: outcome.result,
                run_started_at: run.started_at,
                run_ended_at: run.ended_at,
                run_summary: &summary_key,
                run_summary_params: &summary_params_value,
                run_metrics: metrics_to_store.as_ref(),
                run_evidence: &redacted_evidence,
                run_error: error_json.as_deref(),
                from_result,
                incomplete: outcome.incomplete,
                confirmed_incomplete_failure: outcome.confirmed_incomplete_failure,
                verified_nothing: outcome.verified_nothing,
                time_budget_reached: outcome.time_budget_reached,
                redaction: &redaction,
                raw_retention_days: self.raw_retention_days,
            };

            let inc_outcome = apply_incident_transitions(&mut tx, &inc_ctx).await?;
            let recovers_error = !outcome.verified_nothing
                && inc_outcome
                    .incident
                    .as_ref()
                    .is_some_and(|i| i.cause == "errored" && i.resolved_at.is_some());
            let final_latest = if !count_failure && recovers_error {
                sqlx::query(
                    "UPDATE checks SET latest_run_result = $2, updated_at = $3 WHERE id = $1",
                )
                .bind(check.id)
                .bind(to_result.as_str())
                .bind(run.ended_at)
                .execute(&mut *tx)
                .await?;
                to_result
            } else {
                new_latest_result
            };

            (final_latest, inc_outcome)
        };

        // 7. Policy reclassification mark.
        let mut policy_only = false;
        let policy_mark = check.policy_reclassification_pending.as_ref();
        if let Some(mark) = policy_mark
            && mark.is_object()
            && !outcome.incomplete
        {
            policy_only = from_result == CheckResult::Warning
                && current_latest_result == CheckResult::Succeeded;
            sqlx::query(
                "UPDATE checks SET policy_reclassification_pending = NULL, updated_at = $2 WHERE id = $1",
            )
            .bind(check.id)
            .bind(run.ended_at)
            .execute(&mut *tx)
            .await?;
        }

        let inc_id = incident_outcome.incident.as_ref().map(|i| i.id);
        let inc_cause = incident_outcome.incident.as_ref().map(|i| i.cause.as_str());
        let inc_grouped = incident_outcome
            .incident
            .as_ref()
            .is_some_and(|i| incident_is_grouped(&i.evidence));

        // 8. Outbox events.
        let mut recorded_outbox = monitor_side_resolved
            || incident_outcome.opened
            || incident_outcome.cause_changed
            || incident_outcome
                .incident
                .as_ref()
                .is_some_and(|i| i.resolved_at.is_some());
        if from_result != current_latest_result
            && record_outbox_event(
                &mut tx,
                OutboxRecordParams {
                    site: &site_snapshot,
                    check_id: check.id,
                    check_type: check_key,
                    occurred_at: run.ended_at,
                    event_type: "check.result_changed",
                    from_result,
                    to_result: current_latest_result,
                    payload: json!({
                        "run_id": stored_id,
                        "run_ended_at": format_iso_micros(run.ended_at),
                        "summary": &summary_key,
                        "summary_params": &summary_params_value,
                    }),
                    incident_id: inc_id,
                    incident_is_grouped: inc_grouped,
                    cause: inc_cause,
                    dedupe_key: None,
                    payload_version: 1,
                    subject: SuppressionSubject::whole_check(check.id),
                    explicit_suppression_reason: policy_only.then_some("policy_reclassified"),
                    redaction: &redaction,
                    raw_retention_days: self.raw_retention_days,
                },
            )
            .await?
            .is_some()
        {
            recorded_outbox = true;
        }

        if policy_only && let Some(mark) = policy_mark {
            let relabeled_count = mark
                .get("relabeled_ids")
                .and_then(Value::as_array)
                .map_or(0, Vec::len);
            if record_outbox_event(
                &mut tx,
                OutboxRecordParams {
                    site: &site_snapshot,
                    check_id: check.id,
                    check_type: check_key,
                    occurred_at: run.ended_at,
                    event_type: "check.findings_reclassified",
                    from_result,
                    to_result: current_latest_result,
                    payload: json!({
                        "run_id": stored_id,
                        "run_ended_at": format_iso_micros(run.ended_at),
                        "policy_version": mark.get("policy").cloned().unwrap_or(Value::Null),
                        "count": relabeled_count,
                    }),
                    incident_id: inc_id,
                    incident_is_grouped: inc_grouped,
                    cause: inc_cause,
                    dedupe_key: None,
                    payload_version: 1,
                    subject: SuppressionSubject::whole_check(check.id),
                    explicit_suppression_reason: Some("policy_reclassified"),
                    redaction: &redaction,
                    raw_retention_days: self.raw_retention_days,
                },
            )
            .await?
            .is_some()
            {
                recorded_outbox = true;
            }
        }

        for ev in &outcome.events {
            let mut merged_payload = Map::new();
            merged_payload.insert("summary".to_owned(), Value::String(summary_key.clone()));
            merged_payload.insert("summary_params".to_owned(), summary_params_value.clone());
            if let Value::Object(ref ev_map) = ev.payload {
                for (k, v) in ev_map {
                    merged_payload.insert(k.clone(), v.clone());
                }
            }
            merged_payload.insert("run_id".to_owned(), json!(stored_id));
            merged_payload.insert(
                "run_ended_at".to_owned(),
                Value::String(format_iso_micros(run.ended_at)),
            );

            if record_outbox_event(
                &mut tx,
                OutboxRecordParams {
                    site: &site_snapshot,
                    check_id: check.id,
                    check_type: check_key,
                    occurred_at: run.ended_at,
                    event_type: &ev.event_type,
                    from_result,
                    to_result,
                    payload: Value::Object(merged_payload),
                    incident_id: inc_id,
                    incident_is_grouped: inc_grouped,
                    cause: inc_cause,
                    dedupe_key: Some(&ev.dedupe_key),
                    payload_version: ev.payload_version,
                    subject: ev
                        .subject
                        .unwrap_or_else(|| SuppressionSubject::whole_check(check.id)),
                    explicit_suppression_reason: None,
                    redaction: &redaction,
                    raw_retention_days: self.raw_retention_days,
                },
            )
            .await?
            .is_some()
            {
                recorded_outbox = true;
            }
        }

        // 8b. A passing uptime run ends the site's start-only deploys that failed meanwhile (`EndDeploysFromChecks`).
        if self.deploys_enabled
            && check_key == CheckKey::Uptime
            && outcome.result == RunResult::Succeeded
        {
            end_deploys_from_checks(&mut tx, site.id, check.id, run.ended_at).await?;
        }

        // 9. Clear slot + fast confirming rerun for hourly/daily checks.
        let mut next_run_at = compute_cleared_next_run_at(&check, db_now, run.ended_at);
        let rerun_after = if check.interval_seconds >= 3600 {
            600
        } else {
            check.interval_seconds
        };
        let sensitivity = EffectiveAlertSensitivity::for_site(&site_overrides, &settings);
        let inc_open = incident_outcome
            .incident
            .as_ref()
            .is_some_and(|i| i.resolved_at.is_none());
        // A run that started before a catch-up it cannot confirm (in flight at the window's end) also
        // gets its confirming rerun soon (`TransactionalResultRecorder`).
        let opened_or_changed = (incident_outcome.opened || incident_outcome.cause_changed)
            && inc_open
            && check_key != CheckKey::Uptime
            && sensitivity.confirms_other_checks;
        if rerun_after < check.interval_seconds
            && (opened_or_changed || awaits_catch_up_run(&mut tx, check.id).await?)
        {
            let fast_at = run.ended_at + Duration::seconds(i64::from(rerun_after));
            let base_next = next_run_at.unwrap_or(check.next_run_at);
            next_run_at = Some(base_next.min(fast_at));
        }

        release_claim_tx(&mut tx, check.id, true, true, next_run_at, run.ended_at).await?;

        // 10. Update check_run_attempts AFTER check_runs insert (PG trigger dependency).
        let run_phase = if outcome.result.is_failing() {
            "failed"
        } else {
            "done"
        };
        sqlx::query(
            "UPDATE check_run_attempts SET phase = $2, finished_at = $3, check_run_id = $4 WHERE id = $1",
        )
        .bind(attempt.id)
        .bind(run_phase)
        .bind(run.ended_at)
        .bind(stored_id)
        .execute(&mut *tx)
        .await?;

        tx.commit().await?;

        if recorded_outbox {
            self.live.wake_notifications_background();
        }

        // Ensure current_latest_result stays used cleanly in recorded signal.
        current_latest_result = to_result;

        // 11. Post-commit live signals & uptime recovery wake.
        self.emit_finished_signal(
            &site,
            check.id,
            &attempt,
            Some(run.started_at),
            run_phase,
            Some((stored_id, run.ended_at, current_latest_result)),
            false,
        )
        .await;
        self.live
            .publish(&LiveSignal::for_site(
                site.id,
                site.client_id,
                Some(check.id),
                Utc::now(),
            ))
            .await;

        if check_key == CheckKey::Uptime
            && let Err(err) = wake_uptime_recoveries(&self.pool, check.id, &self.live).await
        {
            tracing::warn!(check_id = check.id, error = %err, "wake_uptime_recoveries failed");
        }

        Ok(RecordedRun {
            accepted: true,
            run_id: Some(stored_id),
        })
    }

    #[allow(clippy::too_many_arguments)]
    async fn emit_finished_signal(
        &self,
        site: &LockedSiteRow,
        check_id: i64,
        attempt: &AttemptRow,
        started_at: Option<DateTime<Utc>>,
        outcome_phase: &str,
        recorded: Option<(i64, DateTime<Utc>, CheckResult)>,
        announce_cleared_site: bool,
    ) {
        let now = Utc::now();
        let (check_run_id, ended_at, result) = match recorded {
            Some((id, ended, res)) => (
                Some(id),
                Some(format_iso_micros(ended)),
                Some(res.as_str().to_owned()),
            ),
            None => (None, None, None),
        };
        let signal = LiveSignal::for_run(
            "run.finished",
            site.id,
            site.client_id,
            check_id,
            LiveRunPayload {
                check_id,
                phase: "finished".to_owned(),
                queue_position: None,
                progress_n: None,
                progress_total: None,
                started_at: started_at.map(|s| s.format("%Y-%m-%dT%H:%M:%S+00:00").to_string()),
                actor: attempt.actor_name.clone(),
                origin: attempt.origin.clone(),
                phase_label: None,
                outcome: Some(outcome_phase.to_owned()),
                attempt_id: attempt.id,
                check_run_id,
                ended_at,
                result,
            },
            now,
        );
        self.live.publish(&signal).await;
        if announce_cleared_site {
            self.live
                .publish(&LiveSignal::for_site(
                    site.id,
                    site.client_id,
                    Some(check_id),
                    now,
                ))
                .await;
        }
    }
}

/// Post-commit equivalent of `WakeUptimeRecoveries::__invoke()`: flips pending recovery-waiting
/// deliveries to `recovery_checks_ready` with `next_attempt_at = LEAST(next_attempt_at, now)`
/// so the notification dispatcher picks them up immediately.
/// PHP `EndDeploysFromChecks`: a passing uptime run ends each open start-only deploy of the site (`expects_finish`
/// false, no end yet, grace maximum not passed) whose uptime check failed since the deploy started. Its grace ends a
/// minute later, never later than it already does (`LEAST` against the row, so a finish committed meanwhile is never
/// lengthened). Nothing while the Owner toggle `features.deploys` is off. Inside the recording transaction.
pub async fn end_deploys_from_checks(
    tx: &mut Transaction<'_, Postgres>,
    site_id: i64,
    uptime_check_id: i64,
    passed_at: DateTime<Utc>,
) -> Result<u64, DbError> {
    let ended = sqlx::query(
        r#"
        UPDATE deploys d
        SET finished_at = $3, end_source = 'heuristic', grace_until = LEAST(d.grace_until, $3 + interval '1 minute')
        WHERE d.site_id = $1
          AND d.grace_until >= $3
          AND d.started_at <= $3
          AND d.expects_finish = false
          AND d.finished_at IS NULL
          AND EXISTS (SELECT 1 FROM settings WHERE "group" = 'features' AND name = 'deploys' AND payload::jsonb = 'true'::jsonb)
          AND EXISTS (
              SELECT 1 FROM check_runs r
              WHERE r.check_id = $2 AND r.result = 'failed' AND r.ended_at >= d.started_at AND r.ended_at < $3
          )
        "#,
    )
    .bind(site_id)
    .bind(uptime_check_id)
    .bind(passed_at)
    .execute(&mut **tx)
    .await?;
    Ok(ended.rows_affected())
}

pub async fn wake_uptime_recoveries(
    pool: &PgPool,
    check_id: i64,
    live: &LiveSignalPublisher,
) -> Result<usize, DbError> {
    let rows: Vec<(i64, i64, DateTime<Utc>)> = sqlx::query_as(
        r#"
        SELECT d.id, d.event_id, d.next_attempt_at
        FROM deliveries d
        WHERE d.state = 'pending'
          AND d.suppressed = false
          AND d.last_reason = 'recovery_checks_pending'
          AND d.event_id IN (
              SELECT e.id FROM events e
              WHERE e.check_id = $1
                AND e.type IN (
                    'incident.resolved',
                    'incident.opened',
                    'incident.cause_changed',
                    'maintenance.catch_up',
                    'incident.still_down'
                )
          )
        ORDER BY d.id ASC
        LIMIT 100
        "#,
    )
    .bind(check_id)
    .fetch_all(pool)
    .await?;

    if rows.len() == 100 {
        tracing::warn!(
            check_id,
            limit = 100,
            "uptime recovery wake reached its cap"
        );
    }

    let now = Utc::now();
    let mut woken_events = Vec::new();
    for (delivery_id, event_id, next_attempt_at) in rows {
        let target_time = next_attempt_at.min(now);
        let res = sqlx::query(
            r#"
            UPDATE deliveries
            SET last_reason = 'recovery_checks_ready',
                next_attempt_at = $2
            WHERE id = $1
              AND state = 'pending'
              AND suppressed = false
              AND last_reason = 'recovery_checks_pending'
            "#,
        )
        .bind(delivery_id)
        .bind(target_time)
        .execute(pool)
        .await?;

        if res.rows_affected() == 1 {
            woken_events.push(event_id);
        }
    }

    let count = woken_events.len();
    if !woken_events.is_empty() {
        let client_ids: Vec<i64> = sqlx::query_scalar(
            r#"
            SELECT DISTINCT s.client_id
            FROM events e
            JOIN sites s ON s.id = e.site_id
            WHERE e.id = ANY($1)
               OR e.id IN (SELECT event_id FROM deliveries WHERE digest_event_id = ANY($1))
            "#,
        )
        .bind(&woken_events)
        .fetch_all(pool)
        .await?;

        if !client_ids.is_empty() {
            live.publish(&LiveSignal::for_coalesced_clients(client_ids, now))
                .await;
        }
        // PHP `WakeUptimeRecoveries`: the woken recoveries are due now.
        live.wake_notifications_background();
    }

    Ok(count)
}

#[derive(Debug, Clone)]
struct LockedCheckRow {
    id: i64,
    site_id: i64,
    check_type: String,
    config: Value,
    config_secrets: Option<String>,
    run_headers: Option<String>,
    enabled: bool,
    interval_seconds: i32,
    failure_threshold: i32,
    next_run_at: DateTime<Utc>,
    claim_token: Option<Uuid>,
    active_run_id: Option<i64>,
    latest_run_result: String,
    first_result_at: Option<DateTime<Utc>>,
    failing_since: Option<DateTime<Utc>>,
    consecutive_failures: i32,
    manual_run: bool,
    policy_reclassification_pending: Option<Value>,
    pending_reason: Option<String>,
}

impl<'r> FromRow<'r, PgRow> for LockedCheckRow {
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
            failure_threshold: row.try_get("failure_threshold")?,
            next_run_at: row.try_get("next_run_at")?,
            claim_token: row.try_get("claim_token")?,
            active_run_id: row.try_get("active_run_id")?,
            latest_run_result: row.try_get("latest_run_result")?,
            first_result_at: row.try_get("first_result_at")?,
            failing_since: row.try_get("failing_since")?,
            consecutive_failures: row.try_get("consecutive_failures")?,
            manual_run: row.try_get("manual_run")?,
            policy_reclassification_pending: row.try_get("policy_reclassification_pending")?,
            pending_reason: row.try_get("pending_reason")?,
        })
    }
}

#[derive(Debug, Clone)]
struct LockedSiteRow {
    id: i64,
    client_id: i64,
    client_name: String,
    url: String,
    friendly_name: Option<String>,
    crawler_headers: Option<String>,
    paused_at: Option<DateTime<Utc>>,
    alert_after_minutes: Option<i16>,
    alert_recovery_checks: Option<i16>,
    alert_confirms_other_checks: Option<bool>,
    alert_reminders: Option<String>,
}

impl<'r> FromRow<'r, PgRow> for LockedSiteRow {
    fn from_row(row: &'r PgRow) -> Result<Self, sqlx::Error> {
        Ok(Self {
            id: row.try_get("id")?,
            client_id: row.try_get("client_id")?,
            client_name: row.try_get("client_name")?,
            url: row.try_get("url")?,
            friendly_name: row.try_get("friendly_name")?,
            crawler_headers: row.try_get("crawler_headers")?,
            paused_at: row.try_get("paused_at")?,
            alert_after_minutes: row.try_get("alert_after_minutes")?,
            alert_recovery_checks: row.try_get("alert_recovery_checks")?,
            alert_confirms_other_checks: row.try_get("alert_confirms_other_checks")?,
            alert_reminders: row.try_get("alert_reminders")?,
        })
    }
}

#[derive(Debug, Clone)]
struct AttemptRow {
    id: i64,
    origin: String,
    cancel_requested_at: Option<DateTime<Utc>>,
    actor_name: Option<String>,
}

impl<'r> FromRow<'r, PgRow> for AttemptRow {
    fn from_row(row: &'r PgRow) -> Result<Self, sqlx::Error> {
        Ok(Self {
            id: row.try_get("id")?,
            origin: row.try_get("origin")?,
            cancel_requested_at: row.try_get("cancel_requested_at")?,
            actor_name: row.try_get("actor_name")?,
        })
    }
}

async fn lock_check_with_dependents(
    tx: &mut Transaction<'_, Postgres>,
    check_id: i64,
    dep_ids: &[i64],
) -> Result<Option<LockedCheckRow>, DbError> {
    let mut others: Vec<i64> = dep_ids
        .iter()
        .copied()
        .filter(|&id| id != check_id)
        .collect();
    others.sort_unstable();
    others.dedup();

    for &id in others.iter().filter(|&&id| id < check_id) {
        let _: Option<i64> =
            sqlx::query_scalar("SELECT id FROM checks WHERE id = $1 FOR KEY SHARE")
                .bind(id)
                .fetch_optional(&mut **tx)
                .await?;
    }

    let check: Option<LockedCheckRow> = sqlx::query_as(
        r#"
        SELECT id, site_id, type, config, config_secrets, run_headers,
               enabled, interval_seconds, failure_threshold, next_run_at,
               claim_token, active_run_id, latest_run_result, first_result_at,
               failing_since, consecutive_failures, manual_run,
               policy_reclassification_pending, pending_reason
        FROM checks
        WHERE id = $1
        FOR UPDATE
        "#,
    )
    .bind(check_id)
    .fetch_optional(&mut **tx)
    .await?;

    for &id in others.iter().filter(|&&id| id > check_id) {
        let _: Option<i64> =
            sqlx::query_scalar("SELECT id FROM checks WHERE id = $1 FOR KEY SHARE")
                .bind(id)
                .fetch_optional(&mut **tx)
                .await?;
    }

    Ok(check)
}

async fn lock_site_for_no_key_update(
    tx: &mut Transaction<'_, Postgres>,
    site_id: i64,
) -> Result<LockedSiteRow, DbError> {
    let row: Option<LockedSiteRow> = sqlx::query_as(
        r#"
        SELECT s.id, s.client_id, c.name AS client_name, s.url, s.friendly_name,
               s.crawler_headers, s.paused_at, s.alert_after_minutes,
               s.alert_recovery_checks, s.alert_confirms_other_checks, s.alert_reminders
        FROM sites s
        JOIN clients c ON c.id = s.client_id
        WHERE s.id = $1
        FOR NO KEY UPDATE OF s
        "#,
    )
    .bind(site_id)
    .fetch_optional(&mut **tx)
    .await?;

    row.ok_or_else(|| DbError::Invariant(format!("site {site_id} not found")))
}

async fn load_attempt_by_token(
    tx: &mut Transaction<'_, Postgres>,
    claim_token: Uuid,
) -> Result<AttemptRow, DbError> {
    let token_str = claim_token.to_string();
    let row: Option<AttemptRow> = sqlx::query_as(
        r#"
        SELECT a.id, a.origin, a.cancel_requested_at, u.name AS actor_name
        FROM check_run_attempts a
        LEFT JOIN users u ON u.id = a.actor_user_id
        WHERE a.claim_token = $1
        "#,
    )
    .bind(&token_str)
    .fetch_optional(&mut **tx)
    .await?;

    row.ok_or_else(|| {
        DbError::Invariant(format!("attempt for claim_token {claim_token} not found"))
    })
}

async fn set_cron_serialized_retry(
    tx: &mut Transaction<'_, Postgres>,
    check_id: i64,
    required: bool,
) -> Result<(), DbError> {
    sqlx::query(
        r#"
        INSERT INTO cron_definition_revisions (check_id, revision, serialized_retry)
        VALUES ($1, 0, $2)
        ON CONFLICT (check_id) DO UPDATE
        SET serialized_retry = EXCLUDED.serialized_retry
        "#,
    )
    .bind(check_id)
    .bind(required)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

fn compute_cleared_next_run_at(
    check: &LockedCheckRow,
    db_now: DateTime<Utc>,
    completed_at: DateTime<Utc>,
) -> Option<DateTime<Utc>> {
    let at = db_now.max(completed_at);
    // Manual runs retain a future slot; an overdue slot advances without changing its phase.
    if !check.manual_run || check.next_run_at <= at {
        Some(CheckSchedule::next_slot(
            check.id,
            check.interval_seconds,
            at,
        ))
    } else {
        None
    }
}

fn project_summary(
    raw_key: &str,
    raw_params: &BTreeMap<String, Value>,
    error_json: Option<&str>,
    redaction: &RedactionContext,
) -> Result<(String, Value), DbError> {
    let mut key = raw_key.to_owned();
    let mut params_map = Map::with_capacity(raw_params.len());
    for (k, v) in raw_params {
        if !(v.is_string() || v.is_number() || v.is_boolean() || v.is_null()) {
            return Err(DbError::Invariant(
                "run summary parameters must be scalar".to_owned(),
            ));
        }
        params_map.insert(k.clone(), v.clone());
    }

    if matches!(key.as_str(), "checks.engine.errored" | "causes.error")
        && let Some(raw_err) = error_json
        && let Ok(err_val) = serde_json::from_str::<Value>(raw_err)
    {
        let err_class = err_val.get("class").and_then(Value::as_str);
        if err_class == Some("Illuminate\\Validation\\ValidationException") {
            key = "causes.engine.result_invalid".to_owned();
            params_map.clear();
        } else if key == "checks.engine.errored"
            && let Some(msg) = err_val.get("message").and_then(Value::as_str)
        {
            key = "causes.error".to_owned();
            params_map.clear();
            params_map.insert("message".to_owned(), Value::String(msg.to_owned()));
        }
    }

    let has_string = params_map.values().any(Value::is_string);
    let params_val = if has_string {
        redact_string_leaves(
            &Value::Object(params_map),
            &redaction.secrets,
            &redaction.urls,
        )
    } else {
        Value::Object(params_map)
    };

    Ok((key, params_val))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn projects_and_redacts_summary_params() {
        let mut params = BTreeMap::new();
        params.insert("detail".to_owned(), json!("token=topsecret1234"));
        let redaction = RedactionContext::new(vec!["topsecret1234".to_owned()], vec![]);
        let (key, projected) = project_summary("causes.failed", &params, None, &redaction).unwrap();
        assert_eq!(key, "causes.failed");
        assert_eq!(projected["detail"], "token=[redacted]");
    }

    #[test]
    fn rejects_non_scalar_summary_params() {
        let mut params = BTreeMap::new();
        params.insert("nested".to_owned(), json!({"a": 1}));
        let redaction = RedactionContext::default();
        let res = project_summary("causes.failed", &params, None, &redaction);
        assert!(matches!(res, Err(DbError::Invariant(_))));
    }
}
