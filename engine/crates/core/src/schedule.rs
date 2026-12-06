use chrono::{DateTime, TimeZone, Utc};

pub struct CheckSchedule;

impl CheckSchedule {
    /// Epoch-aligned slots matching PHP `CheckSchedule::nextSlot`:
    /// `phase = crc32((string)$checkId) % $intervalSeconds`
    /// `slot = floor((after - phase) / intervalSeconds) + 1`
    pub fn next_slot(check_id: i64, interval_seconds: i32, after: DateTime<Utc>) -> DateTime<Utc> {
        let interval = i64::from(interval_seconds.max(1));
        let phase = i64::from(crc32fast::hash(check_id.to_string().as_bytes())) % interval;
        let diff = after.timestamp() - phase;
        let slot = diff.div_euclid(interval) + 1;
        let ts = phase + slot * interval;
        Utc.timestamp_opt(ts, 0).single().unwrap_or(after)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn matches_php_crc32_slot_formula() {
        let after = Utc.timestamp_opt(1_700_000_000, 500_000_000).unwrap();
        let next = CheckSchedule::next_slot(42, 60, after);
        assert!(next.timestamp() > after.timestamp());
        assert!(next.timestamp() <= after.timestamp() + 60);
        let phase = i64::from(crc32fast::hash(b"42")) % 60;
        assert_eq!(next.timestamp().rem_euclid(60), phase);
    }
}
