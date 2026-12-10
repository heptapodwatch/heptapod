---
title: Performance
description: Detect slow responses from Uptime timings with a median threshold, a 7-day baseline and a share of slow responses.
---

The performance check watches your site's response times and raises a **Warning** when pages stay slow or are slow too often. It reuses the timings already collected by [Uptime](./uptime.md) instead of sending extra requests of its own, and it never marks a site **Down**. A slow response that still arrives within the uptime timeout is never **Down** either.

## At a glance

- **Enabled by default:** Yes (requires [Uptime](./uptime.md) to collect response-time samples)
- **Default schedule:** Every 1 minute (presets: 1 min, 5 min, 15 min, 60 min)
- **Queue:** `checks-fast`
- **Possible states:** **OK**, **Warning**

## How it works in practice

Performance evaluates your site's speed in three steps on every run (every 60 seconds by default):

1. **Take the recent samples:** It gathers successful response times from [Uptime](./uptime.md) over the recent sample window (at least 60 minutes) and computes the **median**. Using the median stops a single slow request from setting off a false alarm.
2. **Compare against three rules:** An evaluation is elevated if the median exceeds **Threshold** (default `2000` ms) or climbs well above the 7-day usual speed for the same UTC hour. Usual speed needs a rise of at least **Minimum change from normal** and at least `200` ms. The evaluation is also elevated if too many single responses are slow. That means at least **Slow share** (default `5`%) of the samples, and at least 3 of them, took longer than **Slow response limit** (default `5000` ms).
3. **Confirm before changing state:** Performance waits for 3 elevated evaluations in a row (about 3 minutes at the default 60-second cadence) before raising a **Warning**. Clearing it also requires 3 consecutive evaluations below the recovery limit.

The **Response time** card plots the **Hourly average** (mean), **p95** (95% of hourly uptime responses finished at or below this value), and **Usual** (7-day median for the same UTC hour). Below the chart, **Slow responses, 24 h** shows how many uptime responses of the last 24 hours took longer than **Slow response limit**, with the slowest five and their times. This list sends no notification. The displayed hourly mean is for visibility and never triggers a warning by itself.

## Settings

| Setting                        | API key                      | Default   | What it does                                                                                                                    |
| ------------------------------ | ---------------------------- | --------- | ------------------------------------------------------------------------------------------------------------------------------- |
| **Threshold**                  | `threshold_in_ms`            | `2000` ms | Fixed ceiling for the sample-window median (minimum `0`).                                                                       |
| **Minimum change from normal** | `change_percentage`          | `50`%     | Percent above the 7-day baseline median needed for a relative slowdown warning, or below it for a speed-up event (minimum `0`). |
| **Recovery margin**            | `recovery_margin_percentage` | `5`%      | Margin (`0`–`20`%) below the warning limit that the median or the slow share must clear to end a **Warning**.                   |
| **Slow response limit**        | `slow_response_limit_in_ms`  | `5000` ms | A single response slower than this counts as slow (minimum `1`).                                                                |
| **Slow share**                 | `slow_share_percentage`      | `5`%      | Share (`0`–`100`%) of slow samples in the window that counts as elevated. `0` turns the slow-responses rule off.                |

The API returns only the keys you explicitly saved; omitted keys use these defaults. The settings sheet shows the computed threshold recovery target under **Recovers below** (`1900 ms` with the default settings).

## Results

| State       | When it happens                                                                                                                                                            | What to check                                                                                                                                                       |
| ----------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **OK**      | The recent median and slow share stay within all limits, or fewer than 3 consecutive evaluations were elevated.                                                            | Nothing needed.                                                                                                                                                     |
| **Warning** | Three consecutive evaluations exceeded **Threshold**, stayed above the 7-day usual level, or had too many slow responses, and 3 recovery evaluations have not cleared yet. | Inspect the **Response time** chart, **Slow responses, 24 h** and [Uptime](./uptime.md) phase timings (DNS, TLS, server processing) to see where latency increased. |

Performance raises **Warning**, never **Failed** or **Down**. If [Uptime](./uptime.md) is disabled, **Down**, or scheduled less often than every 12 hours, Performance has no fresh samples and keeps its current state without recording a new result.

## Exact evaluation rules

### Warning triggers

Each evaluation checks the sample window against three rules. An evaluation is elevated when any applies:

- **Fixed threshold:** The median is above **Threshold**. This rule has no minimum sample count, so a single slow sample in a sparse window can still count.
- **Usual level:** The median is above both the baseline `p90` and `baseline median × (1 + Minimum change from normal / 100)`, and at least `200` ms above the baseline median. A small rise such as 47 ms to 93 ms does not trigger a warning.
- **Slow responses:** At least **Slow share** of the samples, and at least 3 of them, took longer than **Slow response limit**. With the defaults and an uptime check every minute, that is 3 responses over 5000 ms within the hour. The check then says, for example, "8 of 60 responses took longer than 5,000 ms". Set **Slow share** to `0` to turn this rule off.

Three elevated evaluations in a row raise a **Warning**, and any normal evaluation resets that count. While a warning or recovery is being confirmed, the check shows its progress (`1 of 3`, `2 of 3`).

### Recovery and hysteresis

A **Warning** clears after 3 consecutive evaluations at or below the recovery limit of every rule:

- **Fixed rule:** At or below `Threshold × (1 - Recovery margin / 100)` (`1900` ms with defaults).
- **Usual-level rule:** The same recovery margin applied below the greater of the relative limit and `baseline median + 200 ms`.
- **Slow-responses rule:** Fewer than 3 slow samples, or a share below `Slow share × (1 - Recovery margin / 100)` (`4.75`% with defaults).

A value between the warning limit and the recovery limit keeps the **Warning** open and resets recovery progress. Setting **Recovery margin** to `0` removes the hysteresis band. Changing the margin takes effect on the next evaluation while preserving current counts.

### Sample window and 7-day baseline

- **Samples:** Performance reads total response times from **Up** (and **Warning**) Uptime runs in a window of `2 × Uptime interval`, clamped between 60 minutes and 23 hours. Failed runs, **Check error** runs, and runs without timings are excluded.
- **Uptime cadence limit:** An Uptime check running less often than every 12 hours doesn't produce response-time data for Performance.
- **Baseline:** The baseline consists of Uptime response times from the same UTC hour on each of the past 7 days, excluding today. An evaluation at 14:30 UTC compares with 14:00–15:00 UTC across those 7 days. Percentiles use linear interpolation.
- **Baseline readiness:** The usual-level rule activates once there are at least 3 current samples and 9 baseline samples from at least 3 days, with a positive median. Until then, only **Threshold** and **Slow responses** apply.

### Faster responses

A sustained speed-up logs one event in Activity and check history (for example `Got faster: 2.1 s → 0.31 s (-85%)`) without changing the check state or opening an incident.

- It requires the same baseline readiness as the usual-level rule.
- Outside a **Warning**, the median must sit below `baseline median × (1 - Minimum change from normal / 100)` and at least `200` ms below the baseline median for 3 evaluations in a row.
- Recovering from a **Warning** doesn't emit a speed-up event. After one fires, 3 normal evaluations must occur before another can fire.
- Speed-up alerts belong to the **Changes** category in [Notifications](../notifications.md), which is off by default.

In the API, the run metric `change_percentage` reports the observed percent difference between the current and baseline medians, not the configured setting.
