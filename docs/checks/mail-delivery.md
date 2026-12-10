---
title: Mail delivery
description: Verify that a site's outbound mail actually arrives by sending scheduled canary messages and checking SPF, DKIM, and DMARC.
---

:::caution
Mail delivery is experimental and off by default. To turn it on, set `HEPTAPOD_MAIL_DELIVERY_ENABLED=true` in `.env.prod`, recreate the containers (`docker compose --env-file .env.prod up -d --force-recreate app worker scheduler`), and enable **Mail delivery (experimental)** in **System → Settings → General**.
:::

Sending an email from your app only proves that the app handed the message to an SMTP server or mail API. The mail delivery check verifies the full delivery path by having your site send a scheduled canary email to a mail relay that reports each arrival back to Heptapod. If a provider account locks up, SMTP credentials expire, a queue worker stalls, or DNS authentication breaks, Heptapod catches it.

## At a glance

| Property | Value                                                                                           |
| -------- | ----------------------------------------------------------------------------------------------- |
| Default  | Off (experimental)                                                                              |
| Schedule | Evaluated every 5 minutes (fixed); expects a canary every hour, 6 hours, day (default), or week |
| Queue    | `checks-fast`                                                                                   |
| States   | **OK**, **Warning**, **Failed**                                                                 |

## 1. Set up the mail relay

