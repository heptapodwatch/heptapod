use chrono::{DateTime, Utc};
use heptapod_core::{CheckKey, HeaderPair, LaravelEncrypter};
use serde_json::{Map, Value};
use sqlx::{Postgres, Transaction};

use crate::error::DbError;

#[derive(Debug, Clone)]
pub(crate) struct InstanceAlertSettings {
    pub alert_after_minutes: i16,
    pub alert_recovery_checks: i16,
    pub alert_confirms_other_checks: bool,
    pub check_error_reclassified_at: Option<DateTime<Utc>>,
}

#[derive(Debug, Clone, Copy)]
pub(crate) struct EffectiveAlertSensitivity {
    pub alert_after_minutes: i16,
    pub alert_recovery_checks: i16,
    pub confirms_other_checks: bool,
}

impl EffectiveAlertSensitivity {
    pub(crate) fn for_site(site: &SiteAlertOverrides, settings: &InstanceAlertSettings) -> Self {
        match (
            site.alert_after_minutes,
            site.alert_recovery_checks,
            site.alert_confirms_other_checks,
            site.alert_reminders.as_deref(),
        ) {
            (Some(minutes), Some(recovery), Some(confirms), Some(_)) => Self {
                alert_after_minutes: minutes,
                alert_recovery_checks: recovery,
                confirms_other_checks: confirms,
            },
            _ => Self {
                alert_after_minutes: settings.alert_after_minutes,
                alert_recovery_checks: settings.alert_recovery_checks,
                confirms_other_checks: settings.alert_confirms_other_checks,
            },
        }
    }
}

#[derive(Debug, Clone)]
pub(crate) struct SiteAlertOverrides {
    pub alert_after_minutes: Option<i16>,
    pub alert_recovery_checks: Option<i16>,
    pub alert_confirms_other_checks: Option<bool>,
    pub alert_reminders: Option<String>,
}

pub(crate) async fn load_instance_alert_settings(
    tx: &mut Transaction<'_, Postgres>,
) -> Result<InstanceAlertSettings, DbError> {
    let rows: Vec<(String, Value)> = sqlx::query_as(
        r#"
        SELECT name, payload::jsonb
        FROM settings
        WHERE "group" = 'instance'
          AND name IN (
              'alert_after_minutes',
              'alert_recovery_checks',
              'alert_confirms_other_checks',
              'check_error_reclassified_at'
          )
        "#,
    )
    .fetch_all(&mut **tx)
    .await?;

    let mut alert_after_minutes: Option<i16> = None;
    let mut alert_recovery_checks: Option<i16> = None;
    let mut alert_confirms_other_checks: Option<bool> = None;
    let mut check_error_reclassified_at = None;

    for (name, payload) in rows {
        match name.as_str() {
            "alert_after_minutes" => {
                let v = payload
                    .as_i64()
                    .and_then(|n| i16::try_from(n).ok())
                    .ok_or_else(|| {
                        DbError::Invariant(
                            "instance setting alert_after_minutes must be an integer".to_owned(),
                        )
                    })?;
                alert_after_minutes = Some(v);
            }
            "alert_recovery_checks" => {
                let v = payload
                    .as_i64()
                    .and_then(|n| i16::try_from(n).ok())
                    .ok_or_else(|| {
                        DbError::Invariant(
                            "instance setting alert_recovery_checks must be an integer".to_owned(),
                        )
                    })?;
                alert_recovery_checks = Some(v);
            }
            "alert_confirms_other_checks" => {
                let v = payload.as_bool().ok_or_else(|| {
                    DbError::Invariant(
                        "instance setting alert_confirms_other_checks must be a boolean".to_owned(),
                    )
                })?;
                alert_confirms_other_checks = Some(v);
            }
            "check_error_reclassified_at" if !payload.is_null() => {
                let s = payload.as_str().ok_or_else(|| {
                    DbError::Invariant(
                        "instance setting check_error_reclassified_at must be a string or null"
                            .to_owned(),
                    )
                })?;
                let parsed = DateTime::parse_from_rfc3339(s).map_err(|_| {
                    DbError::Invariant(
                        "instance setting check_error_reclassified_at must be RFC3339".to_owned(),
                    )
                })?;
                check_error_reclassified_at = Some(parsed.with_timezone(&Utc));
            }
            _ => {}
        }
    }

    Ok(InstanceAlertSettings {
        alert_after_minutes: alert_after_minutes.ok_or_else(|| {
            DbError::Invariant("missing instance setting alert_after_minutes".to_owned())
        })?,
        alert_recovery_checks: alert_recovery_checks.ok_or_else(|| {
            DbError::Invariant("missing instance setting alert_recovery_checks".to_owned())
        })?,
        alert_confirms_other_checks: alert_confirms_other_checks.ok_or_else(|| {
            DbError::Invariant("missing instance setting alert_confirms_other_checks".to_owned())
        })?,
        check_error_reclassified_at,
    })
}

