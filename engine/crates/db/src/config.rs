use std::env;
use std::time::Duration;

use heptapod_core::{CheckKey, LaravelEncrypter};
use sqlx::PgPool;
use sqlx::postgres::{PgConnectOptions, PgPoolOptions, PgSslMode};

use crate::error::DbError;

/// Checks hold a pool connection only for their SQL statements, never during HTTP, so the pool does not scale with
/// check concurrency: a few connections serve every check.
const DEFAULT_POOL_MAX_CONNECTIONS: u32 = 6;
/// The wake listener holds one connection for good; enabled maintenance holds its advisory lock on a second and
/// works on a third, which leaves at least one for checks.
const MIN_POOL_MAX_CONNECTIONS: u32 = 4;

#[derive(Debug, Clone)]
pub struct DbConfig {
    pub host: String,
    pub port: u16,
    pub database: String,
    pub username: String,
    pub password: String,
    pub sslmode: String,
    pub statement_timeout: String,
    pub pool_max_connections: u32,
}

impl DbConfig {
    pub fn from_env() -> Result<Self, DbError> {
        Self::from_lookup(|k| env::var(k).ok())
    }

    pub fn from_lookup<F>(lookup: F) -> Result<Self, DbError>
    where
        F: Fn(&str) -> Option<String>,
    {
        let host = non_empty(lookup("DB_HOST")).unwrap_or_else(|| "127.0.0.1".to_owned());
        let port = parse_u16("DB_PORT", lookup("DB_PORT"), 5432)?;
        let database = non_empty(lookup("DB_DATABASE")).unwrap_or_else(|| "heptapod".to_owned());
        let username = non_empty(lookup("DB_USERNAME")).unwrap_or_else(|| "heptapod".to_owned());
        let password = lookup("DB_PASSWORD").unwrap_or_default();
        let sslmode = non_empty(lookup("DB_SSLMODE")).unwrap_or_else(|| "prefer".to_owned());
        let statement_timeout = non_empty(lookup("DB_BACKGROUND_STATEMENT_TIMEOUT"))
            .unwrap_or_else(|| "120s".to_owned());
        let pool_max_connections = match non_empty(lookup("HEPTAPOD_ENGINE_DB_POOL_MAX")) {
            None => DEFAULT_POOL_MAX_CONNECTIONS,
            Some(v) => v
                .parse::<u32>()
                .ok()
                .filter(|n| *n >= MIN_POOL_MAX_CONNECTIONS)
                .ok_or_else(|| {
                    DbError::Config(format!(
                        "invalid HEPTAPOD_ENGINE_DB_POOL_MAX: {v} (a whole number of at least {MIN_POOL_MAX_CONNECTIONS})"
                    ))
                })?,
        };

        Ok(Self {
            host,
            port,
            database,
            username,
            password,
            sslmode,
            statement_timeout,
            pool_max_connections,
        })
    }

    pub fn connect_options(&self) -> Result<PgConnectOptions, DbError> {
        let ssl_mode = match self.sslmode.to_ascii_lowercase().as_str() {
            "disable" => PgSslMode::Disable,
            "allow" => PgSslMode::Allow,
            "prefer" => PgSslMode::Prefer,
            "require" => PgSslMode::Require,
            "verify-ca" => PgSslMode::VerifyCa,
            "verify-full" => PgSslMode::VerifyFull,
            other => {
                return Err(DbError::Config(format!(
                    "unsupported DB_SSLMODE value: {other}"
                )));
            }
        };

        // Match config/database.php: disable JIT and keep UTC + public search_path.
        let mut opts = PgConnectOptions::new()
            .host(&self.host)
            .port(self.port)
            .database(&self.database)
            .username(&self.username)
            .password(&self.password)
            .ssl_mode(ssl_mode)
            .options([
                ("jit", "off"),
                ("search_path", "public"),
                ("TimeZone", "UTC"),
                ("statement_timeout", self.statement_timeout.as_str()),
            ]);

        opts = opts.application_name("heptapod-rust-engine");
        Ok(opts)
    }

