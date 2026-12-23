use chrono::{DateTime, Duration, Utc};
use heptapod_core::{
    CheckKey, CheckResult, RedactionContext, RunErrorCode, RunResult, SuppressionSubject,
};
use serde_json::{Map, Value, json};
use sqlx::postgres::PgRow;
use sqlx::{AssertSqlSafe, FromRow, Postgres, Row, Transaction};

use crate::error::DbError;
use crate::internal::{
    EffectiveAlertSensitivity, InstanceAlertSettings, SiteAlertOverrides,
    find_active_muting_maintenance_window,
};
use crate::live::format_iso_micros;
use crate::outbox::{EventSiteSnapshot, OutboxRecordParams, record_outbox_event};

/// What rows before `RunErrorCode` stored as `error.class` for a reclassified check error.
const LEGACY_RECLASSIFIED_CHECK_ERROR_CLASS: &str = "Heptapod\\Contracts\\ReclassifiedCheckError";

pub(crate) const DEPENDENT_CHECK_TYPES: [&str; 4] =
    ["lighthouse", "sitemap", "broken_links", "mixed_content"];

#[derive(Debug, Clone)]
pub(crate) struct IncidentRow {
    pub id: i64,
    pub check_id: i64,
    pub site_id: i64,
    pub cause: String,
    pub opened_at: DateTime<Utc>,
    pub resolved_at: Option<DateTime<Utc>>,
    pub evidence: Value,
    pub alert_episode_started_at: Option<DateTime<Utc>>,
    pub alert_after_minutes: Option<i16>,
    pub alert_recovery_checks: Option<i16>,
}

impl<'r> FromRow<'r, PgRow> for IncidentRow {
    fn from_row(row: &'r PgRow) -> Result<Self, sqlx::Error> {
        Ok(Self {
            id: row.try_get("id")?,
            check_id: row.try_get("check_id")?,
            site_id: row.try_get("site_id")?,
            cause: row.try_get("cause")?,
            opened_at: row.try_get("opened_at")?,
            resolved_at: row.try_get("resolved_at")?,
            evidence: row.try_get("evidence")?,
            alert_episode_started_at: row.try_get("alert_episode_started_at")?,
            alert_after_minutes: row.try_get("alert_after_minutes")?,
            alert_recovery_checks: row.try_get("alert_recovery_checks")?,
        })
    }
}

#[derive(Debug, Clone)]
pub(crate) struct IncidentTransitionOutcome {
    pub incident: Option<IncidentRow>,
    pub opened: bool,
    pub cause_changed: bool,
}

pub(crate) struct IncidentApplyContext<'a> {
    pub site: &'a EventSiteSnapshot,
    pub site_overrides: &'a SiteAlertOverrides,
    pub settings: &'a InstanceAlertSettings,
    pub check_id: i64,
    pub check_type: CheckKey,
    pub consecutive_failures: i32,
    pub failure_threshold: i32,
    pub failing_since: Option<DateTime<Utc>>,
    pub run_id: i64,
    pub run_result: RunResult,
    pub run_started_at: DateTime<Utc>,
    pub run_ended_at: DateTime<Utc>,
    pub run_summary: &'a str,
    pub run_summary_params: &'a Value,
    pub run_metrics: Option<&'a Value>,
    pub run_evidence: &'a Value,
    pub run_error: Option<&'a str>,
    pub from_result: CheckResult,
    pub incomplete: bool,
    pub confirmed_incomplete_failure: bool,
    pub verified_nothing: bool,
    pub time_budget_reached: bool,
    pub redaction: &'a RedactionContext,
    pub raw_retention_days: i64,
}

pub(crate) fn incident_is_grouped(evidence: &Value) -> bool {
    uptime_parent_id(evidence).is_some() && !has_own_opening(evidence)
}

fn has_own_opening(evidence: &Value) -> bool {
    evidence
        .get("uptime_dependency_released_at")
        .is_some_and(|v| !v.is_null())
        || evidence
            .get("notification_opening_accepted")
            .and_then(Value::as_bool)
            == Some(true)
}

fn uptime_parent_id(evidence: &Value) -> Option<i64> {
    evidence
        .get("uptime_parent_incident_id")
        .and_then(Value::as_i64)
}

fn recheck_after(evidence: &Value) -> Option<DateTime<Utc>> {
    evidence
        .get("uptime_recheck_after")
        .and_then(Value::as_str)
        .and_then(|s| DateTime::parse_from_rfc3339(s).ok())
        .map(|dt| dt.with_timezone(&Utc))
}

