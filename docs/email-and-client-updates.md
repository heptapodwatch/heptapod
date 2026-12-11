---
title: Email and client updates
description: Configure outbound email, customize how Heptapod emails look, and send manual incident or findings updates to clients.
---

Heptapod uses email for automatic alert notifications, team invitations, password resets, email address verification, and manual updates you send to clients. Owners control the server mail transport and visual branding across the whole instance.

## Email setup

A fresh Heptapod installation starts with `MAIL_MAILER=log`, which writes emails to the application log without sending them. The `array` mailer also skips delivery. Deliveries made under either mailer appear as **Logged, not delivered** in your incident timelines and message history.

Owners can check the active mail transport in **Settings → Email** under **Delivery**. To configure SMTP or an API mail driver in `.env.prod` and recreate the containers, follow the [email section in Configuration](./deploy/configuration.md#email). After configuring mail, open any email channel under **Settings → Alerts** and select **Send test** to confirm real delivery.

## Email appearance

Owners customize how every email from the instance looks in **Settings → Email**. The settings apply to alert emails, system alerts, manual client updates, invitations, and account emails. A live preview beside the form lets you inspect an alert or password reset in both light and dark mode before saving.

1. Choose a **Design**: **Branded** (logo, cards, status colours, and action buttons) or **Plain** (minimal text that reads like a personal email).
2. Optionally set a **Sender name** (up to 100 characters, single line). The From email address comes from your server configuration (`MAIL_FROM_ADDRESS`).
3. Optionally upload a **Logo** and a **Logo for dark mode** (PNG or JPEG, up to 512 KB, at most 4,096 × 4,096 pixels). You must upload a main logo before adding a dark-mode logo.
4. Optionally pick an **Accent colour** (`#rrggbb`) for primary buttons and links, and add one line of plain **Footer text** (up to 160 characters, such as your company name and address).
5. Select **Save**.

A few layout rules to keep in mind:

- **Plain** emails use only your sender name and footer text.
- Logos render 24 px high and up to 200 px wide. Export PNGs at 2× size for sharp screens. SVG uploads are rejected because Gmail blocks them and Outlook for Windows hides them.
- If you do not upload a dark-mode logo, mail apps in dark mode place your main logo on a small light plate. Some Gmail mobile apps invert colours regardless of dark-mode rules, so a logo that reads well on both light and dark backgrounds is safest.
- Accent colours must meet at least a 4.5:1 contrast ratio with white text; status colours (**Down**, **Recovered**) stay unchanged. If a chosen colour is too light, the form suggests a darker shade.

## Send to a client

Even when automatic client alerts are turned off, Owners and Admins with access to a client can send a curated email update for a specific incident or check findings. Members can view the sent history on the client page.

1. Open an incident and select **Send incident to client…** in its block, or open a [Broken links, Mixed content](./checks/broken-links-and-mixed-content.md), or [Sitemap](./checks/sitemap.md) check with current findings and select **Send to client…** on the findings.
2. Pick one or more of the client's email channels (paused channels are still selectable; non-email channels are shown as unavailable).
3. Optionally add **Another address (this time only)**. That address receives one delivery attempt and is not saved as a channel.
4. Optionally write a **Note** (up to 2,000 characters) to appear above the details in your own words.
5. For findings checks, optionally check **Attach CSV** to include all findings (up to 10,000 rows and 5 MB).
6. Choose the email **Design** (**Branded** or **Plain**) and inspect the **Preview**. Client emails always use the client's language and time zone and omit links back into Heptapod.
7. Select **Send to client**.

Manual client updates follow these delivery rules:

- Messages send immediately, bypassing quiet hours, with `Reply-To` pointed at your account email.
- Content is snapshotted at send time, so later edits to the check or channel do not change an in-flight email. Removing a channel before delivery cancels its send.
- Duplicate clicks or retries within 24 hours are deduplicated automatically.
- Rate limits allow up to 20 messages per sender per hour and 10 messages per client per 24 hours.

Open the client's **Messages** tab to track delivery status for every sent update. Select **Open message** to view the exact email as sent, **Download CSV** to fetch the attached findings, or **Send again** on an undelivered message to retry with the same note.
