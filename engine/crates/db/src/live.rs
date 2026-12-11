use std::collections::BTreeMap;
use std::sync::Arc;
use std::time::Duration;

use chrono::{DateTime, Utc};
use hmac::{Hmac, KeyInit, Mac};
use redis::AsyncCommands;
use serde::Serialize;
use sha2::Sha256;
use tokio::io::{AsyncReadExt, AsyncWriteExt};
use tokio::net::TcpStream;
use tokio::sync::Mutex as AsyncMutex;
use uuid::Uuid;

use crate::config::{RedisConfig, ReverbConfig};

type HmacSha256 = Hmac<Sha256>;

const MAX_CHANNELS_PER_TRIGGER: usize = 100;

#[derive(Debug, Clone, Serialize)]
pub struct LiveRunPayload {
    pub check_id: i64,
    pub phase: String,
    pub queue_position: Option<i64>,
    pub progress_n: Option<i32>,
    pub progress_total: Option<i32>,
    pub started_at: Option<String>,
    pub actor: Option<String>,
    pub origin: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub phase_label: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub outcome: Option<String>,
    pub attempt_id: i64,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub check_run_id: Option<i64>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub ended_at: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub result: Option<String>,
}

#[derive(Debug, Clone)]
pub struct LiveSignal {
    pub topic: String,
    pub ids: BTreeMap<String, i64>,
    pub at: String,
    pub client_id: Option<i64>,
    pub client_ids: Vec<i64>,
    pub run: Option<LiveRunPayload>,
}

#[derive(Debug, Serialize)]
struct BroadcastPayload<'a> {
    topic: &'a str,
    ids: &'a BTreeMap<String, i64>,
    at: &'a str,
    #[serde(skip_serializing_if = "Option::is_none")]
    run: Option<&'a LiveRunPayload>,
}

impl LiveSignal {
    pub fn for_site(
        site_id: i64,
        client_id: i64,
        check_id: Option<i64>,
        now: DateTime<Utc>,
    ) -> Self {
        let mut ids = BTreeMap::new();
        ids.insert("client".to_owned(), client_id);
        ids.insert("site".to_owned(), site_id);
        if let Some(cid) = check_id {
            ids.insert("check".to_owned(), cid);
        }
        Self {
            topic: "state.changed".to_owned(),
            ids,
            at: format_iso_seconds(now),
            client_id: Some(client_id),
            client_ids: Vec::new(),
            run: None,
        }
    }

    pub fn for_run(
        topic: &str,
        site_id: i64,
        client_id: i64,
        check_id: i64,
        run: LiveRunPayload,
        now: DateTime<Utc>,
    ) -> Self {
        let mut ids = BTreeMap::new();
        ids.insert("site".to_owned(), site_id);
        ids.insert("check".to_owned(), check_id);
        Self {
            topic: topic.to_owned(),
            ids,
            at: format_iso_micros(now),
            client_id: Some(client_id),
            client_ids: Vec::new(),
            run: Some(run),
        }
    }

    pub fn for_coalesced_clients(mut client_ids: Vec<i64>, now: DateTime<Utc>) -> Self {
        client_ids.sort_unstable();
        client_ids.dedup();
        Self {
            topic: "state.changed".to_owned(),
            ids: BTreeMap::new(),
            at: format_iso_seconds(now),
            client_id: None,
            client_ids,
            run: None,
        }
    }

    /// Logical channel names without `presence-` prefix (for Redis `live:changed-at:{channel}`).
    pub fn logical_channels(&self) -> Vec<String> {
        let mut channels = vec!["instance".to_owned()];
        if !self.client_ids.is_empty() {
            for id in &self.client_ids {
                channels.push(format!("client.{id}"));
            }
        } else if let Some(id) = self.client_id {
            channels.push(format!("client.{id}"));
        }
        channels
    }

    /// Presence channel names for Reverb / Pusher broadcast.
    pub fn presence_channels(&self) -> Vec<String> {
        self.logical_channels()
            .into_iter()
            .map(|ch| format!("presence-{ch}"))
            .collect()
    }

    pub fn broadcast_json(&self) -> Result<String, serde_json::Error> {
        let payload = BroadcastPayload {
            topic: &self.topic,
            ids: &self.ids,
            at: &self.at,
            run: self.run.as_ref(),
        };
        serde_json::to_string(&payload)
    }
}

