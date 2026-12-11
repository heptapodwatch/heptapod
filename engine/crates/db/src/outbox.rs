use chrono::{DateTime, Duration, Utc};
use heptapod_core::{
    CheckKey, CheckResult, RedactionContext, SecretRedactor, SuppressionComponent,
    SuppressionSubject,
};
use serde_json::{Map, Value};
use sqlx::{AssertSqlSafe, Postgres, Transaction};

use crate::error::DbError;
use crate::internal::find_active_muting_maintenance_window;

const PAYLOAD_PROTOCOL_FACTS: &[&str] = &[
    "result",
    "from_result",
    "from_cause",
    "to_cause",
    "from_reason_key",
    "to_reason_key",
    "run_id",
    "run_ended_at",
    "summary",
    "failure_started_at",
    "recovered_at",
    "since",
];

const SUMMARY_PARAMS_PROTOCOL_FACTS: &[&str] = &["presentation", "resolution_key"];

const FEED_VISIBLE_WHERE: &str = r#"
    events.type <> 'incident.still_down'
    AND events.type NOT IN ('client_message.findings', 'client_message.incident')
    AND NOT ((events.type = 'cron.task_result_changed'
        AND (events.payload->>'from_result' IS NULL OR events.payload->>'from_result' = 'pending')
        AND events.payload->>'result' = 'succeeded') IS TRUE)
    AND (events.type <> 'check.result_changed' OR (
        events.from_result IS NOT NULL
        AND events.from_result <> 'pending'
        AND events.from_result <> events.to_result
        AND NOT EXISTS (
            SELECT 1 FROM events transition
            WHERE transition.check_id IS NOT DISTINCT FROM events.check_id
              AND transition.site_id IS NOT DISTINCT FROM events.site_id
              AND transition.occurred_at = events.occurred_at
              AND transition.type IN ('incident.opened', 'incident.resolved', 'incident.cause_changed')
              AND transition.payload->>'run_id' = events.payload->>'run_id'
              AND transition.payload->>'run_ended_at' = events.payload->>'run_ended_at'
        )
    ))
    AND NOT (events.type = 'sitemap.issues_changed' AND EXISTS (
        SELECT 1 FROM events transition
        WHERE transition.check_id = events.check_id
          AND transition.site_id = events.site_id
          AND transition.occurred_at = events.occurred_at
          AND transition.from_result IS NOT DISTINCT FROM events.from_result
          AND transition.to_result IS NOT DISTINCT FROM events.to_result
          AND transition.type IN ('incident.opened', 'incident.resolved', 'incident.cause_changed')
    ))
    AND NOT (events.type = 'check.result_changed'
        AND events.to_result IN ('warning', 'failed', 'errored-or-timed-out')
        AND EXISTS (
            SELECT 1 FROM events dns_change
            WHERE dns_change.type = 'dns.records_changed'
              AND dns_change.check_id IS NOT DISTINCT FROM events.check_id
              AND dns_change.site_id IS NOT DISTINCT FROM events.site_id
              AND dns_change.occurred_at = events.occurred_at
              AND dns_change.from_result IS NOT DISTINCT FROM events.from_result
              AND dns_change.to_result IS NOT DISTINCT FROM events.to_result
              AND jsonb_typeof(events.payload->'run_id') = 'number'
              AND (CASE
                  WHEN dns_change.type <> 'dns.records_changed' THEN NULL
                  WHEN dns_change.dedupe_key ~ '^dns:[1-9][0-9]*:[1-9][0-9]*$'
                      AND (dns_change.check_id IS NULL OR split_part(dns_change.dedupe_key, ':', 2) = dns_change.check_id::text)
                      THEN split_part(dns_change.dedupe_key, ':', 3)
                  ELSE ('Invalid DNS event dedupe key: ' || coalesce(dns_change.dedupe_key, 'NULL'))::bigint::text
              END) = events.payload->>'run_id'
        )
    )
    AND NOT (events.type = 'check.result_changed'
        AND events.to_result IN ('failed', 'errored-or-timed-out')
        AND EXISTS (
            SELECT 1 FROM incidents failure_window
            WHERE failure_window.check_id = events.check_id
              AND failure_window.first_failure_at <= events.occurred_at
              AND (failure_window.resolved_at IS NULL OR events.occurred_at <= failure_window.resolved_at)
        )
    )