pub(crate) fn site_display_name(friendly_name: Option<&str>, url: &str) -> String {
    if let Some(name) = friendly_name
        && !name.is_empty()
    {
        return name.to_owned();
    }

    // Strip query/fragment first (`[?#].*$`).
    let without_suffix = match url.find(['?', '#']) {
        Some(idx) => &url[..idx],
        None => url,
    };

    // Strip leading scheme `^[A-Za-z][A-Za-z0-9+.-]*://` and optional `userinfo@`.
    let without_prefix = if let Some(scheme_end) = without_suffix.find("://") {
        let scheme = &without_suffix[..scheme_end];
        let valid_scheme = scheme
            .bytes()
            .next()
            .is_some_and(|b| b.is_ascii_alphabetic())
            && scheme
                .bytes()
                .all(|b| b.is_ascii_alphanumeric() || matches!(b, b'+' | b'.' | b'-'));
        if valid_scheme {
            let after_scheme = &without_suffix[scheme_end + 3..];
            if let Some(at_pos) = after_scheme.find('@') {
                let before_at = &after_scheme[..at_pos];
                if !before_at.contains('/') {
                    &after_scheme[at_pos + 1..]
                } else {
                    after_scheme
                }
            } else {
                after_scheme
            }
        } else {
            without_suffix
        }
    } else {
        without_suffix
    };

    without_prefix.trim_end_matches('/').to_owned()
}

pub(crate) fn merge_json_recursive(base: &mut Value, overlay: Value) {
    match (base, overlay) {
        (Value::Object(base_map), Value::Object(overlay_map)) => {
            for (k, v) in overlay_map {
                match base_map.get_mut(&k) {
                    Some(existing) => merge_json_recursive(existing, v),
                    None => {
                        base_map.insert(k, v);
                    }
                }
            }
        }
        // PHP encodes empty associative arrays as JSON `[]`; array_replace_recursive($map, []) is a no-op.
        (Value::Object(_), Value::Array(items)) if items.is_empty() => {}
        (Value::Array(base_items), Value::Array(overlay_items)) => {
            for (idx, v) in overlay_items.into_iter().enumerate() {
                if let Some(existing) = base_items.get_mut(idx) {
                    merge_json_recursive(existing, v);
                } else {
                    base_items.push(v);
                }
            }
        }
        (slot, other) => {
            *slot = other;
        }
    }
}

pub(crate) fn collect_string_leaves(value: &Value, out: &mut Vec<String>) {
    match value {
        Value::String(s) => out.push(s.clone()),
        Value::Array(items) => {
            for item in items {
                collect_string_leaves(item, out);
            }
        }
        Value::Object(map) => {
            for v in map.values() {
                collect_string_leaves(v, out);
            }
        }
        _ => {}
    }
}

pub(crate) fn collect_http_url_leaves(value: &Value, out: &mut Vec<String>) {
    match value {
        Value::String(s) if s.starts_with("http") => out.push(s.clone()),
        Value::Array(items) => {
            for item in items {
                collect_http_url_leaves(item, out);
            }
        }
        Value::Object(map) => {
            for v in map.values() {
                collect_http_url_leaves(v, out);
            }
        }
        _ => {}
    }
}

pub(crate) struct DecryptedExecutionSecrets {
    pub merged_config: Value,
    pub crawler_headers: Vec<HeaderPair>,
    pub secrets: Vec<String>,
}

pub(crate) fn decrypt_execution_secrets(
    encrypter: &LaravelEncrypter,
    public_config: &Value,
    encrypted_config_secrets: Option<&str>,
    encrypted_run_headers: Option<&str>,
    encrypted_crawler_headers: Option<&str>,
) -> Result<DecryptedExecutionSecrets, DbError> {
    let mut merged_config = match public_config {
        Value::Object(_) => public_config.clone(),
        _ => Value::Object(Map::new()),
    };
    let mut secrets = Vec::new();

    if let Some(raw) = encrypted_config_secrets
        && !raw.is_empty()
    {
        let decrypted = encrypter.decrypt_json(raw)?;
        collect_string_leaves(&decrypted, &mut secrets);
        merge_json_recursive(&mut merged_config, decrypted);
    }

    if let Some(raw) = encrypted_run_headers
        && !raw.is_empty()
    {
        let decrypted = encrypter.decrypt_json(raw)?;
        collect_string_leaves(&decrypted, &mut secrets);
        if let Value::Object(ref mut map) = merged_config {
            map.insert("http_client_headers".to_owned(), decrypted);
        }
    }

    let mut crawler_headers = Vec::new();
    if let Some(raw) = encrypted_crawler_headers
        && !raw.is_empty()
    {
        let decrypted = encrypter.decrypt_json(raw)?;
        if let Value::Array(items) = decrypted {
            for item in items {
                if let (Some(name), Some(value)) = (
                    item.get("name").and_then(Value::as_str),
                    item.get("value").and_then(Value::as_str),
                ) {
                    secrets.push(value.to_owned());
                    crawler_headers.push(HeaderPair {
                        name: name.to_owned(),
                        value: value.to_owned(),
                    });
                }
            }
        }
    }

    Ok(DecryptedExecutionSecrets {
        merged_config,
        crawler_headers,
        secrets,
    })
}

