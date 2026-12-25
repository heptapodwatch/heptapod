---
title: Alert sensitivity and snoozing
description: Tune outage delays, confirming runs, Down reminders, outage grouping and check snoozes to cut alert noise without losing history.
---

Alert sensitivity controls how long a problem must persist before Heptapod sends an alert and how often reminders follow. It only delays or skips notifications; your incidents, check runs, and uptime history remain complete.

Owners and Admins set the team default in **Settings → Alerts** under **Alert sensitivity** (select **Change…**), or override it for an individual site in **Site settings → Alerts**. Members see the team default there without changing it. Sites inherit the team default (which starts on **Relaxed**) unless you override them.

## Alert sensitivity presets

Each sensitivity profile combines four settings. Picking a preset fills all four values, and you can adjust any value afterwards.

| Preset       | Alert after (failed minutes) | Recovery after (good checks) | Wait for a confirming run | Down reminders           |
| ------------ | ---------------------------- | ---------------------------- | ------------------------- | ------------------------ |
| **Strict**   | 2                            | 1                            | No                        | After 1 h, 4 h and 1 day |
| **Balanced** | 5                            | 3                            | Yes                       | After 1 h, 4 h and 1 day |
| **Relaxed**  | 15                           | 3                            | Yes                       | Once, after a day        |
| **Patient**  | 30                           | 3                            | Yes                       | Once, after a day        |
| **YOLO**     | 60                           | 3                            | Yes                       | Once, after a day        |
| **Custom**   | 2–60                         | 1–10                         | Yes or No                 | Either schedule          |

- The sheet highlights whichever preset matches all four settings, or **Custom** when your combination does not match a preset. The four fields and the preview sit under **Custom timing and example**, which opens on its own while **Custom** is saved.
- A site set to **Team default** shows the team settings read-only and follows future changes to the team default.
- Changes to **Alert after** and **Recovery after** apply to new outages, not an outage already in progress. Changes to **Wait for a confirming run** and **Down reminders** apply immediately, including to open incidents.
- The **What you would receive** preview illustrates example outages with your current settings so you can see exactly when opening alerts, reminders, and recoveries would go out.

:::note
If a site carries a custom timing outside the 2–60 minute UI range (set through the API or an Oh Dear import), Heptapod keeps that value active and displays it. Choosing a new number in the UI requires a value between 2 and 60 minutes.
:::

## Uptime outages vs other checks

Uptime and non-uptime checks handle transient blips differently so you catch real outages without waking up for a single dropped packet.

### Uptime outages

Before recording a **Down** check, Heptapod retries a failed uptime request once after 5 seconds inside the same check run. If the retry succeeds, the site stays **Up** and the run notes the initial failure. For retry timeouts and instance-wide concurrency limits, see the [uptime check guide](./checks/uptime.md).

- **Alert after** counts failed minutes starting from the first failed check. It applies to uptime **Check error** results too.
- An outage shorter than the alert delay still appears in your incident list, without sending a notification.
- Brief recoveries that do not reach **Recovery after** consecutive good checks stay inside the same outage episode. Heptapod sends at most one opening alert per channel for that episode, and the incident duration covers the full episode.
- Missing checks do not count toward recovery, and a new failure resets the good-check count.

### Other checks

When **Wait for a confirming run** is enabled, a **Failed** or **Check error** result on any non-uptime check sends an alert only after the next run confirms the same state.

- Hourly and daily checks schedule a confirming run 10 minutes after the first bad result. Faster checks wait for their next scheduled run.
- The confirming run fetches fresh data from the site; crawl checks do not reuse earlier crawl results.
- If the problem clears before the confirming run, the incident stays in history, and neither an opening alert nor a recovery alert is sent.
- Switching between **Failed** and **Check error** starts a new confirmation cycle.
- Daily digests include an alert only after its confirming run completes.
- When **Wait for a confirming run** is off, the first bad result alerts right away.

The API exposes a monitor's effective sensitivity as a read-only `alert_sensitivity` object; see [Heptapod API](./api.md).

## Reminders

