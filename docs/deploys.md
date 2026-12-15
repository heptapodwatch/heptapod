---
title: Deploys
description: Report deploys through the API so charts and incident timelines show them and a deploying site's alerts wait for a short grace period.
---

:::caution
Deploys are experimental and off by default. To turn them on, set `HEPTAPOD_DEPLOYS_ENABLED=true` in `.env.prod`, recreate the containers (`docker compose --env-file .env.prod up -d --force-recreate app worker scheduler`), and enable **Deploys (experimental)** in **Settings → General**.
:::

A deploy is an event, not a maintenance window. Your deploy script reports its start and finish, and Heptapod uses it as context and for a short alert hold.

- The site's **Response time** chart shows each deploy as a thin band from start to finish, or as a dashed line while it has not finished.
- An incident's **Timeline** lists the site's deploys from one hour before the first failure, for example "Deploy `a1b2c3`".
- A server's **Waiting**, **Load per vCPU**, **CPU** and **RAM** charts mark the deploys of the sites that run on it, with the site name.
- Clients never see deploys, and a deploy never shows as maintenance.

## Report a deploy

You need a token with **Deploys → Change** (`deploys:write`), which only Owners and Admins can hold. The **Deploy automation** starting point includes it while deploys are on.

1. At the start of the deploy, send the site's host name or monitor ID:

    ```sh
    curl -sS -X POST "$HEPTAPOD_URL/api/deploys" \
      -H "Authorization: Bearer $HEPTAPOD_TOKEN" -H "Accept: application/json" \
      -H "Content-Type: application/json" -H "Idempotency-Key: deploy-$GIT_SHA" \
      -d "{\"site\": \"example.com\", \"ref\": \"$GIT_SHA\", \"message\": \"Release 2.4\"}"
    ```

2. When the deploy is done, finish it. Send the `id` from step 1, or let Heptapod take the site's newest deploy:

    ```sh
    curl -sS -X POST "$HEPTAPOD_URL/api/deploys/latest/finish?site=example.com" \
      -H "Authorization: Bearer $HEPTAPOD_TOKEN" -H "Accept: application/json"
    ```

The response of each call returns the deploy with its `grace_until`. A host name that matches several of your sites is refused; send the monitor ID instead.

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

A finish ends the grace period one minute later, never after the maximum. Without a finish, the maximum applies.