fn availability_failure(evidence: &Value) -> Option<&str> {
    evidence.get("availability_failure").and_then(Value::as_str)
}

fn incident_requires_complete_recovery(incident: &IncidentRow) -> bool {
    match incident.evidence.get("requires_complete_recovery") {
        Some(Value::Bool(b)) => *b,
        _ => incident.cause == "failed",
    }
}

fn format_iso_z(dt: DateTime<Utc>) -> String {
    dt.format("%Y-%m-%dT%H:%M:%S%.6fZ").to_string()
}

pub(crate) async fn dependent_check_ids(
    pool_or_conn: &sqlx::PgPool,
    site_id: i64,
) -> Result<Vec<i64>, DbError> {
    let ids: Vec<i64> = sqlx::query_scalar(
        r#"
        SELECT id
        FROM checks
        WHERE site_id = $1
          AND type = ANY($2)
        ORDER BY id ASC
        "#,
    )
    .bind(site_id)
    .bind(&DEPENDENT_CHECK_TYPES[..])
    .fetch_all(pool_or_conn)
    .await?;
    Ok(ids)
}

pub(crate) async fn apply_incident_transitions(
    tx: &mut Transaction<'_, Postgres>,
    ctx: &IncidentApplyContext<'_>,
) -> Result<IncidentTransitionOutcome, DbError> {
    let mut incident: Option<IncidentRow> = sqlx::query_as(
        r#"
        SELECT id, check_id, site_id, cause, opened_at, first_failure_at, resolved_at,
               evidence, alert_episode_started_at, alert_after_minutes, alert_recovery_checks
        FROM incidents
        WHERE check_id = $1
          AND resolved_at IS NULL
        LIMIT 1
        "#,
    )
    .bind(ctx.check_id)
    .fetch_optional(&mut **tx)
    .await?;

    if !ctx.verified_nothing
        && let Some(ref mut inc) = incident
        && inc.evidence.get("unverified_reason_key").is_some()
    {
        if let Value::Object(ref mut map) = inc.evidence {
            map.remove("unverified_reason_key");
            map.remove("unverified_reason_params");
            map.remove("unverified_run_id");
        }
        update_incident_evidence(tx, inc.id, &inc.evidence, ctx.run_ended_at).await?;
    }

    let requires_complete = if let Some(ref mut inc) = incident {
        if ctx.incomplete && inc.cause == "errored" {
            resolve_legacy_requires_complete_recovery(tx, inc, ctx.run_ended_at).await?
        } else {
            incident_requires_complete_recovery(inc)
        }
    } else {
        false
    };

    if ctx.verified_nothing && (incident.is_some() || ctx.run_result.is_good()) {
        if let Some(ref mut inc) = incident
            && inc.cause == "errored"
        {
            let previous_reason = inc
                .evidence
                .get("unverified_reason_key")
                .or_else(|| inc.evidence.get("summary"))
                .and_then(Value::as_str)
                .map(str::to_owned);
            if previous_reason.as_deref() != Some(ctx.run_summary) {
                if let Value::Object(ref mut map) = inc.evidence {
                    map.insert(
                        "unverified_reason_key".to_owned(),
                        Value::String(ctx.run_summary.to_owned()),
                    );
                    map.insert(
                        "unverified_reason_params".to_owned(),
                        ctx.run_summary_params.clone(),
                    );
                    map.insert("unverified_run_id".to_owned(), json!(ctx.run_id));
                }
                update_incident_evidence(tx, inc.id, &inc.evidence, ctx.run_ended_at).await?;
                record_outbox_event(
                    tx,
                    OutboxRecordParams {
                        site: ctx.site,
                        check_id: ctx.check_id,
                        check_type: ctx.check_type,
                        occurred_at: ctx.run_ended_at,
                        event_type: "incident.cause_changed",
                        from_result: CheckResult::Errored,
                        to_result: CheckResult::Errored,
                        payload: json!({
                            "result": RunResult::Errored.as_str(),
                            "run_id": ctx.run_id,
                            "run_ended_at": format_iso_micros(ctx.run_ended_at),
                            "summary": ctx.run_summary,
                            "summary_params": ctx.run_summary_params,
                            "from_cause": "errored",
                            "to_cause": "errored",
                            "from_reason_key": previous_reason,
                            "to_reason_key": ctx.run_summary,
                        }),
                        incident_id: Some(inc.id),
                        incident_is_grouped: incident_is_grouped(&inc.evidence),
                        cause: Some("errored"),
                        dedupe_key: None,
                        payload_version: 1,
                        subject: SuppressionSubject::whole_check(ctx.check_id),
                        explicit_suppression_reason: None,
                        redaction: ctx.redaction,
                        raw_retention_days: ctx.raw_retention_days,
                    },
                )
                .await?;
            }
        }
        return Ok(IncidentTransitionOutcome {
            incident,
            opened: false,
            cause_changed: false,
        });
    }

    let recovers_error = !ctx.verified_nothing
        && !ctx.time_budget_reached
        && incident.as_ref().is_some_and(|i| i.cause == "errored")
        && !requires_complete
        && ctx.run_result.is_good();

    if ctx.incomplete && !ctx.confirmed_incomplete_failure && !recovers_error {
        return Ok(IncidentTransitionOutcome {
            incident,
            opened: false,
            cause_changed: false,
        });
    }

    let to = CheckResult::from(ctx.run_result);
    let base_payload = json!({
        "run_id": ctx.run_id,
        "run_ended_at": format_iso_micros(ctx.run_ended_at),
        "summary": ctx.run_summary,
        "summary_params": ctx.run_summary_params,
    });

    if ctx.run_result.is_good() {
        if let Some(ref mut inc) = incident {
            if incident_is_grouped(&inc.evidence)
                && let Some(after) = recheck_after(&inc.evidence)
                && ctx.run_started_at <= after
            {
                return Ok(IncidentTransitionOutcome {
                    incident,
                    opened: false,
                    cause_changed: false,
                });
            }
            if ctx.incomplete && ctx.confirmed_incomplete_failure {
                return Ok(IncidentTransitionOutcome {
                    incident,
                    opened: false,
                    cause_changed: false,
                });
            }
            if ctx.incomplete {
                sqlx::query(
                    "UPDATE checks SET failing_since = NULL, consecutive_failures = 0, updated_at = $2 WHERE id = $1",
                )
                .bind(ctx.check_id)
                .bind(ctx.run_ended_at)
                .execute(&mut **tx)
                .await?;
            }

            inc.resolved_at = Some(ctx.run_ended_at);
            sqlx::query("UPDATE incidents SET resolved_at = $2, updated_at = $2 WHERE id = $1")
                .bind(inc.id)
                .bind(ctx.run_ended_at)
                .execute(&mut **tx)
                .await?;

            record_outbox_event(
                tx,
                OutboxRecordParams {
                    site: ctx.site,
                    check_id: ctx.check_id,
                    check_type: ctx.check_type,
                    occurred_at: ctx.run_ended_at,
                    event_type: "incident.resolved",
                    from_result: ctx.from_result,
                    to_result: to,
                    payload: base_payload,
                    incident_id: Some(inc.id),
                    incident_is_grouped: incident_is_grouped(&inc.evidence),
                    cause: Some(inc.cause.as_str()),
                    dedupe_key: None,
                    payload_version: 1,
                    subject: SuppressionSubject::whole_check(ctx.check_id),
                    explicit_suppression_reason: None,
                    redaction: ctx.redaction,
                    raw_retention_days: ctx.raw_retention_days,
                },
            )
            .await?;

            synchronize_uptime_dependencies(tx, ctx, inc).await?;
        }
        return Ok(IncidentTransitionOutcome {
            incident,
            opened: false,
            cause_changed: false,
        });
    }

    let cause = if ctx.run_result == RunResult::Errored {
        "errored"
    } else {
        "failed"
    };

    if let Some(ref mut inc) = incident {
        let mut cause_changed = false;
        if inc.cause != cause {
            cause_changed = true;
            let old_cause = inc.cause.clone();
            let pre_activation = inc
                .evidence
                .get("upgrade_reclassification_consumed")
                .is_none()
                && ctx
                    .settings
                    .check_error_reclassified_at
                    .is_some_and(|at| inc.opened_at < at);
            let reclassified =
                pre_activation && is_reclassified_on_upgrade(ctx.run_error, &old_cause, cause);

            if let Value::Object(ref mut map) = inc.evidence {
                map.insert(
                    "requires_complete_recovery".to_owned(),
                    Value::Bool(requires_complete || old_cause == "failed" || cause == "failed"),
                );
                if pre_activation {
                    map.insert(
                        "upgrade_reclassification_consumed".to_owned(),
                        json!(ctx.run_id),
                    );
                }
            }
            inc.cause = cause.to_owned();

            sqlx::query(
                "UPDATE incidents SET cause = $2, evidence = $3, updated_at = $4 WHERE id = $1",
            )
            .bind(inc.id)
            .bind(&inc.cause)
            .bind(&inc.evidence)
            .bind(ctx.run_ended_at)
            .execute(&mut **tx)
            .await?;

            let mut cause_payload = base_payload;
            if let Value::Object(ref mut map) = cause_payload {
                map.insert("from_cause".to_owned(), Value::String(old_cause));
                map.insert("to_cause".to_owned(), Value::String(cause.to_owned()));
            }

            record_outbox_event(
                tx,
                OutboxRecordParams {
                    site: ctx.site,
                    check_id: ctx.check_id,
                    check_type: ctx.check_type,
                    occurred_at: ctx.run_ended_at,
                    event_type: "incident.cause_changed",
                    from_result: ctx.from_result,
                    to_result: to,
                    payload: cause_payload,
                    incident_id: Some(inc.id),
                    incident_is_grouped: incident_is_grouped(&inc.evidence),
                    cause: Some(cause),
                    dedupe_key: None,
                    payload_version: 1,
                    subject: SuppressionSubject::whole_check(ctx.check_id),
                    explicit_suppression_reason: reclassified.then_some("policy_reclassified"),
                    redaction: ctx.redaction,
                    raw_retention_days: ctx.raw_retention_days,
                },
            )
            .await?;
        }

        synchronize_uptime_dependencies(tx, ctx, inc).await?;

        return Ok(IncidentTransitionOutcome {
            incident,
            opened: false,
            cause_changed,
        });
    }

    if ctx.consecutive_failures < ctx.failure_threshold {
        return Ok(IncidentTransitionOutcome {
            incident: None,
            opened: false,
            cause_changed: false,
        });
    }

    let first_failure = ctx.failing_since.ok_or_else(|| {
        DbError::Invariant("an opening incident requires its first_failure_at".to_owned())
    })?;

    let maint_window_id =
        find_active_muting_maintenance_window(tx, ctx.site.site_id, ctx.run_ended_at, true)
            .await?
            .map(|(id, _)| id);

    let (episode_started_at, alert_after_minutes, alert_recovery_checks) =
        if ctx.check_type == CheckKey::Uptime {
            let ep = compute_uptime_alert_episode_opening(
                tx,
                ctx.check_id,
                first_failure,
                ctx.site_overrides,
                ctx.settings,
            )
            .await?;
            (
                Some(ep.started_at),
                Some(ep.alert_after_minutes),
                Some(ep.recovery_checks),
            )
        } else {
            (None, None, None)
        };

    let opening_evidence = json!({
        "run_id": ctx.run_id,
        "run_ended_at": format_iso_micros(ctx.run_ended_at),
        "summary": ctx.run_summary,
        "summary_params": ctx.run_summary_params,
        "metrics": ctx.run_metrics,
        "evidence": ctx.run_evidence,
        "error": ctx.run_error,
        "requires_complete_recovery": cause == "failed",
    });

    let mut created: IncidentRow = sqlx::query_as(
        r#"
        INSERT INTO incidents (
            check_id, site_id, cause, opened_at, first_failure_at,
            opened_during_maintenance_window_id,
            alert_episode_started_at, alert_after_minutes, alert_recovery_checks,
            evidence, created_at, updated_at
        )
        VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, $10, $11, $11)
        RETURNING id, check_id, site_id, cause, opened_at, first_failure_at, resolved_at,
                  evidence, alert_episode_started_at, alert_after_minutes, alert_recovery_checks
        "#,
    )
    .bind(ctx.check_id)
    .bind(ctx.site.site_id)
    .bind(cause)
    .bind(ctx.run_ended_at)
    .bind(first_failure)
    .bind(maint_window_id)
    .bind(episode_started_at)
    .bind(alert_after_minutes)
    .bind(alert_recovery_checks)
    .bind(&opening_evidence)
    .bind(ctx.run_ended_at)
    .fetch_one(&mut **tx)
    .await?;

    synchronize_uptime_dependencies(tx, ctx, &mut created).await?;

    record_outbox_event(
        tx,
        OutboxRecordParams {
            site: ctx.site,
            check_id: ctx.check_id,
            check_type: ctx.check_type,
            occurred_at: ctx.run_ended_at,
            event_type: "incident.opened",
            from_result: ctx.from_result,
            to_result: to,
            payload: base_payload,
            incident_id: Some(created.id),
            incident_is_grouped: incident_is_grouped(&created.evidence),
            cause: Some(cause),
            dedupe_key: None,
            payload_version: 1,
            subject: SuppressionSubject::whole_check(ctx.check_id),
            explicit_suppression_reason: None,
            redaction: ctx.redaction,
            raw_retention_days: ctx.raw_retention_days,
        },
    )
    .await?;

    Ok(IncidentTransitionOutcome {
        incident: Some(created),
        opened: true,
        cause_changed: false,
    })
}