"#;

#[derive(Debug, Clone)]
pub(crate) struct EventSiteSnapshot {
    pub site_id: i64,
    pub site_name: String,
    pub site_url_redacted: String,
    pub client_id: i64,
    pub client_name: String,
}

#[derive(Debug, Clone)]
pub(crate) struct OutboxRecordParams<'a> {
    pub site: &'a EventSiteSnapshot,
    pub check_id: i64,
    pub check_type: CheckKey,
    pub occurred_at: DateTime<Utc>,
    pub event_type: &'a str,
    pub from_result: CheckResult,
    pub to_result: CheckResult,
    pub payload: Value,
    pub incident_id: Option<i64>,
    pub incident_is_grouped: bool,
    pub cause: Option<&'a str>,
    pub dedupe_key: Option<&'a str>,
    pub payload_version: i32,
    pub subject: SuppressionSubject,
    pub explicit_suppression_reason: Option<&'a str>,
    pub redaction: &'a RedactionContext,
    pub raw_retention_days: i64,
}

#[derive(Debug, Clone)]
pub(crate) struct SuppressionDecision {
    pub suppressed: bool,
    pub reason: Option<String>,
    pub evaluated_at: DateTime<Utc>,
}

/// Evaluates suppression in PHP precedence order:
/// 1. Explicit suppression reason (e.g. `policy_reclassified`)
/// 2. `uptime_dependency` (incident grouped under open uptime outage)
/// 3. Active muting `maintenance_periods`
/// 4. Active `check_snoozes` (whole-check or matching component)
pub(crate) async fn evaluate_suppression(
    tx: &mut Transaction<'_, Postgres>,
    site_id: i64,
    subject: SuppressionSubject,
    at: DateTime<Utc>,
    explicit_reason: Option<&str>,
    incident_is_grouped: bool,
) -> Result<SuppressionDecision, DbError> {
    if let Some(reason) = explicit_reason {
        return Ok(SuppressionDecision {
            suppressed: true,
            reason: Some(reason.to_owned()),
            evaluated_at: at,
        });
    }

    if incident_is_grouped {
        return Ok(SuppressionDecision {
            suppressed: true,
            reason: Some("uptime_dependency".to_owned()),
            evaluated_at: at,
        });
    }

    if find_active_muting_maintenance_window(tx, site_id, at, false)
        .await?
        .is_some()
    {
        return Ok(SuppressionDecision {
            suppressed: true,
            reason: Some("maintenance".to_owned()),
            evaluated_at: at,
        });
    }

    let snoozed: bool = match (subject.component_type, subject.component_id) {
        (Some(comp_type), Some(comp_id)) => {
            sqlx::query_scalar(
                r#"
                SELECT EXISTS (
                    SELECT 1 FROM check_snoozes
                    WHERE check_id = $1
                      AND starts_at <= $2
                      AND ends_at > $2
                      AND (unsnoozed_at IS NULL OR unsnoozed_at > $2)
                      AND (
                          component_type IS NULL
                          OR (component_type = $3 AND component_id = $4)
                      )
                )
                "#,
            )
            .bind(subject.check_id)
            .bind(at)
            .bind(comp_type.as_str())
            .bind(comp_id)
            .fetch_one(&mut **tx)
            .await?
        }
        _ => {
            sqlx::query_scalar(
                r#"
                SELECT EXISTS (
                    SELECT 1 FROM check_snoozes
                    WHERE check_id = $1
                      AND component_type IS NULL
                      AND starts_at <= $2
                      AND ends_at > $2
                      AND (unsnoozed_at IS NULL OR unsnoozed_at > $2)
                )
                "#,
            )
            .bind(subject.check_id)
            .bind(at)
            .fetch_one(&mut **tx)
            .await?
        }
    };

    if snoozed {
        return Ok(SuppressionDecision {
            suppressed: true,
            reason: Some("snooze".to_owned()),
            evaluated_at: at,
        });
    }

    Ok(SuppressionDecision {
        suppressed: false,
        reason: None,
        evaluated_at: at,
    })
}

