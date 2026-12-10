---
title: Application health
description: Poll a JSON health endpoint in the Oh Dear format, track each reported component, and list open Composer security advisories.
---

The application health check polls a JSON endpoint on your application to monitor internal services such as databases, queues, and disk space. It reads the Oh Dear health result format, so any stack can expose an endpoint, and it works out of the box with Laravel's `spatie/laravel-health` package including Composer security advisories.

## At a glance

- **Enabled by default:** No
- **Default schedule:** Every 1 minute (presets: 1 min, 5 min, 15 min, 60 min)
- **Queue:** `checks-fast`
- **Possible states:** **OK**, **Warning**, **Failed**, **Check error**

## Health endpoint format

Your application exposes an HTTP or HTTPS URL that returns JSON with a Unix timestamp (`finishedAt`) and a list of components (`checkResults`). Heptapod sends your **Shared secret** in the `oh-dear-health-check-secret` request header, so your endpoint should reject requests without a matching header (for example with `403`).

```json
{
    "finishedAt": 1735689600,
    "checkResults": [
        {
            "name": "Database",
            "label": "Database",
            "status": "ok",
            "shortSummary": "Connected",
            "notificationMessage": "",
            "meta": {}
        },
        {
            "name": "DiskSpace",
            "label": "Used disk space",
            "status": "warning",
            "shortSummary": "82% used",
            "notificationMessage": "Disk space is 82% full.",
            "meta": { "disk_space_used_percentage": 82 }
        }
    ]
}
```

Each component reports one of five `status` values: `ok`, `warning`, `failed`, `crashed`, or `skipped`. Any other value makes the run a **Check error**.

## Connect the endpoint

1. Open the site and go to **Settings**.
2. Turn on **Application health** to open the **Check settings** sheet.
3. Enter the final endpoint address in **URL**, such as `https://example.com/oh-dear-health-check-results`.
4. Enter the secret your application expects in **Shared secret**, and add any extra **Request headers** if required.
5. Select **Apply**, then **Save**.

After the first run, the **Application health** tab lists every reported component.

When editing an already-enabled check from its **Configure** sheet, select **Test health endpoint** to verify reachability, authentication, freshness, and JSON structure before **Save** unlocks. If you change **URL** to a different scheme, host, or port, re-enter **Shared secret** and any secret **Request headers** values so stored credentials are never sent to another origin.

To mute alerts temporarily, use **Snooze** under **More actions** in the check header; see [Alert sensitivity](../alert-sensitivity.md).

## Laravel and Composer security advisories

If you monitor a Laravel application, `spatie/laravel-health` provides the endpoint out of the box, and `spatie/security-advisories-health-check` reports vulnerable Composer packages.

Run these steps in the site's Laravel project:

1. Install the packages and publish the configuration and migrations:

    ```bash
    composer require spatie/laravel-health spatie/security-advisories-health-check
    php artisan vendor:publish --tag="health-config"
    php artisan vendor:publish --tag="health-migrations"
    php artisan migrate
    ```

2. In `config/health.php`, set `'enabled' => true` under `oh_dear_endpoint`.
3. Add a long random secret to the site's `.env`:

    ```dotenv
    OH_DEAR_HEALTH_CHECK_SECRET=replace-with-a-long-random-secret
    ```

4. Register the check in `app/Providers/AppServiceProvider.php` inside `boot()`:

    ```php
    use Spatie\Health\Facades\Health;
    use Spatie\SecurityAdvisoriesHealthCheck\SecurityAdvisoriesCheck;

    Health::checks([
        SecurityAdvisoriesCheck::new()->cacheResultsForMinutes(60),
    ]);
    ```

5. Deploy the site and make sure its Laravel scheduler runs `health:check` at least every few minutes.

The 60-minute cache keeps your app from querying Packagist on every run. On PHP 8.2, Composer installs v1.2 of the advisory package, which doesn't have `cacheResultsForMinutes()`; call `SecurityAdvisoriesCheck::new()` without it. Keep the default check name `SecurityAdvisories`, because Heptapod parses advisory details only for a component with that exact name.

### Security advisories view

Any open advisory marks the **Security advisories** component **Failed** and follows your usual [failure notifications](../notifications.md).

- The **Security advisories** card groups open advisories by package, ordered by highest severity, with the worst package expanded first.
- Each advisory lists severity (when known), title with a link, CVE (when known), affected versions, and report date.
- **Sites affected** opens the **Sites** list filtered to every site carrying that package.
- Setting the advisories filter on **Sites** to **With advisories** lists every site with at least one open advisory.
- A run that reports no advisories clears the list and removes the site from that filter.
- A **Check error** or a `skipped` advisories result keeps the last reported advisories on screen.

## Settings

| Setting             | API key      | Default         | What it does                                                                                           |
| ------------------- | ------------ | --------------- | ------------------------------------------------------------------------------------------------------ |
| **URL**             | `result_url` | None (required) | Direct `http` or `https` endpoint URL without redirects (max 2,048 characters).                        |
| **Shared secret**   | `secret`     | None (required) | Sent in the `oh-dear-health-check-secret` request header (stored encrypted).                           |
| **Request headers** | `headers`    | None            | Up to 100 extra name/value headers (values stay encrypted); `oh-dear-health-check-secret` is reserved. |

## Results

The worst reported component determines the check's state.

| State           | When it happens                                                                                                                                                                         | What to check                                                                                                                                      |
| --------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------- |
| **OK**          | Every component reports `ok`, or `checkResults` is empty (`[]`), and no skipped component carries an unresolved issue.                                                                  | Nothing needed.                                                                                                                                    |
| **Warning**     | At least one component reports `warning`, and none report `failed` or `crashed`.                                                                                                        | Inspect the component's message on the **Application health** tab.                                                                                 |
| **Failed**      | At least one component reports `failed` or `crashed`.                                                                                                                                   | Inspect the failing component or the **Security advisories** card.                                                                                 |
| **Check error** | The endpoint is unreachable, times out, redirects, or returns a non-`2xx` status. Also occurs on invalid JSON, unknown `status` values, size limits, or a stale or future `finishedAt`. | Check the direct URL without redirects, verify **Shared secret**, confirm your scheduler refreshes `finishedAt`, and run **Test health endpoint**. |

A `skipped` component is unverified and never counts as healthy. If a component had an unresolved **Failed** or **Warning** state, reporting `skipped` keeps that severity. The check cannot recover to **OK** until a verified `ok` result arrives. When every component in a response is `skipped`, the run cannot resolve an open incident.

## Limits and configuration

- **Timeout and redirects:** Requests time out after 30 seconds. Redirects are disabled so secrets are never forwarded; enter the final destination URL directly.
- **Freshness and clock skew:** `finishedAt` must be no older than 300 seconds (5 minutes) and no more than 60 seconds in the future.
- **Response and metadata caps:** Response body up to 1 MiB (`1,048,576` bytes), up to 1,000 components per response, and up to 100 custom request headers. Serialized `meta` payloads are capped at depth 8, 4,000 entries, and 128 KiB total across all components.
- **Test probe rate limit:** **Test health endpoint** allows up to 6 tests per minute per user.
