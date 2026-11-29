---
title: Mail delivery
description: Prove that a site's mail really arrives: the site sends a canary mail on a schedule, and Heptapod checks that it arrived.
sidebar:
    order: 6
---

:::note
Mail delivery is experimental and off by default. Your administrator enables it with `HEPTAPOD_MAIL_DELIVERY_ENABLED=true`; an Owner then switches it on in **Settings → General**.
:::

The mail delivery check answers one question: can this site send mail? The site sends one canary mail through its real mail path on a schedule. A sent mail proves only that the site handed it off; an arrived mail proves the whole path works: credentials, provider account, queue worker and DNS.

## What the results mean

| Situation                                                     | Result                                 |
| ------------------------------------------------------------- | -------------------------------------- |
| A mail arrived within the expected interval plus grace        | **OK**                                 |
| No mail arrived within the expected interval plus grace       | **Failed**: "No mail received since …" |
| The last mail arrived, but SPF, DKIM or DMARC reported `fail` | **Warning**, naming the failed check   |
| The receiving server reported no SPF, DKIM or DMARC result    | **OK**, shown as Not reported          |

Before the first mail arrives, the check waits one expected interval plus grace before it fails. Failures open incidents and send alerts like every other check.

The check page and the site overview show the last mail: when it arrived and its delay after its `Date` header. They also show the SPF, DKIM and DMARC results of the receiving server. A result the server did not report is never a failure. Each result shows the domain it was checked for: SPF the envelope sender's domain, each DKIM signature its signing domain, and DMARC the sender domain with its policy.

Heptapod never receives the mail. The relay reports its arrival time, envelope sender, `Date`, `Message-ID`, the three results and the domains they were checked for, and Heptapod keeps only the latest of these per check.

## Why DMARC can fail when SPF and DKIM pass

DMARC passes only when SPF or DKIM passes for a domain that matches the sender domain in the mail's `From`. Under relaxed alignment, the default, a subdomain matches: DKIM for `mail.example.com` counts for `example.com`. A domain with strict alignment needs the exact domain.

For example, a shop sends as `shop@example.com` through a mail provider. SPF passes for `bounces.mailprovider.example`, which authorizes the provider's server, and DKIM for `mailprovider.example`. DMARC fails because neither is `example.com`. Set up the provider's domain authentication, usually a DKIM key for `example.com`.

The DMARC policy is what the domain owner requests for failing mail. `none` requests no action, `quarantine` asks receivers to treat it as spam, and `reject` asks them to refuse it. Each receiver decides itself.

## Add the check