Heptapod does not receive email directly. A lightweight mail relay receives each canary message and sends a small JSON summary back to Heptapod. These steps use Cloudflare Email Routing and an Email Worker, though any relay that implements the [relay HTTP contract](#relay-http-contract) works.

1. As an Owner, open **System → Settings → General → Mail canary**, enter a **Canary mail address** without a `+` (for example `canary@example.com`), and select **Save**.
2. Select **Generate secret** and copy the **Relay secret**. It is shown once. Use **Replace secret** if you ever need to rotate it; canary reports are rejected until the relay uses the new secret.
3. In Cloudflare, enable **Email Routing** for your domain and turn on **Subaddressing** in its settings.
4. Deploy the [example Cloudflare worker](https://github.com/heptapodwatch/heptapod/tree/main/docs/examples/mail-canary-worker). Set `HEPTAPOD_CANARY_URL` to the **Relay endpoint** shown in Heptapod, then store the secret and deploy:

    ```bash
    npx wrangler secret put HEPTAPOD_SECRET
    npx wrangler deploy
    ```

5. Add an Email Routing rule in Cloudflare for `canary@example.com` with action **Send to a Worker** pointing to `heptapod-mail-canary`.

Each mail delivery check gets its own subaddress (`canary+<token>@example.com`). To disable the canary relay instance-wide, clear **Canary mail address** in **System → Settings → General**; mail delivery checks then show **Mail canary not set up** and stop evaluating.

## 2. Enable the check in Heptapod

Once the relay is configured, turn the check on for each site you want to monitor.

1. Open the site's **Settings → Checks**, enable **Mail delivery**, and select **Save**.
2. Select **Configure** next to **Mail delivery** to choose how often the site sends its canary and how much grace time to allow.
3. Open the **Mail delivery** check page to copy the site's unique **Canary address** (`canary+<token>@example.com`). Owners and Admins see the full address; Members see it masked.
4. Select **Show email setup** for copy-paste snippets with the canary address already filled in. If an address leaks, select **Rotate address** to generate a new one; the old address stops working immediately.

| Setting            | API key             | Default         | Values                                                                         | Effect                                                                 |
| ------------------ | ------------------- | --------------- | ------------------------------------------------------------------------------ | ---------------------------------------------------------------------- |
| **Expected every** | `expected_interval` | `Day` (`daily`) | `Hour` (`hourly`), `6 hours` (`six_hours`), `Day` (`daily`), `Week` (`weekly`) | How often your site sends its canary email.                            |
| **Grace period**   | `grace_minutes`     | `60` min        | `5–1,440` min                                                                  | Extra time allowed after the expected interval before the check fails. |

Heptapod evaluates the check every 5 minutes so missed emails and recoveries show up quickly. Time while the check is disabled, paused, or waiting for relay setup does not count toward a missing canary.

## 3. Send canary mail from your site

Configure your site to send a small email to its canary address on the schedule you chose above. Always send through the same mail transport your users rely on.

### Laravel

Create a mailable and schedule it in your Laravel project:

```php
<?php
// app/Mail/HeptapodCanary.php
namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class HeptapodCanary extends Mailable
{
    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Heptapod mail canary');
    }

    public function content(): Content
    {
        return new Content(htmlString: '<p>Heptapod mail canary</p>');
    }
}
```

```php
// routes/console.php
use App\Mail\HeptapodCanary;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schedule;

// Use queue() to test your queue worker too, or send() if your app sends synchronously.
Schedule::call(fn () => Mail::to('canary+<token>@example.com')->queue(new HeptapodCanary))
    ->daily()
    ->name('heptapod-mail-canary');
```

### WordPress

Save this must-use plugin to `wp-content/mu-plugins/heptapod-mail-canary.php`:

```php
<?php
add_action('heptapod_mail_canary', function () {
    wp_mail('canary+<token>@example.com', 'Heptapod mail canary', 'Heptapod mail canary');
});

add_action('init', function () {
    if (! wp_next_scheduled('heptapod_mail_canary')) {
        wp_schedule_event(time(), 'daily', 'heptapod_mail_canary');
    }
});
```

WP-Cron only runs on page visits. On low-traffic WordPress sites, trigger `wp-cron.php` from a system cron job so canary emails go out on time.

### Test a missing canary

To verify alerting end to end, pause your site's scheduled send (or point it at a different address) and wait past the grace period. Confirm the check turns **Failed**, then restore the schedule and confirm it recovers.

### Optional: report send errors through application health

The canary check only detects a missing email after the grace period passes. On a Laravel site using [Application health](./application-health.md), you can also catch SMTP or API send exceptions within minutes. Cache the last send outcome with only the exception class and code so credentials never leak:

```php
// routes/console.php
use App\Mail\HeptapodCanary;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schedule;

Schedule::call(function () {
    try {
        Mail::to('canary+<token>@example.com')->send(new HeptapodCanary);
        Cache::forever('heptapod-canary', ['at' => now()->toIso8601String(), 'error' => null]);
    } catch (Throwable $exception) {
        Cache::forever('heptapod-canary', [
            'at' => now()->toIso8601String(),
            'error' => class_basename($exception).' (code '.$exception->getCode().')',
        ]);
        throw $exception;
    }
})->daily()->name('heptapod-mail-canary');
```

```php
<?php
// app/Health/MailCanaryCheck.php
namespace App\Health;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Result;

class MailCanaryCheck extends Check
{
    public function run(): Result
    {
        $last = Cache::get('heptapod-canary');
        $result = Result::make();

        if ($last === null) {
            return $result->warning('No canary mail sent yet.');
        }
        if ($last['error'] !== null) {
            return $result->failed('Canary mail failed: '.$last['error']);
        }
        if (Carbon::parse($last['at'])->lt(now()->subHours(25))) {
            return $result->warning('No canary mail sent for more than a day.');
        }

        return $result->ok('Canary mail sent at '.$last['at'].'.');
    }
}
```

Register `MailCanaryCheck::new()` alongside your other Spatie Health checks. Send errors then appear in **Application health**, while actual inbox arrival continues to be verified by **Mail delivery**.

## Results

| Result      | When it happens                                                                                            | What to check                                                                                      |
| ----------- | ---------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------- |
| **OK**      | A canary arrived within the expected interval plus grace, and none of SPF, DKIM, or DMARC reported `fail`. | Unreported authentication verdicts show as **Not reported** and do not cause a warning or failure. |
| **Warning** | The latest canary arrived, but SPF, DKIM, or DMARC reported `fail`.                                        | Check the failed authentication verdict and domain shown on the check page.                        |
| **Failed**  | No canary arrived within the expected interval plus grace (`"No mail since …"`).                           | Inspect your app's scheduler, mail queue, SMTP/API credentials, and mail relay logs.               |

Before the first canary arrives, Heptapod waits one full expected interval plus grace before failing. Failures open incidents and send alerts like any other check.

The check page and site overview show when the latest canary arrived and its delivery delay after the `Date` header. They also display SPF, DKIM, and DMARC verdicts with each checked domain. Heptapod keeps only metadata for the latest canary per check and never stores message bodies.

### Why DMARC can fail when SPF and DKIM pass

DMARC only passes when SPF or DKIM passes for a domain that aligns with the address in the mail's `From` header. Under relaxed alignment (the default), a subdomain matches: DKIM signed for `mail.example.com` satisfies DMARC for `example.com`. Strict alignment requires an exact domain match.

For example, suppose a shop sends as `shop@example.com` through a third-party mail provider. SPF passes for `bounces.mailprovider.example` (the provider's envelope domain), and DKIM passes for `mailprovider.example`. DMARC still fails because neither domain aligns with `example.com`. Configure custom domain authentication with your mail provider—typically a DKIM record for `example.com`—so the signature aligns with your `From` domain.

The displayed DMARC policy (`none`, `quarantine`, or `reject`) is the action the domain owner asks receiving servers to take on failing mail.

## Relay HTTP contract

Custom relays report each received canary by sending a `POST` request to the **Relay endpoint** (`/mail/canary`) with:

- `Authorization: Bearer <relay secret>`
- `Content-Type: application/json`
- Body size of at most `8 KB` (the bundled Caddy web server enforces this limit before PHP; configure the same 8 KB limit if you run your own reverse proxy)

The JSON object must include all required keys below. The four domain keys (`spf_domain`, `dkim_domains`, `from_domain`, `dmarc_policy`) are optional, but must be sent either all together or omitted together. Unknown keys and empty strings (`""`) are rejected; use `null` for missing values.

| Key                    | Type and rules                                                                                                                                          |
| ---------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `recipient`            | Required. SMTP envelope recipient, such as `canary+<token>@example.com` (max 320 chars).                                                                |
| `received_at`          | Required. Arrival timestamp in ISO 8601 with `Z` or UTC offset (for example `2026-11-29T10:00:00.000Z`). Must not be more than 5 minutes in the future. |
| `from`                 | Required (nullable). SMTP envelope sender (max 320 chars) or `null`.                                                                                    |
| `date`                 | Required (nullable). Mail `Date` header as ISO 8601 with `Z` or offset, or `null`.                                                                      |
| `message_id`           | Required (nullable). `Message-ID` header (max 998 chars) or `null`.                                                                                     |
| `spf`, `dkim`, `dmarc` | Required (nullable). Receiving server verdict: `pass`, `fail`, `softfail`, `neutral`, `none`, `temperror`, `permerror`, or `null`.                      |
| `spf_domain`           | Optional group (nullable). Envelope sender domain checked by SPF (`smtp.mailfrom`), lowercase with at least two labels (max 253 chars), or `null`.      |
| `dkim_domains`         | Optional group. JSON array of up to 10 objects: `{"domain": "<lowercase domain or null>", "verdict": "<verdict>"}`.                                     |
| `from_domain`          | Optional group (nullable). Sender domain checked by DMARC (`header.from`), or `null`.                                                                   |
| `dmarc_policy`         | Optional group (nullable). `none`, `quarantine`, `reject`, or `null`.                                                                                   |

:::note
Only report authentication verdicts added by your own receiving mail server—never copy `Authentication-Results` headers supplied by the sender. The example Cloudflare worker reads only the first `Authentication-Results` header and accepts it only when its identifier is `mx.cloudflare.net`. Keep the relay secret inside your relay; anyone holding the secret and a check's canary address can submit reports.
:::

### Relay responses

| Status | Meaning                                                                                                                |
| ------ | ---------------------------------------------------------------------------------------------------------------------- |
| `204`  | Accepted and recorded as the check's latest canary.                                                                    |
| `401`  | Invalid relay secret.                                                                                                  |
| `404`  | Unknown canary address, or Mail delivery / Mail canary is turned off.                                                  |
| `413`  | Request body exceeds 8 KB.                                                                                             |
| `415`  | `Content-Type` is not JSON.                                                                                            |
| `422`  | Missing, unknown, blank, or invalid field (including `received_at` more than 5 minutes ahead).                         |
| `429`  | Rate limit exceeded (more than 600 authenticated reports per minute per relay secret); wait for `Retry-After` seconds. |