pub(crate) async fn record_outbox_event(
    tx: &mut Transaction<'_, Postgres>,
    params: OutboxRecordParams<'_>,
) -> Result<Option<i64>, DbError> {
    if params.subject.check_id != params.check_id {
        return Err(DbError::InvalidArgument(
            "an addon event cannot target another check".to_owned(),
        ));
    }

    if let Some(dedupe_key) = params.dedupe_key {
        let exists: bool = sqlx::query_scalar(
            "SELECT EXISTS (SELECT 1 FROM events WHERE check_id = $1 AND dedupe_key = $2)",
        )
        .bind(params.check_id)
        .bind(dedupe_key)
        .fetch_one(&mut **tx)
        .await?;
        if exists {
            return Ok(None);
        }
    }

    let decision = evaluate_suppression(
        tx,
        params.site.site_id,
        params.subject,
        params.occurred_at,
        params.explicit_suppression_reason,
        params.incident_is_grouped,
    )
    .await?;

    let redacted_payload = redact_event_payload(
        &params.payload,
        &params.redaction.secrets,
        &params.redaction.urls,
    );

    let flap_group_id = assign_flap_group(
        tx,
        params.check_id,
        params.event_type,
        params.subject.component_type,
        params.from_result,
        params.to_result,
        params.occurred_at,
    )
    .await?;

    let event_id: i64 = sqlx::query_scalar(
        r#"
        INSERT INTO events (
            site_id, check_id, incident_id, occurred_at, type,
            from_result, to_result, cause, payload_version, payload,
            dedupe_key, component_type, component_id,
            suppressed, suppression_reason, suppression_evaluated_at,
            site_name, site_url, client_name, client_id, check_type,
            flap_group_id
        )
        VALUES (
            $1, $2, $3, $4, $5,
            $6, $7, $8, $9, $10,
            $11, $12, $13,
            $14, $15, $16,
            $17, $18, $19, $20, $21,
            $22
        )
        RETURNING id
        "#,
    )
    .bind(params.site.site_id)
    .bind(params.check_id)
    .bind(params.incident_id)
    .bind(params.occurred_at)
    .bind(params.event_type)
    .bind(params.from_result.as_str())
    .bind(params.to_result.as_str())
    .bind(params.cause)
    .bind(params.payload_version)
    .bind(&redacted_payload)
    .bind(params.dedupe_key)
    .bind(
        params
            .subject
            .component_type
            .map(SuppressionComponent::as_str),
    )
    .bind(params.subject.component_id)
    .bind(decision.suppressed)
    .bind(decision.reason.as_deref())
    .bind(decision.evaluated_at)
    .bind(&params.site.site_name)
    .bind(&params.site.site_url_redacted)
    .bind(&params.site.client_name)
    .bind(params.site.client_id)
    .bind(params.check_type.as_str())
    .bind(flap_group_id)
    .fetch_one(&mut **tx)
    .await?;

    project_flap_groups(
        tx,
        event_id,
        flap_group_id,
        params.check_id,
        params.incident_id,
        params.event_type,
        params.occurred_at,
        params.raw_retention_days,
    )
    .await?;

    Ok(Some(event_id))
}

fn flap_eligible(
    event_type: &str,
    component_type: Option<SuppressionComponent>,
    from_result: CheckResult,
    to_result: CheckResult,
) -> bool {
    event_type == "check.result_changed"
        && component_type.is_none()
        && from_result != CheckResult::Pending
        && to_result != CheckResult::Pending
        && from_result != to_result
}