#[derive(Clone)]
pub struct LiveSignalPublisher {
    redis: Option<RedisConfig>,
    reverb: Option<ReverbConfig>,
    cache_conn: Arc<AsyncMutex<Option<redis::aio::MultiplexedConnection>>>,
    queue_conn: Arc<AsyncMutex<Option<redis::aio::MultiplexedConnection>>>,
}

impl std::fmt::Debug for LiveSignalPublisher {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("LiveSignalPublisher")
            .field("redis", &self.redis.is_some())
            .field("reverb", &self.reverb.is_some())
            .finish()
    }
}

impl LiveSignalPublisher {
    pub fn new(redis: Option<RedisConfig>, reverb: Option<ReverbConfig>) -> Self {
        Self {
            redis,
            reverb,
            cache_conn: Arc::new(AsyncMutex::new(None)),
            queue_conn: Arc::new(AsyncMutex::new(None)),
        }
    }

    pub fn noop() -> Self {
        Self {
            redis: None,
            reverb: None,
            cache_conn: Arc::new(AsyncMutex::new(None)),
            queue_conn: Arc::new(AsyncMutex::new(None)),
        }
    }

    /// Best-effort post-commit publish matching Laravel's `rescue(...)` listener:
    /// writes Redis `live:changed-at:{channel}` timestamps and optionally triggers Reverb HTTP API.
    pub async fn publish(&self, signal: &LiveSignal) {
        if let Some(redis_cfg) = &self.redis
            && let Err(err) = self.record_change(redis_cfg, signal).await
        {
            tracing::warn!(error = %err, topic = %signal.topic, "failed to record live signal timestamp in redis");
        }

        if let Some(reverb_cfg) = &self.reverb
            && reverb_cfg.is_enabled()
            && let Err(err) = self.broadcast_reverb(reverb_cfg, signal).await
        {
            tracing::warn!(error = %err, topic = %signal.topic, "failed to broadcast live signal to reverb");
        }
    }

    pub async fn publish_all(&self, signals: &[LiveSignal]) {
        for signal in signals {
            self.publish(signal).await;
        }
    }

    /// Spawns live signal publication off the critical dispatch loop so slow Reverb or Redis
    /// responses cannot stall check claiming or heartbeats.
    pub fn publish_all_background(&self, signals: Vec<LiveSignal>) {
        if signals.is_empty() || (self.redis.is_none() && self.reverb.is_none()) {
            return;
        }
        let publisher = self.clone();
        tokio::spawn(async move {
            publisher.publish_all(&signals).await;
        });
    }

    /// Wakes Laravel's `DispatchNotifications` job on the `notifications` queue (matching
    /// `OutboxRecorded` listener) guarded by Laravel's `ShouldBeUniqueUntilProcessing` cache lock.
    pub fn wake_notification_dispatcher_background(&self) {
        if self.redis.is_none() {
            return;
        }
        let publisher = self.clone();
        tokio::spawn(async move {
            if let Some(redis_cfg) = &publisher.redis
                && let Err(err) = publisher.wake_notification_dispatcher(redis_cfg).await
            {
                tracing::warn!(error = %err, "failed to enqueue DispatchNotifications wake-up");
            }
        });
    }

    async fn get_cache_conn(
        &self,
        redis_cfg: &RedisConfig,
    ) -> Result<redis::aio::MultiplexedConnection, redis::RedisError> {
        let mut guard = self.cache_conn.lock().await;
        if let Some(conn) = guard.as_ref() {
            return Ok(conn.clone());
        }
        let client = redis::Client::open(redis_cfg.cache_connection_info())?;
        let conn = tokio::time::timeout(
            Duration::from_secs(2),
            client.get_multiplexed_async_connection(),
        )
        .await
        .map_err(|_| {
            redis::RedisError::from((redis::ErrorKind::IoError, "redis connect timeout"))
        })??;
        *guard = Some(conn.clone());
        Ok(conn)
    }

    async fn get_queue_conn(
        &self,
        redis_cfg: &RedisConfig,
    ) -> Result<redis::aio::MultiplexedConnection, redis::RedisError> {
        let mut guard = self.queue_conn.lock().await;
        if let Some(conn) = guard.as_ref() {
            return Ok(conn.clone());
        }
        let client = redis::Client::open(redis_cfg.queue_connection_info())?;
        let conn = tokio::time::timeout(
            Duration::from_secs(2),
            client.get_multiplexed_async_connection(),
        )
        .await
        .map_err(|_| {
            redis::RedisError::from((redis::ErrorKind::IoError, "redis queue connect timeout"))
        })??;
        *guard = Some(conn.clone());
        Ok(conn)
    }