1. [Set up the relay](#set-up-the-relay) first: until the instance has a canary mail address and a relay secret, the check shows **Mail canary not set up** and does not run.
2. In the site's **Settings → Checks**, turn on **Mail delivery** and **Save**.
3. Select **Configure Mail delivery**. Set **Expected every** to how often the site sends its canary: hour, 6 hours, day or week (default day). Set the **Grace period** a late mail may take (default 60 minutes).
4. Open the check. Its **Canary address** is `canary+<token>@example.com`. Owners and Admins see the address; Members see it masked.
5. **Show email setup** has the snippets below with the address filled in. **Rotate address** replaces the address; the old one stops working at once.

The check evaluates every 5 minutes, so a missing mail and a recovery show soon after they happen. Time while the check is turned off, paused or not set up never counts as missing mail.

## Set up the relay

A mail relay receives the canaries and reports each one to Heptapod. These steps use Cloudflare Email Routing and an Email Worker. Another relay works if it follows the [relay contract](#relay-contract).

1. As an Owner, in **Settings → General → Mail canary**, enter the **Canary mail address**, such as `canary@example.com`, and **Save**. Use an address without a plus.
2. Select **Generate secret** and copy the **Relay secret**. It is shown once. **Replace secret** issues a new one; canaries are refused until the relay uses it.
3. In Cloudflare, enable **Email Routing** for the domain and turn on **Subaddressing** in its settings.
4. Deploy the [example worker](https://github.com/heptapodwatch/heptapod/tree/main/docs/examples/mail-canary-worker). Set `HEPTAPOD_CANARY_URL` to the **Relay endpoint** shown in the settings, then store the secret:

    ```bash
    npx wrangler secret put HEPTAPOD_SECRET
    npx wrangler deploy
    ```

5. Add a routing rule: custom address `canary@example.com`, action **Send to a Worker**, the worker `heptapod-mail-canary`.

Each mail delivery check receives mail at its own address, `canary+<token>@example.com`.

The worker reads the mail's raw header block. It takes SPF, DKIM, DMARC and their domains only from the first `Authentication-Results` field, and only if its identifier is exactly `mx.cloudflare.net`. SPF is the result for the envelope sender (`smtp.mailfrom`), the one DMARC uses. Cloudflare adds that field above the sender's; anything else is shown as Not reported. When Heptapod refuses a report, the worker rejects the mail, and the sending server returns it as undeliverable.

Leave the address empty to turn the canary off: mail delivery checks then show **Mail canary not set up** and stop running.

## Relay contract

The relay posts one JSON object per received mail to the **Relay endpoint**, with `Authorization: Bearer <relay secret>` and `Content-Type: application/json`. The body is at most 8 KB. The domain keys are optional and come together: send all four or none. Every other key is required:

| Key                    | Value                                                                                                                       |
| ---------------------- | --------------------------------------------------------------------------------------------------------------------------- |
| `recipient`            | The SMTP envelope recipient, such as `canary+<token>@example.com`                                                           |
| `received_at`          | When the relay received the mail, ISO 8601, such as `2026-11-29T10:00:00.000Z`                                              |
| `from`                 | The envelope sender, or `null`                                                                                              |
| `date`                 | The mail's `Date` header as ISO 8601, or `null`                                                                             |
| `message_id`           | The mail's `Message-ID` header, or `null`                                                                                   |
| `spf`, `dkim`, `dmarc` | The receiving server's result: `pass`, `fail`, `softfail`, `neutral`, `none`, `temperror`, `permerror` or `null`            |
| `spf_domain`           | The domain of the envelope sender SPF was checked for (`smtp.mailfrom`), or `null`                                          |
| `dkim_domains`         | Each DKIM signature as `{"domain": …, "verdict": …}`: its signing domain (`header.d`) or `null`, and its result; at most 10 |
| `from_domain`          | The sender domain DMARC checked (`header.from`), or `null`                                                                  |
| `dmarc_policy`         | The domain's DMARC policy (`policy.dmarc`): `none`, `quarantine`, `reject` or `null`                                        |

A domain is lowercase, has at least two labels, at most 253 characters, and is never an address. A relay without the domain keys still works; the check page then shows its results without domains.

Report only results the relay's own receiving server wrote; never copy headers the sender could set. Other keys, and empty strings instead of `null`, are refused.

Heptapod trusts the relay: anyone with the relay secret and a check's address can report a mail with any results. Keep the secret in the relay only, and replace it if it leaks.

The bundled web server refuses bodies above 8 KB on `/mail/canary` before the app reads them. Behind your own proxy or web server, set the same 8 KB request body limit for `/mail/canary`.

| Answer | Meaning                                                             |
| ------ | ------------------------------------------------------------------- |
| `204`  | Recorded as the check's last mail                                   |
| `401`  | Wrong secret                                                        |
| `404`  | No check has this address, or the canary is off                     |
| `413`  | Body larger than 8 KB                                               |
| `415`  | Not JSON                                                            |
| `422`  | A key is missing, unknown or has a wrong value                      |
| `429`  | More than 600 reports per minute; retry after `Retry-After` seconds |

## Send the canary from Laravel

Add a mailable and schedule it in the site's Laravel project:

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

// routes/console.php
use App\Mail\HeptapodCanary;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schedule;

// queue() sends through your queue worker like your other mail; use send() if your app sends without a queue.
Schedule::call(fn () => Mail::to('canary+<token>@example.com')->queue(new HeptapodCanary))
    ->daily()->name('heptapod-mail-canary');
```

## Send the canary from WordPress

Save this as `wp-content/mu-plugins/heptapod-mail-canary.php`:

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

WP-Cron runs on page visits. On a site with few visitors, trigger `wp-cron.php` from a system cron job.

## Report send errors through application health

The canary shows a missing mail only after the grace time. A Laravel site that uses [application health](application-health.md) can also report why the last send failed, such as a refused SMTP login, within minutes.

1. Send the canary synchronously and keep its last outcome in the cache. Store only the exception class and code: exception messages can contain addresses or credentials:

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
            Cache::forever('heptapod-canary', ['at' => now()->toIso8601String(),
                'error' => class_basename($exception).' (code '.$exception->getCode().')']);
            throw $exception;
        }
    })->daily()->name('heptapod-mail-canary');
    ```

2. Add a health check that reports the outcome:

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

3. Register it with the other checks: `Health::checks([MailCanaryCheck::new(), ...])`.

A failed send then shows as **Failed** in the site's application health check. Whether the mail arrived is still judged by the canary.

## Test a missing canary

Pause the site's scheduled send, or point it at another address, and wait past the grace time. Confirm the check turns **Failed**, then restore the send and confirm the recovery.
