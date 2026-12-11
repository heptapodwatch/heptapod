---
title: Migrate from Oh Dear
description: Import your Oh Dear monitors, checks, cron tasks, maintenance windows and notification channels into Heptapod via the UI or CLI.
---

Heptapod includes a built-in Oh Dear importer that reads your account with a read-only token and previews every change before writing anything. You can run it from the web UI to map tags to clients, or from the command line for quick bulk imports.

Heptapod is an independent project and is not affiliated with or endorsed by Oh Dear.

## Import in the web UI

Owners and Admins can import from **Settings → Import**. The web UI is the best option when you organize sites by client, because it lets you map Oh Dear teams and tags to Heptapod clients before anything is created.

1. Create a read-only API token in Oh Dear.
2. In Heptapod, open **Settings → Import** and paste the token into **Oh Dear API token**.
3. Choose which sections to include: **Sites and checks**, **Maintenance**, **Cron checks**, and **Notification channels**.
4. Select **Show plan**. This step sends only `GET` requests to Oh Dear and saves nothing.
5. Assign Oh Dear teams or tags to Heptapod clients (any tag-based notification channels mapped to a single client become client channels automatically).
6. Review per-site notices and skipped items, then start the import.

## Import from the command line

If you prefer the terminal or want to script a dry run, pipe your read-only Oh Dear token over standard input using `--token-stdin`:

```sh
printf '%s' "$OH_DEAR_READ_ONLY_TOKEN" | sudo docker compose --env-file .env.prod exec -T app php artisan heptapod:import-ohdear --token-stdin --dry-run
```

Review the plan table and any per-monitor notices, then run the same command without `--dry-run` to apply it:

```sh
printf '%s' "$OH_DEAR_READ_ONLY_TOKEN" | sudo docker compose --env-file .env.prod exec -T app php artisan heptapod:import-ohdear --token-stdin
```

You can also pass `OH_DEAR_API_TOKEN` in the container environment, or omit both in an interactive terminal to enter the token at a hidden prompt. Avoid command-line flags like `--token=` or `docker compose exec -e`, because arguments are visible in the host process list.

To import only specific sections, add `--only=sites,maintenance,cron,channels` (any comma-separated subset). Leaving `sites` out lets you import maintenance, cron tasks, or channels without overwriting site or check edits you made in Heptapod.

:::note
The CLI imports sites into **No client** and skips tag or tag-group notification channels. Use **Settings → Import** in the web UI if you want to assign sites and tag channels to clients during import.
:::

## What gets imported

| Resource              | Imported into Heptapod                                                                                                                                                                                                          | Skipped or not copied                                                                                           |
| --------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------- |
| Sites & tags          | All HTTP monitors, friendly names, notes, tags, and crawler headers (secrets stay encrypted).                                                                                                                                   | Non-HTTP monitors, remote probe locations (Heptapod checks from one server), badges, IDs.                       |
| Checks                | Uptime, Performance, Certificate, DNS, Domain, Application health, Broken links, Mixed content, Sitemap, Cron, and **Lighthouse** (when the browser service is enabled). Disabled checks keep their settings and stay disabled. | Ports, DNS blocklist, AI checks, and report settings. Lighthouse is skipped if the browser service is disabled. |
| Cron tasks            | Non-empty cron task definitions and schedules.                                                                                                                                                                                  | Checks with no definitions in Oh Dear, past ping history.                                                       |
| Maintenance windows   | One-off and recurring maintenance periods (imported muted with catch-up alerts enabled, using Oh Dear's team time zone).                                                                                                        | Past ended periods beyond import time.                                                                          |
| Notification channels | Team destinations (and tag destinations mapped to one client in the UI) for Email, Slack (bot & webhook), Microsoft Teams (Workflows), Discord webhook, Google Chat, Pushover, ntfy, and Webhook.                               | Telegram, Office 365 Teams connectors, Zoom, PagerDuty, Opsgenie, SMS, and per-monitor destinations.            |
| History               | None — Heptapod starts collecting fresh runs and incidents after import.                                                                                                                                                        | Past check results, uptime history, and historical incidents.                                                   |

### Notable setting mappings

- **Broken links:** `exclude_patterns` entries are folded into **Do not crawl URLs**, and valid `whitelisted_urls` become **Ignored URLs**.
- **Alert timing:** An uptime `failed_notification_threshold` of `2`, `null`, or absent inherits Heptapod's team [alert sensitivity](./alert-sensitivity.md); `0` maps to a 1-minute alert delay, and other values keep their minute count.
- **Setup required:** Optional checks missing required credentials in Oh Dear (such as an Application health URL or secret) are reported in the plan and skipped rather than created broken.
- **Invalid values:** If one check has invalid fields, Heptapod imports the site and its valid checks, lists every bad field, and exits non-zero on the CLI.

## After importing

- **Safe reruns:** Heptapod matches sites and channels by their stored Oh Dear ID, so rerunning the importer updates mapped records without creating duplicates. Existing sites created manually in Heptapod are never overwritten, and items removed from Oh Dear are not deleted locally.
- **Update webhook receivers:** Imported webhook channels receive a new signing secret and send Heptapod's JSON payload and signature headers. Update your receivers by following [webhook receivers](./webhook-receivers.md).
- **Point cron jobs at Heptapod:** Imported cron tasks keep stable local UUIDs across reruns, but their ping URLs belong to your Heptapod instance. Update your server crontabs (see [cron heartbeats](./checks/cron-heartbeats.md)) or point `spatie/laravel-schedule-monitor` at your instance (see [Oh Dear compatibility](./api.md#oh-dear-compatibility)).
- **Verify alert routing:** Review **Team channels** in **Settings → Alerts** and each channel's sheet to verify that every imported check alerts the channels you expect (see [notifications](./notifications.md#sites-without-an-alert-route)).