fn is_reclassified_on_upgrade(run_error: Option<&str>, from_cause: &str, to_cause: &str) -> bool {
    if from_cause != "failed" || to_cause != "errored" {
        return false;
    }
    let Some(raw) = run_error else {
        return false;
    };
    let Ok(val) = serde_json::from_str::<Value>(raw) else {
        return false;
    };
    val.get("code").and_then(Value::as_str) == Some(RunErrorCode::ReclassifiedCheckError.as_str())
        || val.get("class").and_then(Value::as_str) == Some(LEGACY_RECLASSIFIED_CHECK_ERROR_CLASS)
}

async fn resolve_legacy_requires_complete_recovery(
    tx: &mut Transaction<'_, Postgres>,
    incident: &mut IncidentRow,
    ended_at: DateTime<Utc>,
) -> Result<bool, DbError> {
    if incident
        .evidence
        .get("requires_complete_recovery")
        .is_some()
    {
        return Ok(incident_requires_complete_recovery(incident));
    }

    let rows: Vec<(String, Option<String>, Value)> = sqlx::query_as(
        r#"
        SELECT type, cause, payload
        FROM events
        WHERE incident_id = $1
          AND type IN ('incident.opened', 'incident.cause_changed')
          AND occurred_at >= $2
          AND occurred_at <= $3
        ORDER BY occurred_at DESC
        LIMIT 1001
        "#,
    )
    .bind(incident.id)
    .bind(incident.opened_at)
    .bind(ended_at)
    .fetch_all(&mut **tx)
    .await?;

    let had_findings = rows.iter().any(|(_, cause, payload)| {
        cause.as_deref() == Some("failed")
            || payload.get("from_cause").and_then(Value::as_str) == Some("failed")
            || payload.get("to_cause").and_then(Value::as_str) == Some("failed")
    });
    let has_opened = rows.iter().any(|(t, _, _)| t == "incident.opened");
    let history_incomplete = rows.len() > 1000 || !has_opened;
    let requires = had_findings || history_incomplete;

    if let Value::Object(ref mut map) = incident.evidence {
        map.insert(
            "requires_complete_recovery".to_owned(),
            Value::Bool(requires),
        );
    }
    update_incident_evidence(tx, incident.id, &incident.evidence, ended_at).await?;
    Ok(requires)
}

