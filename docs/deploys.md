---
title: Deploys
description: Report deploys through the API so charts and incident timelines show them and a deploying site's alerts wait for a short grace period.
---

:::caution
Deploys are experimental and off by default. To turn them on, set `HEPTAPOD_DEPLOYS_ENABLED=true` in `.env.prod`, recreate the containers (`docker compose --env-file .env.prod up -d --force-recreate app worker scheduler engine`), and enable **Deploys (experimental)** in **Settings → General**.
:::

A deploy is an event, not a maintenance window. Your deploy script reports its start and finish, and Heptapod uses it as context and for a short alert hold.

- The site page shows its newest deploy under the state, for example "Last deploy 2 h ago · `a1b2c3` · Deploy failed".
- **Sites** shows a **Deploys 30d** column with each site's deploys of the last 30 days. A site that never reported a deploy shows nothing there, and the column appears only while a listed site has deploys.
- The site's **Response time** chart shows each deploy as a thin band from start to end, or as a dashed line while its end is unknown. Its tooltip names the outcome.
- An incident's **Timeline** lists the site's deploys from one hour before the first failure, for example "Deploy `a1b2c3`".
- An incident that started during a deploy or up to 15 minutes after its end says so, in the incident and its alerts. For example: "Started 3 min after deploy `a1b2c3` began." This states when it started, not a cause.
- A server's **Waiting**, **Load per vCPU**, **CPU** and **RAM** charts mark the deploys of the sites that run on it, with the site name.
- Clients never see deploys, and a deploy never shows as maintenance. A site that never reported a deploy looks as before.

## Report a deploy

You need a token with **Deploys → Change** (`deploys:write`), which only Owners and Admins can hold. The **Deploy automation** starting point includes it while deploys are on.

1. At the start of the deploy, send the site's host name or monitor ID. Send `"expects_finish": true` when your script also finishes the deploy in step 2:

    ```sh
    curl -sS -X POST "$HEPTAPOD_URL/api/deploys" \
      -H "Authorization: Bearer $HEPTAPOD_TOKEN" -H "Accept: application/json" \
      -H "Content-Type: application/json" -H "Idempotency-Key: deploy-$GIT_SHA" \
      -d "{\"site\": \"example.com\", \"ref\": \"$GIT_SHA\", \"message\": \"Release 2.4\", \"expects_finish\": true}"
    ```

2. When the deploy is done, finish it with its `status`: `succeeded` (the default) or `failed`. Send the `id` from step 1, or let Heptapod take the site's newest deploy:

    ```sh
    curl -sS -X POST "$HEPTAPOD_URL/api/deploys/latest/finish?site=example.com" \
      -H "Authorization: Bearer $HEPTAPOD_TOKEN" -H "Accept: application/json" \
      -H "Content-Type: application/json" -d '{"status": "failed"}'
    ```

The response of each call returns the deploy with its `grace_until` and `status`. A host name that matches several of your sites is refused; send the monitor ID instead. With `deploys:read`, the monitors API adds each site's `last_deploy` and `deploys_30d`.

## Outcome

The outcome of a deploy comes only from your script, never from a guess:

| Deploy                                                               | Outcome                 | End                                |
| -------------------------------------------------------------------- | ----------------------- | ---------------------------------- |
| Finished with `status: succeeded`                                    | **Succeeded**           | The finish                         |
| Finished with `status: failed`                                       | **Deploy failed**       | The finish                         |
| Started with `expects_finish`, no finish when its grace period ended | **Deploy not finished** | Unknown                            |
| Started without `expects_finish` (start-only)                        | None                    | From the uptime checks, or unknown |

A start-only deploy never shows as not finished or failed. Its end is the first passing uptime check after a failed one within its grace period, shown as "Ended about 10:04, from checks". If the site never failed during that time, its end stays unknown: the chart shows a line and no duration. A finish sent later replaces the end from checks.

## Failed deploys

A failed deploy is a problem of its site until a later deploy succeeds. It is not an incident.

- **Deploy failed** heads the site's **Needs attention** with its ref, time and message. The site counts as **Failed** on **Status**, in the **Sites** list and its **Status** filter, and in the Heptapod mark.
- **Deploy not finished** shows the same way as a **Warning**, without an alert.
- A later deploy that succeeds clears it. A start-only deploy clears it once its end from the uptime checks is known, or once its grace period ends.
- A failed deploy sends an alert in the **Deploys** [notification category](./notifications.md#categories), and its clearing deploy sends a recovery. Quiet hours and muting maintenance windows apply, snoozes do not. Deploy alerts never wait for another deploy's grace period.

## Grace period

While a deploy's grace period runs, new alerts of that site wait. Checks keep running and incidents open as usual.

- A problem that is still there when the grace period ends alerts as usual, with its real start time.
- A problem that is gone by then sends nothing; the incident stays in the site's history.
- Alerts of other sites, of servers and recoveries never wait.

The grace period is a maximum. Heptapod takes the first of these at the start:

| Source                                           | Grace period                                                                                   |
| ------------------------------------------------ | ---------------------------------------------------------------------------------------------- |
| `grace_minutes` in the start call                | As sent, 0 to 240 minutes                                                                      |
| The site's measured deploys                      | The 90th percentile of the last 20 finished deploys of the site, once at least 2 have finished |
| **Deploy grace** in the site's **Site settings** | 5 minutes unless changed                                                                       |

A finish, or an end from the uptime checks, ends the grace period one minute later, never after the maximum. Without either, the maximum applies. The measured deploys include ends from the uptime checks.
