---
title: Watchdog
description: Get an alert from outside your server when Heptapod itself stops, using its heartbeat and health URL.
---

Heptapod cannot alert you when its own server goes down. A watchdog is a service outside your server that alerts you when Heptapod's heartbeat stops arriving or its health URL fails.

## What Heptapod reports itself

Heptapod opens the system issue "No check has finished for more than ten minutes" when checks are due but no result arrives. Owners receive it, along with Admins who opted into system alerts (and any team channels subscribed to System alerts).

- The scheduler evaluates system issues every five minutes and sends this email directly from your server. If the scheduler stops, the dispatcher evaluates system issues instead.
- If the server, the database, or the mail connection is down, that email cannot leave the server.
- A watchdog covers server and database outages, because it alerts when an expected signal stops arriving.
- A watchdog cannot detect a broken mail connection: both the heartbeat and `/up` stay healthy.

## Signals

Heptapod provides two signals for a watchdog: an outbound heartbeat it sends every minute, and a health URL the watchdog polls.

### Heartbeat

Set `INSTANCE_HEARTBEAT_URL` in `.env.prod` (see [Configuration](./deploy/configuration.md)), then recreate the `scheduler` and `app` containers. The scheduler sends a `GET` request to that URL every minute.

- The request appends one query parameter: `check_age_seconds`. Put a secret token in the URL path or query string.
- The URL must use `https://`. Plain `http://` is allowed only for a host listed in `HEPTAPOD_DELIVERY_PRIVATE_HOSTS`, because the URL itself is the secret.
- Requests go to public addresses only unless the host is listed in `HEPTAPOD_DELIVERY_PRIVATE_HOSTS`. A watchdog on a private network requires that entry even over `https://`.
- Requests go directly to the watchdog and ignore `HTTP_PROXY` and `HTTPS_PROXY`.
- Requests do not follow redirects and time out after 10 seconds. Any non-2xx response (including a redirect) counts as a failed heartbeat.
- Leave `INSTANCE_HEARTBEAT_URL` empty to disable the heartbeat.
- Heptapod queries PostgreSQL to build the request, so if the database is down, the heartbeat is not sent.
- During an upgrade or rollback, the scheduler stops and does not send heartbeats. Expect a watchdog alert if the upgrade runs longer than your watchdog's grace time.
- **System → Settings → General** shows under **Watch the watcher** whether the heartbeat is configured and when it last succeeded.

A missing heartbeat points to the server, the scheduler, PostgreSQL, or the network path between Heptapod and the watchdog.

### Check age

`check_age_seconds` reports how long checks have been due without a finished result. Its value is one of:

- An integer: seconds since the later of the last finished check run and the time the oldest outstanding check became due. A check is outstanding while it is due or held by a worker.
- The literal `null`: no result is expected because no enabled check on an active site is due or held, or Heptapod is in maintenance mode (`php artisan down`).

Checks unavailable on your server (for example Lighthouse when browser services are disabled) do not count.

A heartbeat with a growing integer means the scheduler is running, but checks are not finishing (most commonly because the queue worker stopped). Heptapod opens its own system issue above 600 seconds.

### Health URL

`/up` on your Heptapod URL returns HTTP 200 while the web application serves requests. Any other status, timeout, or refused connection is a failure.

- `/up` does not check PostgreSQL, Redis, the queue worker, or the scheduler.
- `/up` continues returning 200 during maintenance mode as long as the web container runs.
- **System → Settings → General** shows the exact URL under **Health URL for polling**.

A failing `/up` check means the watchdog cannot reach Heptapod's web application (visitors on other networks may still reach it). Because the heartbeat and `/up` fail independently, watch both.

## Choose a watchdog

Pick one option below. Make sure its alert channel does not depend on your Heptapod server.

### A dead-man service and an uptime monitor

Combine two external services, such as Healthchecks.io for the heartbeat and any uptime monitor for `/up`:

1. Create a dead-man check with a 1-minute period and a grace time of a few minutes.
2. Set its ping URL as `INSTANCE_HEARTBEAT_URL` in `.env.prod` and recreate the containers.
3. Add an uptime monitor for `https://<your-heptapod-host>/up`.

You receive an alert when the heartbeat stops or `/up` fails. Generic dead-man services ignore `check_age_seconds`, so they will not alert when checks stall while the scheduler keeps running.

### Heptapod Sentinel

[Heptapod Sentinel](https://github.com/heptapodwatch/sentinel) is a ready-made watchdog for one Heptapod instance. It runs on the Cloudflare Workers free tier and understands all three signals:

- Alerts when no heartbeat arrives for five minutes.
- Alerts when `check_age_seconds` stays above 900 for two heartbeats in a row.
- Polls `/up` every five minutes and alerts after two failures in a row.
- Delivers alerts to a webhook, ntfy, Brevo, or Cloudflare email.

See its README for setup instructions and limits. It is a reference implementation with best-effort support.

### Build your own

Any service outside your server can act as a watchdog if it:

1. Accepts a `GET` request every minute at a secret URL and responds with 2xx.
2. Alerts when no request arrives for a few minutes.
3. Reads `check_age_seconds` and alerts when the integer stays high, treating `null` as healthy.
4. Requests `/up` every few minutes and alerts on repeated failures, treating redirects as failures.
