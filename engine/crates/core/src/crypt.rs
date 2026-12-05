use aes::Aes256;
use base64::Engine;
use base64::engine::general_purpose::STANDARD;
use cbc::Decryptor;
use cbc::cipher::block_padding::Pkcs7;
use cbc::cipher::{BlockDecryptMut, KeyIvInit};
use hmac::{Hmac, Mac};
use serde::Deserialize;
use serde_json::Value;
use sha2::Sha256;
use subtle::ConstantTimeEq;

type Aes256CbcDec = Decryptor<Aes256>;
type HmacSha256 = Hmac<Sha256>;

#[derive(Debug, thiserror::Error)]
pub enum CryptError {
    #[error("invalid APP_KEY format: {0}")]
    InvalidKey(String),
    #[error("invalid encrypted payload: {0}")]
    InvalidPayload(String),
    #[error("MAC verification failed")]
    InvalidMac,
    #[error("decryption failed")]
    DecryptFailed,
    #[error("decrypted plaintext is not valid JSON: {0}")]
    InvalidJson(#[from] serde_json::Error),
}

#[derive(Deserialize)]
struct LaravelPayload {
    iv: String,
    value: String,
    mac: String,
}

#[derive(Clone)]
pub struct LaravelEncrypter {
    keys: Vec<[u8; 32]>,
}

impl std::fmt::Debug for LaravelEncrypter {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("LaravelEncrypter")
            .field("key_count", &self.keys.len())
            .finish()
    }
}

impl LaravelEncrypter {
    pub fn from_env_strings(
        app_key: &str,
        previous_keys: Option<&str>,
    ) -> Result<Self, CryptError> {
        let mut keys = vec![parse_laravel_key(app_key)?];
        if let Some(prev) = previous_keys {
            for part in prev.split(',').map(str::trim).filter(|s| !s.is_empty()) {
                keys.push(parse_laravel_key(part)?);
            }
        }
        Ok(Self { keys })
    }

    pub fn from_raw_keys(keys: Vec<[u8; 32]>) -> Result<Self, CryptError> {
        if keys.is_empty() {
            return Err(CryptError::InvalidKey("at least one key required".into()));
        }
        Ok(Self { keys })
    }

    /// Raw primary 32-byte key (used by crawl config/target HMAC fingerprints).
    pub fn primary_key(&self) -> &[u8; 32] {
        &self.keys[0]
    }

    /// Decrypts a Laravel `Crypt::encryptString` / `encrypted:array` payload (serialize = false).
    pub fn decrypt_string(&self, encoded: &str) -> Result<String, CryptError> {
        let json_bytes = STANDARD
            .decode(encoded.as_bytes())
            .map_err(|e| CryptError::InvalidPayload(e.to_string()))?;
        let payload: LaravelPayload = serde_json::from_slice(&json_bytes)
            .map_err(|e| CryptError::InvalidPayload(e.to_string()))?;

        let iv_bytes = STANDARD
            .decode(payload.iv.as_bytes())
            .map_err(|e| CryptError::InvalidPayload(e.to_string()))?;
        let iv: [u8; 16] = iv_bytes
            .try_into()
            .map_err(|_| CryptError::InvalidPayload("IV must be 16 bytes".into()))?;

        let ciphertext = STANDARD
            .decode(payload.value.as_bytes())
            .map_err(|e| CryptError::InvalidPayload(e.to_string()))?;
        let expected_mac = hex::decode(payload.mac.as_bytes())
            .map_err(|e| CryptError::InvalidPayload(e.to_string()))?;

        for key in &self.keys {
            let mut mac = HmacSha256::new_from_slice(key)
                .map_err(|_| CryptError::InvalidKey("HMAC key length".into()))?;
            mac.update(payload.iv.as_bytes());
            mac.update(payload.value.as_bytes());
            let computed = mac.finalize().into_bytes();

            if expected_mac.len() == computed.len()
                && bool::from(computed.as_slice().ct_eq(expected_mac.as_slice()))
            {
                let mut buf = ciphertext;
                let plaintext = Aes256CbcDec::new(key.into(), &iv.into())
                    .decrypt_padded_mut::<Pkcs7>(&mut buf)
                    .map_err(|_| CryptError::DecryptFailed)?;
                return String::from_utf8(plaintext.to_vec())
                    .map_err(|_| CryptError::DecryptFailed);
            }
        }

        Err(CryptError::InvalidMac)
    }

