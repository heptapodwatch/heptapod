pub mod persistence;

use std::collections::BTreeMap;
use std::str::FromStr;

use chrono::{DateTime, Duration, Utc};
use heptapod_core::{
    AddonEvent, CheckContext, CheckOutcome, CheckResult, NoResultReason, RunResult,
    SuppressionComponent, SuppressionSubject,
};
use heptapod_db::{DbError, PersistenceFinalizer, RunOutcome};
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};
use sqlx::PgPool;
use thiserror::Error;

pub use persistence::{
    CRON_TASK_CHUNK_SIZE, CronPersistenceFinalizer, CronStore, CronTaskRow,
    DEFAULT_GRACE_TIME_IN_MINUTES, MAX_FAILURE_MESSAGE_CHARS, PgCronStore, StagedCronRunTask,
    cron_advance_revision, cron_current_revision, cron_current_revision_tx,
    cron_requires_serialization, cron_serialize_next, validate_staged_batch,
};

const MAX_COLLECTED_TASK_NAMES: usize = 4;
const HEADLINE_TASK_LIMIT: usize = 3;

#[derive(Debug, Error)]
pub enum CronError {
    #[error("invalid cron configuration: {0}")]
    InvalidConfig(String),

    #[error("invalid cron task definition: {0}")]
    InvalidTask(String),

    #[error("cron definitions changed during evaluation")]
    StaleEvaluation,

    #[error("cron invariant violation: {0}")]
    Invariant(String),

    #[error("database error: {0}")]
    Db(#[from] DbError),

    #[error("JSON serialization error: {0}")]
    Serialization(#[from] serde_json::Error),
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
pub enum CronTaskResult {
    #[serde(rename = "pending")]
    Pending,
    #[serde(rename = "pingFinished")]
    Finished,
    #[serde(rename = "pingFailed")]
    Failed,
    #[serde(rename = "pingMissed")]
    Missed,
}

impl CronTaskResult {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::Pending => "pending",
            Self::Finished => "pingFinished",
            Self::Failed => "pingFailed",
            Self::Missed => "pingMissed",
        }
    }
}

impl FromStr for CronTaskResult {
    type Err = String;

    fn from_str(s: &str) -> Result<Self, Self::Err> {
        match s {
            "pending" => Ok(Self::Pending),
            "pingFinished" => Ok(Self::Finished),
            "pingFailed" => Ok(Self::Failed),
            "pingMissed" => Ok(Self::Missed),
            other => Err(format!("unknown cron task result: {other}")),
        }
    }
}

#[derive(Debug, Clone, Copy, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct CronMetrics {
    pub succeeded: i64,
    pub warning: i64,
    pub failed: i64,
    pub pending: i64,
}

impl CronMetrics {
    pub const fn total(self) -> i64 {
        self.succeeded + self.warning + self.failed + self.pending
    }
}

/// Exact port of `CheckRunPresentationData::headlineCount(int $total, int $limit)`:
/// shows `limit + 1` items instead of folding a single trailing item into "and 1 more".
pub fn headline_count(total: usize, limit: usize) -> usize {
    debug_assert!(limit >= 1, "headline limit must be >= 1");
    let effective_limit = limit.max(1);
    let bonus = usize::from(total.saturating_sub(effective_limit) == 1);
    total.min(effective_limit + bonus)
}

#[derive(Debug, Default, Clone, Copy)]
pub struct CronCheck;

impl CronCheck {
    pub const fn new() -> Self {
        Self
    }

