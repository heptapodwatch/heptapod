---
title: Lighthouse
description: Run daily Google Lighthouse audits for performance, accessibility, best practices, and SEO with score thresholds and Web Vitals trends.
---

The Lighthouse check runs a real Google Lighthouse audit against your site's URL in headless Chromium. Each audit scores performance, accessibility, best practices, and SEO from 0 to 100 and records key loading metrics like Largest Contentful Paint and Total Blocking Time. Because real browser scores naturally vary by a few points between runs, use thresholds and weekly trends rather than reacting to single snapshots.

## At a glance

| Property | Value                                                                                 |
| -------- | ------------------------------------------------------------------------------------- |
| Default  | On (when the browser service is enabled)                                              |
| Schedule | Every 24 hours (presets: 6 hours, 12 hours, 24 hours, 7 days)                         |
| Queue    | `checks-browser` (runs one audit at a time; can be cancelled while queued or running) |
| States   | **OK**, **Warning**, **Check error** (never **Failed** or **Down**)                   |

## Requirements

Lighthouse requires Heptapod's optional browser stack, which the installer enables by default on servers with enough memory:

- `COMPOSE_PROFILES=browser` and `HEPTAPOD_BROWSER_ENABLED=true` in `.env.prod` (see [Configuration](../deploy/configuration.md)).
- Two dedicated containers: `lighthouse` (headless Chromium) and `lighthouse-proxy` (a Rust egress proxy that enforces outbound network safety rules for browser traffic).

If the browser service is disabled or not running, the check displays `"Browser service not installed."` and skips scheduling. Because headless Chromium is memory-intensive, audits run strictly one at a time.

## Settings

| Setting                     | API key                 | Default                      | Values                                                                         | Effect                                                                                                                                                                                                    |
| --------------------------- | ----------------------- | ---------------------------- | ------------------------------------------------------------------------------ | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Device**                  | `device_emulation`      | `Mobile` (`mobile`)          | `Mobile` (`mobile`), `Desktop` (`desktop`)                                     | Emulated viewport and network profile used by Lighthouse.                                                                                                                                                 |
| **CPU slowdown multiplier** | `cpu_slowdown_modifier` | `4` (mobile) / `1` (desktop) | `1–20` (empty uses the device default)                                         | Throttles simulated CPU speed during the audit.                                                                                                                                                           |
| **Score thresholds**        | `notification_settings` | Empty (disabled)             | `0–100` per category (`performance`, `accessibility`, `best_practices`, `seo`) | Minimum score before alerting. Empty categories do not enforce a threshold, though 10-point drops still warn.                                                                                             |
| **HTTP headers**            | `http_client_headers`   | Empty                        | Up to `20` name/value pairs                                                    | Extra headers sent on same-origin requests (for example, to pass basic auth). Values are stored as secrets, override site crawler headers with the same name, and are stripped on cross-origin redirects. |

## Results

Lighthouse never marks a check **Failed** or a site **Down**. Score problems and slow loads raise a **Warning**; broken audits raise a **Check error**.

| Result          | When it happens                                                                                                                                                                                                                                                                             | Notes                                                                                                                                        |
| --------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------- |
| **OK**          | Every category meets its configured threshold, no score dropped by 10 points or more from the previous successful audit, and the page finished loading within Lighthouse's wait window.                                                                                                     | —                                                                                                                                            |
| **Warning**     | Any category falls below its configured threshold, any category drops by at least 10 points compared to the previous successful audit, or the page loaded too slowly (`"The page loaded too slowly; scores may be incomplete."`).                                                           | Crossing a configured threshold also emits a threshold-change event.                                                                         |
| **Check error** | The audit could not finish: the 150-second budget ran out, the report exceeded 8 MiB, or the page hung, crashed Chromium, or returned non-HTML. Also occurs when Lighthouse cannot score the page or the service is busy or unreachable. A run out of budget opens no incident (see below). | Displays the audit stage where execution stopped (`Browser launch`, `Page navigation`, `Data collection`, `Auditing`, or `Report creation`). |

### Audits that run out of time

When an audit does not finish within its 150-second budget, the check shows **Check error** ("The page took longer than 150 s to audit") on the check and in its run history. Heptapod opens no incident and sends no alert. The budget is a limit of the audit, not a sign that the site is broken. It is usually a page that keeps loading and never settles, and such a page tends to run out of time on every audit. An incident that a run out of budget opened in an earlier version closes quietly on the next such run.

Everything else still alerts as usual: a page that fails to load, hangs, crashes Chromium, or returns non-HTML opens an incident. An incident that is already open for such a failure stays open when a later audit runs out of time.

## Metrics and history

Alongside the four category scores, every successful audit captures six loading metrics:

- **First Contentful Paint (FCP):** Time until the first text or image renders.
- **Speed Index (SI):** How quickly the visible viewport fills with content.
- **Largest Contentful Paint (LCP):** Time until the largest visible text block or image renders.
- **Time to Interactive (TTI):** Time until the page reliably responds to user input.
- **Total Blocking Time (TBT):** Total time long tasks block the main thread during loading.
- **Cumulative Layout Shift (CLS):** Unexpected visual movement of page content.

The check page plots daily averages (UTC) for these loading metrics and weekly averages (UTC weeks starting Monday, up to 156 weeks) for the four category scores.

### Implementation details

- **Bounded storage:** Heptapod stores the category scores, the six timing metrics, and threshold evidence—not the full raw Lighthouse JSON report.
- **Skipped `charset` audit:** Heptapod skips Lighthouse's `charset` audit so a slow main document produces scores with a slow-load **Warning** instead of aborting the entire report with a protocol timeout.
- **User-Agent:** Unlike HTTP checks that send `HeptapodBot`, Lighthouse sends the headless Chromium User-Agent (see [Request headers](./runs.md#request-headers)).
