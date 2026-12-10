---
title: Maintenance windows
description: Mute alerts during planned work on sites, clients or tags, and send one catch-up alert for anything still failing afterward.
---

A maintenance window marks planned work on a single site, all sites for a client, or every site with a tag. Checks keep running and recording incidents throughout the window, while you choose whether to mute notifications.

## Schedule a window

Owners and Admins can create maintenance windows.

1. Open **Maintenance** and select **New window** (or select **Schedule maintenance** from any site's header to prefill that site).
2. Choose the **Target**: **Site**, **Client**, or **Tag**, then pick the record.
3. Enter **Starts** and **Ends** in 24-hour format and pick the **Timezone**. Site and client windows default to the client's time zone; tag windows default to your profile time zone.
4. Optionally enter a **Reason** describing the planned work.
5. Under **Repeats**, pick **Once**, **Daily**, **Weekly**, or **Monthly**.
6. Keep or toggle **Mute alerts during the window** and **Alert if still failing at the end** (both are on by default).
7. Select **Schedule maintenance**.

The **Maintenance** list defaults to 50 windows per page (you can switch between 10, 20, 50, and 100) and labels each window **Planned**, **Active**, or **Done**. Filter the list by **Window state** or client. A site's **Overview** links straight to its windows; if a site leaves a shared client or tag window early, that window shows as **Done** at the departure time.

## What happens during a window

- A window is active from its start time (inclusive) until its end time (exclusive) and closes automatically.
- Checks keep running, and incidents open, resolve, and stay visible in history as normal.
- A muted window suppresses opening alerts, recovery alerts, and all **Down** reminders for covered sites, including reminders for incidents opened before the window started.
- An unmuted window marks planned work without changing alert delivery.
- Client and tag windows match dynamically at check time, so sites added to that client or tag later join automatically.
- A site's **Overview** displays the active or upcoming window on its **Maintenance** control, and the site navigation marks active maintenance with **Maintenance**.

## Catch-up alerts

With **Alert if still failing at the end** on, an incident that opened during a muted window and is still open at the window's end triggers a catch-up alert. The alert, immediate or in a digest, goes out only if the check's first run that starts after the window still fails. Checks that run hourly or less often run again within 10 minutes of the window's end, so their catch-up does not wait a full interval. Catch-up alerts follow each channel's normal categories, site exceptions, quiet hours, and digests.

- **Uptime outages:** Each open uptime outage sends its normal opening alert per channel with the note "Maintenance has ended. This interruption is still ongoing." Any check grouped under that outage is covered by the uptime alert.
- **Other failing checks:** All other failing checks on the same site combine into one message per channel titled `[After maintenance] <site> is still failing`. Each channel includes only the categories it subscribes to.
- **No false catch-ups:** Incidents that recovered before the window ended, or that recover in the first run after it, do not trigger a catch-up. They stay in the incident history. Active check snoozes still suppress their incidents.
- **Overlapping or shared windows:** If another muted window still covers the site, the catch-up waits until that window ends too. When overlapping muted windows cover an incident, the earliest-ending window with catch-up enabled owns it. A site leaving a shared window early gets its catch-up without waiting for the remaining sites, which wait for the window to finish.
- **Follow-up alerts:** The catch-up counts as the opening alert, so later reminders and the recovery alert follow from it.

If **Alert if still failing at the end** is off, a still-open uptime outage sends its opening alert at the window end or its alert-sensitivity deadline, whichever is later, and reminders follow the site's [reminder schedule](./alert-sensitivity.md#reminders).

## Edit, end, skip, or delete a window

Owners and Admins manage windows from the row actions in the **Maintenance** list:

| Action              | Applies to                       | Effect                                                                                                                                                           |
| ------------------- | -------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Edit**            | Any window that has not ended    | Updates a one-time window directly, or updates future occurrences of a recurring series while leaving active and past runs unchanged. Repeat type cannot change. |
| **End window**      | An active window                 | Takes its sites out of maintenance immediately. Other active windows keep running.                                                                               |
| **Skip occurrence** | A planned occurrence in a series | Removes only that single occurrence while keeping the rest of the series.                                                                                        |
| **Delete window**   | A planned one-time window        | Permanently deletes the planned window.                                                                                                                          |
| **Delete series**   | A recurring series               | Deletes future occurrences; an occurrence already running finishes on schedule.                                                                                  |

Every change is recorded in the audit log.

## Recurring windows

- **Daily** repeats every N days, **Weekly** every N weeks on chosen **Weekdays**, and **Monthly** every N months (either on a **Day of month** or an **Nth weekday**, such as the second Tuesday). N ranges from 1 to 52.
- One-time windows can span any length of time. Each occurrence of a **recurring** window can last up to 24 hours.
- Heptapod generates upcoming recurring occurrences ahead of time up to the configured horizon (`heptapod.maintenance.horizon_days`, 30 days by default).
- During daylight saving changes, an ambiguous local clock time uses its first occurrence, and a skipped spring time moves forward.

## Visibility by role

- Owners and Admins can view and edit every maintenance window.
- Members with access to all clients can view every window read-only.
- Members limited to assigned clients see only site and client windows for those clients. They do not see tag windows because sites from other clients can share a tag. On an affected site's **Overview**, they see only that maintenance is active and whether alerts are muted.

## Live updates and API

The **Maintenance** list and site pages refresh on window boundaries (best-effort every minute). On the list, incoming changes from window boundaries or other tabs buffer behind **N new changes** while your own edits appear right away.

To schedule, list, start, or stop site maintenance windows from CI or deploy scripts, use the [Heptapod API](./api.md) (`maintenance:read` and `maintenance:write`). Client and tag windows are managed in the web UI.
