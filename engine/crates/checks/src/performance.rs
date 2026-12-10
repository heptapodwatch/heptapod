use std::collections::{BTreeMap, HashSet};
use std::sync::Arc;

use chrono::{DateTime, Duration, Utc};
use heptapod_core::{
    AddonEvent, CheckContext, CheckKey, CheckOutcome, CheckResult, NoResultReason, RunResult,
};
use heptapod_db::{BoxFuture, DbError, DbHistoryReader, HistoryRun, HistoryWindow, RunOutcome};
use serde_json::{Map, Value, json};
use sqlx::PgPool;
use thiserror::Error;

pub const MAXIMUM_UPTIME_INTERVAL_SECONDS: i32 = 43_200;
pub const MINIMUM_INCREASE_IN_MS: f64 = 200.0;
pub const DEFAULT_THRESHOLD_IN_MS: f64 = 2000.0;
pub const DEFAULT_CHANGE_PERCENTAGE: i64 = 50;
pub const DEFAULT_RECOVERY_MARGIN_PERCENTAGE: i64 = 5;
pub const DEFAULT_SLOW_RESPONSE_LIMIT_IN_MS: i64 = 5000;
pub const DEFAULT_SLOW_SHARE_PERCENTAGE: i64 = 5;
const HISTORY_READ_LIMIT: i64 = 10_000;

#[derive(Debug, Error)]
pub enum PerformanceError {
    #[error("invalid performance configuration: {0}")]
    InvalidConfig(String),

    #[error("database error: {0}")]
    Db(#[from] DbError),
}

pub struct PerformanceResponseTimeWindow;

impl PerformanceResponseTimeWindow {
    pub const MAXIMUM_UPTIME_INTERVAL_SECONDS: i32 = MAXIMUM_UPTIME_INTERVAL_SECONDS;

    /// The 23h cap cannot overlap the previous day's baseline UTC hour.
    pub fn seconds(uptime_interval_seconds: Option<i32>) -> i64 {
        let interval = i64::from(uptime_interval_seconds.unwrap_or(0));
        (2 * interval).clamp(3600, 82_800)
    }
}

pub trait PerformanceHistory: Send + Sync {
    fn read_runs<'a>(
        &'a self,
        site_id: i64,
        check_type: CheckKey,
        from: DateTime<Utc>,
        until: DateTime<Utc>,
        limit: i64,
        extra_windows: &'a [HistoryWindow],
    ) -> BoxFuture<'a, Result<Vec<HistoryRun>, DbError>>;

    fn uptime_interval_seconds<'a>(
        &'a self,
        site_id: i64,
    ) -> BoxFuture<'a, Result<Option<i32>, DbError>>;
}

#[derive(Debug, Clone)]
pub struct PgPerformanceHistory {
    pool: PgPool,
}

impl PgPerformanceHistory {
    pub fn new(pool: PgPool) -> Self {
        Self { pool }
    }
}

impl PerformanceHistory for PgPerformanceHistory {
    fn read_runs<'a>(
        &'a self,
        site_id: i64,
        check_type: CheckKey,
        from: DateTime<Utc>,
        until: DateTime<Utc>,
        limit: i64,
        extra_windows: &'a [HistoryWindow],
    ) -> BoxFuture<'a, Result<Vec<HistoryRun>, DbError>> {
        Box::pin(DbHistoryReader::read_runs(
            &self.pool,
            site_id,
            check_type,
            from,
            until,
            limit,
            extra_windows,
        ))
    }

    fn uptime_interval_seconds<'a>(
        &'a self,
        site_id: i64,
    ) -> BoxFuture<'a, Result<Option<i32>, DbError>> {
        Box::pin(DbHistoryReader::uptime_interval_seconds(
            &self.pool, site_id,
        ))
    }
}

#[derive(Debug, Clone, PartialEq)]
pub struct PerformanceMetrics {
    pub average_response_time_in_ms: f64,
    pub previous_average_response_time_in_ms: Option<f64>,
    pub change_percentage: Option<f64>,
    pub sample_count: usize,
    pub previous_sample_count: usize,
    pub consecutive_warning_samples: i64,
    pub consecutive_good_samples: i64,
    pub consecutive_improved_samples: i64,
    pub consecutive_normal_samples: i64,
}

impl PerformanceMetrics {
    pub fn from_value(value: &Value) -> Option<Self> {
        let map = value.as_object()?;
        let average = map.get("average_response_time_in_ms")?.as_f64()?;
        let previous = map
            .get("previous_average_response_time_in_ms")
            .and_then(Value::as_f64);
        let change = map.get("change_percentage").and_then(Value::as_f64);
        let sample_count = usize::try_from(map.get("sample_count")?.as_u64()?).ok()?;
        let previous_sample_count =
            usize::try_from(map.get("previous_sample_count")?.as_u64()?).ok()?;
        let consecutive_warning_samples = map
            .get("consecutive_warning_samples")
            .and_then(Value::as_i64)
            .unwrap_or(0);
        let consecutive_good_samples = map
            .get("consecutive_good_samples")
            .and_then(Value::as_i64)
            .unwrap_or(0);
        let consecutive_improved_samples = map
            .get("consecutive_improved_samples")
            .and_then(Value::as_i64)
            .unwrap_or(0);
        let consecutive_normal_samples = map
            .get("consecutive_normal_samples")
            .and_then(Value::as_i64)
            .unwrap_or(0);
        Some(Self {
            average_response_time_in_ms: average,
            previous_average_response_time_in_ms: previous,
            change_percentage: change,
            sample_count,
            previous_sample_count,
            consecutive_warning_samples,
            consecutive_good_samples,
            consecutive_improved_samples,
            consecutive_normal_samples,
        })
    }

    pub fn to_value(&self) -> Value {
        let mut map = Map::new();
        map.insert(
            "average_response_time_in_ms".to_owned(),
            json_number(self.average_response_time_in_ms),
        );
        map.insert(
            "previous_average_response_time_in_ms".to_owned(),
            match self.previous_average_response_time_in_ms {
                Some(v) => json_number(v),
                None => Value::Null,
            },
        );
        map.insert(
            "change_percentage".to_owned(),
            match self.change_percentage {
                Some(v) => json_number(v),
                None => Value::Null,
            },
        );
        map.insert("sample_count".to_owned(), json!(self.sample_count));
        map.insert(
            "previous_sample_count".to_owned(),
            json!(self.previous_sample_count),
        );
        map.insert(
            "consecutive_warning_samples".to_owned(),
            json!(self.consecutive_warning_samples),
        );
        map.insert(
            "consecutive_good_samples".to_owned(),
            json!(self.consecutive_good_samples),
        );
        map.insert(
            "consecutive_improved_samples".to_owned(),
            json!(self.consecutive_improved_samples),
        );
        map.insert(
            "consecutive_normal_samples".to_owned(),
            json!(self.consecutive_normal_samples),
        );
        Value::Object(map)
    }
}