/// Whether an open incident of the check is reported by a maintenance catch-up that no run of the check
/// has confirmed yet: no run started at or after the catch-up (`AlertConfirmation::awaitsCatchUpRun`).
pub(crate) async fn awaits_catch_up_run(
    tx: &mut Transaction<'_, Postgres>,
    check_id: i64,
) -> Result<bool, DbError> {
    let awaits: bool = sqlx::query_scalar(
        r#"
        SELECT EXISTS (
            SELECT 1
            FROM maintenance_catch_up_incidents link
            JOIN events catch_up ON catch_up.id = link.event_id
            JOIN incidents incident ON incident.id = link.incident_id
            WHERE incident.check_id = $1
              AND incident.resolved_at IS NULL
              AND catch_up.type = 'maintenance.catch_up'
              AND NOT EXISTS (
                  SELECT 1
                  FROM check_runs
                  WHERE check_runs.check_id = incident.check_id
                    AND check_runs.ended_at > catch_up.occurred_at
                    AND check_runs.started_at >= catch_up.occurred_at
              )
        )
        "#,
    )
    .bind(check_id)
    .fetch_one(&mut **tx)
    .await?;
    Ok(awaits)
}

/// Checks if a check currently awaits a confirming run (`AlertConfirmation::awaitsConfirmingRun`): a
/// pending maintenance catch-up of any check type, or for a non-uptime check an open incident's latest
/// unsuppressed opening/cause_changed event.
pub(crate) async fn awaits_confirming_run(
    tx: &mut Transaction<'_, Postgres>,
    check_id: i64,
    check_type: CheckKey,
    site_overrides: &SiteAlertOverrides,
    settings: &InstanceAlertSettings,
) -> Result<bool, DbError> {
    if awaits_catch_up_run(tx, check_id).await? {
        return Ok(true);
    }
    if check_type == CheckKey::Uptime {
        return Ok(false);
    }
    let sensitivity = EffectiveAlertSensitivity::for_site(site_overrides, settings);
    if !sensitivity.confirms_other_checks {
        return Ok(false);
    }

    let row: Option<(String, DateTime<Utc>, Option<DateTime<Utc>>)> = sqlx::query_as(
        r#"
        SELECT e.type, e.occurred_at, i.opened_at
        FROM events e
        JOIN incidents i ON i.id = e.incident_id
        WHERE e.check_id = $1
          AND e.type IN ('incident.opened', 'incident.cause_changed')
          AND e.suppressed = false
          AND i.check_id = $1
          AND i.resolved_at IS NULL
        ORDER BY e.occurred_at DESC, e.id DESC
        LIMIT 1
        "#,
    )
    .bind(check_id)
    .fetch_optional(&mut **tx)
    .await?;

    let Some((event_type, occurred_at, incident_opened_at)) = row else {
        return Ok(false);
    };
    let observed_at = if event_type == "incident.opened" {
        incident_opened_at.unwrap_or(occurred_at)
    } else {
        occurred_at
    };

    let has_later_run: bool = sqlx::query_scalar(
        r#"
        SELECT EXISTS (
            SELECT 1
            FROM check_runs
            WHERE check_id = $1
              AND ended_at > $2
        )
        "#,
    )
    .bind(check_id)
    .bind(observed_at)
    .fetch_one(&mut **tx)
    .await?;

    Ok(!has_later_run)
}