    pub async fn execute_with<S>(
        &self,
        store: &S,
        context: &CheckContext,
    ) -> Result<RunOutcome, CronError>
    where
        S: CronStore + ?Sized,
    {
        validate_cron_config(&context.config)?;

        let acceptance_revision = match context.acceptance_revision {
            Some(rev) => rev,
            None => store.current_revision(context.check_id).await?,
        };

        let mut metrics = CronMetrics::default();
        let mut completed_after_grace: i64 = 0;
        let mut events: Vec<AddonEvent> = Vec::new();
        let mut failed_names: Vec<String> = Vec::new();
        let mut warning_names: Vec<String> = Vec::new();
        let mut next_due_at: Option<DateTime<Utc>> = None;

        let mut after_id: i64 = 0;
        loop {
            let tasks = store
                .fetch_tasks_chunk(context.check_id, after_id, CRON_TASK_CHUNK_SIZE)
                .await?;
            if tasks.is_empty() {
                break;
            }
            if let Some(last) = tasks.last() {
                after_id = last.id;
            }
            let chunk_len = tasks.len() as i64;

            let mut staged_rows: Vec<StagedCronRunTask> = Vec::new();

            for task in tasks {
                let grace_minutes = task.grace_minutes()?;
                let deadline = task.next_due_at + Duration::minutes(i64::from(grace_minutes));

                // A failure ping that a later success overwrote before this evaluation still counts once.
                let result = if context.started_at >= deadline
                    || task.failure_revision > task.evaluated_failure_revision
                {
                    CheckResult::Failed
                } else {
                    task.aggregate_result
                };

                if result == CheckResult::Errored {
                    return Err(CronError::Invariant(
                        "Cron task results cannot be engine errors.".to_owned(),
                    ));
                }

                match result {
                    CheckResult::Succeeded => metrics.succeeded += 1,
                    CheckResult::Warning => metrics.warning += 1,
                    CheckResult::Failed => metrics.failed += 1,
                    CheckResult::Pending => metrics.pending += 1,
                    CheckResult::Errored => unreachable!(),
                }

                if result == CheckResult::Failed && failed_names.len() < MAX_COLLECTED_TASK_NAMES {
                    failed_names.push(task.name.clone());
                }
                if result == CheckResult::Succeeded && task.late_by_seconds > 0 {
                    completed_after_grace += 1;
                }
                if result == CheckResult::Warning && warning_names.len() < MAX_COLLECTED_TASK_NAMES
                {
                    warning_names.push(task.name.clone());
                }
                if next_due_at.is_none_or(|earliest| task.next_due_at < earliest) {
                    next_due_at = Some(task.next_due_at);
                }

                if result == CheckResult::Pending {
                    continue;
                }

                let new_failure = result == CheckResult::Failed
                    && task.failure_revision > task.evaluated_failure_revision;
                let failure_message = if new_failure {
                    task.ping_meta
                        .as_ref()
                        .and_then(|m| m.get("failure_message"))
                        .and_then(Value::as_str)
                        .map(ToOwned::to_owned)
                } else {
                    None
                };

                // Keep the accepted component baseline, including an unknown pre-upgrade baseline;
                // never borrow the aggregate incident time.
                let failure_at = if result == CheckResult::Failed {
                    if task.evaluated_result == Some(CheckResult::Failed) {
                        task.evaluated_failure_at
                    } else {
                        Some(context.started_at)
                    }
                } else {
                    None
                };

                staged_rows.push(StagedCronRunTask {
                    cron_check_id: task.id,
                    result,
                    ping_revision: task.ping_revision,
                    failure_revision: task.failure_revision,
                    failure_message: failure_message.clone(),
                    late_by_seconds: task.late_by_seconds,
                    failure_started_at: failure_at,
                });

                if task.evaluated_result != Some(result) || new_failure {
                    let event_failure_started = failure_at
                        .or(task.evaluated_failure_at)
                        .map(format_iso8601_seconds);
                    let recovered_at = if result == CheckResult::Succeeded
                        && matches!(
                            task.evaluated_result,
                            Some(CheckResult::Failed | CheckResult::Warning)
                        ) {
                        Some(format_iso8601_seconds(context.started_at))
                    } else {
                        None
                    };
                    let coalesced_count = if new_failure {
                        task.failure_revision - task.evaluated_failure_revision
                    } else {
                        0
                    };
                    let task_summary = task_result_summary(result)?;

                    events.push(AddonEvent {
                        event_type: "cron.task_result_changed".to_owned(),
                        dedupe_key: format!(
                            "cron:{}:{}:{}:{}",
                            task.id,
                            context.run_id,
                            result.as_str(),
                            task.failure_revision
                        ),
                        payload_version: 3,
                        payload: json!({
                            "component_name": task.name,
                            "failure_started_at": event_failure_started,
                            "recovered_at": recovered_at,
                            "cron_check_id": task.id,
                            "name": task.name,
                            "from_result": task.evaluated_result.map(CheckResult::as_str),
                            "result": result.as_str(),
                            "late_by_seconds": task.late_by_seconds,
                            "failure_message": failure_message,
                            "coalesced_count": coalesced_count,
                            "summary": task_summary,
                            "summary_params": { "presentation": "direct" },
                        }),
                        subject: Some(SuppressionSubject::component(
                            context.check_id,
                            SuppressionComponent::Cron,
                            task.id,
                        )),
                        presentation_params: None,
                    });
                }
            }

            if !staged_rows.is_empty() {
                store
                    .stage_task_results(context, acceptance_revision, &staged_rows)
                    .await?;
            }

            if chunk_len < CRON_TASK_CHUNK_SIZE {
                break;
            }
        }

        if metrics.total() == 0 {
            let mut params = BTreeMap::new();
            params.insert(
                "resolution_key".to_owned(),
                Value::String("cron.resolved_no_tasks".to_owned()),
            );
            let mut outcome = CheckOutcome::new(
                RunResult::Succeeded,
                "cron.no_tasks",
                params,
                Some(serde_json::to_value(metrics)?),
            );
            outcome.acceptance_revision = Some(acceptance_revision);
            return Ok(RunOutcome::Completed(Box::new(outcome)));
        }

        if metrics.succeeded + metrics.warning + metrics.failed == 0 {
            return Ok(RunOutcome::NoResult(NoResultReason::CronTasksPending));
        }

        let run_result = if metrics.failed > 0 {
            RunResult::Failed
        } else if metrics.warning > 0 {
            RunResult::Warning
        } else {
            RunResult::Succeeded
        };

        let mut summary = if metrics.failed > 0 {
            "cron.tasks_failed"
        } else if metrics.warning > 0 {
            "cron.tasks_late"
        } else if metrics.pending > 0 {
            "cron.tasks_pending"
        } else if completed_after_grace > 0 {
            "cron.tasks_completed_late"
        } else {
            "cron.tasks_on_time"
        };

        let mut params = BTreeMap::new();
        params.insert("succeeded".to_owned(), Value::from(metrics.succeeded));
        params.insert("warning".to_owned(), Value::from(metrics.warning));
        params.insert("failed".to_owned(), Value::from(metrics.failed));
        params.insert("pending".to_owned(), Value::from(metrics.pending));
        params.insert("total".to_owned(), Value::from(metrics.total()));

        if summary == "cron.tasks_completed_late" {
            params.insert("late".to_owned(), Value::from(completed_after_grace));
        }

        if !failed_names.is_empty() {
            let failed_total = metrics.failed as usize;
            let visible = headline_count(failed_total, HEADLINE_TASK_LIMIT);
            let shown = visible.min(failed_names.len());
            params.insert(
                "names".to_owned(),
                Value::String(failed_names[..shown].join(", ")),
            );
            let remaining = failed_total.saturating_sub(visible);
            params.insert("remaining".to_owned(), Value::from(remaining as i64));
            if remaining >= 2 {
                summary = "cron.tasks_failed_more";
            }
        }

        if summary == "cron.tasks_late" && !warning_names.is_empty() {
            let warning_total = metrics.warning as usize;
            let visible = headline_count(warning_total, HEADLINE_TASK_LIMIT);
            let shown = visible.min(warning_names.len());
            params.insert(
                "names".to_owned(),
                Value::String(warning_names[..shown].join(", ")),
            );
            let remaining = warning_total.saturating_sub(visible);
            params.insert("remaining".to_owned(), Value::from(remaining as i64));
            summary = if remaining >= 2 {
                "cron.tasks_late_more"
            } else if warning_total == 1 {
                "cron.tasks_late_named_one"
            } else {
                "cron.tasks_late_named"
            };
        }

        if summary == "cron.tasks_on_time"
            && let Some(due) = next_due_at
        {
            params.insert("next_due_at_epoch".to_owned(), Value::from(due.timestamp()));
        }

        let mut outcome = CheckOutcome::new(
            run_result,
            summary,
            params,
            Some(serde_json::to_value(metrics)?),
        );
        outcome.events = events;
        outcome.acceptance_revision = Some(acceptance_revision);
        Ok(RunOutcome::Completed(Box::new(outcome)))
    }
}