Only open uptime **Down** incidents send repeat reminders. Other checks send an opening alert and a single resolution alert.

- **After 1 h, 4 h and 1 day** sends reminders 1 hour after the opening alert, 4 hours after that, and 24 hours after the second reminder.
- **Once, after a day** sends one reminder 24 hours after the opening alert.
- After the final scheduled reminder, reminders stop. The site remains **Down** in Heptapod, and a recovery alert still goes out when it comes back.
- Only channels whose opening alert was accepted receive reminders, spaced at least one hour apart per channel.
- Quiet hours do not delay outage reminders. Snoozing the incident or running a muted [maintenance window](./maintenance.md) stops reminders while active, even for incidents that opened earlier.
- When a snooze or maintenance window ends, Heptapod sends at most one overdue reminder rather than a burst, without resetting the schedule.

## Recovery alerts

Heptapod sends a recovery alert only to channels where the matching opening alert was accepted.

- If an opening alert was held by quiet hours or a digest and the check recovers before it sends, Heptapod drops both the opening and the recovery alert.
- If a **Down** alert has not been attempted yet when recovery is confirmed, Heptapod sends one combined message (`was down HH:MM–HH:MM (duration), up again`) instead of separate **Down** and **Recovered** alerts.
- If a channel already attempted or delivered the **Down** alert before recovery, it receives the normal separate **Recovered** alert.
- Repeated failures of the same component (such as a scheduled task or application health check) share one recovery alert.
- Recovery alerts include the total duration, such as `[Recovered] example.com after 7 min`. Chat alerts label this **Total downtime** for uptime and **Total duration** for other checks.

## Checks grouped under an outage

When a site is **Down**, failures on [Lighthouse](./checks/lighthouse.md), [Sitemap](./checks/sitemap.md), [Broken links, and Mixed content](./checks/broken-links-and-mixed-content.md) that share the same root cause join the uptime alert instead of triggering separate alerts.

- Grouping applies to TLS failures and HTTP 5xx errors on the site's start page or first sitemap document. HTTP 4xx errors, external broken links, and low scores alert independently.
- The uptime alert lists grouped checks under **Also affected**. Each check keeps its own result and incident record. A check that already sent its own alert is never grouped retroactively.
- Once the site recovers, each grouped check runs again on its next normal schedule. It sends its own alert only if that re-check still fails.
- If the site goes **Down** again before the re-check runs, the check stays grouped under the new outage.

## Snooze a check

To silence alerts for one check without stopping data collection, open the check's page and select **Snooze**. Choose **For 1 hour**, **For 1 day**, **For 7 days**, or **Until a date…**.

- The check keeps running and recording results, but sends no alerts while snoozed.
- Problems that start during a snooze do not alert after the snooze expires.
- Select **End snooze** at any time to resume alerts early.
- Owners, Admins, and Members with access to the site can snooze checks.

While snoozed, the check header displays **Snoozed until …**, and the Sites list keeps the check's status colour with pause bars overlaid.

## When monitoring stops and moving sites

Stopping monitoring or moving a site to another client closes active alert loops cleanly so stale alerts do not fire.

### Pausing, turning off checks, or deleting a site

Turning a check off (**Turn check off…** under **More actions**, Owners and Admins), pausing a site, or deleting a site closes its open incidents without sending recovery alerts. Pending openings, reminders, and recoveries are suppressed with **Monitoring stopped** (a send already in flight can still finish).

Deleting a site removes its checks, runs, and incidents while retaining timeline events and delivery history without a link to the site. The site pauses immediately and shows **Deleting…** while background cleanup finishes; once deleted, you can add the URL again.

### Moving a site to another client

Owners and Admins can move a site to another active client in **Site settings**. Check settings, secrets, and history move with the site, while client notification channels and client maintenance windows stay with the original client.

- Members assigned to the new client gain access; Members assigned only to the old client lose access.
- Open incidents close without sending alerts and note "Site moved to another client". Any check still failing opens a fresh alert for the new client's channels.
- Site exceptions on channels and active check snoozes travel with the site.
- The site is removed from future daily digests (a digest already queued before the move may still send).