#[derive(Debug, Clone)]
pub struct PerformanceConfig {
    pub threshold_in_ms: f64,
    pub change_percentage: i64,
    pub recovery_margin_percentage: i64,
    pub slow_response_limit_in_ms: i64,
    pub slow_share_percentage: i64,
}

impl Default for PerformanceConfig {
    fn default() -> Self {
        Self {
            threshold_in_ms: DEFAULT_THRESHOLD_IN_MS,
            change_percentage: DEFAULT_CHANGE_PERCENTAGE,
            recovery_margin_percentage: DEFAULT_RECOVERY_MARGIN_PERCENTAGE,
            slow_response_limit_in_ms: DEFAULT_SLOW_RESPONSE_LIMIT_IN_MS,
            slow_share_percentage: DEFAULT_SLOW_SHARE_PERCENTAGE,
        }
    }
}

impl PerformanceConfig {
    pub fn from_value(value: &Value) -> Result<Self, PerformanceError> {
        let mut cfg = Self::default();
        let Some(map) = value.as_object() else {
            return Ok(cfg);
        };

        if let Some(v) = map.get("threshold_in_ms")
            && !v.is_null()
        {
            let threshold = v.as_f64().filter(|n| n.is_finite()).ok_or_else(|| {
                PerformanceError::InvalidConfig("threshold_in_ms must be numeric".to_owned())
            })?;
            if threshold < 0.0 {
                return Err(PerformanceError::InvalidConfig(
                    "threshold_in_ms must be non-negative".to_owned(),
                ));
            }
            cfg.threshold_in_ms = threshold;
        }

        if let Some(v) = map.get("change_percentage")
            && !v.is_null()
        {
            let change = v.as_i64().ok_or_else(|| {
                PerformanceError::InvalidConfig("change_percentage must be an integer".to_owned())
            })?;
            if change < 0 {
                return Err(PerformanceError::InvalidConfig(
                    "change_percentage must be non-negative".to_owned(),
                ));
            }
            cfg.change_percentage = change;
        }

        if let Some(v) = map.get("recovery_margin_percentage")
            && !v.is_null()
        {
            let margin = v.as_i64().ok_or_else(|| {
                PerformanceError::InvalidConfig(
                    "recovery_margin_percentage must be an integer".to_owned(),
                )
            })?;
            if !(0..=20).contains(&margin) {
                return Err(PerformanceError::InvalidConfig(
                    "recovery_margin_percentage must be between 0 and 20".to_owned(),
                ));
            }
            cfg.recovery_margin_percentage = margin;
        }

        if let Some(v) = map.get("slow_response_limit_in_ms")
            && !v.is_null()
        {
            let limit = v.as_i64().filter(|n| *n >= 1).ok_or_else(|| {
                PerformanceError::InvalidConfig(
                    "slow_response_limit_in_ms must be a positive integer".to_owned(),
                )
            })?;
            cfg.slow_response_limit_in_ms = limit;
        }

        if let Some(v) = map.get("slow_share_percentage")
            && !v.is_null()
        {
            let share = v
                .as_i64()
                .filter(|n| (0..=100).contains(n))
                .ok_or_else(|| {
                    PerformanceError::InvalidConfig(
                        "slow_share_percentage must be an integer between 0 and 100".to_owned(),
                    )
                })?;
            cfg.slow_share_percentage = share;
        }

        Ok(cfg)
    }
}

pub struct PerformanceCheck {
    history: Arc<dyn PerformanceHistory>,
}

impl PerformanceCheck {
    pub fn new(history: Arc<dyn PerformanceHistory>) -> Self {
        Self { history }
    }