    async fn wake_notification_dispatcher(
        &self,
        redis_cfg: &RedisConfig,
    ) -> Result<(), redis::RedisError> {
        // Laravel's cache lock_connection is `default` (REDIS_DB), matching the queue connection.
        let lock_key = redis_cfg.cache_key(DISPATCH_NOTIFICATIONS_UNIQUE_LOCK);
        let mut queue_conn = self.get_queue_conn(redis_cfg).await?;
        let acquired: Option<String> = tokio::time::timeout(
            Duration::from_secs(2),
            redis::cmd("SET")
                .arg(&lock_key)
                .arg("rust-engine")
                .arg("NX")
                .arg("EX")
                .arg(120)
                .query_async(&mut queue_conn),
        )
        .await
        .map_err(|_| redis::RedisError::from((redis::ErrorKind::IoError, "redis lock timeout")))?
        .inspect_err(|_| {
            if let Ok(mut g) = self.queue_conn.try_lock() {
                *g = None;
            }
        })?;

        if acquired.is_none() {
            return Ok(());
        }

        let payload = dispatch_notifications_job_payload(&Uuid::new_v4().to_string()).to_string();

        let queue_key = redis_cfg.queue_key("notifications");
        let push_res: Result<(), redis::RedisError> = tokio::time::timeout(
            Duration::from_secs(2),
            queue_conn.rpush::<_, _, ()>(&queue_key, payload),
        )
        .await
        .map_err(|_| redis::RedisError::from((redis::ErrorKind::IoError, "redis rpush timeout")))?;
        if push_res.is_err() {
            let mut g = self.queue_conn.lock().await;
            *g = None;
        }
        push_res
    }

    async fn record_change(
        &self,
        redis_cfg: &RedisConfig,
        signal: &LiveSignal,
    ) -> Result<(), redis::RedisError> {
        let mut conn = self.get_cache_conn(redis_cfg).await?;

        let stamp_ms = Utc::now().timestamp_millis().to_string();
        let pairs: Vec<(String, String)> = signal
            .logical_channels()
            .into_iter()
            .map(|ch| {
                (
                    redis_cfg.cache_key(&format!("live:changed-at:{ch}")),
                    stamp_ms.clone(),
                )
            })
            .collect();

        let res = tokio::time::timeout(Duration::from_secs(2), conn.mset::<_, _, ()>(&pairs))
            .await
            .map_err(|_| {
                redis::RedisError::from((redis::ErrorKind::IoError, "redis mset timeout"))
            })?;
        if res.is_err() {
            let mut g = self.cache_conn.lock().await;
            *g = None;
        }
        res
    }

    async fn broadcast_reverb(
        &self,
        reverb_cfg: &ReverbConfig,
        signal: &LiveSignal,
    ) -> Result<(), String> {
        let (Some(app_id), Some(app_key), Some(app_secret), Some(host)) = (
            reverb_cfg.app_id.as_deref(),
            reverb_cfg.app_key.as_deref(),
            reverb_cfg.app_secret.as_deref(),
            reverb_cfg.host.as_deref(),
        ) else {
            return Ok(());
        };
        if !reverb_cfg.scheme.eq_ignore_ascii_case("http") {
            return Err(format!(
                "unsupported REVERB_SCHEME '{}': internal Reverb publisher requires http",
                reverb_cfg.scheme
            ));
        }

        let data = signal
            .broadcast_json()
            .map_err(|e| format!("serialize live signal: {e}"))?;
        let channels = signal.presence_channels();
        let path = format!("/apps/{app_id}/events");

        for chunk in channels.chunks(MAX_CHANNELS_PER_TRIGGER) {
            let body = serde_json::json!({
                "name": "LiveSignal",
                "channels": chunk,
                "data": data,
            })
            .to_string();
            let timestamp = Utc::now().timestamp();
            let query = sign_pusher_query(&path, app_key, app_secret, timestamp, body.as_bytes())?;
            post_http_json(host, reverb_cfg.port, &path, &query, &body).await?;
        }
        Ok(())
    }
}

fn format_iso_seconds(dt: DateTime<Utc>) -> String {
    dt.format("%Y-%m-%dT%H:%M:%S+00:00").to_string()
}

pub(crate) fn format_iso_micros(dt: DateTime<Utc>) -> String {
    dt.format("%Y-%m-%dT%H:%M:%S%.6f+00:00").to_string()
}

