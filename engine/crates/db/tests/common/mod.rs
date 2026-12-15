use heptapod_db::DbConfig;
use sqlx::PgPool;

/// A pool on `heptapod_test`, migrated by PHP; `TEST_DB_*` overrides the dev stack's defaults.
pub async fn test_pool() -> PgPool {
    let cfg = DbConfig {
        host: std::env::var("TEST_DB_HOST").unwrap_or_else(|_| "postgres".to_owned()),
        port: std::env::var("TEST_DB_PORT")
            .ok()
            .and_then(|v| v.parse().ok())
            .unwrap_or(5432),
        database: std::env::var("TEST_DB_DATABASE").unwrap_or_else(|_| "heptapod_test".to_owned()),
        username: std::env::var("TEST_DB_USERNAME").unwrap_or_else(|_| "heptapod".to_owned()),
        password: std::env::var("TEST_DB_PASSWORD").unwrap_or_else(|_| "secret".to_owned()),
        sslmode: "disable".to_owned(),
        statement_timeout: "30s".to_owned(),
        pool_max_connections: 4,
    };
    cfg.connect_pool()
        .await
        .expect("postgres heptapod_test unreachable")
}