    pub async fn execute(&self, context: &CheckContext) -> Result<RunOutcome, PerformanceError> {
        let config = PerformanceConfig::from_value(&context.config)?;
        let uptime_interval = self
            .history
            .uptime_interval_seconds(context.site_id)
            .await?;
        let window_secs = PerformanceResponseTimeWindow::seconds(uptime_interval);
        let current_from = context.started_at - Duration::seconds(window_secs);

        let hour = start_of_utc_hour(context.started_at);
        let mut extra_windows = Vec::with_capacity(7);
        for day in 1..=7 {
            let from = hour - Duration::days(day);
            extra_windows.push(HistoryWindow {
                from,
                until: from + Duration::hours(1),
            });
        }

        let runs = self
            .history
            .read_runs(
                context.site_id,
                CheckKey::Uptime,
                current_from,
                context.started_at,
                HISTORY_READ_LIMIT,
                &extra_windows,
            )
            .await?;

        let mut current: Vec<f64> = Vec::new();
        let mut previous: Vec<f64> = Vec::new();
        let mut days: HashSet<String> = HashSet::new();

        for run in &runs {
            if !matches!(run.result, RunResult::Succeeded | RunResult::Warning) {
                continue;
            }
            let Some(seconds) = run
                .metrics
                .as_ref()
                .and_then(|m| m.get("total_time_in_seconds"))
                .and_then(Value::as_f64)
            else {
                continue;
            };
            if !seconds.is_finite() || seconds < 0.0 {
                continue;
            }
            let ms = seconds * 1000.0;
            if run.ended_at >= current_from {
                current.push(ms);
            } else {
                previous.push(ms);
                days.insert(run.ended_at.format("%Y-%m-%d").to_string());
            }
        }

        if current.is_empty() {
            let reason = if uptime_interval.unwrap_or(0) > MAXIMUM_UPTIME_INTERVAL_SECONDS {
                NoResultReason::PerformanceUptimeIntervalTooLong
            } else {
                NoResultReason::PerformanceNoSamples
            };
            return Ok(RunOutcome::NoResult(reason));
        }

        let average = current.iter().sum::<f64>() / (current.len() as f64);
        current.sort_by(f64::total_cmp);
        let median = percentile_cont(&current, 0.5);

        // Sparse history cannot establish a usual response range; the absolute threshold still applies.
        previous.sort_by(f64::total_cmp);
        let baseline = if previous.len() >= 9 && days.len() >= 3 {
            Some(percentile_cont(&previous, 0.5))
        } else {
            None
        };
        let p90 = baseline.map(|_| percentile_cont(&previous, 0.9));
        let change = match baseline {
            Some(b) if current.len() >= 3 && b > 0.0 => Some((median - b) / b * 100.0),
            _ => None,
        };

        let threshold = config.threshold_in_ms;
        let minimum_increase = config.change_percentage;
        let slow = median > threshold;
        let relative_threshold = match (baseline, p90) {
            (Some(b), Some(p)) => Some(p.max(b * (1.0 + (minimum_increase as f64) / 100.0))),
            _ => None,
        };
        let changed = match (relative_threshold, change, baseline) {
            (Some(rt), Some(_), Some(b)) => median > rt && (median - b) >= MINIMUM_INCREASE_IN_MS,
            _ => false,
        };

        let slow_limit = config.slow_response_limit_in_ms;
        let slow_share = config.slow_share_percentage;
        let sample_count = current.len() as i64;
        let slow_count = current.iter().filter(|ms| **ms > slow_limit as f64).count() as i64;
        // Share 0 turns the rule off. It needs three slow samples, so a single blip in a sparse window never counts.
        let slow_responses =
            slow_share > 0 && slow_count >= 3 && slow_count * 100 >= slow_share * sample_count;

        let mut summary = if slow {
            "performance.median_above_threshold".to_owned()
        } else if changed {
            "performance.median_above_configured_range".to_owned()
        } else if slow_responses {
            "performance.slow_responses".to_owned()
        } else {
            "performance.succeeded".to_owned()
        };
        let insert_slow_params = |params: &mut BTreeMap<String, Value>| {
            params.insert("slow_count".to_owned(), json!(slow_count));
            params.insert("sample_count".to_owned(), json!(sample_count));
            params.insert("slow_limit".to_owned(), json!(slow_limit));
        };

        let mut params = BTreeMap::new();
        params.insert("average".to_owned(), json_rounded_2(average));
        if slow {
            params.insert("median".to_owned(), json_rounded_2(median));
            params.insert("threshold".to_owned(), json_number(threshold));
        } else if changed && let (Some(b), Some(p), Some(rt)) = (baseline, p90, relative_threshold)
        {
            params.insert("median".to_owned(), json_rounded_2(median));
            params.insert("baseline".to_owned(), json_rounded_2(b));
            params.insert("p90".to_owned(), json_rounded_2(p));
            params.insert("delta".to_owned(), json_rounded_2(median - b));
            params.insert("minimum_increase".to_owned(), json!(minimum_increase));
            params.insert("relative_threshold".to_owned(), json_rounded_2(rt));
        } else if slow_responses {
            insert_slow_params(&mut params);
        }

        let was_warning = context
            .previous
            .as_ref()
            .is_some_and(|prev| prev.result == CheckResult::Warning);
        let margin = config.recovery_margin_percentage;
        // Multiply before dividing so e.g. 2000 * (100 - 7) / 100 is exact 1860.0.
        let recovery_bound = |val: f64| val * ((100 - margin) as f64) / 100.0;
        let absolute_recovery_below = recovery_bound(threshold);
        let relative_recovery_below = match (relative_threshold, change, baseline) {
            (Some(rt), Some(_), Some(b)) => {
                Some(recovery_bound(rt.max(b + MINIMUM_INCREASE_IN_MS)))
            }
            _ => None,
        };
        let relative_good = match (relative_threshold, change, baseline) {
            (Some(rt), Some(_), Some(b)) => {
                median <= recovery_bound(rt) || median < recovery_bound(b + MINIMUM_INCREASE_IN_MS)
            }
            _ => true,
        };
        let median_good = median <= absolute_recovery_below && relative_good;
        // The slow share recovers below share × (1 − margin); the strict bound keeps margin 0 at the entry boundary.
        let slow_responses_good = slow_share == 0
            || slow_count < 3
            || slow_count * 10_000 < slow_share * (100 - margin) * sample_count;
        let warning_sample = if was_warning {
            !median_good || !slow_responses_good
        } else {
            slow || changed || slow_responses
        };
        let recovery_below = match relative_recovery_below {
            Some(rel) => absolute_recovery_below.min(rel),
            None => absolute_recovery_below,
        };

        let previous_metrics = context
            .previous
            .as_ref()
            .and_then(|p| p.metrics.as_ref())
            .and_then(PerformanceMetrics::from_value);
        let warning_samples = if warning_sample {
            (previous_metrics
                .as_ref()
                .map_or(0, |m| m.consecutive_warning_samples)
                + 1)
            .min(3)
        } else {
            0
        };
        let good_samples = if warning_sample {
            0
        } else {
            (previous_metrics
                .as_ref()
                .map_or(0, |m| m.consecutive_good_samples)
                + 1)
            .min(3)
        };
        let warning = warning_samples == 3 || (was_warning && good_samples < 3);

        // Speed-up confirms like a warning, only outside one.
        let fast = !was_warning
            && !warning_sample
            && change.is_some()
            && baseline.is_some_and(|b| {
                median < b * ((100 - minimum_increase) as f64) / 100.0
                    && (b - median) >= MINIMUM_INCREASE_IN_MS
            });
        let normal = !fast && !was_warning && !warning_sample && change.is_some();

        let mut latch_metrics = previous_metrics;
        if context.previous.is_some() && latch_metrics.is_none() {
            // Carry speed-up latch across errored runs (which store no metrics) up to 1 day.
            let evaluated = self
                .history
                .read_runs(
                    context.site_id,
                    CheckKey::Performance,
                    context.started_at - Duration::days(1),
                    context.started_at,
                    HISTORY_READ_LIMIT,
                    &[],
                )
                .await?;
            latch_metrics = evaluated
                .last()
                .and_then(|r| r.metrics.as_ref())
                .and_then(PerformanceMetrics::from_value);
        }

        let previous_improved = latch_metrics
            .as_ref()
            .map_or(0, |m| m.consecutive_improved_samples);
        let normal_samples = if normal && previous_improved == 3 {
            (latch_metrics
                .as_ref()
                .map_or(0, |m| m.consecutive_normal_samples)
                + 1)
            .min(3)
        } else {
            0
        };
        let improved_samples = if fast {
            (previous_improved + 1).min(3)
        } else if previous_improved == 3 && normal_samples < 3 {
            3
        } else {
            0
        };

        let mut events = Vec::new();
        if fast
            && previous_improved == 2
            && let (Some(b), Some(c)) = (baseline, change)
        {
            let improvement = json!({
                "baseline": json_rounded_2(b),
                "median": json_rounded_2(median),
                "change_percentage": json_rounded_2(c),
            });
            events.push(AddonEvent {
                event_type: "performance.improved".to_owned(),
                dedupe_key: format!("performance:{}:{}", context.check_id, context.run_id),
                payload_version: 1,
                payload: improvement.clone(),
                subject: None,
                presentation_params: Some(improvement),
            });
        }

        if !warning && warning_samples > 0 {
            summary = "performance.confirming_warning".to_owned();
            params.clear();
            params.insert("average".to_owned(), json_rounded_2(average));
            params.insert("count".to_owned(), json!(warning_samples));
        } else if warning && good_samples > 0 {
            summary = "performance.confirming_recovery".to_owned();
            params.clear();
            params.insert("average".to_owned(), json_rounded_2(average));
            params.insert("count".to_owned(), json!(good_samples));
        } else if was_warning && !warning {
            summary = "performance.recovered_below".to_owned();
            params.clear();
            params.insert("average".to_owned(), json_rounded_2(average));
            params.insert("median".to_owned(), json_rounded_2(median));
            params.insert("recovery_below".to_owned(), json_rounded_2(recovery_below));
        } else if was_warning
            && !slow
            && !changed
            && !slow_responses
            && median_good
            && warning_sample
        {
            summary = "performance.slow_responses_recovery_band".to_owned();
            params.clear();
            params.insert("average".to_owned(), json_rounded_2(average));
            insert_slow_params(&mut params);
            params.insert(
                "recovery_share".to_owned(),
                json_rounded_2((slow_share * (100 - margin)) as f64 / 100.0),
            );
        } else if was_warning && !slow && !changed && !slow_responses && warning_sample {
            summary = "performance.recovery_band".to_owned();
            params.clear();
            params.insert("average".to_owned(), json_rounded_2(average));
            params.insert("median".to_owned(), json_rounded_2(median));
            params.insert("recovery_below".to_owned(), json_rounded_2(recovery_below));
            if !relative_good
                && let (Some(b), Some(p), Some(rt)) = (baseline, p90, relative_threshold)
            {
                params.insert("baseline".to_owned(), json_rounded_2(b));
                params.insert("p90".to_owned(), json_rounded_2(p));
                params.insert("relative_threshold".to_owned(), json_rounded_2(rt));
            }
        }

        let metrics = PerformanceMetrics {
            average_response_time_in_ms: average,
            previous_average_response_time_in_ms: baseline,
            change_percentage: change,
            sample_count: current.len(),
            previous_sample_count: previous.len(),
            consecutive_warning_samples: warning_samples,
            consecutive_good_samples: good_samples,
            consecutive_improved_samples: improved_samples,
            consecutive_normal_samples: normal_samples,
        };

        let mut outcome = CheckOutcome::new(
            if warning {
                RunResult::Warning
            } else {
                RunResult::Succeeded
            },
            summary,
            params,
            Some(metrics.to_value()),
        );
        outcome.events = events;

        Ok(RunOutcome::Completed(Box::new(outcome)))
    }
}

