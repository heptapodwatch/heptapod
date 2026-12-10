---
title: Check runs
description: Monitor queued, running, and late checks, trigger or cancel runs manually, understand request headers, and tune worker queues and retention.
---

Every enabled check runs on its schedule across one of Heptapod's three worker queues: fast, crawl, or browser. **Operations → Runs** (`/runs`) gives you a live view of what is queued, running, and recently finished, followed by a searchable history of check attempts. Use it to diagnose slow queues, confirm manual runs, or trace why a check produced an error.

## Reading the Runs screen

The **Runs** page has two sections: the **Live run board** at the top (queued, running, and recent checks from the last 24 hours) and **Attempt history** below. Attempt history also includes skipped and cancelled runs. Upcoming scheduled due times live on **Upcoming**, not on Runs.

In the sidebar under **Operations**, the badge next to **Runs** counts **Late** checks only. A check is marked **Late** when it has not started within `max(60 seconds, 10% of its interval)` after its due time, and shows **Late by** with the delay.

### States and results

| Label           | Meaning                                                                                                                                                                                                                                    |
| --------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| **Down**        | The site has an open failed uptime incident. An uptime **Check error** does not mark a site **Down**, and a single failed uptime run may occur before the outage incident opens depending on [alert sensitivity](../alert-sensitivity.md). |
| **Failed**      | The check itself failed (applies to non-uptime checks as well as individual failed uptime runs).                                                                                                                                           |
| **Check error** | The attempt errored or timed out. A check error indicates a measurement or transport problem rather than proof that the site is down.                                                                                                      |
| Late            | Scheduling state (not a result): the due check missed its start window.                                                                                                                                                                    |

Read the check type, result, and recorded cause together; see [Notifications](../notifications.md) for how results turn into incidents and alerts.

### Filtering attempt history

You can narrow **Attempt history** by **Client**, **Check**, **Check type**, **State**, **History time range** (`Last 24 hours` or `Last 7 days`), and **Started** (`All runs` or `Started manually`). Filters always respect your role and client visibility.

To keep history readable, repeated attempts with the exact same result state as the previous run are hidden by default. Enable **Show runs with the same result as before** to display every retained attempt (this filter compares result states, not individual metrics or findings). First results, changed results, queued, running, late attempts, and attempts whose prior result was pruned always stay visible.

### Running checks manually

- **Single check:** Select **Run check** on any check page to queue an immediate run. If that check already has a queued or running attempt, Heptapod skips queueing a duplicate. At most **2 manual crawl runs** and **1 manual browser run** can be queued or running at the same time across the instance.
- **Whole site:** Select **Run all checks…** on a site's **Overview** to queue every enabled check after confirming the list (which shows each check's queue and maximum runtime). Enable **Only fast checks** to skip crawl and browser checks. The result reports each check as queued or skipped (`busy`, `queue full`, `unavailable`, or `fast checks only`); one busy check never blocks the rest.

Manual runs never shift a check's regular schedule.

### Cancelling a run

You can cancel long-running **Broken links**, **Mixed content**, and **Lighthouse** runs by selecting **Cancel** on the check page. **Sitemap** shares the crawl queue but cannot be cancelled once started.

- A queued run is stopped before it starts.
- A running check stops at its next checkpoint and records as **Cancelled**, without saving a result, changing incidents, or emitting change events.
- If the check already recorded a result before the cancel request arrived, that result stands.
- Cancelling a run never changes the check's next due time.

## Pausing a site

To pause monitoring for a site without losing its history, open the site's **Overview** and select **Pause site** under **More actions**. Pausing stops scheduled checks and alerts until you select **Resume site**. You can also set a timed resume, such as 1 hour or tomorrow at 08:00 in your time zone.

Use **Pause site** when a site is offline indefinitely or parked. For planned work with a scheduled window and maintenance status, use [Maintenance windows](../maintenance.md). If you want checks to keep running while holding alerts, snooze the check or incident instead.

## Monitor outage guard

If your Heptapod server loses DNS resolution or outbound internet access, you want one System alert rather than a storm of false **Down** alerts for every monitored site.

When at least **3 distinct uptime checks** fail with network errors (DNS, connection, or timeout) within **2 minutes**, Heptapod dispatches a background control probe. It checks two external DNS hostnames and two direct-IP targets on independent providers without delaying the triggering checks.

- **Both DNS probes fail:** DNS-resolution uptime failures are recorded as **Check error** instead of **Down**.
- **Both direct-IP probes fail:** DNS, connection, and timeout uptime failures are recorded as **Check error** instead of **Down**.
- **HTTP, TLS, and content errors stay Down:** Server errors (such as `5xx`), TLS certificate errors, and content assertion failures always follow normal **Down** handling.
- **No false site downtime:** Reclassified runs do not open site incidents, send per-site alerts, or count toward site downtime. Instead, a single System alert reports the monitor outage and its recovery.