    pub async fn connect_pool(&self) -> Result<PgPool, DbError> {
        let opts = self.connect_options()?;
        let pool = PgPoolOptions::new()
            .max_connections(self.pool_max_connections)
            .acquire_timeout(Duration::from_secs(15))
            .connect_with(opts)
            .await?;
        Ok(pool)
    }
}

#[derive(Debug, Clone)]
pub struct RedisConfig {
    pub host: String,
    pub port: u16,
    pub username: Option<String>,
    pub password: Option<String>,
    pub db: i64,
    pub cache_db: i64,
    pub redis_prefix: String,
    pub cache_prefix: String,
}

impl RedisConfig {
    pub fn from_lookup<F>(lookup: &F) -> Result<Self, DbError>
    where
        F: Fn(&str) -> Option<String>,
    {
        let app_name = non_empty(lookup("APP_NAME")).unwrap_or_else(|| "laravel".to_owned());
        let app_slug = slugify_app_name(&app_name);

        let host = non_empty(lookup("REDIS_HOST")).unwrap_or_else(|| "127.0.0.1".to_owned());
        let port = parse_u16("REDIS_PORT", lookup("REDIS_PORT"), 6379)?;
        let username = nullable_env(lookup("REDIS_USERNAME"));
        let password = nullable_env(lookup("REDIS_PASSWORD"));
        let db = parse_i64("REDIS_DB", lookup("REDIS_DB"), 0)?;
        let cache_db = parse_i64("REDIS_CACHE_DB", lookup("REDIS_CACHE_DB"), 1)?;
        let redis_prefix =
            non_empty(lookup("REDIS_PREFIX")).unwrap_or_else(|| format!("{app_slug}-database-"));
        let cache_prefix =
            non_empty(lookup("CACHE_PREFIX")).unwrap_or_else(|| format!("{app_slug}-cache-"));

        Ok(Self {
            host,
            port,
            username,
            password,
            db,
            cache_db,
            redis_prefix,
            cache_prefix,
        })
    }

    pub fn cache_connection_info(&self) -> redis::ConnectionInfo {
        self.connection_info(self.cache_db)
    }

    pub fn cache_key(&self, key: &str) -> String {
        format!("{}{}{}", self.redis_prefix, self.cache_prefix, key)
    }

    pub fn queue_connection_info(&self) -> redis::ConnectionInfo {
        self.connection_info(self.db)
    }

    fn connection_info(&self, db: i64) -> redis::ConnectionInfo {
        let mut settings = redis::RedisConnectionInfo::default()
            .set_db(db)
            .set_protocol(redis::ProtocolVersion::RESP2);
        if let Some(username) = &self.username {
            settings = settings.set_username(username);
        }
        if let Some(password) = &self.password {
            settings = settings.set_password(password);
        }
        redis::IntoConnectionInfo::into_connection_info(redis::ConnectionAddr::Tcp(
            self.host.clone(),
            self.port,
        ))
        .expect("a TCP address converts to connection info")
        .set_redis_settings(settings)
    }

    pub fn queue_key(&self, queue: &str) -> String {
        format!("{}queues:{queue}", self.redis_prefix)
    }
}

#[derive(Debug, Clone)]
pub struct ReverbConfig {
    pub broadcast_connection: String,
    pub app_id: Option<String>,
    pub app_key: Option<String>,
    pub app_secret: Option<String>,
    pub host: Option<String>,
    pub port: u16,
    pub scheme: String,
}

impl ReverbConfig {
    pub fn from_lookup<F>(lookup: &F) -> Result<Self, DbError>
    where
        F: Fn(&str) -> Option<String>,
    {
        let broadcast_connection =
            non_empty(lookup("BROADCAST_CONNECTION")).unwrap_or_else(|| "null".to_owned());
        let app_id = nullable_env(lookup("REVERB_APP_ID"));
        let app_key = nullable_env(lookup("REVERB_APP_KEY"));
        let app_secret = nullable_env(lookup("REVERB_APP_SECRET"));
        let host = nullable_env(lookup("REVERB_HOST"));
        let port = parse_u16("REVERB_PORT", lookup("REVERB_PORT"), 443)?;
        let scheme = non_empty(lookup("REVERB_SCHEME")).unwrap_or_else(|| "https".to_owned());

        Ok(Self {
            broadcast_connection,
            app_id,
            app_key,
            app_secret,
            host,
            port,
            scheme,
        })
    }

