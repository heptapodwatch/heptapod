//! PHP `CheckRegistry::availability()` per check type: a type that cannot run now is never claimed, an attempt that
//! starts or records while it is unavailable ends as `skipped/check_unavailable` (`Check::isActive()`), and the engine
//! keeps advertising the type.

use heptapod_core::{CheckKey, LaravelEncrypter};
use sqlx::PgConnection;

use crate::error::DbError;

#[derive(Debug, Clone)]
pub struct CheckTypeAvailability {
    /// `None` while `HEPTAPOD_MAIL_DELIVERY_ENABLED` is off; the encrypter reads the relay secret.
    mail_delivery: Option<LaravelEncrypter>,
    /// `HEPTAPOD_BROWSER_ENABLED`.
    browser_enabled: bool,
}

/// The environment defaults: mail delivery off, the browser on.
impl Default for CheckTypeAvailability {
    fn default() -> Self {
        Self {
            mail_delivery: None,
            browser_enabled: true,
        }
    }
}

impl CheckTypeAvailability {
    pub fn new(
        mail_delivery_enabled: bool,
        browser_enabled: bool,
        encrypter: &LaravelEncrypter,
    ) -> Self {
        Self {
            mail_delivery: mail_delivery_enabled.then(|| encrypter.clone()),
            browser_enabled,
        }
    }

    pub async fn is_available(
        &self,
        conn: &mut PgConnection,
        check_type: CheckKey,
    ) -> Result<bool, DbError> {
        match check_type {
            CheckKey::MailDelivery => match &self.mail_delivery {
                None => Ok(false),
                Some(encrypter) => mail_delivery_ready(conn, encrypter).await,
            },
            CheckKey::Lighthouse => Ok(lighthouse_available(self.browser_enabled)),
            _ => Ok(true),
        }
    }

    pub async fn available_types(
        &self,
        conn: &mut PgConnection,
        check_types: &[CheckKey],
    ) -> Result<Vec<CheckKey>, DbError> {
        let mut available = Vec::with_capacity(check_types.len());
        for &check_type in check_types {
            if self.is_available(&mut *conn, check_type).await? {
                available.push(check_type);
            }
        }
        Ok(available)
    }
}

/// `LighthouseCheck::availability()`: Lighthouse checks run only while the browser services are enabled.
const fn lighthouse_available(browser_enabled: bool) -> bool {
    browser_enabled
}

/// `MailDeliveryCheck::availability()` once the environment allows it: the Owner switched it on, and the instance has a
/// canary address and a relay secret that decrypts to a string with APP_KEY (`CanaryMailRelaySecret::current()`).
async fn mail_delivery_ready(
    conn: &mut PgConnection,
    encrypter: &LaravelEncrypter,
) -> Result<bool, DbError> {
    let (switched_on, secret): (bool, Option<String>) = sqlx::query_as(
        r#"
        SELECT EXISTS (SELECT 1 FROM settings WHERE "group" = 'features' AND name = 'mail_delivery' AND payload::jsonb = 'true'::jsonb)
                   AND EXISTS (SELECT 1 FROM settings WHERE "group" = 'instance' AND name = 'canary_mail_address' AND payload::jsonb <> 'null'::jsonb),
               (SELECT payload::jsonb #>> '{}' FROM settings
                WHERE "group" = 'canary_mail_relay' AND name = 'secret' AND jsonb_typeof(payload::jsonb) = 'string')
        "#,
    )
    .fetch_one(conn)
    .await?;
    // PHP throws on a secret it cannot decrypt (APP_KEY rotated without it in APP_PREVIOUS_KEYS); the relay then cannot
    // authenticate, so the engine treats it as not set up.
    Ok(switched_on
        && secret
            .and_then(|payload| encrypter.decrypt_string(&payload).ok())
            .is_some_and(|plaintext| is_serialized_php_string(&plaintext)))
}

/// Spatie's `Crypto::encrypt()` serializes the value; only a PHP string (`s:<bytes>:"…";`) counts as a secret.
fn is_serialized_php_string(serialized: &str) -> bool {
    serialized
        .strip_prefix("s:")
        .and_then(|rest| rest.split_once(":\""))
        .and_then(|(length, rest)| Some((length.parse::<usize>().ok()?, rest)))
        .is_some_and(|(length, rest)| rest.len() == length + 2 && rest.ends_with("\";"))
}