struct UptimeEpisodeSnapshot {
    started_at: DateTime<Utc>,
    alert_after_minutes: i16,
    recovery_checks: i16,
}

async fn compute_uptime_alert_episode_opening(
    tx: &mut Transaction<'_, Postgres>,
    check_id: i64,
    first_failure: DateTime<Utc>,
    site_overrides: &SiteAlertOverrides,
    settings: &InstanceAlertSettings,
) -> Result<UptimeEpisodeSnapshot, DbError> {
    let sensitivity = EffectiveAlertSensitivity::for_site(site_overrides, settings);
    let mut started_at = first_failure;
    let mut alert_after_minutes = sensitivity.alert_after_minutes;
    let mut recovery_checks = sensitivity.alert_recovery_checks;

    let previous: Option<IncidentRow> = sqlx::query_as(
        r#"
        SELECT id, check_id, site_id, cause, opened_at, first_failure_at, resolved_at,
               evidence, alert_episode_started_at, alert_after_minutes, alert_recovery_checks
        FROM incidents
        WHERE check_id = $1
        ORDER BY opened_at DESC, id DESC
        LIMIT 1
        "#,
    )
    .bind(check_id)
    .fetch_optional(&mut **tx)
    .await?;

    if let Some(prev) = previous
        && let (Some(prev_started), Some(prev_minutes), Some(prev_checks), Some(prev_resolved)) = (
            prev.alert_episode_started_at,
            prev.alert_after_minutes,
            prev.alert_recovery_checks,
            prev.resolved_at,
        )
    {
        let stopped_by_admin: bool = sqlx::query_scalar(
            r#"
            SELECT EXISTS (
                SELECT 1 FROM events
                WHERE incident_id = $1
                  AND type = 'incident.resolved'
                  AND suppression_reason = 'monitoring_stopped'
            )
            "#,
        )
        .bind(prev.id)
        .fetch_one(&mut **tx)
        .await?;

        let until = first_failure - Duration::microseconds(1);
        if !stopped_by_admin
            && !uptime_recovery_confirmed(
                tx,
                check_id,
                prev_resolved,
                until,
                i64::from(prev_checks),
            )
            .await?
        {
            started_at = prev_started;
            alert_after_minutes = prev_minutes;
            recovery_checks = prev_checks;
        }
    }

    Ok(UptimeEpisodeSnapshot {
        started_at,
        alert_after_minutes,
        recovery_checks,
    })
}

