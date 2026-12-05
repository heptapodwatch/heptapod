use heptapod_core::CryptError;
use thiserror::Error;

#[derive(Debug, Error)]
pub enum DbError {
    #[error("database error: {0}")]
    Sqlx(#[from] sqlx::Error),

    #[error("redis error: {0}")]
    Redis(#[from] redis::RedisError),

    #[error("decryption error: {0}")]
    Crypt(#[from] CryptError),

    #[error("json error: {0}")]
    Json(#[from] serde_json::Error),

    #[error("configuration error: {0}")]
    Config(String),

    #[error("invalid argument: {0}")]
    InvalidArgument(String),

    #[error("database invariant violated: {0}")]
    Invariant(String),

    #[error("check run cancelled or lease lost")]
    Cancelled,

    #[error(
        "history window {window} reached its {limit} observation limit; refusing incomplete history"
    )]
    HistoryOverflow { window: i32, limit: i64 },
}

impl DbError {
    /// Returns true if the underlying PostgreSQL error is a deadlock (`40P01`).
    pub fn is_deadlock(&self) -> bool {
        match self {
            Self::Sqlx(sqlx::Error::Database(db_err)) => db_err.code().as_deref() == Some("40P01"),
            _ => false,
        }
    }
}