    pub fn is_enabled(&self) -> bool {
        self.broadcast_connection == "reverb"
            && self.app_id.is_some()
            && self.app_key.is_some()
            && self.app_secret.is_some()
            && self.host.is_some()
    }
}

#[derive(Clone)]
pub struct EngineEnv {
    pub db: DbConfig,
    pub redis: RedisConfig,
    pub reverb: ReverbConfig,
    pub app_key: String,
    pub app_previous_keys: Option<String>,
    pub heptapod_version: String,
    pub rust_engine_check_types: Vec<CheckKey>,
    pub raw_retention_days: i64,
    pub attempt_retention_days: i64,
    pub hourly_rollup_retention_days: i64,
    pub daily_rollup_retention_days: i64,
    pub history_retention_days: i64,
    pub failed_job_retention_days: i64,
    pub hourly_rollup_deletion_enabled: bool,
    pub certificate_health_ca_file: Option<String>,
    pub uptime_max_response_bytes: usize,
    pub browser_enabled: bool,
    pub mail_delivery_enabled: bool,
    pub lighthouse_url: Option<String>,
    pub lighthouse_proxy_control_url: Option<String>,
    pub crawl_timeout_seconds: Option<i64>,
}

impl std::fmt::Debug for EngineEnv {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("EngineEnv")
            .field("db_host", &self.db.host)
            .field("db_port", &self.db.port)
            .field("db_database", &self.db.database)
            .field("redis_host", &self.redis.host)
            .field("redis_port", &self.redis.port)
            .field("heptapod_version", &self.heptapod_version)
            .field("rust_engine_check_types", &self.rust_engine_check_types)
            .field("raw_retention_days", &self.raw_retention_days)
            .field("uptime_max_response_bytes", &self.uptime_max_response_bytes)
            .field("browser_enabled", &self.browser_enabled)
            .finish()
    }
}

impl EngineEnv {
    pub fn from_env() -> Result<Self, DbError> {
        Self::from_lookup(|k| env::var(k).ok())
    }