async fn uptime_recovery_confirmed(
    tx: &mut Transaction<'_, Postgres>,
    check_id: i64,
    from: DateTime<Utc>,
    until: DateTime<Utc>,
    required: i64,
) -> Result<bool, DbError> {
    if until < from {
        return Ok(false);
    }
    let preceding = (required - 1).max(0);
    // Postgres requires an integer literal or non-parameterized frame offset for ROWS BETWEEN N PRECEDING.
    let sql = format!(
        r#"
        SELECT EXISTS (
            SELECT 1 FROM (
                SELECT count(*) FILTER (WHERE result IN ('succeeded', 'warning'))
                    OVER (ORDER BY ended_at, id ROWS BETWEEN {preceding} PRECEDING AND CURRENT ROW) AS good
                FROM check_runs
                WHERE check_id = $1
                  AND ended_at >= $2
                  AND ended_at <= $3
            ) streaks
            WHERE good = $4
        )
        "#
    );
    let confirmed: bool = sqlx::query_scalar(AssertSqlSafe(sql.as_str()))
        .bind(check_id)
        .bind(from)
        .bind(until)
        .bind(required)
        .fetch_one(&mut **tx)
        .await?;
    Ok(confirmed)
}

#[derive(Debug, Clone)]
struct OpenSiteIncidentRow {
    id: i64,
    check_id: i64,
    site_id: i64,
    cause: String,
    opened_at: DateTime<Utc>,
    resolved_at: Option<DateTime<Utc>>,
    evidence: Value,
    check_type: String,
    check_latest_run_result: String,
    check_summary: Option<String>,
    check_summary_params: Value,
}

