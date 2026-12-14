---
title: Uptime
description: Check whether a site responds over HTTP or HTTPS, verify status codes and content, and open an incident when it goes down.
---

The uptime check requests your site's URL from your Heptapod server to verify visitors can reach it. Out of the box it expects a `2xx` response within 30 seconds, and you can tighten the rules to inspect status codes, headers, text, redirects, or JSON bodies. For slow-response warnings, Uptime feeds its timing samples into the [Performance](./performance.md) check.

## At a glance

- **Enabled by default:** Yes
- **Default schedule:** Every 1 minute (presets: 1 min, 5 min, 15 min, 60 min)
- **Queue:** `checks-fast`
- **Failure threshold:** 2 failed checks in a row before the site becomes **Down**
- **Possible states:** **Up**, **Down**, **Check error**

## What counts as up

Every new site starts with Uptime enabled. By default, a check passes when the site answers within 30 seconds with a `2xx` status after at most 5 redirects.

Pick a URL that reflects real visitor health. A home page can stay **Up** while a checkout flow or API is broken, so add a separate site for critical paths when needed. Avoid URLs that change data on `GET` requests.

To tighten what counts as **Up**, open the site, go to the **Uptime** tab, and select **Configure**. You can adjust two groups of rules:

- **Request:** Change the HTTP method, send form fields or a raw JSON body, adjust the timeout or redirect limit, and add headers such as `Authorization` for protected pages.
- **Response:** Restrict accepted HTTP status codes, require or forbid text in the body, match response headers, enforce a final redirect URL, or assert on up to 10 JSON fields.

Values in **Headers**, **Final redirect URL**, **Request fields**, and **Raw request body** are stored encrypted and never displayed again. When editing other settings later, leave secret fields untouched to keep their saved values.

## Settings

| Setting                       | API key                       | Default | What it does                                                                                                                          |
| ----------------------------- | ----------------------------- | ------- | ------------------------------------------------------------------------------------------------------------------------------------- |
| **Accepted HTTP statuses**    | `valid_status_codes`          | `2*`    | Status codes or wildcard patterns (one per line), such as `200`, `2*`, or `30*`.                                                      |
| **Body contains**             | `look_for_string`             | None    | Exact text that must appear in the response body.                                                                                     |
| **Body must not contain**     | `absent_string`               | None    | Exact text that must not appear in the response body.                                                                                 |
| **Expected response headers** | `expected_response_headers`   | None    | Header rules using `equals`, `not equals`, `contains`, or `not contains`.                                                             |
| **Response body rules**       | `response_body_assertions`    | None    | Up to 10 dot-path rules on JSON values (`equals`, `not equals`, `contains`, `greater than`, `less than`, `exists`, `does not exist`). |
| **Final redirect URL**        | `expected_final_redirect_url` | None    | Exact `http` or `https` URL that redirects must end on (stored as a secret).                                                          |
| **Method**                    | `http_verb`                   | `GET`   | HTTP method: `GET`, `HEAD`, `POST`, `PUT`, `PATCH`, `DELETE`, or `OPTIONS`.                                                           |
| **Request fields**            | `payload`                     | None    | Form name/value pairs sent as `application/x-www-form-urlencoded` (values stored as secrets).                                         |
| **Raw request body**          | `raw_payload`                 | None    | Raw JSON body sent as `application/json`; overrides **Request fields** when set (stored as a secret).                                 |
| **Headers**                   | `http_client_headers`         | None    | Extra HTTP headers sent on every probe (values stored as secrets).                                                                    |
| **Timeout**                   | `timeout`                     | `30` s  | Seconds to wait for the initial request before timing out (minimum `1`).                                                              |
| **Maximum redirects**         | `max_redirect_count`          | `5`     | Maximum HTTP redirects to follow before failing (minimum `0`).                                                                        |

## Results

| State           | When it happens                                                                                                                                                                          | What to check                                                                                                                                        |
| --------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Up**          | The site answered within the timeout and matched every configured rule.                                                                                                                  | Nothing needed.                                                                                                                                      |
| **Down**        | Two consecutive checks failed (connection, DNS, TLS, timeout, bad status, missing or forbidden text, header mismatch, wrong final redirect, too many redirects, or a failing JSON rule). | Open the incident, inspect the error and timing, test the URL from your Heptapod server, and check DNS, TLS, and origin logs.                        |
| **Check error** | Bot protection blocked the probe, the response or JSON body exceeded its size limit, a target or redirect hit a blocked private address, or the monitor lost connectivity.               | Allowlist your server IP or `HeptapodBot`, adjust `UPTIME_MAX_RESPONSE_BYTES`, check the URL, or review [Check runs](./runs.md) for monitor outages. |

## Investigate an outage

1. Open the incident and check the recorded error and first failure timestamp.
2. Request the same URL from your Heptapod server, not only from your browser.
3. Compare DNS resolution, TLS handshake, HTTP status code, and your site's server logs.
4. Add a note to the incident so teammates have context.

Before planned work, schedule a [maintenance window](../maintenance.md) so alerts wait until the window ends. To mute alerts temporarily without closing checks, use **Snooze** on the check page; see [Alert sensitivity](../alert-sensitivity.md). To stop all checks for a site, pause the site from its settings.

## How it works

### Retries and incident confirmation

When an uptime request fails, Heptapod waits 5 seconds and tries once more inside the same check run. That retry uses a 10-second timeout (capped by your configured **Timeout** and the time remaining before the next scheduled run). If the retry passes, the run stays **Up** and logs the failed first attempt in history.

Retries are capped instance-wide at 1 per minute per uptime slot: 16 in the Rust check engine (the default), or 1 per `checks-fast` worker process when PHP runs uptime. During a wide outage, checks beyond that budget record their failure immediately so retries don't stall the other checks.

**Check error** outcomes are never retried. Bot-protection challenges, response size limits, outbound policy refusals, and monitor outages report **Check error** right away.

A single failed check does not mark a site **Down**. After 2 failed checks in a row, the site becomes **Down** and an incident opens. When alerts go out depends on your [alert sensitivity](../alert-sensitivity.md) settings.

### Limits and configuration

- **Response size limit (`UPTIME_MAX_RESPONSE_BYTES`):** Defaults to `10485760` bytes (10 MiB) for both downloaded and decoded response bodies. Larger responses report **Check error**; change the cap in `.env` (see [Configuration](../deploy/configuration.md)).
- **JSON body assertions:** Up to 10 rules per check. Responses must be valid JSON smaller than 2 MiB; larger bodies report **Check error** rather than skipping assertions.
- **Monitor outage guard:** If your Heptapod server loses DNS or internet access, Uptime records **Check error** (`monitor_outage`) instead of opening false **Down** incidents. See [Check runs](./runs.md) for how control probes work.
- **Single probe location:** Every check runs from your Heptapod server. For independent verification from another network, pair Heptapod with a second monitor.
- **Slow responses:** Uptime records the timing breakdown for each run, while [Performance](./performance.md) evaluates trends and raises **Warning** when latency climbs.
