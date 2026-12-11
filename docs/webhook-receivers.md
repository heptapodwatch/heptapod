---
title: Webhook receivers
description: Verify HMAC-SHA256 signatures, read the JSON alert payload, and handle retries and deduplication in your webhook receiver.
---

Webhook channels deliver signed JSON `POST` requests whenever a matching site, system, or server alert fires. Every request includes a timestamped HMAC-SHA256 signature so your receiver can verify authenticity and reject replayed payloads before acting on them.

## Channel setup and delivery rules

Configure a webhook channel under **Settings → Alerts** (**Team channels** or **Your channels**) or **Client settings → Notifications**:

- **URL:** Requires `https://` by default. Turn on **Allow plain HTTP** only for a trusted receiver such as a local test fixture; plain HTTP exposes both the payload and signature on the network.
- **Signing secret:** At least 32 characters (for example, generated with `openssl rand -hex 32`).
- **Custom headers:** Under **Custom headers**, add up to 5 extra headers (such as `Authorization`). Saved values are hidden in the form and must be re-entered if you change the receiver origin. Heptapod blocks overriding reserved transport and signature headers (`Content-Type`, `Host`, `Signature`, `X-Heptapod-Timestamp`, `X-Heptapod-Delivery`, `Idempotency-Key`, and hop-by-hop headers).
- **Network guardrails:** Outbound requests use a 5-second connect timeout and 20-second total timeout, never follow redirects, and cap receiver responses at 1 MiB. Private, loopback, link-local, and cloud metadata addresses are blocked unless the instance Owner lists the exact host in `HEPTAPOD_DELIVERY_PRIVATE_HOSTS` (see [configuration](./deploy/configuration.md)).
- **Retries:** Non-2xx responses and network errors retry with exponential backoff (1, 2, 4, 8, 16, 32 minutes, then hourly) for up to **24 hours**. **System** alert webhooks retry every **5 minutes** without a 24-hour cap.

## Headers

| Header                                   | Value                                                                                           | Signed |
| ---------------------------------------- | ----------------------------------------------------------------------------------------------- | ------ |
| `X-Heptapod-Timestamp`                   | Unix timestamp in decimal seconds, refreshed on each delivery attempt                           | Yes    |
| `Signature`                              | Lowercase hex HMAC-SHA256 of `timestamp + "." + raw JSON body`, keyed with the signing secret   | —      |
| `X-Heptapod-Delivery`, `Idempotency-Key` | Delivery hints (`<event_id>:<destination_id>`). Do not rely on unsigned headers to deduplicate. | No     |

## Verify a delivery

1. Read the raw request body bytes before parsing JSON.
2. Reject missing or malformed headers with HTTP `401`.
3. Reject timestamps more than 300 seconds away from your server clock in either direction (keep clocks synced with NTP).
4. Compute HMAC-SHA256 over `timestamp + "." + rawBody` using your signing secret and compare against `Signature` in constant time. Signatures over the body alone are invalid.
5. Parse the verified JSON body.
6. Atomically record `(event_id, destination_id)` before running any side effects. If that pair already exists, skip processing.
7. Return any `2xx` status code, including for duplicates you already processed.

Keep stored deduplication keys for at least **24 hours** (the full retry window for normal alerts; longer if the webhook receives **System** alerts). Retries carry a new `X-Heptapod-Timestamp` and `Signature`, but the same signed `event_id` and `destination_id`.

Test deliveries set `"is_test": true` and `"event_id": 0`. Verify their signature and return `2xx` without triggering downstream actions.

## Example payload

Below is a canonical payload for an uptime **Down** alert:

```json
{
    "event_id": 4821,
    "destination_id": 12,
    "severity": "down",
    "cause": "failed",
    "title": "Example shop is down",
    "summary": "HTTP 503\nCheck: uptime\nSite: https://shop.example.com/\nSince: 2026-10-30T09:10:00+00:00",
    "headline": "Uptime: HTTP 503 Service Unavailable.",
    "changes": [],
    "details": [],
    "site_id": 7,
    "site_label": "Example shop",
    "site_url": "https://shop.example.com/",
    "check_type": "uptime",
    "also_affected": [],
    "rechecking": [],
    "since": "2026-10-30T09:10:00+00:00",
    "downtime_seconds": null,
    "link": "https://monitor.example.com/incidents/91",
    "is_test": false,
    "repositories": [
        {
            "url": "https://github.com/example/shop",
            "label": "Shop"
        }
    ]
}
```

## Payload fields

### Identifying the alert type

`severity` expresses urgency (`"down"`, `"recovered"`, `"warning"`, `"error"`, or `"info"`), not whether a site is unreachable. A non-uptime failure (such as an expired certificate) also sends `"severity": "down"`.

To tell a **Down** site from a **Failed** check or a **Check error**, inspect `check_type`, `severity`, and `cause` together:

- **Site Down (uptime outage):** `check_type === "uptime"`, `severity === "down"`, and `cause === "failed"`.
- **Failed non-uptime check:** `check_type !== "uptime"` (non-null), `severity === "down"`, and `cause === "failed"`.
- **Check error:** `severity === "error"` and `cause === "errored"`.
- **Warning / Info / Recovery:** `cause === null`, with `severity` set to `"warning"`, `"info"`, or `"recovered"`.

Possible values of `check_type` are `uptime`, `performance`, `certificate_health`, `broken_links`, `mixed_content`, `dns`, `domain`, `lighthouse`, `cron`, `application_health`, `sitemap`, `mail_delivery`, or `null` (for combined post-maintenance catch-ups, System alerts, and Server alerts).

### Field reference

| Field                               | Description                                                                                                                                    |
| ----------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------- |
| `event_id`, `destination_id`        | Signed integer identifiers. Deduplicate on the pair `(event_id, destination_id)`.                                                              |
| `title`, `summary`                  | Localized alert title and multi-line summary (ISO 8601 dates; durations appear as "Total downtime" for all check types).                       |
| `headline`                          | Localized summary of the event itself (falls back to retained summary if run evidence expired).                                                |
| `changes`, `details`                | Arrays of localized change lines and secondary facts (such as unverified links); `[]` when empty.                                              |
| `site_id`, `site_label`, `site_url` | Site metadata (`null` for System and Server alerts). Alerts for deleted sites are suppressed before sending.                                   |
| `also_affected`, `rechecking`       | Check keys grouped under an uptime outage or re-checking after recovery; `[]` when empty.                                                      |
| `since`, `downtime_seconds`         | ISO 8601 start time and elapsed seconds on recovery (`null` on opening alerts). For non-uptime checks, `downtime_seconds` is failure duration. |
| `link`                              | URL to the incident, site, System health, or server page (`null` for removed servers).                                                         |
| `is_test`                           | `true` for test deliveries (`event_id: 0`), `false` otherwise.                                                                                 |
| `repositories`                      | Linked Git repositories (`[{"url": …, "label": …}]`) on team and personal webhooks; always `[]` on client webhooks and System/Server alerts.   |

If a **Down** alert has not been attempted before recovery is confirmed, Heptapod sends one combined delivery with `severity: "recovered"`, `since`, `downtime_seconds`, and a `"was down …, up again"` title. Once a **Down** attempt starts, retries keep the original payload so deduplicating receivers still process the separate **Recovered** delivery.

## System and server alerts

Both **System** and **Servers** alerts reuse the standard payload keys with `site_id`, `site_label`, `site_url`, and `check_type` set to `null`:

- **System alerts** (team webhooks with **System** enabled): `title` begins with `[System]` or `[System recovered]`, `severity` is `"down"`, `"warning"`, or `"recovered"`, `cause` is `null`, and `link` points to **System health**.
- **Server alerts** (team webhooks set to **All sites**, or Owner/Admin personal webhooks with **Servers** enabled): `title` starts with `[Server]` or `[Server recovered]`, `severity` is `"warning"` or `"recovered"`, and `cause` is `null`. Both `link` and `server.url` point to the server page (`null` if removed), and the payload adds a `server` object (`{"id": 3, "name": "web-1", "url": "https://monitor.example.com/servers/3"}`). Other alerts omit `server`.

## Verification examples

### PHP

```php
$raw = file_get_contents('php://input');
$timestamp = $_SERVER['HTTP_X_HEPTAPOD_TIMESTAMP'] ?? '';
$signature = $_SERVER['HTTP_SIGNATURE'] ?? '';

if (
    ! preg_match('/^[1-9][0-9]{0,9}$/D', $timestamp)
    || ! preg_match('/^[a-f0-9]{64}$/D', $signature)
    || abs(time() - (int) $timestamp) > 300
    || ! hash_equals(hash_hmac('sha256', $timestamp.'.'.$raw, $secret), $signature)
) {
    http_response_code(401);
    exit;
}

$event = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
// Atomically record [$event['event_id'], $event['destination_id']] before running side effects.
```

### Node.js

Run this against the raw request `Buffer` before any JSON body-parsing middleware:

```js
import { createHmac, timingSafeEqual } from 'node:crypto';

export function verifyWebhook(
    rawBody,
    headers,
    secret,
    now = Math.floor(Date.now() / 1000),
) {
    const timestamp = headers['x-heptapod-timestamp'];
    const signature = headers.signature;

    if (
        typeof timestamp !== 'string' ||
        !/^[1-9][0-9]{0,9}$/.test(timestamp) ||
        typeof signature !== 'string' ||
        !/^[a-f0-9]{64}$/.test(signature) ||
        Math.abs(now - Number(timestamp)) > 300
    ) {
        return false;
    }

    const expected = createHmac('sha256', secret)
        .update(timestamp + '.')
        .update(rawBody)
        .digest();

    return timingSafeEqual(expected, Buffer.from(signature, 'hex'));
}
// Return 401 when false. Parse JSON and atomically deduplicate (event_id, destination_id) when true.
```