impl<'r> FromRow<'r, PgRow> for OpenSiteIncidentRow {
    fn from_row(row: &'r PgRow) -> Result<Self, sqlx::Error> {
        Ok(Self {
            id: row.try_get("id")?,
            check_id: row.try_get("check_id")?,
            site_id: row.try_get("site_id")?,
            cause: row.try_get("cause")?,
            opened_at: row.try_get("opened_at")?,
            resolved_at: row.try_get("resolved_at")?,
            evidence: row.try_get("evidence")?,
            check_type: row.try_get("check_type")?,
            check_latest_run_result: row.try_get("check_latest_run_result")?,
            check_summary: row.try_get("check_summary")?,
            check_summary_params: row.try_get("check_summary_params")?,
        })
    }
}

async fn synchronize_uptime_dependencies(
    tx: &mut Transaction<'_, Postgres>,
    ctx: &IncidentApplyContext<'_>,
    incident: &mut IncidentRow,
) -> Result<(), DbError> {
    if ctx.check_type != CheckKey::Uptime && !ctx.check_type.is_uptime_dependent() {
        return Ok(());
    }

    let run_avail = ctx
        .run_evidence
        .get("availability_failure")
        .cloned()
        .unwrap_or(Value::Null);
    if let Value::Object(ref mut map) = incident.evidence {
        map.insert("availability_failure".to_owned(), run_avail);
    } else {
        let mut map = Map::new();
        map.insert("availability_failure".to_owned(), run_avail);
        incident.evidence = Value::Object(map);
    }
    update_incident_evidence(tx, incident.id, &incident.evidence, ctx.run_ended_at).await?;

    let mut open_rows: Vec<OpenSiteIncidentRow> = sqlx::query_as(
        r#"
        SELECT i.id, i.check_id, i.site_id, i.cause, i.opened_at, i.resolved_at, i.evidence,
               c.type AS check_type,
               c.latest_run_result AS check_latest_run_result,
               c.summary AS check_summary,
               c.summary_params AS check_summary_params
        FROM incidents i
        JOIN checks c ON c.id = i.check_id
        WHERE i.site_id = $1
          AND i.resolved_at IS NULL
        "#,
    )
    .bind(ctx.site.site_id)
    .fetch_all(&mut **tx)
    .await?;

    let uptime_open = open_rows
        .iter()
        .find(|row| row.check_type == "uptime")
        .cloned();

    if ctx.check_type == CheckKey::Uptime {
        for dep in &mut open_rows {
            let Ok(dep_key) = dep.check_type.parse::<CheckKey>() else {
                continue;
            };
            if !dep_key.is_uptime_dependent() {
                continue;
            }
            if incident_is_grouped(&dep.evidence)
                && uptime_parent_id(&dep.evidence) == Some(incident.id)
            {
                if incident.cause == "errored" {
                    release_dependent(tx, dep, dep_key, ctx).await?;
                } else if let Some(resolved_at) = incident.resolved_at {
                    if let Value::Object(ref mut map) = dep.evidence {
                        map.insert(
                            "uptime_recheck_after".to_owned(),
                            Value::String(format_iso_z(resolved_at)),
                        );
                    }
                    update_incident_evidence(tx, dep.id, &dep.evidence, ctx.run_ended_at).await?;
                }
            } else if let Some(ref up) = uptime_open
                && should_group_with(up, &dep.evidence, dep.site_id, dep_key)
            {
                group_dependent(
                    tx,
                    dep.id,
                    dep.site_id,
                    dep.check_id,
                    dep.opened_at,
                    &mut dep.evidence,
                    up.id,
                    ctx.run_ended_at,
                )
                .await?;
            }
        }
    } else if ctx.check_type.is_uptime_dependent() && incident.resolved_at.is_none() {
        if let Some(ref up) = uptime_open
            && should_group_with(up, &incident.evidence, incident.site_id, ctx.check_type)
        {
            group_dependent(
                tx,
                incident.id,
                incident.site_id,
                incident.check_id,
                incident.opened_at,
                &mut incident.evidence,
                up.id,
                ctx.run_ended_at,
            )
            .await?;
        } else if incident_is_grouped(&incident.evidence) {
            let should_release = match recheck_after(&incident.evidence) {
                None => true,
                Some(after) => ctx.run_started_at > after,
            };
            if should_release {
                let mut dep_row = OpenSiteIncidentRow {
                    id: incident.id,
                    check_id: incident.check_id,
                    site_id: incident.site_id,
                    cause: incident.cause.clone(),
                    opened_at: incident.opened_at,
                    resolved_at: incident.resolved_at,
                    evidence: incident.evidence.clone(),
                    check_type: ctx.check_type.as_str().to_owned(),
                    check_latest_run_result: CheckResult::from(ctx.run_result).as_str().to_owned(),
                    check_summary: Some(ctx.run_summary.to_owned()),
                    check_summary_params: ctx.run_summary_params.clone(),
                };
                release_dependent(tx, &mut dep_row, ctx.check_type, ctx).await?;
                incident.evidence = dep_row.evidence;
            }
        }
    }

    Ok(())
}