/// Finds the highest-priority active muting maintenance window covering `site_id` at `at`.
/// Returns `(id, starts_at)`.
pub(crate) async fn find_active_muting_maintenance_window(
    tx: &mut Transaction<'_, Postgres>,
    site_id: i64,
    at: DateTime<Utc>,
    order_for_opening: bool,
) -> Result<Option<(i64, DateTime<Utc>)>, DbError> {
    let sql = if order_for_opening {
        r#"
        SELECT mp.id, mp.starts_at
        FROM maintenance_periods mp
        WHERE mp.mute_alerts = true
          AND mp.starts_at <= $2
          AND mp.ends_at > $2
          AND (
              (mp.target_type = 'site' AND mp.target_id = $1)
              OR (mp.target_type = 'client' AND mp.target_id IN (SELECT client_id FROM sites WHERE id = $1))
              OR (mp.target_type = 'tag' AND mp.target_id IN (
                  SELECT tag_id FROM taggables WHERE taggable_type = 'site' AND taggable_id = $1
              ))
          )
          AND NOT EXISTS (
              SELECT 1 FROM maintenance_site_exclusions exclusion
              WHERE exclusion.maintenance_period_id = mp.id
                AND exclusion.site_id = $1
                AND exclusion.left_at <= $2
          )
        ORDER BY mp.catch_up_at_end DESC, mp.ends_at ASC, mp.id ASC
        LIMIT 1
        "#
    } else {
        r#"
        SELECT mp.id, mp.starts_at
        FROM maintenance_periods mp
        WHERE mp.mute_alerts = true
          AND mp.starts_at <= $2
          AND mp.ends_at > $2
          AND (
              (mp.target_type = 'site' AND mp.target_id = $1)
              OR (mp.target_type = 'client' AND mp.target_id IN (SELECT client_id FROM sites WHERE id = $1))
              OR (mp.target_type = 'tag' AND mp.target_id IN (
                  SELECT tag_id FROM taggables WHERE taggable_type = 'site' AND taggable_id = $1
              ))
          )
          AND NOT EXISTS (
              SELECT 1 FROM maintenance_site_exclusions exclusion
              WHERE exclusion.maintenance_period_id = mp.id
                AND exclusion.site_id = $1
                AND exclusion.left_at <= $2
          )
        ORDER BY mp.starts_at ASC, mp.id ASC
        LIMIT 1
        "#
    };

    let row: Option<(i64, DateTime<Utc>)> = sqlx::query_as(sql)
        .bind(site_id)
        .bind(at)
        .fetch_optional(&mut **tx)
        .await?;
    Ok(row)
}

pub(crate) async fn release_claim_tx(
    tx: &mut Transaction<'_, Postgres>,
    check_id: i64,
    reset_freshness: bool,
    clear_pending: bool,
    next_run_at: Option<DateTime<Utc>>,
    updated_at: DateTime<Utc>,
) -> Result<(), DbError> {
    if reset_freshness {
        sqlx::query(
            r#"
            UPDATE checks
            SET claim_token = NULL,
                dispatched_at = NULL,
                lease_expires_at = NULL,
                run_started_at = NULL,
                active_run_id = NULL,
                run_headers = NULL,
                manual_run = false,
                awaiting_result_since = NULL,
                lost_attempts = 0,
                last_loss_started_at = NULL,
                pending_reason = CASE WHEN $2 THEN NULL ELSE pending_reason END,
                next_run_at = COALESCE($3, next_run_at),
                updated_at = $4
            WHERE id = $1
            "#,
        )
        .bind(check_id)
        .bind(clear_pending)
        .bind(next_run_at)
        .bind(updated_at)
        .execute(&mut **tx)
        .await?;
    } else {
        sqlx::query(
            r#"
            UPDATE checks
            SET claim_token = NULL,
                dispatched_at = NULL,
                lease_expires_at = NULL,
                run_started_at = NULL,
                active_run_id = NULL,
                run_headers = NULL,
                manual_run = false,
                pending_reason = CASE WHEN $2 THEN NULL ELSE pending_reason END,
                next_run_at = COALESCE($3, next_run_at),
                updated_at = $4
            WHERE id = $1
            "#,
        )
        .bind(check_id)
        .bind(clear_pending)
        .bind(next_run_at)
        .bind(updated_at)
        .execute(&mut **tx)
        .await?;
    }
    Ok(())
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    #[test]
    fn site_display_name_matches_php() {
        assert_eq!(
            site_display_name(Some("My Site"), "https://example.test/path"),
            "My Site"
        );
        assert_eq!(
            site_display_name(Some(""), "https://user:pass@example.test/app/?token=1#top"),
            "example.test/app"
        );
        assert_eq!(
            site_display_name(None, "https://example.test/"),
            "example.test"
        );
    }

    #[test]
    fn merges_json_recursively_like_php_array_replace_recursive() {
        let mut base = json!({"a": 1, "nested": {"x": "old", "keep": true}});
        let overlay = json!({"nested": {"x": "secret", "new": "val"}});
        merge_json_recursive(&mut base, overlay);
        assert_eq!(
            base,
            json!({"a": 1, "nested": {"x": "secret", "keep": true, "new": "val"}})
        );
    }
}