pub async fn execute_cron(
    pool: PgPool,
    context: &CheckContext,
) -> Result<(RunOutcome, Box<dyn PersistenceFinalizer>), CronError> {
    let store = PgCronStore::new(pool);
    let outcome = CronCheck::new().execute_with(&store, context).await?;
    Ok((outcome, Box::new(CronPersistenceFinalizer)))
}

pub async fn execute_cron_in_tx<'t>(
    tx: sqlx::Transaction<'t, sqlx::Postgres>,
    context: &CheckContext,
) -> Result<(sqlx::Transaction<'t, sqlx::Postgres>, RunOutcome), CronError> {
    let store = persistence::TxCronStore::new(tx);
    let outcome = CronCheck::new().execute_with(&store, context).await?;
    Ok((store.into_inner(), outcome))
}

fn validate_cron_config(config: &Value) -> Result<(), CronError> {
    match config {
        // Cron has no settings; keys only a newer release stores are ignored, like Schema::knownValues in PHP.
        Value::Null | Value::Object(_) => Ok(()),
        Value::Array(items) if items.is_empty() => Ok(()),
        _ => Err(CronError::InvalidConfig(
            "Cron check config must be an object.".to_owned(),
        )),
    }
}

fn task_result_summary(result: CheckResult) -> Result<&'static str, CronError> {
    match result {
        CheckResult::Succeeded => Ok("cron.task_succeeded"),
        CheckResult::Failed => Ok("cron.task_failed"),
        CheckResult::Warning => Ok("cron.task_late"),
        CheckResult::Pending | CheckResult::Errored => Err(CronError::Invariant(
            "A cron task result-change event needs a final state.".to_owned(),
        )),
    }
}