fn should_group_with(
    uptime: &OpenSiteIncidentRow,
    dep_evidence: &Value,
    dep_site_id: i64,
    dep_key: CheckKey,
) -> bool {
    if uptime.cause == "errored" || has_own_opening(dep_evidence) {
        return false;
    }
    let matches_failure = uptime.site_id == dep_site_id
        && uptime.resolved_at.is_none()
        && uptime.check_type == "uptime"
        && dep_key.is_uptime_dependent()
        && availability_failure(&uptime.evidence).is_some()
        && availability_failure(&uptime.evidence) == availability_failure(dep_evidence);

    matches_failure
        || (incident_is_grouped(dep_evidence)
            && (uptime_parent_id(dep_evidence) == Some(uptime.id)
                || recheck_after(dep_evidence).is_some()))
}

#[allow(clippy::too_many_arguments)]
async fn group_dependent(
    tx: &mut Transaction<'_, Postgres>,
    dep_id: i64,
    dep_site_id: i64,
    dep_check_id: i64,
    dep_opened_at: DateTime<Utc>,
    dep_evidence: &mut Value,
    uptime_id: i64,
    at: DateTime<Utc>,
) -> Result<(), DbError> {
    if has_own_opening(dep_evidence)
        || (incident_is_grouped(dep_evidence) && uptime_parent_id(dep_evidence) == Some(uptime_id))
    {
        return Ok(());
    }

    if let Value::Object(ref mut map) = *dep_evidence {
        map.insert("uptime_parent_incident_id".to_owned(), json!(uptime_id));
        map.remove("uptime_recheck_after");
    }
    update_incident_evidence(tx, dep_id, dep_evidence, at).await?;

    // Lock candidate deliveries in ascending id order (NotificationLocks level 9) before bulk update.
    let locked_ids: Vec<i64> = sqlx::query_scalar(
        r#"
        SELECT d.id
        FROM deliveries d
        WHERE d.event_id IN (
            SELECT e.id
            FROM events e
            WHERE e.site_id = $1
              AND e.check_id = $2
              AND e.incident_id = $3
              AND e.occurred_at >= $4
              AND e.occurred_at <= $5
        )
          AND d.suppressed = false
          AND d.state IN ('pending', 'failed')
        ORDER BY d.id ASC
        FOR UPDATE
        "#,
    )
    .bind(dep_site_id)
    .bind(dep_check_id)
    .bind(dep_id)
    .bind(dep_opened_at)
    .bind(at)
    .fetch_all(&mut **tx)
    .await?;

    if !locked_ids.is_empty() {
        sqlx::query(
            r#"
            UPDATE deliveries
            SET suppressed = true,
                suppression_reason = 'uptime_dependency',
                suppression_evaluated_at = $2
            WHERE id = ANY($1)
              AND suppressed = false
              AND state IN ('pending', 'failed')
            "#,
        )
        .bind(&locked_ids)
        .bind(at)
        .execute(&mut **tx)
        .await?;
    }

    Ok(())
}