The first wave of checks can still record normal failures before the probe verdict is cached. With a failure threshold of 1 (or an already failing check), those checks may still open **Down**. If the control probes succeed, normal **Down** handling applies (covering partial network faults). If the control probes fail during a genuine broad outage, uptime runs show **Check error** and the System issue explains why.

Control probes send no telemetry or instance data. By default they test `one.one.one.one` and `dns.google` for DNS, and `1.1.1.1:443` and `8.8.8.8:443` for direct IP connectivity, with a 5-second timeout. Customize them—or set them empty to disable the guard—with `HEPTAPOD_CONTROL_PROBE_DNS_HOSTS`, `HEPTAPOD_CONTROL_PROBE_IP_TARGETS`, and `HEPTAPOD_CONTROL_PROBE_TIMEOUT_SECONDS` in `.env.prod` (see [Configuration](../deploy/configuration.md)).

## Request headers

Every outbound HTTP request from Heptapod—checks, crawls, sitemaps, site icons, RDAP lookups, update checks, and HTTP notifications—identifies itself with:

```text
User-Agent: HeptapodBot/<version> (+https://heptapod.watch/bot)
```

Unless overridden, HTTP checks also send these default headers:

| Header            | Default value                                     |
| ----------------- | ------------------------------------------------- |
| `Accept`          | `text/html,application/xhtml+xml;q=0.9,*/*;q=0.8` |
| `Accept-Language` | `en,de;q=0.9,*;q=0.5`                             |

- Update checks and RDAP lookups request JSON (`Accept: application/json`) instead.
- Site crawler headers and check-specific headers can override these defaults on same-origin requests.
- **Cross-origin redirect protection:** If a redirect leaves the configured origin, Heptapod strips custom headers and credentials. It sends only the public headers above, even if a later redirect returns to the original host.
- **Exceptions:** [Lighthouse](./lighthouse.md) sends the headless Chromium User-Agent. Certificate, DNS, and WHOIS checks do not make HTTP requests.

## Queues, check engines, and retention

### Worker pools and the Rust check engine

PHP workers process three dedicated Redis queues inside the `worker` container:

| Queue            | Check types                                                                                   | Default PHP concurrency            |
| ---------------- | --------------------------------------------------------------------------------------------- | ---------------------------------- |
| `checks-fast`    | Uptime, Performance, Certificate health, DNS, Domain, Cron, Application health, Mail delivery | `1` (`HEPTAPOD_FAST_CONCURRENCY`)  |
| `checks-crawl`   | Broken links, Mixed content, Sitemap                                                          | `0` (`HEPTAPOD_CRAWL_CONCURRENCY`) |
| `checks-browser` | Lighthouse                                                                                    | `1` (fixed)                        |

By default the Rust check engine (`engine` container) runs every check type listed in `HEPTAPOD_RUST_ENGINE_CHECK_TYPES`: all but Lighthouse. Mail delivery checks and Lighthouse stay in the PHP worker. If the engine stops, PHP picks up the check types it has workers for. Broken link, mixed content, and sitemap checks wait for the engine while `HEPTAPOD_CRAWL_CONCURRENCY=0`, the default. After ten minutes, System health shows "The check engine is not running". See [Configuration](../deploy/configuration.md#rust-check-engine) to run every check in PHP and for sizing details.

If a worker dies before starting a claimed job, Heptapod requeues it after **10 minutes** on `checks-fast` or **25 minutes** on `checks-crawl` and `checks-browser`. Jobs waiting normally behind other work keep their claim. Live progress updates on an open check page stream at most once per second while you view it.

### Data retention

Heptapod prunes older monitoring data automatically on a schedule. Adjust any retention window in `.env.prod` (see [Configuration](../deploy/configuration.md)):

| Data                            | Default retention                   | Environment variable                                                                   |
| ------------------------------- | ----------------------------------- | -------------------------------------------------------------------------------------- |
| Check run attempts              | `7` days                            | `MONITORING_ATTEMPT_RETENTION_DAYS`                                                    |
| Raw check results and snapshots | `30` days                           | `MONITORING_RAW_RETENTION_DAYS`                                                        |
| Check history and events        | `365` days                          | `MONITORING_HISTORY_RETENTION_DAYS`                                                    |
| Daily rollups                   | `730` days                          | `MONITORING_DAILY_ROLLUP_RETENTION_DAYS`                                               |
| Hourly rollups                  | `92` days (deletion off by default) | `MONITORING_HOURLY_ROLLUP_RETENTION_DAYS`, `MONITORING_HOURLY_ROLLUP_DELETION_ENABLED` |
| Failed queue jobs               | `7` days                            | `MONITORING_FAILED_JOB_RETENTION_DAYS`                                                 |