    pub fn from_lookup<F>(lookup: F) -> Result<Self, DbError>
    where
        F: Fn(&str) -> Option<String>,
    {
        let db = DbConfig::from_lookup(&lookup)?;
        let redis = RedisConfig::from_lookup(&lookup)?;
        let reverb = ReverbConfig::from_lookup(&lookup)?;

        let app_key = lookup("APP_KEY")
            .filter(|v| !v.is_empty())
            .ok_or_else(|| DbError::Config("APP_KEY is required".to_owned()))?;
        let app_previous_keys = lookup("APP_PREVIOUS_KEYS").filter(|v| {
            !v.is_empty()
                && !v.eq_ignore_ascii_case("null")
                && !v.eq_ignore_ascii_case("(null)")
                && !v.eq_ignore_ascii_case("empty")
                && !v.eq_ignore_ascii_case("(empty)")
        });
        let heptapod_version =
            non_empty(lookup("HEPTAPOD_VERSION")).unwrap_or_else(|| "unknown".to_owned());

        let rust_engine_check_types =
            parse_check_types(lookup("HEPTAPOD_RUST_ENGINE_CHECK_TYPES"))?;

        let raw_retention_days = parse_i64(
            "MONITORING_RAW_RETENTION_DAYS",
            lookup("MONITORING_RAW_RETENTION_DAYS"),
            30,
        )?;
        let attempt_retention_days = parse_i64(
            "MONITORING_ATTEMPT_RETENTION_DAYS",
            lookup("MONITORING_ATTEMPT_RETENTION_DAYS"),
            7,
        )?;
        let hourly_rollup_retention_days = parse_i64(
            "MONITORING_HOURLY_ROLLUP_RETENTION_DAYS",
            lookup("MONITORING_HOURLY_ROLLUP_RETENTION_DAYS"),
            92,
        )?;
        let daily_rollup_retention_days = parse_i64(
            "MONITORING_DAILY_ROLLUP_RETENTION_DAYS",
            lookup("MONITORING_DAILY_ROLLUP_RETENTION_DAYS"),
            730,
        )?;
        let history_retention_days = parse_i64(
            "MONITORING_HISTORY_RETENTION_DAYS",
            lookup("MONITORING_HISTORY_RETENTION_DAYS"),
            365,
        )?;
        let failed_job_retention_days = parse_i64(
            "MONITORING_FAILED_JOB_RETENTION_DAYS",
            lookup("MONITORING_FAILED_JOB_RETENTION_DAYS"),
            7,
        )?;
        let hourly_rollup_deletion_enabled = parse_bool(
            "MONITORING_HOURLY_ROLLUP_DELETION_ENABLED",
            lookup("MONITORING_HOURLY_ROLLUP_DELETION_ENABLED"),
            false,
        )?;
        for (name, val) in [
            ("MONITORING_RAW_RETENTION_DAYS", raw_retention_days),
            ("MONITORING_ATTEMPT_RETENTION_DAYS", attempt_retention_days),
            (
                "MONITORING_HOURLY_ROLLUP_RETENTION_DAYS",
                hourly_rollup_retention_days,
            ),
            (
                "MONITORING_DAILY_ROLLUP_RETENTION_DAYS",
                daily_rollup_retention_days,
            ),
            ("MONITORING_HISTORY_RETENTION_DAYS", history_retention_days),
            (
                "MONITORING_FAILED_JOB_RETENTION_DAYS",
                failed_job_retention_days,
            ),
        ] {
            if val < 1 {
                return Err(DbError::Config(format!("{name} must be positive")));
            }
        }

        let certificate_health_ca_file = nullable_env(lookup("CERTIFICATE_HEALTH_CA_FILE"));
        let uptime_max_response_bytes = parse_usize(
            "UPTIME_MAX_RESPONSE_BYTES",
            lookup("UPTIME_MAX_RESPONSE_BYTES"),
            10_485_760,
        )?;
        // config/heptapod.php reads a set but empty (or null) value as off; the engine must agree, it decides whether
        // Lighthouse checks are claimed.
        let browser_raw = lookup("HEPTAPOD_BROWSER_ENABLED");
        let browser_enabled = match browser_raw.as_deref().map(str::trim) {
            Some(v) if v.is_empty() || v.eq_ignore_ascii_case("null") => false,
            _ => parse_bool("HEPTAPOD_BROWSER_ENABLED", browser_raw, true)?,
        };
        // config/heptapod.php `features.mail_delivery`: a hard off below the Owner toggle.
        let mail_delivery_enabled = parse_bool(
            "HEPTAPOD_MAIL_DELIVERY_ENABLED",
            lookup("HEPTAPOD_MAIL_DELIVERY_ENABLED"),
            false,
        )?;
        let lighthouse_url = if browser_enabled {
            Some(
                nullable_env(lookup("HEPTAPOD_LIGHTHOUSE_URL"))
                    .or_else(|| nullable_env(lookup("LIGHTHOUSE_URL")))
                    .unwrap_or_else(|| "http://lighthouse:3000".to_owned()),
            )
        } else {
            None
        };
        let lighthouse_proxy_control_url =
            nullable_env(lookup("HEPTAPOD_LIGHTHOUSE_PROXY_CONTROL_URL"));
        let crawl_timeout_seconds = match nullable_env(lookup("HEPTAPOD_CRAWL_TIMEOUT_SECONDS")) {
            Some(raw) => {
                let parsed = raw.parse::<i64>().map_err(|_| {
                    DbError::Config(format!(
                        "invalid HEPTAPOD_CRAWL_TIMEOUT_SECONDS value: {raw}"
                    ))
                })?;
                Some(parsed.clamp(1, 1200))
            }
            None => None,
        };

        Ok(Self {
            db,
            redis,
            reverb,
            app_key,
            app_previous_keys,
            heptapod_version,
            rust_engine_check_types,
            raw_retention_days,
            attempt_retention_days,
            hourly_rollup_retention_days,
            daily_rollup_retention_days,
            history_retention_days,
            failed_job_retention_days,
            hourly_rollup_deletion_enabled,
            certificate_health_ca_file,
            uptime_max_response_bytes,
            browser_enabled,
            mail_delivery_enabled,
            lighthouse_url,
            lighthouse_proxy_control_url,
            crawl_timeout_seconds,
        })
    }

