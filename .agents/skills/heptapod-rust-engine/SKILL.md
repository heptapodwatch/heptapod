---
name: heptapod-rust-engine
description: Project-specific rules, container build workflow, clippy lints, SSRF invariants, DB recording rules, and differential proof harness for the Heptapod Rust engine spike in .worktrees/rust-engine/engine/.
---

# Heptapod Rust Engine — Build, Code & Verification Rules

Read `.agents/skills/rust-best-practices/SKILL.md` alongside this skill before writing Rust code.

## 1. Container-Only Toolchain (No Host Rust)

Always run `cargo` inside `docker.io/library/rust:1-slim` with rootless Podman and persistent host caches under `~/.cache/rust-engine/`:

```bash
export DOCKER_HOST=unix:///run/user/1000/podman/podman.sock
mkdir -p ~/.cache/rust-engine/cargo-registry ~/.cache/rust-engine/cargo-git ~/.cache/rust-engine/target

docker run --rm \
  -v /home/jonas/dev/heptapod/heptapod.app/.worktrees/rust-engine:/workspace:Z \
  -v /home/jonas/.cache/rust-engine/cargo-registry:/usr/local/cargo/registry \
  -v /home/jonas/.cache/rust-engine/cargo-git:/usr/local/cargo/git \
  -v /home/jonas/.cache/rust-engine/target:/target \
  -e CARGO_TARGET_DIR=/target \
  -w /workspace/engine \
  rust:1-slim \
  cargo test --workspace
```

When running integration tests against the local Postgres/Redis/Fixtures containers, attach `--network rust-engine_default`.
Never build in `/tmp` (it is RAM tmpfs). Always pin exact crate versions in `Cargo.lock`.

## 2. Quality & Clippy Gate

Every milestone must pass before moving on:
```bash
cargo fmt --all -- --check
cargo clippy --workspace --all-targets -- -D warnings
cargo test --workspace
```
- No `.unwrap()` or `.expect()` in non-test production code.
- Use `thiserror` in library crates (`core`, `http`, `db`, `checks`); `anyhow` only in `crates/engine` binary.
- Fail loud: no silent fallbacks or swallowed errors.
- No private strings (hostnames, local paths, emails, internal URLs) in code or commits.
- Comments only for a non-obvious *why*.

## 3. Non-Negotiable Architecture & Schema Rules

- **Zero schema changes**: Laravel migrations are the sole owner of Postgres schema. Never run DDL migrations from Rust (except daily `check_runs_YYYY_MM_DD` partition maintenance in M4 matching `CheckDataMaintenance`).
- **Exact DB invariants**:
  - `check_runs` insert MUST happen BEFORE updating `check_run_attempts` to `done`/`failed` (PG trigger `check_run_attempts_history_result` depends on it).
  - `events` insert MUST populate `site_name`, `site_url` (redacted), `client_name`, `client_id`, `check_type`, `suppressed`, `suppression_reason`, `suppression_evaluated_at`, and update `event_flap_groups` when eligible.
  - Recording lock order MUST match `NotificationLocks`: `checks` ascending ID (`FOR KEY SHARE` on uptime dependents, `FOR UPDATE` on target check), then `sites` (`FOR NO KEY UPDATE`).
  - Microsecond `timestamptz(6)` precision preserved everywhere; `DateTime<Utc>` bound natively via `sqlx`.
  - Secret decryption (`checks.config_secrets`, `checks.run_headers`, `sites.crawler_headers`): `AES-256-CBC` + constant-time `HMAC-SHA256(key, iv_b64 || value_b64)` with `serialize: false` (raw JSON), supporting `APP_KEY` + `APP_PREVIOUS_KEYS`. Never log decrypted secrets or URLs with query strings/userinfo.
- **SSRF non-negotiables**:
  - Match `docker/lighthouse/proxy/policy-cases.json` and `config/outbound-metadata.json` byte-for-byte.
  - Never use `IpAddr::is_global()` directly; use the explicit PHP 8.5 CIDR table.
  - Unmap `::ffff:0:0/96` before classification; reject IPv6 zone IDs and `64:ff9b::/96`, `64:ff9b:1::/48`, `2002::/16` always.
  - Dial pinned `SocketAddr` directly; ignore all `HTTP_PROXY`/`HTTPS_PROXY`/`ALL_PROXY` env vars.
  - Sticky cross-origin header stripping across `A -> B -> A`; block cross-origin redirects with non-empty body.
  - Enforce wire-byte AND decoded-byte limits independently per hop (skip `Content-Length` check on `HEAD`, `1xx`, `204`, `304`).

## 4. Proof Standard per Milestone

Write evidence to `/home/jonas/dev/heptapod/heptapod.app/.pi/evidence/rust-engine/m<N>/`:
1. Differential export (PHP vs Rust on same fixtures, seed, clock) with empty diff; list every normalized field (IDs, timestamps, durations).
2. Failure paths tested (timeouts, DNS, TLS, refused, redirects, oversize, bot protection, rate limits, maintenance, cancellation, killed mid-run lease recovery).
3. PHP test mapping (still passing or ported Rust counterpart).
4. 3-run `VmHWM` + cgroup `memory.peak` + wall time measurement table (PHP vs Rust).