async fn release_dependent(
    tx: &mut Transaction<'_, Postgres>,
    dep: &mut OpenSiteIncidentRow,
    dep_key: CheckKey,
    ctx: &IncidentApplyContext<'_>,
) -> Result<(), DbError> {
    if has_own_opening(&dep.evidence) {
        return Ok(());
    }
    let parent_id = uptime_parent_id(&dep.evidence).ok_or_else(|| {
        DbError::Invariant("a deferred opening needs its uptime parent incident id".to_owned())
    })?;
    if let Value::Object(ref mut map) = dep.evidence {
        map.insert(
            "uptime_dependency_released_at".to_owned(),
            Value::String(format_iso_z(ctx.run_ended_at)),
        );
    }
    update_incident_evidence(tx, dep.id, &dep.evidence, ctx.run_ended_at).await?;

    let to_result = dep
        .check_latest_run_result
        .parse::<CheckResult>()
        .unwrap_or(CheckResult::Failed);
    let dedupe_key = format!(
        "uptime-release:{}:{}:{}.{:06}",
        dep.id,
        parent_id,
        ctx.run_ended_at.timestamp(),
        ctx.run_ended_at.timestamp_subsec_micros(),
    );

    record_outbox_event(
        tx,
        OutboxRecordParams {
            site: ctx.site,
            check_id: dep.check_id,
            check_type: dep_key,
            occurred_at: ctx.run_ended_at,
            event_type: "incident.opened",
            from_result: CheckResult::Pending,
            to_result,
            payload: json!({
                "summary": dep.check_summary,
                "summary_params": dep.check_summary_params,
                "uptime_parent_incident_id": parent_id,
            }),
            incident_id: Some(dep.id),
            incident_is_grouped: false,
            cause: Some(dep.cause.as_str()),
            dedupe_key: Some(&dedupe_key),
            payload_version: 1,
            subject: SuppressionSubject::whole_check(dep.check_id),
            explicit_suppression_reason: None,
            redaction: ctx.redaction,
            raw_retention_days: ctx.raw_retention_days,
        },
    )
    .await?;

    Ok(())
}

async fn update_incident_evidence(
    tx: &mut Transaction<'_, Postgres>,
    incident_id: i64,
    evidence: &Value,
    updated_at: DateTime<Utc>,
) -> Result<(), DbError> {
    sqlx::query("UPDATE incidents SET evidence = $2, updated_at = $3 WHERE id = $1")
        .bind(incident_id)
        .bind(evidence)
        .bind(updated_at)
        .execute(&mut **tx)
        .await?;
    Ok(())
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn reads_a_reclassified_check_error_from_its_code_and_from_a_legacy_class() {
        let current = r#"{"code":"reclassified_check_error","message":"Response exceeded the uptime inspection limit."}"#;
        let legacy = r#"{"class":"Heptapod\\Contracts\\ReclassifiedCheckError","message":"Response exceeded the uptime inspection limit."}"#;
        for error in [current, legacy] {
            assert!(is_reclassified_on_upgrade(Some(error), "failed", "errored"));
            assert!(!is_reclassified_on_upgrade(
                Some(error),
                "errored",
                "errored"
            ));
        }
        assert!(!is_reclassified_on_upgrade(
            Some(r#"{"code":"runtime_error","message":"failed"}"#),
            "failed",
            "errored"
        ));
    }
}