    pub fn encrypter(&self) -> Result<LaravelEncrypter, DbError> {
        Ok(LaravelEncrypter::from_env_strings(
            &self.app_key,
            self.app_previous_keys.as_deref(),
        )?)
    }
}

fn non_empty(val: Option<String>) -> Option<String> {
    val.map(|s| s.trim().to_owned()).filter(|s| !s.is_empty())
}

fn nullable_env(val: Option<String>) -> Option<String> {
    non_empty(val).filter(|s| !s.eq_ignore_ascii_case("null"))
}

fn parse_u16(name: &str, raw: Option<String>, default: u16) -> Result<u16, DbError> {
    match non_empty(raw) {
        Some(v) => v
            .parse::<u16>()
            .map_err(|_| DbError::Config(format!("invalid {name}: {v}"))),
        None => Ok(default),
    }
}

fn parse_i64(name: &str, raw: Option<String>, default: i64) -> Result<i64, DbError> {
    match non_empty(raw) {
        Some(v) => v
            .parse::<i64>()
            .map_err(|_| DbError::Config(format!("invalid {name}: {v}"))),
        None => Ok(default),
    }
}

fn parse_usize(name: &str, raw: Option<String>, default: usize) -> Result<usize, DbError> {
    match non_empty(raw) {
        Some(v) => v
            .parse::<usize>()
            .map_err(|_| DbError::Config(format!("invalid {name}: {v}"))),
        None => Ok(default),
    }
}

fn parse_bool(name: &str, raw: Option<String>, default: bool) -> Result<bool, DbError> {
    match non_empty(raw) {
        None => Ok(default),
        Some(v) => match v.to_ascii_lowercase().as_str() {
            "1" | "true" | "yes" | "on" => Ok(true),
            "0" | "false" | "no" | "off" => Ok(false),
            _ => Err(DbError::Config(format!("invalid boolean {name}: {v}"))),
        },
    }
}

pub fn parse_check_types(raw: Option<String>) -> Result<Vec<CheckKey>, DbError> {
    let Some(list) = nullable_env(raw) else {
        return Ok(Vec::new());
    };
    let mut out = Vec::new();
    for part in list.split(',').map(str::trim).filter(|s| !s.is_empty()) {
        let key: CheckKey = part.parse().map_err(|_| {
            DbError::Config(format!(
                "unknown check type in HEPTAPOD_RUST_ENGINE_CHECK_TYPES: {part}"
            ))
        })?;
        if !out.contains(&key) {
            out.push(key);
        }
    }
    Ok(out)
}

