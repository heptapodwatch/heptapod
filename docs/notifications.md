---
title: Notifications
description: Route outage, failure, warning and system alerts to team, personal and client channels, with quiet hours and daily digests.
---

Heptapod delivers alerts through channels organized at the team, personal, and client levels. For each channel, you choose which alert categories arrive immediately, wait for the daily digest, or stay off.

To control how quickly outages trigger alerts or how reminders behave, see [alert sensitivity and snoozing](./alert-sensitivity.md). For SMTP setup, email branding, and manual client updates, see [email and client updates](./email-and-client-updates.md).

## Channel types

Heptapod supports 11 notification channel types across email, chat apps, push services, and webhooks.

| Type            | Required settings                                                           | Setup guide                                              |
| --------------- | --------------------------------------------------------------------------- | -------------------------------------------------------- |
| Email           | Email address                                                               | [Email setup](./email-and-client-updates.md#email-setup) |
| Slack           | Bot token and channel ID                                                    | [Slack](./channels.md#slack)                             |
| Slack webhook   | HTTPS incoming webhook URL (Slack or compatible service such as Mattermost) | [Slack webhook](./channels.md#slack-webhook)             |
| Microsoft Teams | Workflows webhook URL                                                       | [Microsoft Teams](./channels.md#microsoft-teams)         |
| Discord         | Bot token and channel ID                                                    | [Discord](./channels.md#discord)                         |
| Discord webhook | Discord incoming webhook URL                                                | [Discord webhook](./channels.md#discord-webhook)         |
| Google Chat     | Google Chat space incoming webhook URL                                      | [Google Chat](./channels.md#google-chat)                 |
| Telegram        | Bot token and chat ID                                                       | [Telegram](./channels.md#telegram)                       |
| Pushover        | Application token and user key                                              | [Pushover](./channels.md#pushover)                       |
| ntfy            | Server URL and topic (optional access token)                                | [ntfy](./channels.md#ntfy)                               |
| Webhook         | Receiver URL and signing secret (optional up to 5 custom headers)           | [Webhook receivers](./webhook-receivers.md)              |

## Where channels live

Channels belong to one of three places depending on who should receive the alerts.

| Page                            | Who can edit                                | Purpose                                                               |
| ------------------------------- | ------------------------------------------- | --------------------------------------------------------------------- |
| **Settings → Notifications**    | Owners and Admins                           | Shared team channels, such as a shared mailbox, team chat, or webhook |
| **Settings → My notifications** | Each user, for their own account            | Your account email and any extra personal channels you add            |
| **Client → Notifications**      | Owners and Admins with access to the client | Channels where a client receives automatic or manual updates          |

Members manage only their own channels and cannot view team or client channels. A Member restricted to assigned clients receives alerts only for those clients' sites.

## Categories

Every channel has a grid of categories. Each category can be set to **Immediate**, **Digest** (where supported), or **Off**.

| Category    | What it covers                                                                   | Digest allowed |
| ----------- | -------------------------------------------------------------------------------- | -------------- |
| Outage      | A site is **Down** (uptime check).                                               | No             |
| Failure     | A check result is **Failed** (certificate, DNS, broken links, and so on).        | No             |
| Check error | Heptapod could not complete the check, such as a timeout or blocked request.     | Yes            |
| Warning     | Something needs attention soon.                                                  | Yes            |
| Expiring    | A certificate or domain is approaching expiry.                                   | Yes            |
| Recovery    | An outage ended or a check returned to **OK**.                                   | No             |
| Changes     | New broken links, DNS or certificate changes, lower scores, or faster responses. | Yes            |
| System      | Heptapod itself needs attention: backups, mail delivery, or the scheduler.       | No             |
| Servers     | A monitored [server](./servers.md) has a disk, memory, load, or reporting issue. | Yes            |

Category availability depends on the channel scope and role:

- **System** is available only on Owner and Admin account emails and on team channels. It is never offered on extra personal channels, client channels, or to Members.
- Every Owner account email always receives **System** alerts, including during quiet hours or while paused. That row is locked on.
- **Servers** is available only on Owner and Admin personal channels and on team channels set to **All sites**. It is never offered to clients, Members, or single-client team channels.

## Defaults

New channels start with role-based defaults so urgent failures reach your team without flooding clients or inboxes with low-priority noise.

| Channel                     | Immediate                                                     | Daily digest | Off                                |
| --------------------------- | ------------------------------------------------------------- | ------------ | ---------------------------------- |
| Team channel                | Outage, Failure, Warning, Expiring, Recovery                  | Check error  | Changes, System, Servers           |
| First Owner's account email | Outage, Failure, Warning, Expiring, Recovery, System, Servers | Check error  | Changes                            |
| Other Owners' account email | Outage, Failure, Recovery, System, Servers                    | Check error  | Warning, Expiring, Changes         |
| Admin's account email       | Outage, Failure, Recovery, Servers                            | Check error  | Warning, Expiring, Changes, System |
| Member's account email      | Outage, Failure, Recovery                                     | Check error  | Warning, Expiring, Changes         |
| Client channel              | None                                                          | None         | All categories                     |

Extra personal channels use the same starting defaults as your role, without the **System** category. Client channels never send automatic alerts until you turn a category on.

## Manage a channel

Each channel row displays a one-sentence summary of its routing, such as "Gets outages, failures and recoveries immediately; warnings in the 08:00 digest. Not for shop.example.com." Open a row to configure it:

- **Categories:** Toggle categories between Immediate, Digest, and Off. Highlighted rows differ from the channel's starting defaults; select **Reset to defaults** to restore them.
- **Site exceptions:** Under **Not for these sites**, exclude specific sites from this channel.
- **Send test:** Send a test message immediately to verify credentials and connectivity.
- **Pause or Resume:** Pausing stops new alerts and discards queued automatic alerts for that channel. Resuming does not replay discarded alerts. A delivery already in progress can still finish, and pausing an Owner or opted-in Admin account email still delivers **System** alerts.
- **Edit settings:** Change the channel name, transport configuration, **Timezone**, and **Check types** (**All check types** or **Only selected check types**). Check-type filtering applies only to site checks, not **System** or **Servers** alerts. Adding **Uptime** to an existing channel can send an opening alert for an outage that is already open.
- **Team-only options:** Team channels also include **Language** and **Sites** (**All sites** or a single client). Limiting a team channel to one client turns off **Servers** alerts on that channel.
- **Remove channel:** Deletes the channel and drops its queued messages while keeping past delivery history.

Your account email follows your profile sign-in address and cannot be removed. On the account email channel, only **Check types** and **Timezone** are editable. If you change your email address, queued alerts wait until you verify the new address. Users cannot add a second personal email channel.

## Quiet hours and digests

Each recipient (the team, each user, or each client) shares one delivery schedule across all of its channels.

| Setting                         | Effect                                                                              |
| ------------------------------- | ----------------------------------------------------------------------------------- |
| **Quiet from**, **Quiet until** | Holds non-urgent alerts until quiet hours end.                                      |
| **Also quiet on weekends**      | Extends quiet hours across Saturday and Sunday and moves weekend digests to Monday. |
| **Daily digest at**             | Delivery time for the daily summary (`08:00` by default).                           |
| **Digest days**                 | Days of the week the digest is sent (at least one day required).                    |

Quiet hours never hold back urgent alerts. Outages, failures, check errors, their recoveries (resolved incidents and recoveries of failed or errored components), and all **System** alerts bypass quiet hours and weekends. Only warnings, expiry notices, changes, server alerts, and warning recoveries wait for quiet hours to end.

Each channel uses one time zone for both its schedule and the timestamps in its messages, resolved in this order:

1. The channel's own **Timezone** (set in its **Edit** sheet).
2. The owner's time zone: the user's profile (**Settings → Profile**) or the client's **Settings** tab. Team channels skip this step.
3. The instance time zone (**System → Settings → General**).

Leaving a profile, client, or channel on **Default** follows the next level in that list automatically. Alert emails always use the receiving channel's time zone, not the client's time zone on the site. Schedule or time-zone edits take effect starting with the next digest.

Digests gather every open item set to **Digest**, including items opened on earlier days, checked against the recipient's current access. If there are no open items, nothing is sent.

:::note
Daily digests are in beta. They can occasionally repeat warnings, include outdated items, or count a warning twice after it recovers and returns. Use **Immediate** delivery for alerts you rely on.
:::

## Who gets this

Before an outage happens, use **Who gets this** to verify routing. You can open it from **Site settings → Alerts** or from any open incident.

Pick a check and a category to preview which channels receive the alert right away and which wait for quiet hours or a digest. For excluded channels, Heptapod explains why: category off, site excluded, check type filtered, paused, unverified, or no access.

Every enabled check page also shows a one-line channel count, and a site's overview shows it while the Uptime check is on. Owners and Admins get a **Details** link straight into **Who gets this**. The preview sends nothing, does not replay history, and masks other people's addresses for Members.

The sidebar, Sites list, and Add site page warn you if monitored sites have no outage or failure channel. That global warning does not account for per-channel **Check types** filters, so check **Who gets this** to confirm coverage for a specific check.

## Delivery outcomes

Incident timelines and client message histories record the delivery outcome for every message.

| Outcome               | Meaning                                                                                                  |
| --------------------- | -------------------------------------------------------------------------------------------------------- |
| Accepted              | The mail server, chat provider, or webhook receiver accepted the message. Later bounces are not tracked. |
| Rejected              | The server permanently refused the recipient or message (such as SMTP 5xx). Heptapod does not retry.     |
| Failed                | Delivery failed due to a connection, configuration, or temporary provider error.                         |
| Suppressed            | Heptapod intentionally skipped delivery (for example, monitoring stopped or resolved before sending).    |
| Pending               | The message is queued and waiting for its scheduled delivery or next retry attempt.                      |
| Sending               | A worker is delivering the message right away.                                                           |
| Logged, not delivered | Mail is configured with a `log` or `array` transport, so it was written to logs rather than sent.        |

When a normal alert hits a temporary error, Heptapod retries with exponential backoff (1, 2, 4, 8, 16, 32 minutes, then hourly) for up to 24 hours. After 24 hours, Heptapod stops retrying and marks the delivery as Failed with the last error. **System** alerts retry every 5 minutes without a 24-hour cap so instance problems are not dropped while workers or mail recover.

Members see only their own address on delivery rows. If a user loses access to a site's client, pending alerts for that user are dropped.