/// Linear interpolation matching PostgreSQL `percentile_cont` and PHP `PerformanceCheck::percentile`.
pub fn percentile_cont(sorted_samples: &[f64], fraction: f64) -> f64 {
    if sorted_samples.is_empty() {
        return 0.0;
    }
    let position = ((sorted_samples.len() - 1) as f64) * fraction;
    let lower = position.floor() as usize;
    let upper = position.ceil() as usize;
    sorted_samples[lower]
        + (sorted_samples[upper] - sorted_samples[lower]) * (position - (lower as f64))
}

fn start_of_utc_hour(dt: DateTime<Utc>) -> DateTime<Utc> {
    let ts = dt.timestamp();
    let hour_ts = ts - ts.rem_euclid(3600);
    DateTime::<Utc>::from_timestamp(hour_ts, 0).unwrap_or(dt)
}

pub fn round_php_2(value: f64) -> f64 {
    if !value.is_finite() {
        return value;
    }
    let negative = value.is_sign_negative();
    let abs = value.abs();
    // Pre-round to 12 decimal places (matching PHP's php_math_round pre-rounding)
    // so binary representation drift on decimal ties like 1.005 rounds half away from zero to 1.01.
    let formatted = format!("{abs:.12}");
    let (int_part, frac_part) = formatted.split_once('.').unwrap_or((&formatted, ""));
    let int_val: i128 = int_part.parse().unwrap_or(0);
    let frac_bytes = frac_part.as_bytes();
    let d1 = i128::from(frac_bytes.first().copied().unwrap_or(b'0') - b'0');
    let d2 = i128::from(frac_bytes.get(1).copied().unwrap_or(b'0') - b'0');
    let d3 = frac_bytes.get(2).copied().unwrap_or(b'0') - b'0';
    let mut hundredths = int_val * 100 + d1 * 10 + d2;
    if d3 >= 5 {
        hundredths += 1;
    }
    if hundredths == 0 {
        return 0.0;
    }
    let signed = if negative { -hundredths } else { hundredths };
    (signed as f64) / 100.0
}

fn json_rounded_2(value: f64) -> Value {
    json_number(round_php_2(value))
}

