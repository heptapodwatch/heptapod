---
title: Configuration
description: Environment settings in .env.prod, SMTP email setup, worker sizing, and how to apply changes.
---

The installer writes `.env.prod` with mode `0600` in your installation directory (`/opt/heptapod` for the hosted installer, or `$HOME/heptapod` for a Git checkout). It holds server-level settings and secrets. Keep a copy in a password manager alongside your backup key: restoring a backup requires both `APP_KEY` and `BACKUP_ARCHIVE_PASSWORD`.

Day-to-day settings live in the web interface rather than `.env.prod`:

- **Settings → General**: instance name, timezone, experimental feature toggles, backup retention summary, and watchdog status.
- **Settings → Email**: email branding (logo, colors, and footer).
- **Settings → Alerts** and **Client settings → Notifications**: notification channels, routing, quiet hours, and alert sensitivity.
- **System → Health**: worker, queue, scheduler, dispatcher, database, and backup status.
- **System → Database**: database size, growth projection, and free space on its disk.
- **System → Updates & backups**: available releases, release notes, and manual backups.

## Apply a change

Recreate the containers after editing `.env.prod`. A plain `docker compose restart` does not load updated environment values.

On a hosted installation (`/opt/heptapod`):

```sh
cd /opt/heptapod
sudo docker compose --env-file .env.prod up -d --wait
```

On a Git checkout (`$HOME/heptapod`, as a user in the `docker` group), run the same command without `sudo`.

This command leaves the agent of **System → Server** as it is; it reads nothing from `.env.prod`. To restart that agent, run `sudo sh -ec '. ./scripts/lifecycle-lock.sh; start_host_agent docker compose --env-file .env.prod'`.

Verify service status from the server at any time:

```sh
sudo docker compose --env-file .env.prod exec app php artisan heptapod:system-health
```

## Email

Heptapod supports 11 [notification channel types](../channels.md). SMTP is used for email alerts as well as account mail: member invitations, password resets, and email verification.

By default, `MAIL_MAILER=log` writes outgoing email to the application log instead of sending it, and redacts invitation, password-reset, and verification links. When SMTP is not configured yet, generate an invite or password-reset link directly on the server:

```sh
sudo docker compose --env-file .env.prod exec app php artisan heptapod:user:access-link you@example.com --type=invite
```

Pass `--type=reset` to generate a password-reset link for an existing active account.

To send real email, configure SMTP in `.env.prod`:

```ini
MAIL_MAILER=smtp
MAIL_SCHEME=smtp
MAIL_HOST=smtp.example.com
MAIL_PORT=587
MAIL_USERNAME=heptapod@example.com
MAIL_PASSWORD=change-me
MAIL_FROM_ADDRESS=heptapod@example.com
MAIL_FROM_NAME="Heptapod"
```

Use `MAIL_SCHEME=smtp` for STARTTLS (commonly port `587`) or `MAIL_SCHEME=smtps` for implicit TLS (commonly port `465`). Keep `APP_NAME` unchanged, because it also names the cache, session, and backup paths; change `MAIL_FROM_NAME` to customize the sender display name.

After recreating the containers, send a test email from **Settings → Alerts**, from a team channel or your account email. Heptapod records whether the SMTP server accepted each message, which does not guarantee inbox delivery. Customize logo and footer branding under **Settings → Email** (see [Email and client updates](../email-and-client-updates.md)).

## Core and reverse proxy

| Variable                     | Default        | Purpose                                                                                                                    |
| ---------------------------- | -------------- | -------------------------------------------------------------------------------------------------------------------------- |
| `APP_URL`                    | From installer | Public HTTPS URL used for links, emails, passkey origins, and live WebSocket defaults. Change together with `SERVER_NAME`. |
| `SERVER_NAME`                | From installer | Public hostname served by Caddy (or `http://monitor.example.com:8080` when installed with `--behind-proxy`).               |
| `TRUSTED_PROXIES`            | Empty          | Comma-separated IPs or CIDRs of your reverse proxy. Never set `*` or trust an untrusted network.                           |
| `REVERB_APP_ALLOWED_ORIGINS` | Empty          | Extra trusted browser hostnames for live WebSocket connections (comma-separated, no scheme or port; `*` is rejected).      |

For reverse-proxy installation flags (`--behind-proxy`, `--port`, `--app-url`), see the [install guide](./operations.md).

## Workers, browser, and Rust check engine