fn sign_pusher_query(
    path: &str,
    app_key: &str,
    app_secret: &str,
    timestamp: i64,
    body: &[u8],
) -> Result<String, String> {
    let body_md5 = md5_hex(body);
    let unsigned_query = format!(
        "auth_key={app_key}&auth_timestamp={timestamp}&auth_version=1.0&body_md5={body_md5}"
    );
    let string_to_sign = format!("POST\n{path}\n{unsigned_query}");
    let mut mac = HmacSha256::new_from_slice(app_secret.as_bytes())
        .map_err(|e| format!("invalid reverb secret: {e}"))?;
    mac.update(string_to_sign.as_bytes());
    let sig = hex::encode(mac.finalize().into_bytes());
    Ok(format!("{unsigned_query}&auth_signature={sig}"))
}

async fn post_http_json(
    host: &str,
    port: u16,
    path: &str,
    query: &str,
    body: &str,
) -> Result<(), String> {
    let mut stream = tokio::time::timeout(Duration::from_secs(2), TcpStream::connect((host, port)))
        .await
        .map_err(|_| "reverb connect timeout".to_owned())?
        .map_err(|e| format!("reverb connect failed: {e}"))?;

    let req = format!(
        "POST {path}?{query} HTTP/1.1\r\nHost: {host}:{port}\r\nContent-Type: application/json\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{body}",
        body.len()
    );
    tokio::time::timeout(Duration::from_secs(5), async {
        stream
            .write_all(req.as_bytes())
            .await
            .map_err(|e| format!("reverb write failed: {e}"))?;
        let mut resp = [0u8; 256];
        let n = stream
            .read(&mut resp)
            .await
            .map_err(|e| format!("reverb read failed: {e}"))?;
        let head = String::from_utf8_lossy(&resp[..n]);
        if !head.starts_with("HTTP/1.1 2") && !head.starts_with("HTTP/1.0 2") {
            let line = head.lines().next().unwrap_or("empty response");
            return Err(format!("reverb returned non-2xx: {line}"));
        }
        Ok(())
    })
    .await
    .map_err(|_| "reverb request timeout".to_owned())?
}

/// Minimal RFC 1321 MD5 implementation for Pusher HTTP API `body_md5` signing without adding crates.
fn md5_hex(input: &[u8]) -> String {
    const S: [u32; 64] = [
        7, 12, 17, 22, 7, 12, 17, 22, 7, 12, 17, 22, 7, 12, 17, 22, 5, 9, 14, 20, 5, 9, 14, 20, 5,
        9, 14, 20, 5, 9, 14, 20, 4, 11, 16, 23, 4, 11, 16, 23, 4, 11, 16, 23, 4, 11, 16, 23, 6, 10,
        15, 21, 6, 10, 15, 21, 6, 10, 15, 21, 6, 10, 15, 21,
    ];
    const K: [u32; 64] = [
        0xd76aa478, 0xe8c7b756, 0x242070db, 0xc1bdceee, 0xf57c0faf, 0x4787c62a, 0xa8304613,
        0xfd469501, 0x698098d8, 0x8b44f7af, 0xffff5bb1, 0x895cd7be, 0x6b901122, 0xfd987193,
        0xa679438e, 0x49b40821, 0xf61e2562, 0xc040b340, 0x265e5a51, 0xe9b6c7aa, 0xd62f105d,
        0x02441453, 0xd8a1e681, 0xe7d3fbc8, 0x21e1cde6, 0xc33707d6, 0xf4d50d87, 0x455a14ed,
        0xa9e3e905, 0xfcefa3f8, 0x676f02d9, 0x8d2a4c8a, 0xfffa3942, 0x8771f681, 0x6d9d6122,
        0xfde5380c, 0xa4beea44, 0x4bdecfa9, 0xf6bb4b60, 0xbebfbc70, 0x289b7ec6, 0xeaa127fa,
        0xd4ef3085, 0x04881d05, 0xd9d4d039, 0xe6db99e5, 0x1fa27cf8, 0xc4ac5665, 0xf4292244,
        0x432aff97, 0xab9423a7, 0xfc93a039, 0x655b59c3, 0x8f0ccc92, 0xffeff47d, 0x85845dd1,
        0x6fa87e4f, 0xfe2ce6e0, 0xa3014314, 0x4e0811a1, 0xf7537e82, 0xbd3af235, 0x2ad7d2bb,
        0xeb86d391,
    ];

    let mut msg = input.to_vec();
    let bit_len = (input.len() as u64).wrapping_mul(8);
    msg.push(0x80);
    while msg.len() % 64 != 56 {
        msg.push(0);
    }
    msg.extend_from_slice(&bit_len.to_le_bytes());

    let mut a0: u32 = 0x6745_2301;
    let mut b0: u32 = 0xefcd_ab89;
    let mut c0: u32 = 0x98ba_dcfe;
    let mut d0: u32 = 0x1032_5476;

    for chunk in msg.as_chunks::<64>().0 {
        let mut m = [0u32; 16];
        for (i, word) in m.iter_mut().enumerate() {
            let offset = i * 4;
            *word = u32::from_le_bytes([
                chunk[offset],
                chunk[offset + 1],
                chunk[offset + 2],
                chunk[offset + 3],
            ]);
        }

        let (mut a, mut b, mut c, mut d) = (a0, b0, c0, d0);
        for i in 0..64 {
            let (f, g) = match i {
                0..=15 => ((b & c) | ((!b) & d), i),
                16..=31 => ((d & b) | ((!d) & c), (5 * i + 1) % 16),
                32..=47 => (b ^ c ^ d, (3 * i + 5) % 16),
                _ => (c ^ (b | (!d)), (7 * i) % 16),
            };
            let f = f.wrapping_add(a).wrapping_add(K[i]).wrapping_add(m[g]);
            a = d;
            d = c;
            c = b;
            b = b.wrapping_add(f.rotate_left(S[i]));
        }

        a0 = a0.wrapping_add(a);
        b0 = b0.wrapping_add(b);
        c0 = c0.wrapping_add(c);
        d0 = d0.wrapping_add(d);
    }

    let mut digest = [0u8; 16];
    digest[0..4].copy_from_slice(&a0.to_le_bytes());
    digest[4..8].copy_from_slice(&b0.to_le_bytes());
    digest[8..12].copy_from_slice(&c0.to_le_bytes());
    digest[12..16].copy_from_slice(&d0.to_le_bytes());
    hex::encode(digest)
}

