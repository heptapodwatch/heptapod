use std::collections::HashMap;
use std::sync::Arc;
use std::time::{Duration, Instant};

use chrono::Utc;
use heptapod_core::{CheckContext, FetchFailure, FetchFailureKind};
use tokio::sync::Mutex;
use tokio::task::JoinSet;
use tokio::time::{Instant as TokioInstant, sleep_until};

use crate::client::{
    FetchRequest, FetchResult, GuardedHttpClient, HopExecution, HopStep, HttpConfigError,
    record_policy_refusal,
};

pub const MAX_PACED_BATCH_SIZE: usize = 500;
pub const MAX_CONCURRENCY_PER_HOST: usize = 4;
pub const BASE_INTERVAL_MS: u64 = 110;
pub const RESERVE_MARGIN_SECONDS: f64 = 0.5;
pub const MIN_USABLE_SECONDS: f64 = 1.0;
pub const BUDGET_CUTOFF_SECONDS: f64 = RESERVE_MARGIN_SECONDS + MIN_USABLE_SECONDS;
pub const DEFAULT_REQUEST_CEILING_SECONDS: f64 = 10.0;
pub const ALLOWED_ADDITIONAL_DELAYS_MS: [u64; 5] = [0, 10, 25, 50, 100];

pub struct PacedHttpClient {
    http: Arc<GuardedHttpClient>,
    context: CheckContext,
    interval: Duration,
    last_start: Mutex<HashMap<String, Instant>>,
}

struct PendingHop {
    index: usize,
    hop: HopExecution,
    request_ceiling: Duration,
    deadline: Option<Instant>,
    budget_limited: bool,
}

struct CompletedHop {
    index: usize,
    host: String,
    request_ceiling: Duration,
    deadline: Instant,
    budget_limited: bool,
    step: HopStep,
}

impl PacedHttpClient {
    pub fn new(
        http: Arc<GuardedHttpClient>,
        context: CheckContext,
        additional_delay_ms: u64,
    ) -> Result<Self, HttpConfigError> {
        if !ALLOWED_ADDITIONAL_DELAYS_MS.contains(&additional_delay_ms) {
            return Err(HttpConfigError::InvalidPacingDelay(additional_delay_ms));
        }
        Ok(Self {
            http,
            context,
            interval: Duration::from_millis(BASE_INTERVAL_MS + additional_delay_ms),
            last_start: Mutex::new(HashMap::new()),
        })
    }

    pub const fn interval(&self) -> Duration {
        self.interval
    }

    pub async fn fetch(
        &self,
        request: FetchRequest,
    ) -> Result<Option<FetchResult>, HttpConfigError> {
        let mut results = self.fetch_many(vec![request]).await?;
        Ok(results.pop().flatten())
    }