| Variable                                       | Default                                         | Purpose                                                                                                                                                                                                                                                                                                                          |
| ---------------------------------------------- | ----------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `HEPTAPOD_FAST_CONCURRENCY`                    | `1`                                             | PHP workers for fast checks. With the default engine list they run only mail delivery checks and the monitor outage control probe. Each worker above `1` adds 80 MiB to the worker memory budget.                                                                                                                                |
| `HEPTAPOD_CRAWL_CONCURRENCY`                   | `0`                                             | PHP crawl workers. `0` requires all three crawl types (`broken_links`, `mixed_content`, `sitemap`) in `HEPTAPOD_RUST_ENGINE_CHECK_TYPES`. Set `1` when PHP runs crawls, or `2` on 8 GiB or larger hosts (with `WORKER_MEMORY_LIMIT=2640m`).                                                                                      |
| `HEPTAPOD_CRAWL_MEMORY_LIMIT_MB`               | `256`                                           | PHP memory limit per crawl worker (`256`–`4096` MiB), unused without crawl workers. Larger crawls stop cleanly with a check error instead of an OOM kill. Use `768` when PHP runs every crawl.                                                                                                                                   |
| `HEPTAPOD_CRAWL_TIMEOUT_SECONDS`               | `1200`                                          | Execution deadline in seconds (`1`–`1200`) for one broken-links or mixed-content crawl.                                                                                                                                                                                                                                          |
| `WORKER_MEMORY_LIMIT`                          | `560m`                                          | Memory cap for the `worker` container. Common settings: `560m` default, `920m` with one crawl worker at `256` MiB, `1640m` when PHP runs every check, `2640m` with `HEPTAPOD_CRAWL_CONCURRENCY=2`.                                                                                                                               |
| `HEPTAPOD_WEB_MODE`, `HEPTAPOD_WEB_WORKERS`    | `worker`, `4`                                   | `worker` keeps the app booted in Laravel Octane / FrankenPHP workers; `classic` boots per request. Keep `HEPTAPOD_WEB_WORKERS` at `4` or below with the default 384 MiB app cap.                                                                                                                                                 |
| `COMPOSE_PROFILES`, `HEPTAPOD_BROWSER_ENABLED` | `browser`, `true`                               | Enables the Lighthouse browser services. Change both together (`disabled` and `false` to turn off). See [Lighthouse](../checks/lighthouse.md).                                                                                                                                                                                   |
| `HEPTAPOD_RUST_ENGINE_CHECK_TYPES`             | Every type but `lighthouse` and `mail_delivery` | Comma-separated check types the Rust `engine` container runs instead of PHP workers. Valid values: `uptime`, `performance`, `certificate_health`, `broken_links`, `mixed_content`, `dns`, `domain`, `cron`, `application_health`, `sitemap`. `lighthouse` always runs on PHP and is refused here. Empty runs every check in PHP. |
| `HEPTAPOD_ENGINE_DB_POOL_MAX`                  | `6`                                             | Maximum PostgreSQL connections opened by the Rust engine (minimum `4`), independent of check concurrency.                                                                                                                                                                                                                        |

### Rust check engine

The installer writes this list into `.env.prod`:

```ini
HEPTAPOD_RUST_ENGINE_CHECK_TYPES=uptime,performance,dns,domain,certificate_health,application_health,cron,sitemap,broken_links,mixed_content
```

An upgrade adds the same list when `.env.prod` has no `HEPTAPOD_RUST_ENGINE_CHECK_TYPES` line, and prints one line about it. It leaves a set value alone, including an empty one. See [Updating](./updating.md) for the worker pools an upgrade changes.