fn format_iso8601_seconds(dt: DateTime<Utc>) -> String {
    dt.format("%Y-%m-%dT%H:%M:%S+00:00").to_string()
}

#[cfg(test)]
mod tests {
    use super::*;
    use chrono::TimeZone;
    use heptapod_core::{CheckKey, PolicyRefusals};
    use heptapod_db::BoxFuture;
    use std::sync::{Arc, Mutex};
    use uuid::Uuid;

    fn at(y: i32, mo: u32, d: u32, h: u32, mi: u32, s: u32) -> DateTime<Utc> {
        Utc.with_ymd_and_hms(y, mo, d, h, mi, s).unwrap()
    }

    fn test_context(started_at: DateTime<Utc>) -> CheckContext {
        CheckContext {
            site_id: 1,
            check_id: 77,
            check_type: CheckKey::Cron,
            run_id: 101,
            claim_token: Uuid::new_v4(),
            url: "https://example.com".to_owned(),
            started_at,
            deadline: started_at + Duration::seconds(30),
            next_run_at: started_at + Duration::seconds(60),
            interval_seconds: 60,
            config: json!({}),
            secrets: Vec::new(),
            crawler_headers: Vec::new(),
            previous: None,
            manual_run: false,
            confirms_alert: false,
            acceptance_revision: None,
            policy_refusals: Arc::new(PolicyRefusals::new()),
        }
    }

    fn base_task(id: i64, name: &str, next_due_at: DateTime<Utc>) -> CronTaskRow {
        CronTaskRow {
            id,
            check_id: 77,
            name: name.to_owned(),
            grace_time_in_minutes: Some(2),
            next_due_at,
            latest_result: CronTaskResult::Pending,
            aggregate_result: CheckResult::Pending,
            evaluated_result: None,
            evaluated_failure_at: None,
            ping_revision: 0,
            failure_revision: 0,
            evaluated_failure_revision: 0,
            late_by_seconds: 0,
            ping_meta: None,
        }
    }

    struct MemoryCronStore {
        revision: i64,
        stale_on_stage: bool,
        tasks: Vec<CronTaskRow>,
        staged_batches: Mutex<Vec<Vec<StagedCronRunTask>>>,
    }

    impl MemoryCronStore {
        fn new(tasks: Vec<CronTaskRow>) -> Self {
            Self {
                revision: 3,
                stale_on_stage: false,
                tasks,
                staged_batches: Mutex::new(Vec::new()),
            }
        }

        fn staged_flat(&self) -> Vec<StagedCronRunTask> {
            self.staged_batches
                .lock()
                .unwrap()
                .iter()
                .flatten()
                .cloned()
                .collect()
        }

        fn batch_count(&self) -> usize {
            self.staged_batches.lock().unwrap().len()
        }
    }