    pub async fn fetch_many(
        &self,
        requests: Vec<FetchRequest>,
    ) -> Result<Vec<Option<FetchResult>>, HttpConfigError> {
        if requests.len() > MAX_PACED_BATCH_SIZE {
            return Err(HttpConfigError::BatchTooLarge {
                count: requests.len(),
                max: MAX_PACED_BATCH_SIZE,
            });
        }
        if requests.is_empty() {
            return Ok(Vec::new());
        }

        let scope = self.http.scope_for_context(&self.context);
        let mut results: Vec<Option<FetchResult>> = vec![None; requests.len()];
        let mut pending: Vec<PendingHop> = Vec::with_capacity(requests.len());

        for (index, request) in requests.into_iter().enumerate() {
            let ceiling_secs = request
                .timeout_seconds
                .unwrap_or(DEFAULT_REQUEST_CEILING_SECONDS)
                .min(DEFAULT_REQUEST_CEILING_SECONDS);
            match self.http.prepare_hop(request, &self.context)? {
                Ok(hop) => {
                    let budget_limited =
                        self.remaining_seconds() - RESERVE_MARGIN_SECONDS < ceiling_secs;
                    pending.push(PendingHop {
                        index,
                        hop,
                        request_ceiling: Duration::from_secs_f64(ceiling_secs),
                        deadline: None,
                        budget_limited,
                    });
                }
                Err(invalid_result) => {
                    results[index] = Some(invalid_result);
                }
            }
        }

        let mut last_start = self.last_start.lock().await;
        let mut active: HashMap<String, usize> = HashMap::new();
        let mut in_flight: JoinSet<CompletedHop> = JoinSet::new();

        loop {
            while let Some(joined) = in_flight.try_join_next() {
                if let Ok(completed) = joined {
                    self.handle_completed(completed, &mut active, &mut pending, &mut results);
                }
            }

            if pending.is_empty() && in_flight.is_empty() {
                break;
            }

            // Finish started redirect chains before admitting unstarted requests.
            pending.sort_by_key(|item| usize::from(item.deadline.is_none()));

            let mut deferred: Vec<PendingHop> = Vec::new();
            let mut earliest_wake: Option<Instant> = None;

            for mut item in pending.drain(..) {
                let remaining = self.remaining_seconds();
                let usable = remaining - RESERVE_MARGIN_SECONDS;
                let now = Instant::now();

                if usable < MIN_USABLE_SECONDS {
                    item.budget_limited = true;
                    results[item.index] = None;
                    continue;
                }

                if let Some(req_deadline) = item.deadline
                    && now >= req_deadline
                {
                    if remaining <= 0.0 || item.budget_limited {
                        results[item.index] = None;
                    } else {
                        results[item.index] = Some(FetchResult::from_failure(
                            FetchFailure::new(FetchFailureKind::Timeout),
                            item.hop.transfers,
                        ));
                    }
                    continue;
                }

                let host = match item.hop.normalized_host() {
                    Ok(h) => h,
                    Err(_) => {
                        let mut f = FetchFailure::new(FetchFailureKind::InvalidRequest);
                        f.exception_class = Some("InvalidArgumentException".to_owned());
                        results[item.index] =
                            Some(FetchResult::from_failure(f, item.hop.transfers));
                        continue;
                    }
                };

                if active.get(&host).copied().unwrap_or(0) >= MAX_CONCURRENCY_PER_HOST {
                    deferred.push(item);
                    continue;
                }

                if let Some(&prev_start) = last_start.get(&host) {
                    let next_allowed = prev_start + self.interval;
                    if now < next_allowed {
                        earliest_wake = Some(match earliest_wake {
                            Some(current) => current.min(next_allowed),
                            None => next_allowed,
                        });
                        deferred.push(item);
                        continue;
                    }
                }

                // Queue wait precedes the per-request ceiling; redirect hops keep the first admission's deadline.
                let context_deadline_std = now + self.remaining_duration();
                let reserved_deadline = context_deadline_std
                    .checked_sub(Duration::from_millis(500))
                    .unwrap_or(now);
                let hop_deadline = *item
                    .deadline
                    .get_or_insert_with(|| reserved_deadline.min(now + item.request_ceiling));
                item.budget_limited =
                    item.budget_limited || usable < item.request_ceiling.as_secs_f64();

                // Guard DNS resolution runs before stamping per-host spacing so slow lookups
                // never consume the spacing interval for the following dispatch.
                let pinned = match self.http.resolve_hop(&item.hop, &scope, hop_deadline).await {
                    Ok(pinned) => pinned,
                    Err(failure) => {
                        record_policy_refusal(&self.context, &item.hop.request, &failure);
                        let rem_after = self.remaining_seconds();
                        if rem_after <= 0.0
                            || (failure.kind == FetchFailureKind::Timeout && item.budget_limited)
                        {
                            results[item.index] = None;
                        } else {
                            results[item.index] =
                                Some(FetchResult::from_failure(*failure, item.hop.transfers));
                        }
                        continue;
                    }
                };

                // Re-check usable budget after DNS guard; withhold transfer if budget expired.
                if self.remaining_seconds() < BUDGET_CUTOFF_SECONDS {
                    item.budget_limited = true;
                    results[item.index] = None;
                    continue;
                }

                *active.entry(host.clone()).or_insert(0) += 1;

                let http = Arc::clone(&self.http);
                let context = self.context.clone();
                let index = item.index;
                let hop = item.hop;
                let request_ceiling = item.request_ceiling;
                let budget_limited = item.budget_limited;
                let spawn_host = host.clone();

                in_flight.spawn(async move {
                    let step = http
                        .execute_pinned_hop(hop, pinned, hop_deadline, &context)
                        .await;
                    CompletedHop {
                        index,
                        host: spawn_host,
                        request_ceiling,
                        deadline: hop_deadline,
                        budget_limited,
                        step,
                    }
                });

                // Stamp start time after guard + enqueue.
                last_start.insert(host, Instant::now());
            }

            pending = deferred;

            if pending.is_empty() && in_flight.is_empty() {
                break;
            }

            if !in_flight.is_empty() {
                if let Some(wake) = earliest_wake {
                    tokio::select! {
                        joined = in_flight.join_next() => {
                            if let Some(Ok(completed)) = joined {
                                self.handle_completed(completed, &mut active, &mut pending, &mut results);
                            }
                        }
                        () = sleep_until(TokioInstant::from_std(wake)) => {}
                    }
                } else if let Some(Ok(completed)) = in_flight.join_next().await {
                    self.handle_completed(completed, &mut active, &mut pending, &mut results);
                }
            } else if let Some(wake) = earliest_wake {
                if self.remaining_seconds() < BUDGET_CUTOFF_SECONDS {
                    continue;
                }
                sleep_until(TokioInstant::from_std(wake)).await;
            }
        }

        Ok(results)
    }

    fn handle_completed(
        &self,
        completed: CompletedHop,
        active: &mut HashMap<String, usize>,
        pending: &mut Vec<PendingHop>,
        results: &mut [Option<FetchResult>],
    ) {
        if let Some(count) = active.get_mut(&completed.host) {
            *count = count.saturating_sub(1);
        }

        match completed.step {
            HopStep::Redirect(next_hop) => {
                pending.push(PendingHop {
                    index: completed.index,
                    hop: next_hop,
                    request_ceiling: completed.request_ceiling,
                    deadline: Some(completed.deadline),
                    budget_limited: completed.budget_limited,
                });
            }
            HopStep::Finished(result) => {
                let remaining = self.remaining_seconds();
                let is_budget_timeout = result
                    .failure
                    .as_ref()
                    .is_some_and(|f| f.kind == FetchFailureKind::Timeout)
                    && completed.budget_limited;
                if remaining <= 0.0 || is_budget_timeout {
                    results[completed.index] = None;
                } else {
                    results[completed.index] = Some(result);
                }
            }
        }
    }

    fn remaining_seconds(&self) -> f64 {
        let delta = self.context.deadline - Utc::now();
        delta.num_milliseconds() as f64 / 1000.0
    }

    fn remaining_duration(&self) -> Duration {
        (self.context.deadline - Utc::now())
            .to_std()
            .unwrap_or(Duration::ZERO)
    }
}