fn json_number(value: f64) -> Value {
    let value = if value == 0.0 { 0.0 } else { value };
    if value.fract() == 0.0 && value >= (i64::MIN as f64) && value <= (i64::MAX as f64) {
        Value::from(value as i64)
    } else {
        Value::from(value)
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use heptapod_core::{PolicyRefusals, PreviousResult};
    use std::sync::Mutex;
    use uuid::Uuid;

    struct InMemoryHistory {
        uptime_runs: Mutex<Vec<HistoryRun>>,
        perf_runs: Mutex<Vec<HistoryRun>>,
        uptime_interval: Option<i32>,
    }

    impl InMemoryHistory {
        fn new(uptime_runs: Vec<HistoryRun>, uptime_interval: Option<i32>) -> Self {
            Self {
                uptime_runs: Mutex::new(uptime_runs),
                perf_runs: Mutex::new(Vec::new()),
                uptime_interval,
            }
        }

        fn push_perf(&self, run: HistoryRun) {
            self.perf_runs.lock().unwrap().push(run);
        }
    }

    impl PerformanceHistory for InMemoryHistory {
        fn read_runs<'a>(
            &'a self,
            _site_id: i64,
            check_type: CheckKey,
            from: DateTime<Utc>,
            until: DateTime<Utc>,
            _limit: i64,
            extra_windows: &'a [HistoryWindow],
        ) -> BoxFuture<'a, Result<Vec<HistoryRun>, DbError>> {
            Box::pin(async move {
                let source = match check_type {
                    CheckKey::Uptime => self.uptime_runs.lock().unwrap().clone(),
                    CheckKey::Performance => self.perf_runs.lock().unwrap().clone(),
                    _ => Vec::new(),
                };
                let mut windows = vec![HistoryWindow { from, until }];
                windows.extend_from_slice(extra_windows);
                let mut out: Vec<HistoryRun> = source
                    .into_iter()
                    .filter(|r| {
                        r.metrics.is_some()
                            && windows
                                .iter()
                                .any(|w| r.ended_at >= w.from && r.ended_at < w.until)
                    })
                    .collect();
                out.sort_by_key(|r| (r.ended_at, r.id));
                Ok(out)
            })
        }

        fn uptime_interval_seconds<'a>(
            &'a self,
            _site_id: i64,
        ) -> BoxFuture<'a, Result<Option<i32>, DbError>> {
            let interval = self.uptime_interval;
            Box::pin(async move { Ok(interval) })
        }
    }

    fn mk_run(id: i64, ended_at: DateTime<Utc>, seconds: f64) -> HistoryRun {
        HistoryRun {
            id,
            result: RunResult::Succeeded,
            started_at: Some(ended_at - Duration::seconds(1)),
            ended_at,
            metrics: Some(json!({ "total_time_in_seconds": seconds })),
            evidence: json!({}),
            summary: "uptime.succeeded".to_owned(),
            summary_params: json!({}),
        }
    }

    fn mk_context(
        now: DateTime<Utc>,
        config: Value,
        previous: Option<PreviousResult>,
        run_id: i64,
    ) -> CheckContext {
        CheckContext {
            site_id: 1,
            check_id: 42,
            check_type: CheckKey::Performance,
            run_id,
            claim_token: Uuid::new_v4(),
            url: "https://probe.test".to_owned(),
            started_at: now,
            deadline: now + Duration::seconds(10),
            next_run_at: now + Duration::seconds(60),
            interval_seconds: 60,
            config,
            secrets: Vec::new(),
            crawler_headers: Vec::new(),
            previous,
            manual_run: false,
            confirms_alert: false,
            acceptance_revision: None,
            policy_refusals: Arc::new(PolicyRefusals::new()),
        }
    }

    fn build_baseline(now: DateTime<Utc>, samples: &[f64], days: usize) -> Vec<HistoryRun> {
        let hour = start_of_utc_hour(now);
        samples
            .iter()
            .enumerate()
            .map(|(i, &secs)| {
                let day = (i % days + 1) as i64;
                let minute = (i / days + 1) as i64;
                let ended_at = hour - Duration::days(day) + Duration::minutes(minute);
                mk_run((i + 1) as i64, ended_at, secs)
            })
            .collect()
    }

    fn build_current(now: DateTime<Utc>, samples: &[f64]) -> Vec<HistoryRun> {
        samples
            .iter()
            .enumerate()
            .map(|(i, &secs)| {
                let ended_at = now - Duration::minutes((i + 31) as i64);
                mk_run((1000 + i) as i64, ended_at, secs)
            })
            .collect()
    }

    #[test]
    fn percentile_cont_interpolates_linearly() {
        let samples = vec![
            500.0, 600.0, 700.0, 800.0, 1000.0, 1100.0, 1200.0, 1500.0, 2000.0,
        ];
        assert!((percentile_cont(&samples, 0.5) - 1000.0).abs() < 1e-9);
        assert!((percentile_cont(&samples, 0.9) - 1600.0).abs() < 1e-9);
    }

    #[tokio::test]
    async fn returns_no_result_when_no_samples_or_interval_too_long() {
        let now = DateTime::parse_from_rfc3339("2026-10-05T12:30:00Z")
            .unwrap()
            .with_timezone(&Utc);
        let hist = Arc::new(InMemoryHistory::new(vec![], Some(60)));
        let check = PerformanceCheck::new(hist);
        let out = check
            .execute(&mk_context(now, json!({}), None, 1))
            .await
            .unwrap();
        assert!(matches!(
            out,
            RunOutcome::NoResult(NoResultReason::PerformanceNoSamples)
        ));

        let hist_long = Arc::new(InMemoryHistory::new(vec![], Some(86_400)));
        let check_long = PerformanceCheck::new(hist_long);
        let out_long = check_long
            .execute(&mk_context(now, json!({}), None, 2))
            .await
            .unwrap();
        assert!(matches!(
            out_long,
            RunOutcome::NoResult(NoResultReason::PerformanceUptimeIntervalTooLong)
        ));
    }

    #[tokio::test]
    async fn confirms_warning_on_third_evaluation_and_recovers_with_hysteresis_band() {
        let now = DateTime::parse_from_rfc3339("2026-10-05T12:30:00Z")
            .unwrap()
            .with_timezone(&Utc);
        let hist = Arc::new(InMemoryHistory::new(
            build_current(now, &[3.0, 3.0, 3.0]),
            Some(60),
        ));
        let check = PerformanceCheck::new(hist.clone());

        let mut prev: Option<PreviousResult> = None;
        for step in 1..=3 {
            let outcome = match check
                .execute(&mk_context(now, json!({}), prev.clone(), step))
                .await
                .unwrap()
            {
                RunOutcome::Completed(o) => *o,
                RunOutcome::NoResult(_) => panic!("expected completed outcome"),
            };
            if step < 3 {
                assert_eq!(outcome.result, RunResult::Succeeded);
                assert_eq!(outcome.summary, "performance.confirming_warning");
                assert_eq!(outcome.summary_params["count"], json!(step));
            } else {
                assert_eq!(outcome.result, RunResult::Warning);
                assert_eq!(outcome.summary, "performance.median_above_threshold");
                assert_eq!(outcome.summary_params["threshold"], json!(2000));
            }
            prev = Some(PreviousResult {
                result: CheckResult::from(outcome.result),
                run_id: Some(step),
                ended_at: Some(now),
                metrics: outcome.metrics,
                evidence: json!({}),
                summary: Some(outcome.summary),
            });
        }

        // Now drop median to 1950 ms: below 2000 ms threshold, but inside 5% recovery band (> 1900 ms).
        *hist.uptime_runs.lock().unwrap() = build_current(now, &[1.95, 1.95, 1.95]);
        let band_outcome = match check
            .execute(&mk_context(now, json!({}), prev.clone(), 4))
            .await
            .unwrap()
        {
            RunOutcome::Completed(o) => *o,
            RunOutcome::NoResult(_) => panic!("expected completed"),
        };
        assert_eq!(band_outcome.result, RunResult::Warning);
        assert_eq!(band_outcome.summary, "performance.recovery_band");
        assert_eq!(band_outcome.summary_params["recovery_below"], json!(1900));

        // Now drop median to exact recovery bound 1900 ms: 3 good evaluations recover.
        *hist.uptime_runs.lock().unwrap() = build_current(now, &[1.9, 1.9, 1.9]);
        let mut rec_prev = Some(PreviousResult {
            result: CheckResult::from(band_outcome.result),
            run_id: Some(4),
            ended_at: Some(now),
            metrics: band_outcome.metrics,
            evidence: json!({}),
            summary: Some(band_outcome.summary),
        });
        for step in 1..=3 {
            let o = match check
                .execute(&mk_context(now, json!({}), rec_prev.clone(), 4 + step))
                .await
                .unwrap()
            {
                RunOutcome::Completed(o) => *o,
                RunOutcome::NoResult(_) => panic!("expected completed"),
            };
            if step < 3 {
                assert_eq!(o.result, RunResult::Warning);
                assert_eq!(o.summary, "performance.confirming_recovery");
                assert_eq!(o.summary_params["count"], json!(step));
            } else {
                assert_eq!(o.result, RunResult::Succeeded);
                assert_eq!(o.summary, "performance.recovered_below");
                assert_eq!(o.summary_params["recovery_below"], json!(1900));
            }
            rec_prev = Some(PreviousResult {
                result: CheckResult::from(o.result),
                run_id: Some(4 + step),
                ended_at: Some(now),
                metrics: o.metrics,
                evidence: json!({}),
                summary: Some(o.summary),
            });
        }
    }

    #[tokio::test]
    async fn emits_speedup_once_carries_latch_across_errored_run_and_rearms_after_three_normal() {
        let now = DateTime::parse_from_rfc3339("2026-10-05T12:30:00Z")
            .unwrap()
            .with_timezone(&Utc);
        let baseline = build_baseline(now, &[2.0; 9], 3);
        let hist = Arc::new(InMemoryHistory::new(Vec::new(), Some(60)));
        let check = PerformanceCheck::new(hist.clone());

        let mut prev: Option<PreviousResult> = None;
        let mut emitted = 0usize;
        let sequence: Vec<Option<f64>> = vec![
            Some(0.3),
            Some(0.3),
            Some(0.3), // emits #1
            None,      // errored run (no metrics)
            Some(0.3), // still latched, no duplicate emit
            Some(2.0), // normal 1
            Some(2.0), // normal 2
            Some(2.0), // normal 3 -> unlatches!
            Some(0.3), // improved 1
            Some(0.3), // improved 2
            Some(0.3), // emits #2
        ];

        for (idx, item) in sequence.into_iter().enumerate() {
            let at = now + Duration::minutes((idx + 1) as i64);
            let Some(secs) = item else {
                prev = Some(PreviousResult {
                    result: CheckResult::Errored,
                    run_id: Some((idx + 1) as i64),
                    ended_at: Some(at),
                    metrics: None,
                    evidence: json!({}),
                    summary: Some("checks.engine.errored".to_owned()),
                });
                continue;
            };

            let mut all_uptime = baseline.clone();
            all_uptime.extend(build_current(at, &[secs, secs, secs]));
            *hist.uptime_runs.lock().unwrap() = all_uptime;

            let outcome = match check
                .execute(&mk_context(at, json!({}), prev.clone(), (idx + 1) as i64))
                .await
                .unwrap()
            {
                RunOutcome::Completed(o) => *o,
                RunOutcome::NoResult(_) => panic!("expected completed"),
            };

            emitted += outcome.events.len();
            if let Some(ev) = outcome.events.first() {
                assert_eq!(ev.event_type, "performance.improved");
                assert_eq!(ev.payload["baseline"], json!(2000));
                assert_eq!(ev.payload["median"], json!(300));
                assert_eq!(ev.payload["change_percentage"], json!(-85));
            }

            hist.push_perf(HistoryRun {
                id: (idx + 1) as i64,
                result: outcome.result,
                started_at: Some(at),
                ended_at: at,
                metrics: outcome.metrics.clone(),
                evidence: json!({}),
                summary: outcome.summary.clone(),
                summary_params: json!(outcome.summary_params),
            });

            prev = Some(PreviousResult {
                result: CheckResult::from(outcome.result),
                run_id: Some((idx + 1) as i64),
                ended_at: Some(at),
                metrics: outcome.metrics,
                evidence: json!({}),
                summary: Some(outcome.summary),
            });
        }

        assert_eq!(emitted, 2);
    }

    #[tokio::test]
    async fn compares_interpolated_median_and_p90_with_rounded_summary_params() {
        let now = DateTime::parse_from_rfc3339("2026-10-05T12:30:00Z")
            .unwrap()
            .with_timezone(&Utc);
        let mut runs = build_baseline(now, &[0.5, 0.6, 0.7, 0.8, 1.0, 1.1, 1.2, 1.5, 2.0], 3);
        runs.extend(build_current(now, &[1.0, 2.0, 5.0]));
        let hist = Arc::new(InMemoryHistory::new(runs, Some(60)));
        let check = PerformanceCheck::new(hist);

        let mut prev = None;
        let mut last = None;
        for step in 1..=3 {
            let outcome = match check
                .execute(&mk_context(
                    now,
                    json!({"threshold_in_ms": 10000}),
                    prev.clone(),
                    step,
                ))
                .await
                .unwrap()
            {
                RunOutcome::Completed(o) => *o,
                RunOutcome::NoResult(_) => panic!("expected completed"),
            };
            prev = Some(PreviousResult {
                result: CheckResult::from(outcome.result),
                run_id: Some(step),
                ended_at: Some(now),
                metrics: outcome.metrics.clone(),
                evidence: json!({}),
                summary: Some(outcome.summary.clone()),
            });
            last = Some(outcome);
        }

        let outcome = last.unwrap();
        assert_eq!(outcome.result, RunResult::Warning);
        assert_eq!(outcome.summary, "performance.median_above_configured_range");
        assert_eq!(outcome.summary_params["average"], json!(2666.67));
        assert_eq!(outcome.summary_params["median"], json!(2000));
        assert_eq!(outcome.summary_params["baseline"], json!(1000));
        assert_eq!(outcome.summary_params["p90"], json!(1600));
        assert_eq!(outcome.summary_params["delta"], json!(1000));
        assert_eq!(outcome.summary_params["minimum_increase"], json!(50));
        assert_eq!(outcome.summary_params["relative_threshold"], json!(1600));
    }

    #[test]
    fn response_time_window_clamps_between_1h_and_23h() {
        assert_eq!(PerformanceResponseTimeWindow::seconds(None), 3600);
        assert_eq!(PerformanceResponseTimeWindow::seconds(Some(60)), 3600);
        assert_eq!(PerformanceResponseTimeWindow::seconds(Some(3600)), 7200);
        assert_eq!(PerformanceResponseTimeWindow::seconds(Some(86_400)), 82_800);
    }

    #[tokio::test]
    async fn enforces_sparse_baseline_200ms_floor_and_ignores_failed_runs() {
        let now = DateTime::parse_from_rfc3339("2026-10-05T12:30:00Z")
            .unwrap()
            .with_timezone(&Utc);

        // 8 samples on 3 days -> no baseline.
        let mut runs8 = build_baseline(now, &[1.0; 8], 3);
        runs8.extend(build_current(now, &[2.0, 2.0, 2.0]));
        let check8 = PerformanceCheck::new(Arc::new(InMemoryHistory::new(runs8, Some(60))));
        let o8 = match check8
            .execute(&mk_context(now, json!({"threshold_in_ms": 4000}), None, 1))
            .await
            .unwrap()
        {
            RunOutcome::Completed(o) => *o,
            RunOutcome::NoResult(_) => panic!("expected completed"),
        };
        assert_eq!(o8.result, RunResult::Succeeded);
        let m8 = o8.metrics.unwrap();
        assert_eq!(m8["previous_average_response_time_in_ms"], Value::Null);
        assert_eq!(m8["change_percentage"], Value::Null);

        // 9 samples on 2 days -> no baseline.
        let mut runs2d = build_baseline(now, &[1.0; 9], 2);
        runs2d.extend(build_current(now, &[2.0, 2.0, 2.0]));
        let check2d = PerformanceCheck::new(Arc::new(InMemoryHistory::new(runs2d, Some(60))));
        let o2d = match check2d
            .execute(&mk_context(now, json!({"threshold_in_ms": 4000}), None, 2))
            .await
            .unwrap()
        {
            RunOutcome::Completed(o) => *o,
            RunOutcome::NoResult(_) => panic!("expected completed"),
        };
        assert_eq!(
            o2d.metrics.unwrap()["previous_average_response_time_in_ms"],
            Value::Null
        );

        // 200ms floor: baseline 0.1s (100ms), current 0.25s (250ms, +150% > 50%, but delta 150ms < 200ms) -> Succeeded.
        let mut runs_floor = build_baseline(now, &[0.1; 9], 3);
        runs_floor.extend(build_current(now, &[0.25, 0.25, 0.25]));
        // Add a Failed run with huge latency and a Warning run with 0.25s.
        runs_floor.push(HistoryRun {
            id: 9999,
            result: RunResult::Failed,
            started_at: Some(now - Duration::minutes(2)),
            ended_at: now - Duration::minutes(1),
            metrics: Some(json!({ "total_time_in_seconds": 999.0 })),
            evidence: json!({}),
            summary: "uptime.failed".to_owned(),
            summary_params: json!({}),
        });
        let check_floor =
            PerformanceCheck::new(Arc::new(InMemoryHistory::new(runs_floor, Some(60))));
        let ofloor = match check_floor
            .execute(&mk_context(now, json!({}), None, 3))
            .await
            .unwrap()
        {
            RunOutcome::Completed(o) => *o,
            RunOutcome::NoResult(_) => panic!("expected completed"),
        };
        assert_eq!(ofloor.result, RunResult::Succeeded);
        assert_eq!(ofloor.summary, "performance.succeeded");
        assert_eq!(ofloor.metrics.unwrap()["sample_count"], json!(3));
    }

    #[tokio::test]
    async fn recovery_from_warning_never_emits_performance_improved() {
        let now = DateTime::parse_from_rfc3339("2026-10-05T12:30:00Z")
            .unwrap()
            .with_timezone(&Utc);
        let baseline = build_baseline(now, &[2.0; 9], 3);
        let hist = Arc::new(InMemoryHistory::new(Vec::new(), Some(60)));
        let check = PerformanceCheck::new(hist.clone());

        let mut prev: Option<PreviousResult> = None;
        let mut events_total = 0usize;
        for (idx, secs) in [3.0, 3.0, 3.0, 0.3, 0.3, 0.3].into_iter().enumerate() {
            let at = now + Duration::minutes((idx + 1) as i64);
            let mut runs = baseline.clone();
            runs.extend(build_current(at, &[secs, secs, secs]));
            *hist.uptime_runs.lock().unwrap() = runs;

            let outcome = match check
                .execute(&mk_context(at, json!({}), prev.clone(), (idx + 1) as i64))
                .await
                .unwrap()
            {
                RunOutcome::Completed(o) => *o,
                RunOutcome::NoResult(_) => panic!("expected completed"),
            };
            events_total += outcome.events.len();
            prev = Some(PreviousResult {
                result: CheckResult::from(outcome.result),
                run_id: Some((idx + 1) as i64),
                ended_at: Some(at),
                metrics: outcome.metrics,
                evidence: json!({}),
                summary: Some(outcome.summary),
            });
        }
        assert_eq!(events_total, 0);
        assert_eq!(prev.unwrap().result, CheckResult::Succeeded);
    }

    /// Evaluates once per window with the given config, carrying the previous result like the recorder.
    async fn evaluate_windows(windows: &[Vec<f64>], config: Value) -> Vec<CheckOutcome> {
        let now = DateTime::parse_from_rfc3339("2026-10-05T12:30:00Z")
            .unwrap()
            .with_timezone(&Utc);
        let hist = Arc::new(InMemoryHistory::new(Vec::new(), Some(60)));
        let check = PerformanceCheck::new(hist.clone());
        let mut prev: Option<PreviousResult> = None;
        let mut outcomes = Vec::new();
        for (idx, window) in windows.iter().enumerate() {
            *hist.uptime_runs.lock().unwrap() = build_current(now, window);
            let outcome = match check
                .execute(&mk_context(
                    now,
                    config.clone(),
                    prev.clone(),
                    idx as i64 + 1,
                ))
                .await
                .unwrap()
            {
                RunOutcome::Completed(o) => *o,
                RunOutcome::NoResult(_) => panic!("expected completed"),
            };
            prev = Some(PreviousResult {
                result: CheckResult::from(outcome.result),
                run_id: Some(idx as i64 + 1),
                ended_at: Some(now),
                metrics: outcome.metrics.clone(),
                evidence: json!({}),
                summary: Some(outcome.summary.clone()),
            });
            outcomes.push(outcome);
        }
        outcomes
    }

    fn slow_window(fast: usize, slow_seconds: f64) -> Vec<f64> {
        let mut window = vec![0.5; fast];
        window.extend([slow_seconds; 3]);
        window
    }

    // Same window and stored result as PerformanceCheckTest "names the slow share in the summary, not the median".
    #[tokio::test]
    async fn slow_share_warning_matches_php() {
        let window = slow_window(17, 6.0);
        let outcome = evaluate_windows(&[window.clone(), window.clone(), window], json!({}))
            .await
            .pop()
            .unwrap();
        assert_eq!(outcome.result, RunResult::Warning);
        assert_eq!(outcome.summary, "performance.slow_responses");
        assert_eq!(
            json!(outcome.summary_params),
            json!({"average": 1325, "slow_count": 3, "sample_count": 20, "slow_limit": 5000})
        );
        assert_eq!(
            outcome.metrics.unwrap(),
            json!({
                "average_response_time_in_ms": 1325, "previous_average_response_time_in_ms": null,
                "change_percentage": null, "sample_count": 20, "previous_sample_count": 0,
                "consecutive_warning_samples": 3, "consecutive_good_samples": 0,
                "consecutive_improved_samples": 0, "consecutive_normal_samples": 0,
            })
        );
    }

    // The slow-share rows of PerformanceCheckTest "derives response-time warnings ...".
    #[tokio::test]
    async fn slow_share_rule_matches_php_boundaries() {
        let cases = [
            (
                "two slow responses are no share",
                vec![0.5; 18]
                    .into_iter()
                    .chain([6.0, 6.0])
                    .collect::<Vec<_>>(),
                json!({"slow_share_percentage": 1}),
                RunResult::Succeeded,
                "performance.succeeded",
            ),
            (
                "slow share is inclusive",
                slow_window(17, 6.0),
                json!({"slow_share_percentage": 15}),
                RunResult::Warning,
                "performance.slow_responses",
            ),
            (
                "slow share below configured",
                slow_window(17, 6.0),
                json!({"slow_share_percentage": 16}),
                RunResult::Succeeded,
                "performance.succeeded",
            ),
            (
                "slow limit is strict",
                slow_window(17, 5.0),
                json!({}),
                RunResult::Succeeded,
                "performance.succeeded",
            ),
            (
                "configured slow limit",
                vec![0.5; 20],
                json!({"slow_response_limit_in_ms": 400}),
                RunResult::Warning,
                "performance.slow_responses",
            ),
            (
                "share 0 turns the rule off",
                slow_window(17, 6.0),
                json!({"slow_share_percentage": 0}),
                RunResult::Succeeded,
                "performance.succeeded",
            ),
        ];
        for (name, window, config, result, summary) in cases {
            let outcome = evaluate_windows(&[window.clone(), window.clone(), window], config)
                .await
                .pop()
                .unwrap();
            assert_eq!(
                (outcome.result, outcome.summary.as_str()),
                (result, summary),
                "{name}"
            );
        }
    }

    // Same sequence as PerformanceCheckTest "holds a slow-share warning until ...".
    #[tokio::test]
    async fn slow_share_warning_recovers_below_the_margin_like_php() {
        let entry = slow_window(17, 6.0);
        let band = slow_window(18, 6.0);
        let good = slow_window(19, 6.0);
        let outcomes = evaluate_windows(
            &[
                entry.clone(),
                entry.clone(),
                entry,
                band,
                good.clone(),
                good.clone(),
                good,
            ],
            json!({"slow_share_percentage": 15}),
        )
        .await;
        let sequence: Vec<(RunResult, &str)> = outcomes
            .iter()
            .map(|o| (o.result, o.summary.as_str()))
            .collect();
        assert_eq!(
            sequence,
            vec![
                (RunResult::Succeeded, "performance.confirming_warning"),
                (RunResult::Succeeded, "performance.confirming_warning"),
                (RunResult::Warning, "performance.slow_responses"),
                (
                    RunResult::Warning,
                    "performance.slow_responses_recovery_band"
                ),
                (RunResult::Warning, "performance.confirming_recovery"),
                (RunResult::Warning, "performance.confirming_recovery"),
                (RunResult::Succeeded, "performance.recovered_below"),
            ]
        );
        assert_eq!(
            json!(outcomes[3].summary_params),
            json!({"average": 1285.71, "slow_count": 3, "sample_count": 21, "slow_limit": 5000, "recovery_share": 14.25})
        );
    }

    #[test]
    fn rejects_invalid_slow_response_settings() {
        for config in [
            json!({"slow_response_limit_in_ms": 0}),
            json!({"slow_share_percentage": 101}),
            json!({"slow_share_percentage": -1}),
        ] {
            assert!(matches!(
                PerformanceConfig::from_value(&config),
                Err(PerformanceError::InvalidConfig(_))
            ));
        }
    }

    #[test]
    fn round_php_2_matches_php_half_away_from_zero_on_decimal_ties() {
        assert_eq!(round_php_2(1.005), 1.01);
        assert_eq!(round_php_2(-1.005), -1.01);
        assert_eq!(round_php_2(1.004), 1.0);
        assert_eq!(round_php_2(2.675), 2.68);
        assert_eq!(round_php_2(-0.0), 0.0);
    }
}