To run every check in PHP instead, set the list empty and give PHP its worker pools back, then [apply the change](#apply-a-change):

```ini
HEPTAPOD_RUST_ENGINE_CHECK_TYPES=
HEPTAPOD_FAST_CONCURRENCY=2
HEPTAPOD_CRAWL_CONCURRENCY=1
HEPTAPOD_CRAWL_MEMORY_LIMIT_MB=768
WORKER_MEMORY_LIMIT=1640m
```

If the engine stops, PHP runs the check types it has workers for. Without a crawl worker, broken link, mixed content, and sitemap checks wait for the engine. After ten minutes without the engine, **System → Health** shows "The check engine is not running" and emails Owners and Admins who opted into system alerts.

### Worker memory preflight

The `worker` container runs `php artisan heptapod:worker-memory` on startup, and `install.sh` and `upgrade.sh` run the same preflight before changing services. Startup is refused if `WORKER_MEMORY_LIMIT` is below the budget for your worker pools and `HEPTAPOD_CRAWL_MEMORY_LIMIT_MB`. It is also refused if `HEPTAPOD_CRAWL_CONCURRENCY=0` leaves a crawl type outside `HEPTAPOD_RUST_ENGINE_CHECK_TYPES`, or if total container memory caps exceed host RAM minus a 512 MiB reserve.

Always raise `WORKER_MEMORY_LIMIT` before increasing `HEPTAPOD_CRAWL_CONCURRENCY` or `HEPTAPOD_FAST_CONCURRENCY`. Validate your `.env.prod` memory settings before recreating containers:

```sh
cd /opt/heptapod
sudo sh -ec '. ./scripts/worker-memory-preflight.sh; require_worker_memory'
```

## Security and outbound delivery

Outbound requests for notification channels, webhooks, and the watchdog heartbeat allow public IP addresses only and block cloud metadata and link-local addresses.

To allow a private-network target (such as a self-hosted `ntfy` server, internal webhook receiver, or watchdog), list its exact hostname or IP in `HEPTAPOD_DELIVERY_PRIVATE_HOSTS`. Separate entries with commas; do not use URLs, wildcards, or CIDRs:

```ini
HEPTAPOD_DELIVERY_PRIVATE_HOSTS=ntfy.internal.example.com,10.0.0.25
```

Cloud metadata and link-local addresses stay blocked even when listed. Plain `http://` is permitted only for hosts listed in `HEPTAPOD_DELIVERY_PRIVATE_HOSTS`, except Slack, Discord, and Google Chat webhooks, which always require `https://`.

## Storage, backups, and history retention

| Variable                                                                                                                                                       | Default                          | Purpose                                                                                                                                                                                                                                                                  |
| -------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `HEPTAPOD_STORAGE_DISK`                                                                                                                                        | `local`                          | Disk for persistent application files (`local` or `s3`). The S3 Flysystem adapter ships in the image; set `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_DEFAULT_REGION`, `AWS_BUCKET`, and optional `AWS_ENDPOINT` / `AWS_USE_PATH_STYLE_ENDPOINT` when using `s3`. |
| `BACKUP_DISK`                                                                                                                                                  | `backups`                        | Destination disk for scheduled and manual backups (`backups` local volume or `s3`). See [Backups](./backups.md).                                                                                                                                                         |
| `BACKUP_KEEP_ALL_DAYS`, `BACKUP_KEEP_DAILY_DAYS`, `BACKUP_KEEP_WEEKLY_WEEKS`, `BACKUP_KEEP_MONTHLY_MONTHS`, `BACKUP_KEEP_YEARLY_YEARS`, `BACKUP_MAX_MEGABYTES` | `7`, `16`, `8`, `4`, `2`, `5000` | Daily backup cleanup retention policy and total size cap in megabytes.                                                                                                                                                                                                   |
| `HEPTAPOD_UPGRADE_BACKUP_KEEP`                                                                                                                                 | `3`                              | Number of pre-upgrade lifecycle archives retained under `/backups/upgrade-lifecycle`.                                                                                                                                                                                    |
| `HEPTAPOD_POSTGRES_DATA_PATH`                                                                                                                                  | unset                            | A readable folder in the app container on the same disk as the PostgreSQL data. **System → Database** compares its free space with the projected database size, and the low disk space system issue watches it. Unset, **Free disk** shows **Unknown**.                  |
| `MONITORING_RAW_RETENTION_DAYS`                                                                                                                                | `30`                             | Days of raw check results and addon history retained in daily partitions before hourly pruning.                                                                                                                                                                          |
| `MONITORING_HISTORY_RETENTION_DAYS`                                                                                                                            | `365`                            | Days of activity log entries retained before daily pruning.                                                                                                                                                                                                              |
| `MONITORING_HOURLY_ROLLUP_DELETION_ENABLED`                                                                                                                    | `false`                          | When `true`, prunes hourly rollups older than `MONITORING_HOURLY_ROLLUP_RETENTION_DAYS` (`92`) once covered by daily rollups. Run `php artisan heptapod:prune-history --dry-run` before enabling.                                                                        |
| `HEPTAPOD_UPDATE_CHECK_ENABLED`                                                                                                                                | `true`                           | Daily update check against the GitHub releases API at 04:00 UTC. Setting `false` turns update checks off at the server level so the UI cannot re-enable them.                                                                                                            |

## Watchdog and outage guard

Heptapod cannot notify you when its own server goes down. Set `INSTANCE_HEARTBEAT_URL` to a dead-man endpoint at an external service so a missed ping raises an alert outside your server; see [Watchdog](../watchdog.md).

When three or more active uptime checks fail with network errors within 120 seconds, the Monitor outage guard probes independent control targets. This separates a local server network outage from real site downtime (see [Check runs](../checks/runs.md)):

| Variable                                 | Default                      | Purpose                                                                                                        |
| ---------------------------------------- | ---------------------------- | -------------------------------------------------------------------------------------------------------------- |
| `HEPTAPOD_CONTROL_PROBE_DNS_HOSTS`       | `one.one.one.one,dns.google` | Two or three domain names resolved through the host's DNS resolver. Empty disables DNS control probes.         |
| `HEPTAPOD_CONTROL_PROBE_IP_TARGETS`      | `1.1.1.1:443,8.8.8.8:443`    | Two or three `ip:port` or `[ipv6]:port` targets checked with a TCP connect. Empty disables IP control probes.  |
| `HEPTAPOD_CONTROL_PROBE_TIMEOUT_SECONDS` | `5`                          | Per-target timeout in seconds (`1`–`5`). Total targets multiplied by timeout must stay at or below 25 seconds. |

Setting both target lists to empty strings turns the outage guard off.

## Experimental features

Experimental features use a two-step opt-in: enable the server variable in `.env.prod` and recreate the containers, then turn the feature on as an Owner under **Settings → General**. Leaving the variable `false` is a hard off that the UI cannot override.

- `HEPTAPOD_SERVERS_ENABLED=true` enables [Server monitoring](../servers.md).
- `HEPTAPOD_MAIL_DELIVERY_ENABLED=true` enables [Mail delivery checks](../checks/mail-delivery.md).
