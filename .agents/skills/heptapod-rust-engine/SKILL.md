---
name: heptapod-rust-engine
description: Project-specific rules, clippy lints, SSRF invariants, DB recording contracts, and verification commands for the Heptapod Rust engine in engine/.
---

# Heptapod Rust Engine — Build, Code & Verification Rules

## 1. Quality & Clippy Gate

Run every check with the pinned `Cargo.lock` before committing:

```bash
cargo fmt --all -- --check
cargo clippy --locked --workspace --all-targets -- -D warnings
cargo test --locked --workspace
```

When running without a host Rust toolchain, execute those commands inside the pinned `rust:alpine` image used in `.github/workflows/ci.yml`. Integration tests in `heptapod-db` require a Laravel-migrated Postgres database (`TEST_DB_HOST`, `TEST_DB_DATABASE`, `TEST_DB_USERNAME`, `TEST_DB_PASSWORD`) and fail loudly if unavailable.

- No `.unwrap()` or `.expect()` in non-test production code.
- Use `thiserror` in library crates (`core`, `http`, `db`, `checks`); `anyhow` only in `crates/engine`.
- Fail loud: no silent fallbacks or swallowed errors.
- Keep `Cargo.lock` tracked and build with `--locked`.
- Comments only for a non-obvious *why*.

## 2. Architecture & Schema Contracts

- **Zero schema changes**: Laravel migrations are the sole owner of the Postgres schema. Rust never runs DDL migrations outside daily `check_runs_YYYY_MM_DD` partition maintenance (disabled by default via `HEPTAPOD_RUST_ENGINE_ENABLE_MAINTENANCE=false`).
- **Ownership & liveness**:
  - The engine claims and runs every check type; `--types` narrows a manual run. PHP never executes checks in production: `ClaimService::runNow()` only claims (queued lease) and wakes the engine via `pg_notify('heptapod_engine_wake')`. PHP has no check execution at all: tests and the review seeders record synthetic engine-shaped outcomes through the test recorder (`tests/Support/Recording`, `ReviewOutcomes`, `tests/Support/EngineRuns.php`), which mirrors `crates/db/src/recorder.rs`. A recording rule production must run goes into the engine; a rule both share is a SQL function both call (Laravel migration `add_recording_side_effect_functions`).
  - Heartbeats (`rust-engine:<type>:<host>:<pid>` in `dispatcher_heartbeats`) are the dispatcher health System health reads (`DispatcherHeartbeat::newestSeenAt()`).
  - `scheduler_watch.rs` replaces the old PHP dispatcher's fallback: while the scheduler tick (>600 s) or the last evaluation (>900 s) is stale, the engine runs `php artisan heptapod:evaluate-system-issues --fallback` (at most every 5 min). Issue and mail logic stay in PHP; never port them.
  - Notifications: PHP decides, the engine sends (`crates/engine/src/notify.rs`). A wake flag (`heptapod:notifications:wake` in the cache store, set by PHP's `DeliveryHandOff::wake()` and by the engine after it records an event or an outcome) runs `php artisan heptapod:dispatch-notifications --once` through `php::run_artisan` (one PHP subprocess at a time). The engine takes each approved `deliveries.send_payload` once (`heptapod_db::deliveries`), builds it with `heptapod-notify` and writes `send_outcome` fenced by the claim token; PHP's `CompleteEngineOutcomes` completes it. Routing, send-time rules, mail models and completion stay in PHP; never port them. System alerts never reach the engine.
  - `HEPTAPOD_ENGINE_DISPATCH=false` (dev stacks via `scripts/dev-up.sh` only) heartbeats without claiming; the engine ignores it when `APP_ENV=production`.
- **Exact DB invariants**:
  - `check_runs` insert MUST happen before updating `check_run_attempts` to `done`/`failed` (PG trigger `check_run_attempts_history_result`).
  - `events` insert MUST populate `site_name`, `site_url` (redacted), `client_name`, `client_id`, `check_type`, `suppressed`, `suppression_reason`, `suppression_evaluated_at`, and update `event_flap_groups` when eligible.
  - Recording lock order MUST match `NotificationLocks`: `checks` ascending ID (`FOR KEY SHARE` on uptime dependents, `FOR UPDATE` on target check), then `sites` (`FOR NO KEY UPDATE`).
  - Microsecond `timestamptz(6)` precision preserved everywhere; `DateTime<Utc>` bound natively via `sqlx`.
  - Secret decryption (`checks.config_secrets`, `checks.run_headers`, `sites.crawler_headers`): `AES-256-CBC` + constant-time `HMAC-SHA256(key, iv_b64 || value_b64)` with `serialize: false` (raw JSON), supporting `APP_KEY` + `APP_PREVIOUS_KEYS`. Never log decrypted secrets or URLs with query strings/userinfo.
- **SSRF invariants**:
  - Match `docker/lighthouse/proxy/policy-cases.json` and `config/outbound-metadata.json` byte-for-byte.
  - Never use `IpAddr::is_global()` directly; use the explicit PHP 8.5 CIDR table.
  - Unmap `::ffff:0:0/96` before classification; reject IPv6 zone IDs and `64:ff9b::/96`, `64:ff9b:1::/48`, `2002::/16` always.
  - Dial pinned `SocketAddr` directly; ignore all `HTTP_PROXY`/`HTTPS_PROXY`/`ALL_PROXY` env vars.
  - Sticky cross-origin header stripping across `A -> B -> A`; block cross-origin redirects with non-empty body.
  - Enforce wire-byte, decoded-byte, and `Content-Encoding` layer limits independently per hop.

## 3. Verification

Follow `AGENTS.md` and `CONTRIBUTING.md` for canonical PHP, Rust, and CI verification gates.