    /// Decrypts Laravel `'encrypted:array'` column into JSON Value.
    pub fn decrypt_json(&self, encoded: &str) -> Result<Value, CryptError> {
        let plaintext = self.decrypt_string(encoded)?;
        Ok(serde_json::from_str(&plaintext)?)
    }
}

fn parse_laravel_key(raw: &str) -> Result<[u8; 32], CryptError> {
    let trimmed = raw.trim();
    let bytes = if let Some(b64) = trimmed.strip_prefix("base64:") {
        STANDARD
            .decode(b64.as_bytes())
            .map_err(|e| CryptError::InvalidKey(e.to_string()))?
    } else {
        trimmed.as_bytes().to_vec()
    };
    bytes
        .try_into()
        .map_err(|_| CryptError::InvalidKey("key must decode to 32 bytes for AES-256-CBC".into()))
}

#[cfg(test)]
mod tests {
    use super::*;
    use cbc::Encryptor;
    use cbc::cipher::BlockEncryptMut;

    type Aes256CbcEnc = Encryptor<Aes256>;

    fn encrypt_laravel_string(key: &[u8; 32], iv: [u8; 16], plaintext: &str) -> String {
        let mut buf = vec![0u8; plaintext.len() + 16];
        buf[..plaintext.len()].copy_from_slice(plaintext.as_bytes());
        let ct = Aes256CbcEnc::new(key.into(), &iv.into())
            .encrypt_padded_mut::<Pkcs7>(&mut buf, plaintext.len())
            .unwrap();
        let iv_b64 = STANDARD.encode(iv);
        let val_b64 = STANDARD.encode(ct);
        let mut mac = HmacSha256::new_from_slice(key).unwrap();
        mac.update(iv_b64.as_bytes());
        mac.update(val_b64.as_bytes());
        let mac_hex = hex::encode(mac.finalize().into_bytes());
        let json = serde_json::json!({
            "iv": iv_b64,
            "value": val_b64,
            "mac": mac_hex,
            "tag": ""
        });
        STANDARD.encode(json.to_string().as_bytes())
    }

    #[test]
    fn decrypts_laravel_payload_and_supports_previous_keys() {
        let old_key = [1u8; 32];
        let new_key = [2u8; 32];
        let iv = [9u8; 16];
        let encoded = encrypt_laravel_string(&old_key, iv, r#"{"secret":"hunter2"}"#);

        let app_key = format!("base64:{}", STANDARD.encode(new_key));
        let prev = format!("base64:{}", STANDARD.encode(old_key));
        let enc = LaravelEncrypter::from_env_strings(&app_key, Some(&prev)).unwrap();
        let val = enc.decrypt_json(&encoded).unwrap();
        assert_eq!(val["secret"], "hunter2");
    }

    #[test]
    fn rejects_tampered_mac() {
        let key = [3u8; 32];
        let encoded = encrypt_laravel_string(&key, [4u8; 16], r#"{"a":1}"#);
        let enc = LaravelEncrypter::from_raw_keys(vec![[5u8; 32]]).unwrap();
        assert!(matches!(
            enc.decrypt_string(&encoded),
            Err(CryptError::InvalidMac)
        ));
    }

    #[test]
    fn decrypts_real_php_illuminate_encrypter_ciphertext() {
        // Generated by PHP 8.5 Illuminate\Encryption\Encrypter(str_repeat("A", 32), "aes-256-cbc")->encryptString(...)
        let encoded = "eyJpdiI6IkM2b0hucUVJOE5taC9Cc29lRTR1RWc9PSIsInZhbHVlIjoiWDFFd21zeCswS0l0WXFZTmJmU0t5TWdPa1JjVU15UmhJaEpRUzVpN21kN0hiWk5qNzFCQVpWK0t0U3hWdFhNR2h3cG8xOUdySGxTVklIMXBiTkVaM3NXMU9kSTZHb0ZJRmZ0WWsvanorM1k9IiwibWFjIjoiMDI3YjgyZWVhOGRjZDc2OWFlZGUxMjY2ODAzYzg5ZTg5MzcwMWM5NWI4NmZmZGEwYzk5NDM3ZjNkMTFhZGE5OCIsInRhZyI6IiJ9";
        let enc =
            LaravelEncrypter::from_env_strings("AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA", None).unwrap();
        let val = enc.decrypt_json(encoded).unwrap();
        assert_eq!(val["token"], "abc123");
        assert_eq!(val["headers"][0]["name"], "X-Test");
        assert_eq!(val["headers"][0]["value"], "s3cr3t");
    }
}
