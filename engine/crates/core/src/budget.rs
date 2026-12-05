pub struct ExecutionBudget;

impl ExecutionBudget {
    pub const QUEUE_WAIT_SECONDS: i64 = 60;
    pub const GRACE_SECONDS: i64 = 30;
    pub const MAXIMUM_TIMEOUT_SECONDS: i64 = 1200;
    pub const BOOKKEEPING_GRACE_SECONDS: i64 = 15;

    pub const fn queued_lease_seconds(queue: &str) -> i64 {
        match queue.as_bytes() {
            b"checks-crawl" | b"checks-browser" => 1500,
            _ => 600,
        }
    }

    pub const fn running_lease_seconds(timeout_seconds: i64) -> i64 {
        timeout_seconds + Self::GRACE_SECONDS
    }
}