fn slugify_app_name(name: &str) -> String {
    let mut slug = String::with_capacity(name.len());
    let mut prev_dash = false;
    for ch in name.chars() {
        if ch.is_ascii_alphanumeric() {
            slug.push(ch.to_ascii_lowercase());
            prev_dash = false;
        } else if !prev_dash && !slug.is_empty() {
            slug.push('-');
            prev_dash = true;
        }
    }
    while slug.ends_with('-') {
        slug.pop();
    }
    slug
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::collections::HashMap;

    #[test]
    fn parses_engine_env_defaults_and_overrides() {
        let mut vars = HashMap::new();
        vars.insert(
            "APP_KEY",
            "base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=",
        );
        vars.insert("APP_NAME", "Heptapod");
        vars.insert("DB_HOST", "postgres");
        vars.insert("DB_PORT", "5432");
        vars.insert("REDIS_HOST", "redis");
        vars.insert("REDIS_PASSWORD", "null");
        vars.insert(
            "HEPTAPOD_RUST_ENGINE_CHECK_TYPES",
            "uptime, performance, uptime",
        );
        vars.insert("REVERB_HOST", "reverb");
        vars.insert("REVERB_PORT", "8080");
        vars.insert("REVERB_SCHEME", "http");
        vars.insert("BROADCAST_CONNECTION", "reverb");
        vars.insert("REVERB_APP_ID", "app-id");
        vars.insert("REVERB_APP_KEY", "app-key");
        vars.insert("REVERB_APP_SECRET", "app-secret");

        let env = EngineEnv::from_lookup(|k| vars.get(k).map(|v| (*v).to_owned())).unwrap();
        assert_eq!(env.db.host, "postgres");
        assert_eq!(env.redis.password, None);
        assert_eq!(
            env.redis.cache_key("live:changed-at:instance"),
            "heptapod-database-heptapod-cache-live:changed-at:instance"
        );
        assert_eq!(
            env.rust_engine_check_types,
            vec![CheckKey::Uptime, CheckKey::Performance]
        );
        assert!(env.reverb.is_enabled());
        assert!(env.encrypter().is_ok());
    }

    #[test]
    fn sizes_the_pool_from_its_own_key_not_from_check_concurrency() {
        let pool_max = |vars: &[(&str, &str)]| {
            let vars: HashMap<&str, &str> = vars.iter().copied().collect();
            DbConfig::from_lookup(|k| vars.get(k).map(|v| (*v).to_owned()))
                .map(|db| db.pool_max_connections)
        };
        let production_concurrency = [
            ("HEPTAPOD_FAST_CONCURRENCY", "16"),
            ("HEPTAPOD_CRAWL_CONCURRENCY", "1"),
            ("HEPTAPOD_BROWSER_CONCURRENCY", "1"),
        ];

        assert_eq!(pool_max(&production_concurrency).unwrap(), 6);
        assert_eq!(
            pool_max(&[("HEPTAPOD_ENGINE_DB_POOL_MAX", "10")]).unwrap(),
            10
        );
        assert_eq!(
            pool_max(&[("HEPTAPOD_ENGINE_DB_POOL_MAX", "4")]).unwrap(),
            4
        );
        for invalid in ["3", "0", "-1", "six"] {
            assert!(
                matches!(
                    pool_max(&[("HEPTAPOD_ENGINE_DB_POOL_MAX", invalid)]),
                    Err(DbError::Config(_))
                ),
                "{invalid} must be refused"
            );
        }
    }

    /// config/heptapod.php: `filter_var('', FILTER_VALIDATE_BOOLEAN)` is false, so a set but empty value turns the
    /// browser, and with it Lighthouse, off.
    #[test]
    fn reads_a_set_but_empty_browser_flag_as_off() {
        let browser_enabled = |value: Option<&str>| {
            let mut vars = HashMap::from([(
                "APP_KEY",
                "base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=",
            )]);
            if let Some(value) = value {
                vars.insert("HEPTAPOD_BROWSER_ENABLED", value);
            }
            EngineEnv::from_lookup(|k| vars.get(k).map(|v| (*v).to_owned()))
                .unwrap()
                .browser_enabled
        };
        assert!(browser_enabled(None));
        assert!(browser_enabled(Some("true")));
        for off in ["", " ", "null", "false", "0"] {
            assert!(!browser_enabled(Some(off)), "{off:?}");
        }
    }

    #[test]
    fn rejects_unknown_check_type() {
        let res = parse_check_types(Some("uptime,nonexistent".to_owned()));
        assert!(matches!(res, Err(DbError::Config(_))));
    }
}