/// Laravel's `ShouldBeUnique` lock of `DispatchNotifications`, which the PHP worker releases when the job starts.
const DISPATCH_NOTIFICATIONS_UNIQUE_LOCK: &str =
    "laravel_unique_job:Heptapod\\Jobs\\DispatchNotifications:";

/// Laravel's RedisQueue payload of `DispatchNotifications` (no continuation). The fixture
/// `tests/Fixtures/rust-engine-dispatch-notifications-job.json` pins it and the lock key; a Pest test
/// (`NotificationWakeTest`) runs that fixture on a real PHP worker.
fn dispatch_notifications_job_payload(job_uuid: &str) -> serde_json::Value {
    serde_json::json!({
        "uuid": job_uuid,
        "displayName": "Heptapod\\Jobs\\DispatchNotifications",
        "job": "Illuminate\\Queue\\CallQueuedHandler@call",
        "maxTries": null,
        "maxExceptions": null,
        "failOnTimeout": false,
        "backoff": null,
        "timeout": 60,
        "retryUntil": null,
        "data": {
            "commandName": "Heptapod\\Jobs\\DispatchNotifications",
            "command": "O:35:\"Heptapod\\Jobs\\DispatchNotifications\":2:{s:12:\"continuation\";b:0;s:5:\"queue\";s:13:\"notifications\";}"
        },
        "id": job_uuid,
        "attempts": 0
    })
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn dispatch_notifications_payload_matches_the_php_round_trip_fixture() {
        let fixture: serde_json::Value = serde_json::from_str(include_str!(
            "../../../../tests/Fixtures/rust-engine-dispatch-notifications-job.json"
        ))
        .expect("fixture is JSON");
        assert_eq!(
            dispatch_notifications_job_payload("00000000-0000-4000-8000-000000000000"),
            fixture["payload"]
        );
        assert_eq!(
            DISPATCH_NOTIFICATIONS_UNIQUE_LOCK,
            fixture["unique_lock_key"]
        );
    }

    #[test]
    fn md5_matches_rfc1321_vectors() {
        assert_eq!(md5_hex(b""), "d41d8cd98f00b204e9800998ecf8427e");
        assert_eq!(md5_hex(b"abc"), "900150983cd24fb0d6963f7d28e17f72");
        assert_eq!(
            md5_hex(b"message digest"),
            "f96b697d7cb7938d525a2f31aaf161d0"
        );
    }

    #[test]
    fn builds_presence_and_logical_channels() {
        let sig = LiveSignal::for_site(10, 7, Some(42), Utc::now());
        assert_eq!(sig.logical_channels(), vec!["instance", "client.7"]);
        assert_eq!(
            sig.presence_channels(),
            vec!["presence-instance", "presence-client.7"]
        );
    }
}
