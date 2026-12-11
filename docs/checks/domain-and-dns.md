---
title: Domain and DNS
description: Track domain registration expiry and status alongside hourly checks for DNS record changes and nameserver sync.
---

Two checks watch the naming layer your site depends on. **Domain** checks your registration expiry and registry status once a day, while **DNS** inspects your live records every hour against an accepted baseline and flags unexpected changes or nameserver problems.

## At a glance

| Check      | Enabled by default | Default schedule (presets)            | Queue         | Possible states                                  |
| ---------- | ------------------ | ------------------------------------- | ------------- | ------------------------------------------------ |
| **Domain** | Yes                | Every 24 hours (6 h, 12 h, 24 h, 7 d) | `checks-fast` | **OK**, **Warning**, **Failed**, **Check error** |
| **DNS**    | Yes                | Every 1 hour (15 m, 1 h, 6 h, 24 h)   | `checks-fast` | **OK**, **Warning**, **Failed**, **Check error** |

## Domain

The domain check looks up the site's registrable domain once a day (for example `example.com` even if the site URL is `app.example.com`). It queries RDAP first and falls back to WHOIS for TLDs that don't offer RDAP (such as `.at` and `.eu`) or when RDAP fails over HTTP.

Some registries, including `.de` (DENIC) and `.ch` (SWITCH), do not publish domain expiration dates over RDAP or automated WHOIS. For those domains, the check stays **OK**, notes that the registry doesn't publish expiry dates, and still flags at-risk registration statuses.

When the site sits under a private suffix from the [Public Suffix List](https://publicsuffix.org/) (for example `shop.example.github.io` or `app.example.co.com`), the domain check makes no lookup. The registry of `.io` or `.com` holds only the suffix operator's own domain (`github.io`, `co.com`), not `example.github.io` or `example.co.com`. The check stays **OK** and notes that no public registry holds the domain.

The check's page shows the expiry date; within **Expiry warning** days of it the check turns **Warning**.

### Domain settings

| Setting            | API key                          | Default   | What it does                                                                 |
| ------------------ | -------------------------------- | --------- | ---------------------------------------------------------------------------- |
| **Expiry warning** | `expires_soon_threshold_in_days` | `30` days | Days before expiration when the check switches to **Warning** (minimum `0`). |

### Domain results

| State           | When it happens                                                                                                                                                             | What to check                                                                           |
| --------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------- |
| **OK**          | The domain is active and expires later than **Expiry warning**, its registry doesn't publish expiry dates and reports no at-risk status, or it sits under a private suffix. | Nothing needed.                                                                         |
| **Warning**     | The domain expires within **Expiry warning** days.                                                                                                                          | Check auto-renewal and billing details at your registrar.                               |
| **Failed**      | The domain has expired, or the registry reports an at-risk status (`pending_delete`, `redemption_period`, `client_hold`, or `server_hold`).                                 | Sign in to your registrar right away to renew the domain or clear the hold.             |
| **Check error** | The RDAP or WHOIS lookup timed out, returned unreadable data, was blocked by outbound policy, or the registry only offers web-based HTTP WHOIS.                             | Wait for the next scheduled run or verify RDAP and WHOIS connectivity from your server. |

Domain emits `domain.expiry_changed` (when expiry shifts by more than 1 day) and `domain.registration_changed` (when the registrar or status flags change). Both appear in the check history and follow the **Changes** category in [Notifications](../notifications.md).

## DNS

The DNS check queries `A`, `AAAA`, `CNAME`, `MX`, `TXT`, `NS`, and `CAA` records for your site's hostname every hour and compares them with the last accepted baseline. The first complete run creates that initial baseline.

When a record changes, open the **DNS** tab to inspect the diff. If the change was planned, select **Accept as normal** to store the current records as the new baseline and trigger a fresh check.

### DNS settings

| Setting                            | API key                        | Default       | What it does                                                                                                                                                                                     |
| ---------------------------------- | ------------------------------ | ------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| **Monitor the registrable domain** | `monitor_main_domain`          | Off (`false`) | Also watch the apex domain when the site URL is a subdomain (such as `example.com` alongside `www.example.com`).                                                                                 |
| **Additional hostnames**           | `extra_cnames`                 | None          | Up to 20 extra hostnames to watch in the same check, such as a `www` alias or API host.                                                                                                          |
| **Skip record types**              | `ignored_record_types`         | None          | Record types to skip when they rotate often.                                                                                                                                                     |
| **Check nameserver sync**          | `check_nameservers_in_sync`    | Off (`false`) | Verify that every authoritative nameserver reports the same SOA serial and monitored non-`A`/`AAAA` records (`A` and `AAAA` are excluded because geo-DNS and anycast answers legitimately vary). |
| **Accept changes automatically**   | `accept_changes_automatically` | Off (`false`) | Save record changes as the new baseline automatically while still logging change events in history.                                                                                              |

### DNS results

| State           | When it happens                                                                                                                                                                                                        | What to check                                                                                                              |
| --------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------- |
| **OK**          | All monitored records match the accepted baseline, authoritative nameservers answered, and nameservers agree (when sync checking is enabled).                                                                          | Nothing needed.                                                                                                            |
| **Warning**     | Records changed since the accepted baseline, or one or more authoritative nameservers were unreachable while the hostname still resolves.                                                                              | Review the diff and select **Accept as normal** if planned, or investigate why an authoritative nameserver did not answer. |
| **Failed**      | A record type from the accepted baseline disappeared, a monitored hostname resolves to nothing (`A`, `AAAA`, and `CNAME` are all empty), or authoritative nameservers disagree with **Check nameserver sync** enabled. | Check the **DNS comparison** card for the affected hostname and verify your DNS zone or propagation status.                |
| **Check error** | The recursive resolver failed with no authoritative fallback, the check hit its 120-second deadline, or responses exceeded a safety cap.                                                                               | Check DNS connectivity from your Heptapod server, inspect `DNS_RESOLVER`, or trim unusually large zones.                   |

### Limits and configuration

- **Custom resolver (`DNS_RESOLVER`):** By default, DNS uses the host's OS resolver. Set `DNS_RESOLVER` in `.env` (see [Configuration](../deploy/configuration.md)) to query a specific resolver IP or private authoritative server.
- **Safety caps:** A run reports **Check error** if a target exceeds 16 authoritative nameservers or 1,000 queries per run. It also stops above 5,000 retained records (10,000 across raw lookups) or 512 KiB of retained raw output (1 MiB across raw lookups; 128 KiB per `dig` call).
- **Change event size:** A `dns.records_changed` event embeds up to 100 changed records; larger diffs are marked truncated.