    impl CronStore for MemoryCronStore {
        fn current_revision<'a>(&'a self, _check_id: i64) -> BoxFuture<'a, Result<i64, CronError>> {
            let rev = self.revision;
            Box::pin(async move { Ok(rev) })
        }

        fn fetch_tasks_chunk<'a>(
            &'a self,
            _check_id: i64,
            after_id: i64,
            limit: i64,
        ) -> BoxFuture<'a, Result<Vec<CronTaskRow>, CronError>> {
            let mut matching: Vec<CronTaskRow> = self
                .tasks
                .iter()
                .filter(|t| t.id > after_id)
                .cloned()
                .collect();
            matching.sort_by_key(|t| t.id);
            matching.truncate(limit as usize);
            Box::pin(async move { Ok(matching) })
        }

        fn stage_task_results<'a>(
            &'a self,
            _context: &'a CheckContext,
            _acceptance_revision: i64,
            rows: &'a [StagedCronRunTask],
        ) -> BoxFuture<'a, Result<(), CronError>> {
            if self.stale_on_stage {
                return Box::pin(async { Err(CronError::StaleEvaluation) });
            }
            validate_staged_batch(rows).unwrap();
            self.staged_batches.lock().unwrap().push(rows.to_vec());
            Box::pin(async { Ok(()) })
        }
    }

    #[test]
    fn headline_count_matches_php_formula() {
        assert_eq!(headline_count(0, 3), 0);
        assert_eq!(headline_count(1, 3), 1);
        assert_eq!(headline_count(2, 3), 2);
        assert_eq!(headline_count(3, 3), 3);
        assert_eq!(headline_count(4, 3), 4);
        assert_eq!(headline_count(5, 3), 3);
        assert_eq!(headline_count(6, 3), 3);
    }

    #[tokio::test]
    async fn empty_tasks_succeeds_with_resolution_key_and_zero_metrics() {
        let store = MemoryCronStore::new(Vec::new());
        let ctx = test_context(at(2026, 10, 1, 10, 0, 0));

        let outcome = CronCheck::new().execute_with(&store, &ctx).await.unwrap();
        let RunOutcome::Completed(completed) = outcome else {
            panic!("expected completed outcome");
        };
        assert_eq!(completed.result, RunResult::Succeeded);
        assert_eq!(completed.summary, "cron.no_tasks");
        assert_eq!(
            completed.summary_params.get("resolution_key"),
            Some(&json!("cron.resolved_no_tasks"))
        );
        assert_eq!(
            completed.metrics,
            Some(json!({ "succeeded": 0, "warning": 0, "failed": 0, "pending": 0 }))
        );
        assert_eq!(completed.acceptance_revision, Some(3));
        assert!(store.staged_flat().is_empty());
    }

    #[tokio::test]
    async fn all_pending_tasks_returns_no_result_cron_tasks_pending() {
        let task = base_task(1, "Backup", at(2026, 10, 1, 10, 5, 0));
        let store = MemoryCronStore::new(vec![task]);
        let ctx = test_context(at(2026, 10, 1, 10, 6, 59));

        let outcome = CronCheck::new().execute_with(&store, &ctx).await.unwrap();
        assert!(matches!(
            outcome,
            RunOutcome::NoResult(NoResultReason::CronTasksPending)
        ));
        assert!(store.staged_flat().is_empty());
    }

    #[tokio::test]
    async fn evaluates_null_default_five_minute_grace_and_explicit_zero_grace_at_exact_boundaries()
    {
        let due = at(2026, 10, 1, 10, 5, 0);

        // null grace -> default 5 minutes -> expires at 10:10:00
        let mut null_grace = base_task(1, "Default Grace", due);
        null_grace.grace_time_in_minutes = None;
        let store_null = MemoryCronStore::new(vec![null_grace]);

        let before = test_context(at(2026, 10, 1, 10, 10, 0) - Duration::microseconds(1));
        assert!(matches!(
            CronCheck::new()
                .execute_with(&store_null, &before)
                .await
                .unwrap(),
            RunOutcome::NoResult(NoResultReason::CronTasksPending)
        ));

        let exact = test_context(at(2026, 10, 1, 10, 10, 0));
        let RunOutcome::Completed(failed_null) = CronCheck::new()
            .execute_with(&store_null, &exact)
            .await
            .unwrap()
        else {
            panic!("expected failed outcome at grace expiry");
        };
        assert_eq!(failed_null.result, RunResult::Failed);

        // explicit 0 grace -> expires at 10:05:00
        let mut zero_grace = base_task(2, "Zero Grace", due);
        zero_grace.grace_time_in_minutes = Some(0);
        let store_zero = MemoryCronStore::new(vec![zero_grace]);

        let before_zero = test_context(due - Duration::microseconds(1));
        assert!(matches!(
            CronCheck::new()
                .execute_with(&store_zero, &before_zero)
                .await
                .unwrap(),
            RunOutcome::NoResult(NoResultReason::CronTasksPending)
        ));
        let exact_zero = test_context(due);
        let RunOutcome::Completed(failed_zero) = CronCheck::new()
            .execute_with(&store_zero, &exact_zero)
            .await
            .unwrap()
        else {
            panic!("expected failed outcome at zero-grace expiry");
        };
        assert_eq!(failed_zero.result, RunResult::Failed);
    }

    #[tokio::test]
    async fn unevaluated_failure_revision_counts_once_with_coalesced_count_and_event_payload() {
        let due = at(2026, 10, 1, 10, 20, 0);
        let mut task = base_task(15, "Scheduled backup", due);
        task.aggregate_result = CheckResult::Succeeded;
        task.evaluated_result = Some(CheckResult::Failed);
        task.evaluated_failure_at = Some(at(2026, 10, 1, 9, 50, 0));
        task.ping_revision = 4;
        task.failure_revision = 3;
        task.evaluated_failure_revision = 1;
        task.ping_meta = Some(json!({ "failure_message": "New backup error" }));

        let store = MemoryCronStore::new(vec![task]);
        let ctx = test_context(at(2026, 10, 1, 10, 0, 0));

        let RunOutcome::Completed(outcome) =
            CronCheck::new().execute_with(&store, &ctx).await.unwrap()
        else {
            panic!("expected completed outcome");
        };
        assert_eq!(outcome.result, RunResult::Failed);
        assert_eq!(outcome.summary, "cron.tasks_failed");
        assert_eq!(outcome.events.len(), 1);
        let ev = &outcome.events[0];
        assert_eq!(ev.event_type, "cron.task_result_changed");
        assert_eq!(ev.dedupe_key, "cron:15:101:failed:3");
        assert_eq!(ev.payload_version, 3);
        assert_eq!(
            ev.subject,
            Some(SuppressionSubject::component(
                77,
                SuppressionComponent::Cron,
                15
            ))
        );
        assert_eq!(
            ev.payload,
            json!({
                "component_name": "Scheduled backup",
                "failure_started_at": "2026-10-01T09:50:00+00:00",
                "recovered_at": null,
                "cron_check_id": 15,
                "name": "Scheduled backup",
                "from_result": "failed",
                "result": "failed",
                "late_by_seconds": 0,
                "failure_message": "New backup error",
                "coalesced_count": 2,
                "summary": "cron.task_failed",
                "summary_params": { "presentation": "direct" }
            })
        );
        let staged = store.staged_flat();
        assert_eq!(staged.len(), 1);
        assert_eq!(
            staged[0].failure_message.as_deref(),
            Some("New backup error")
        );
        assert_eq!(
            staged[0].failure_started_at,
            Some(at(2026, 10, 1, 9, 50, 0))
        );
    }

    #[tokio::test]
    async fn produces_all_summary_variants_and_headline_name_folding() {
        let now = at(2026, 10, 1, 10, 0, 0);
        let future = at(2026, 10, 1, 10, 30, 0);

        // 1. 5 failed tasks -> cron.tasks_failed_more with 3 names, remaining 2
        let tasks_5_fail: Vec<CronTaskRow> = (1..=5)
            .map(|i| {
                let mut t = base_task(i, &format!("Job {i}"), at(2026, 10, 1, 9, 0, 0));
                t.aggregate_result = CheckResult::Failed;
                t
            })
            .collect();
        let RunOutcome::Completed(out_5_fail) = CronCheck::new()
            .execute_with(&MemoryCronStore::new(tasks_5_fail), &test_context(now))
            .await
            .unwrap()
        else {
            panic!("expected completed");
        };
        assert_eq!(out_5_fail.summary, "cron.tasks_failed_more");
        assert_eq!(
            out_5_fail.summary_params.get("names"),
            Some(&json!("Job 1, Job 2, Job 3"))
        );
        assert_eq!(out_5_fail.summary_params.get("remaining"), Some(&json!(2)));

        // 2. 4 failed tasks -> cron.tasks_failed with all 4 names, remaining 0 (no "and 1 more")
        let tasks_4_fail: Vec<CronTaskRow> = (1..=4)
            .map(|i| base_task(i, &format!("Job {i}"), at(2026, 10, 1, 9, 0, 0)))
            .collect();
        let RunOutcome::Completed(out_4_fail) = CronCheck::new()
            .execute_with(&MemoryCronStore::new(tasks_4_fail), &test_context(now))
            .await
            .unwrap()
        else {
            panic!("expected completed");
        };
        assert_eq!(out_4_fail.summary, "cron.tasks_failed");
        assert_eq!(
            out_4_fail.summary_params.get("names"),
            Some(&json!("Job 1, Job 2, Job 3, Job 4"))
        );
        assert_eq!(out_4_fail.summary_params.get("remaining"), Some(&json!(0)));

        // 3. 1 warning -> cron.tasks_late_named_one; 2 warnings -> cron.tasks_late_named; 5 -> cron.tasks_late_more
        let make_warn = |i: i64| {
            let mut t = base_task(i, &format!("Late {i}"), future);
            t.aggregate_result = CheckResult::Warning;
            t.late_by_seconds = 60;
            t
        };
        let RunOutcome::Completed(w1) = CronCheck::new()
            .execute_with(
                &MemoryCronStore::new(vec![make_warn(1)]),
                &test_context(now),
            )
            .await
            .unwrap()
        else {
            panic!("expected completed");
        };
        assert_eq!(w1.result, RunResult::Warning);
        assert_eq!(w1.summary, "cron.tasks_late_named_one");
        assert_eq!(w1.summary_params.get("names"), Some(&json!("Late 1")));

        let RunOutcome::Completed(w2) = CronCheck::new()
            .execute_with(
                &MemoryCronStore::new(vec![make_warn(1), make_warn(2)]),
                &test_context(now),
            )
            .await
            .unwrap()
        else {
            panic!("expected completed");
        };
        assert_eq!(w2.summary, "cron.tasks_late_named");
        assert_eq!(
            w2.summary_params.get("names"),
            Some(&json!("Late 1, Late 2"))
        );

        let RunOutcome::Completed(w5) = CronCheck::new()
            .execute_with(
                &MemoryCronStore::new((1..=5).map(make_warn).collect()),
                &test_context(now),
            )
            .await
            .unwrap()
        else {
            panic!("expected completed");
        };
        assert_eq!(w5.summary, "cron.tasks_late_more");
        assert_eq!(w5.summary_params.get("remaining"), Some(&json!(2)));

        // 4. succeeded + pending -> cron.tasks_pending
        let mut ok_task = base_task(1, "Ok", future);
        ok_task.aggregate_result = CheckResult::Succeeded;
        let pend_task = base_task(2, "Wait", future);
        let RunOutcome::Completed(mixed_pending) = CronCheck::new()
            .execute_with(
                &MemoryCronStore::new(vec![ok_task.clone(), pend_task]),
                &test_context(now),
            )
            .await
            .unwrap()
        else {
            panic!("expected completed");
        };
        assert_eq!(mixed_pending.result, RunResult::Succeeded);
        assert_eq!(mixed_pending.summary, "cron.tasks_pending");

        // 5. succeeded after grace -> cron.tasks_completed_late with `late` param + recovery event
        let mut late_ok = ok_task.clone();
        late_ok.late_by_seconds = 120;
        late_ok.evaluated_result = Some(CheckResult::Failed);
        late_ok.evaluated_failure_at = Some(at(2026, 10, 1, 9, 0, 0));
        let RunOutcome::Completed(completed_late) = CronCheck::new()
            .execute_with(&MemoryCronStore::new(vec![late_ok]), &test_context(now))
            .await
            .unwrap()
        else {
            panic!("expected completed");
        };
        assert_eq!(completed_late.result, RunResult::Succeeded);
        assert_eq!(completed_late.summary, "cron.tasks_completed_late");
        assert_eq!(completed_late.summary_params.get("late"), Some(&json!(1)));
        assert_eq!(completed_late.events.len(), 1);
        assert_eq!(
            completed_late.events[0].payload["recovered_at"],
            json!("2026-10-01T10:00:00+00:00")
        );
        assert_eq!(
            completed_late.events[0].payload["failure_started_at"],
            json!("2026-10-01T09:00:00+00:00")
        );

        // 6. all on time -> cron.tasks_on_time with earliest next_due_at_epoch
        let mut ok2 = ok_task.clone();
        ok2.id = 2;
        ok2.next_due_at = at(2026, 10, 1, 10, 15, 0);
        let RunOutcome::Completed(on_time) = CronCheck::new()
            .execute_with(
                &MemoryCronStore::new(vec![ok_task, ok2]),
                &test_context(now),
            )
            .await
            .unwrap()
        else {
            panic!("expected completed");
        };
        assert_eq!(on_time.result, RunResult::Succeeded);
        assert_eq!(on_time.summary, "cron.tasks_on_time");
        assert_eq!(
            on_time.summary_params.get("next_due_at_epoch"),
            Some(&json!(at(2026, 10, 1, 10, 15, 0).timestamp()))
        );
    }

    #[tokio::test]
    async fn chunks_over_1000_tasks_and_propagates_stale_evaluation() {
        let now = at(2026, 10, 1, 10, 0, 0);
        let future = at(2026, 10, 1, 10, 30, 0);
        let tasks: Vec<CronTaskRow> = (1..=1005)
            .map(|i| {
                let mut t = base_task(i, &format!("Task {i}"), future);
                t.aggregate_result = CheckResult::Succeeded;
                t.evaluated_result = Some(CheckResult::Succeeded);
                t
            })
            .collect();
        let store = MemoryCronStore::new(tasks);
        let RunOutcome::Completed(out) = CronCheck::new()
            .execute_with(&store, &test_context(now))
            .await
            .unwrap()
        else {
            panic!("expected completed");
        };
        assert_eq!(out.result, RunResult::Succeeded);
        assert_eq!(store.batch_count(), 2);
        assert_eq!(store.staged_flat().len(), 1005);
        assert!(out.events.is_empty());

        let mut stale_store = MemoryCronStore::new(vec![{
            let mut t = base_task(1, "Task 1", future);
            t.aggregate_result = CheckResult::Succeeded;
            t
        }]);
        stale_store.stale_on_stage = true;
        let err = CronCheck::new()
            .execute_with(&stale_store, &test_context(now))
            .await
            .unwrap_err();
        assert!(matches!(err, CronError::StaleEvaluation));
    }

    #[test]
    fn validate_staged_batch_rejects_invalid_inputs() {
        assert!(validate_staged_batch(&[]).is_err());

        let valid_row = StagedCronRunTask {
            cron_check_id: 1,
            result: CheckResult::Failed,
            ping_revision: 0,
            failure_revision: 0,
            failure_message: None,
            late_by_seconds: 0,
            failure_started_at: None,
        };
        assert!(validate_staged_batch(&[valid_row.clone(), valid_row.clone()]).is_err());

        let mut pending_row = valid_row.clone();
        pending_row.result = CheckResult::Pending;
        assert!(validate_staged_batch(&[pending_row]).is_err());

        let mut long_msg = valid_row.clone();
        long_msg.failure_message = Some("x".repeat(MAX_FAILURE_MESSAGE_CHARS + 1));
        assert!(validate_staged_batch(&[long_msg]).is_err());

        let oversized: Vec<StagedCronRunTask> = (1..=1001)
            .map(|id| StagedCronRunTask {
                cron_check_id: id,
                ..valid_row.clone()
            })
            .collect();
        assert!(validate_staged_batch(&oversized).is_err());
    }

    #[tokio::test]
    async fn steady_failure_without_new_revision_emits_no_duplicate_event_and_ignores_newer_config_keys()
    {
        let now = at(2026, 10, 1, 12, 0, 0);
        let mut task = base_task(10, "Hourly", at(2026, 10, 1, 10, 0, 0));
        task.evaluated_result = Some(CheckResult::Failed);
        task.evaluated_failure_at = Some(at(2026, 10, 1, 10, 5, 0));
        task.failure_revision = 1;
        task.evaluated_failure_revision = 1;

        let store = MemoryCronStore::new(vec![task]);
        let mut ctx = test_context(now);
        ctx.acceptance_revision = Some(9);

        let RunOutcome::Completed(out) = CronCheck::new().execute_with(&store, &ctx).await.unwrap()
        else {
            panic!("expected completed");
        };
        assert_eq!(out.result, RunResult::Failed);
        assert!(out.events.is_empty());
        assert_eq!(out.acceptance_revision, Some(9));
        let staged = store.staged_flat();
        assert_eq!(staged.len(), 1);
        assert_eq!(
            staged[0].failure_started_at,
            Some(at(2026, 10, 1, 10, 5, 0))
        );

        let mut bad_ctx = test_context(now);
        bad_ctx.config = json!("not an object");
        let err = CronCheck::new()
            .execute_with(&store, &bad_ctx)
            .await
            .unwrap_err();
        assert!(matches!(err, CronError::InvalidConfig(_)));
        assert!(validate_cron_config(&json!({ "newer_release_key": true })).is_ok());
    }
}