async fn assign_flap_group(
    tx: &mut Transaction<'_, Postgres>,
    check_id: i64,
    event_type: &str,
    component_type: Option<SuppressionComponent>,
    from_result: CheckResult,
    to_result: CheckResult,
    occurred_at: DateTime<Utc>,
) -> Result<Option<i64>, DbError> {
    if !flap_eligible(event_type, component_type, from_result, to_result) {
        return Ok(None);
    }

    type PrevEventRow = (
        i64,
        Option<i64>,
        String,
        Option<String>,
        Option<String>,
        Option<String>,
        DateTime<Utc>,
    );

    let cutoff = occurred_at - Duration::hours(2);
    let prev: Option<PrevEventRow> = sqlx::query_as(
        r#"
        SELECT id, flap_group_id, type, component_type, from_result, to_result, occurred_at
        FROM events
        WHERE check_id = $1
          AND occurred_at > $2
          AND occurred_at <= $3
        ORDER BY occurred_at DESC, id DESC
        LIMIT 1
        "#,
    )
    .bind(check_id)
    .bind(cutoff)
    .bind(occurred_at)
    .fetch_optional(&mut **tx)
    .await?;

    let Some((
        prev_id,
        prev_group,
        prev_type,
        prev_component,
        prev_from_str,
        prev_to_str,
        prev_occurred_at,
    )) = prev
    else {
        return Ok(None);
    };

    if prev_type != "check.result_changed" || prev_component.is_some() {
        return Ok(None);
    }
    let (Some(prev_from_s), Some(prev_to_s)) = (prev_from_str, prev_to_str) else {
        return Ok(None);
    };
    let (Ok(prev_from), Ok(prev_to)) = (
        prev_from_s.parse::<CheckResult>(),
        prev_to_s.parse::<CheckResult>(),
    ) else {
        return Ok(None);
    };

    let follows = prev_from != CheckResult::Pending
        && prev_to != CheckResult::Pending
        && prev_from != prev_to
        && from_result == prev_to
        && to_result == prev_from
        && occurred_at >= prev_occurred_at
        && occurred_at < prev_occurred_at + Duration::hours(2);

    if follows {
        Ok(Some(prev_group.unwrap_or(prev_id)))
    } else {
        Ok(None)
    }
}

#[allow(clippy::too_many_arguments)]
async fn project_flap_groups(
    tx: &mut Transaction<'_, Postgres>,
    event_id: i64,
    flap_group_id: Option<i64>,
    check_id: i64,
    incident_id: Option<i64>,
    event_type: &str,
    occurred_at: DateTime<Utc>,
    raw_retention_days: i64,
) -> Result<(), DbError> {
    let visible_sql = format!(
        "SELECT EXISTS (SELECT 1 FROM events WHERE events.id = $1 AND {FEED_VISIBLE_WHERE})"
    );
    let is_visible: bool = sqlx::query_scalar(AssertSqlSafe(visible_sql.as_str()))
        .bind(event_id)
        .fetch_one(&mut **tx)
        .await?;

    if is_visible {
        store_flap_head(tx, flap_group_id.unwrap_or(event_id), event_id, occurred_at).await?;
    }

    if !matches!(
        event_type,
        "dns.records_changed" | "incident.opened" | "incident.resolved" | "incident.cause_changed"
    ) {
        return Ok(());
    }

    let affected_groups: Vec<i64> = if event_type == "incident.opened"
        && let Some(inc_id) = incident_id
    {
        let first_failure: DateTime<Utc> =
            sqlx::query_scalar("SELECT first_failure_at FROM incidents WHERE id = $1")
                .bind(inc_id)
                .fetch_one(&mut **tx)
                .await?;
        sqlx::query_scalar(
            r#"
            SELECT DISTINCT COALESCE(flap_group_id, id) AS group_id
            FROM events
            WHERE check_id = $1
              AND occurred_at BETWEEN $2 AND $3
            "#,
        )
        .bind(check_id)
        .bind(first_failure)
        .bind(occurred_at)
        .fetch_all(&mut **tx)
        .await?
    } else {
        sqlx::query_scalar(
            r#"
            SELECT DISTINCT COALESCE(flap_group_id, id) AS group_id
            FROM events
            WHERE check_id = $1
              AND occurred_at = $2
            "#,
        )
        .bind(check_id)
        .bind(occurred_at)
        .fetch_all(&mut **tx)
        .await?
    };

    if raw_retention_days < 1 {
        return Err(DbError::Invariant(
            "activity retention must be positive".to_owned(),
        ));
    }
    let since = occurred_at - Duration::days(raw_retention_days);

    let head_sql = format!(
        r#"
        SELECT id, occurred_at FROM (
            (SELECT id, occurred_at
             FROM events
             WHERE flap_group_id = $1
               AND occurred_at > $2
               AND occurred_at <= $3
               AND {FEED_VISIBLE_WHERE}
             ORDER BY occurred_at DESC, id DESC
             LIMIT 1)
            UNION ALL
            (SELECT id, occurred_at
             FROM events
             WHERE id = $1
               AND occurred_at > $2
               AND occurred_at <= $3
               AND {FEED_VISIBLE_WHERE}
             LIMIT 1)
        ) candidate
        ORDER BY occurred_at DESC, id DESC
        LIMIT 1
        "#
    );

    for group_id in affected_groups {
        let latest: Option<(i64, DateTime<Utc>)> = sqlx::query_as(AssertSqlSafe(head_sql.as_str()))
            .bind(group_id)
            .bind(since)
            .bind(occurred_at)
            .fetch_optional(&mut **tx)
            .await?;
        match latest {
            Some((latest_id, latest_at)) => {
                store_flap_head(tx, group_id, latest_id, latest_at).await?;
            }
            None => {
                sqlx::query("DELETE FROM event_flap_groups WHERE id = $1")
                    .bind(group_id)
                    .execute(&mut **tx)
                    .await?;
            }
        }
    }

    Ok(())
}

