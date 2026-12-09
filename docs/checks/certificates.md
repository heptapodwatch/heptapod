---
title: Certificates
description: Verify a site's TLS certificate chain and hostname every hour and warn before it expires or changes issuer.
---

The certificate check connects directly to your site over TLS and verifies the certificate visitors actually receive. It catches expired, self-signed, mismatched, or incomplete certificate chains, and warns ahead of expiry so renewal problems don't turn into browser errors.

## At a glance

- **Enabled by default:** Yes (for `https://` sites)
- **Default schedule:** Every 1 hour (presets: 1 h, 6 h, 24 h, 7 d)
- **Queue:** `checks-fast`
- **Possible states:** **OK**, **Warning**, **Failed**, **Check error**

## How it works in practice

Heptapod enables the certificate check automatically when you add an `https://` site. If you later change a site's URL to `http://` while the check is enabled, the check reports **Failed** because the site doesn't use HTTPS.

The check's page shows the expiry date. Before the certificate expires, the check turns **Warning**, and the site shows it on **Status** and **Sites**.

When a certificate warning fires:

1. Inspect the certificate served on the public hostname, not only the file on your origin server. A CDN or reverse proxy can serve a different certificate.
2. Confirm that automatic renewal (such as an ACME HTTP or DNS challenge) can complete without being blocked.
3. Renew the certificate, reload your web server or proxy if needed, and run the check again to confirm the new expiry date.

:::caution
Do not disable certificate verification on a proxy or client to silence an error. Visitors will still see the same TLS failure.
:::

A valid certificate doesn't confirm that the application behind it is healthy. Pair this check with [Uptime](./uptime.md).

## Settings

| Setting            | API key                          | Default   | What it does                                                                 |
| ------------------ | -------------------------------- | --------- | ---------------------------------------------------------------------------- |
| **Expiry warning** | `expires_soon_threshold_in_days` | `14` days | Days before expiration when the check switches to **Warning** (minimum `0`). |

## Results

| State           | When it happens                                                                                                                                                                                 | What to check                                                                                        |
| --------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------- |
| **OK**          | The certificate chain is trusted, matches the hostname, is within its validity dates, expires after **Expiry warning**, and comes from the same certificate authority.                          | Nothing needed.                                                                                      |
| **Warning**     | The certificate expires within **Expiry warning** days, or a different certificate authority issued it since the previous run.                                                                  | Verify automatic renewal is working, or confirm that a CA change was planned.                        |
| **Failed**      | The certificate is expired, not yet valid, self-signed, untrusted, missing intermediate certificates, mismatched for the hostname, fails the TLS handshake, or the site uses plain HTTP.        | Inspect the live certificate chain on the public hostname and repair the certificate or renewal job. |
| **Check error** | Heptapod could not complete the TLS inspection: DNS failed, TCP connection failed, the handshake timed out, outbound policy blocked the address, or the configured CA bundle could not be read. | Verify port 443 reachability from your Heptapod server or check `CERTIFICATE_HEALTH_CA_FILE`.        |

## Limits and configuration

- **Timeouts:** Each run has a 30-second job timeout and a 10-second network deadline covering DNS resolution, TCP connect, and TLS verification.
- **Issuer changes:** The check compares the issuing organization (the issuer's `O` field, such as `Let's Encrypt`). A switch between intermediates of the same authority (such as `R10` and `R11`) is not a warning. The new intermediate still shows in the check timeline and the certificate change event. When either certificate names no organization, the check compares the issuer name instead.
- **Certificate change events:** Whenever the leaf certificate's SHA-256 fingerprint changes, Heptapod emits `certificate_health.certificate_changed` and records the renewal or replacement in the check timeline. Enable the **Changes** category in [Notifications](../notifications.md) if you want alerts on routine renewals.
- **Custom CA roots (`CERTIFICATE_HEALTH_CA_FILE`):** Set `CERTIFICATE_HEALTH_CA_FILE` in `.env` (see [Configuration](../deploy/configuration.md)) to a readable PEM file to trust extra internal or private certificate authorities alongside the system root store. An unreadable file causes certificate runs to report **Check error**. The Rust check engine reads the file once at start, so restart it after a change (`docker compose --env-file .env.prod restart engine`).
