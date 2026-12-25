---
title: Cron jobs
description: Monitor scheduled tasks with private heartbeat URLs and alert when a job runs late, misses its window, or fails.
---

The cron check watches background jobs that Heptapod cannot reach from outside, such as backups, imports, and scheduled commands. Each task gets a private ping URL that your job calls when it runs, and Heptapod alerts when a run finishes late, misses its deadline, or reports a failure.

## At a glance

- **Enabled by default:** No
- **Default schedule:** Evaluated every 1 minute (presets: 1 min, 5 min, 15 min, 60 min)
- **Queue:** `checks-fast`
- **Possible states:** **Pending**, **OK**, **Warning**, **Failed**

## Set up scheduled tasks

1. Open the site, go to **Settings**, and turn on **Cron**.
2. Add your tasks through the [API](../api.md) (`POST /api/monitors/{monitor}/cron-checks` or `POST /api/monitors/{monitor}/cron-checks/sync`) using a token from **Settings → API tokens**, or sync a Laravel schedule automatically with [`spatie/laravel-schedule-monitor`](https://github.com/spatie/laravel-schedule-monitor). A connected [AI app](../ai-apps.md) with **Read and write** can also add them.
3. Open the **Cron** tab on the site to view each task's schedule, next due time, and **Ping URL**.

Each task uses either a standard 5-field cron expression with an IANA timezone (such as `0 3 * * *` in `Europe/Berlin`) or a simple interval in minutes (minimum `1` minute). Every task also has a **Grace** window (default `5` minutes, minimum `0`) and an optional description. Leave enough grace time for the job's normal runtime when you ping only at the end.

A newly created task starts in **Pending** until its first ping arrives or its first deadline plus grace time passes. While every task on the check is **Pending**, the check waits without raising an incident.

Treat each task's **Ping URL** (`https://monitor.example.com/cron/<uuid>`) as a secret. Anyone with the URL can make a missed run look healthy. If a URL leaks, select **Rotate ping URL** on the task card and update your job.

## Send pings

Ping endpoints accept both `GET` and `POST` requests and answer with `204 No Content`. Ping only after the work succeeds so a failing command never reports success:

```bash
./backup.sh && curl --fail --silent --show-error "https://monitor.example.com/cron/<uuid>"
```

Append a phase segment to report start or failure events explicitly:

| URL                                                | Meaning                                                          |
| -------------------------------------------------- | ---------------------------------------------------------------- |
| `https://monitor.example.com/cron/<uuid>`          | Run finished (same as `/finished`).                              |
| `https://monitor.example.com/cron/<uuid>/starting` | Run started; records start time without changing the task state. |
| `https://monitor.example.com/cron/<uuid>/failed`   | Run failed; marks the task **Failed** right away.                |

Both `GET` query parameters and `POST` request bodies (form data or JSON) accept optional run metadata:

- `runtime`: execution time in seconds (`0` to `31536000`).
- `exit_code`: integer exit status (`0` to `255`). Sending any non-zero `exit_code` on a finish ping marks the task **Failed**, the same as calling `/failed`.
- `memory`: peak memory in bytes (up to 1 TiB).
- `failure_message`: text shown in the alert and history (up to 10,000 characters).

:::danger
Do not send the finish ping before the job runs or from a cleanup trap that runs on every exit. That reports activity even when the job crashed.
:::

## Task settings

| Field               | API key                 | Default               | What it does                                                                                                     |
| ------------------- | ----------------------- | --------------------- | ---------------------------------------------------------------------------------------------------------------- |
| **Name**            | `name`                  | Required              | Task label shown on the **Cron** tab and in alerts (max 255 characters).                                         |
| **Type**            | `type`                  | Required              | `cron` (expression plus timezone) or `simple` (interval in minutes).                                             |
| **Frequency**       | `frequency_in_minutes`  | Required for `simple` | Expected interval between runs in minutes (minimum `1`).                                                         |
| **Cron expression** | `cron_expression`       | Required for `cron`   | Standard 5-field cron expression.                                                                                |
| **Timezone**        | `server_timezone`       | Required for `cron`   | IANA timezone for calculating due times, such as `Europe/Berlin` or `UTC`.                                       |
| **Grace**           | `grace_time_in_minutes` | `5` min               | Minutes past `next_due_at` where a finish ping counts as **Warning** (Late) instead of **Failed** (minimum `0`). |
| **Description**     | `description`           | None                  | Optional notes stored on the task (max 10,000 characters).                                                       |

## Results

The worst task determines the check's overall state.

| State       | When it happens                                                                                                                   | What to check                                                                                             |
| ----------- | --------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------- |
| **Pending** | A new task has not sent its first ping yet and has not passed its first deadline plus grace window.                               | Wait for the first scheduled run or send a test ping.                                                     |
| **OK**      | Every task finished on time (at or before `next_due_at`) with exit code `0`, or no tasks are configured.                          | Nothing needed.                                                                                           |
| **Warning** | At least one task finished late — its finish ping arrived after `next_due_at` and within the grace window — and no task failed.   | Check whether the job is running slower than usual, or raise its grace time.                              |
| **Failed**  | A task missed its window past `next_due_at` plus grace time, called `/failed`, or sent a non-zero `exit_code` on any finish ping. | Check `failure_message` in the alert, inspect server cron logs, and verify the scheduler host is running. |

## Snoozing, Laravel schedules, and testing

- **Per-task snoozing:** You can snooze the whole **Cron** check from its header (**Snooze**), or snooze an individual task through an [AI app](../ai-apps.md) or the API (`POST /api/cron-checks/{cronTask}/snooze` and `POST /api/cron-checks/{cronTask}/unsnooze`). See [API](../api.md) and [Alert sensitivity](../alert-sensitivity.md).
- **Laravel schedules:** [`spatie/laravel-schedule-monitor`](https://github.com/spatie/laravel-schedule-monitor) syncs a Laravel app's `Schedule` definitions and sends pings automatically using Heptapod's Oh Dear-compatible endpoints. See [Oh Dear compatibility](../api.md#oh-dear-compatibility).
- **Unevaluated failures:** Suppose a task sends a failure ping and then a quick success ping before the next evaluation minute. Heptapod still records that failure once so it is never silently lost.
- **Test a missed run:** Pause a non-critical test job and wait past its grace window. Confirm the failure alert arrives, resume the job, and confirm the recovery alert.