async fn store_flap_head(
    tx: &mut Transaction<'_, Postgres>,
    group_id: i64,
    event_id: i64,
    at: DateTime<Utc>,
) -> Result<(), DbError> {
    sqlx::query(
        r#"
        INSERT INTO event_flap_groups (id, latest_event_id, last_at)
        VALUES ($1, $2, $3)
        ON CONFLICT (id) DO UPDATE
        SET latest_event_id = EXCLUDED.latest_event_id,
            last_at = EXCLUDED.last_at
        "#,
    )
    .bind(group_id)
    .bind(event_id)
    .bind(at)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

/// Redacts string leaves in event payload while preserving keys and `PayloadProtocolFacts`,
/// matching `Event::redactPayload()` in PHP.
pub(crate) fn redact_event_payload(payload: &Value, secrets: &[String], urls: &[String]) -> Value {
    let Value::Object(map) = payload else {
        return redact_string_leaves(payload, secrets, urls);
    };
    let mut out = Map::with_capacity(map.len());
    for (k, v) in map {
        if PAYLOAD_PROTOCOL_FACTS.contains(&k.as_str()) {
            out.insert(k.clone(), v.clone());
        } else if k == "summary_params" {
            if let Value::Object(sp_map) = v {
                let mut sp_out = Map::with_capacity(sp_map.len());
                for (sk, sv) in sp_map {
                    if SUMMARY_PARAMS_PROTOCOL_FACTS.contains(&sk.as_str()) {
                        sp_out.insert(sk.clone(), sv.clone());
                    } else {
                        sp_out.insert(sk.clone(), redact_string_leaves(sv, secrets, urls));
                    }
                }
                out.insert(k.clone(), Value::Object(sp_out));
            } else {
                out.insert(k.clone(), redact_string_leaves(v, secrets, urls));
            }
        } else {
            out.insert(k.clone(), redact_string_leaves(v, secrets, urls));
        }
    }
    Value::Object(out)
}

pub(crate) fn redact_string_leaves(value: &Value, secrets: &[String], urls: &[String]) -> Value {
    match value {
        Value::String(s) => Value::String(SecretRedactor::redact(s, secrets, urls)),
        Value::Array(items) => Value::Array(
            items
                .iter()
                .map(|item| redact_string_leaves(item, secrets, urls))
                .collect(),
        ),
        Value::Object(map) => {
            let mut out = Map::with_capacity(map.len());
            for (k, v) in map {
                out.insert(k.clone(), redact_string_leaves(v, secrets, urls));
            }
            Value::Object(out)
        }
        other => other.clone(),
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    #[test]
    fn redact_event_payload_preserves_protocol_facts() {
        let payload = json!({
            "summary": "mysecret-key",
            "run_id": 42,
            "summary_params": {
                "presentation": "mysecret-key",
                "detail": "leaked mysecret-key here"
            },
            "custom": "visit https://example.test/?token=abc123&x=1"
        });
        let secrets = vec!["mysecret-key".to_owned()];
        let redacted = redact_event_payload(&payload, &secrets, &[]);
        assert_eq!(redacted["summary"], "mysecret-key");
        assert_eq!(redacted["summary_params"]["presentation"], "mysecret-key");
        assert_eq!(
            redacted["summary_params"]["detail"],
            "leaked [redacted] here"
        );
        assert_eq!(
            redacted["custom"],
            "visit https://example.test/?token=[redacted]&x=1"
        );
    }
}
