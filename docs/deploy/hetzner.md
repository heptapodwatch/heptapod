---
title: Hetzner deployment
description: Server types, firewall rules, DNS, and installation steps for a Hetzner Cloud VPS.
---

This page covers the Hetzner Cloud specifics on top of the [install guide](./operations.md): server sizing, firewall rules, DNS records, and running the hosted installer. For manual Docker setup, other Linux distributions, or install recovery, see [Linux setups and install recovery](./linux-and-recovery.md).

## Server types

| Setup                                    | amd64 | arm64 | Size                         |
| ---------------------------------------- | ----- | ----- | ---------------------------- |
| Without Lighthouse (`--without-browser`) | CX23  | CAX11 | 2 vCPU, 4 GB RAM, 40 GB disk |
| With Lighthouse (installer default)      | CX33  | CAX21 | 4 vCPU, 8 GB RAM, 80 GB disk |

- Choose **Ubuntu 24.04**. Release images (`ghcr.io/heptapodwatch/heptapod-app` and `ghcr.io/heptapodwatch/heptapod-lighthouse`) ship for both `amd64` and `arm64`.
- Keep at least **12 GiB free** on the Docker filesystem (6 GiB for images and 6 GiB for backup headroom). Larger databases and retained check history need additional space.
- On a 4 GB server (`CX23` or `CAX11`), pass `--without-browser`. Capacity depends on the mix of checks, not only the number of sites. See the [capacity table](./operations.md#installation-and-capacity).
- Checks run in a small Rust engine inside the app image. Lighthouse and mail delivery checks stay in the PHP worker.

## Firewall and DNS

1. Create the Hetzner Cloud server with **Ubuntu 24.04**.
2. Attach a Hetzner Cloud Firewall allowing inbound TCP ports **22** (SSH), **80** (HTTP / ACME), and **443** (HTTPS) only.
3. Point a DNS **A** record for your monitoring domain (for example `monitor.example.com`) at the server's IPv4 address. Add an **AAAA** record only if IPv6 is working on the server.

Caddy obtains and renews TLS certificates automatically, which requires host ports 80 and 443 to be free. If another web server or proxy already uses those ports, install with `--behind-proxy` (see the [install guide](./operations.md)).

## Install Heptapod

Connect over SSH as a `sudo`-capable user and run the hosted one-line installer.

On a **CX23 or CAX11** (4 GB RAM, without Lighthouse):

```sh
curl -fsSL https://heptapod.watch/install.sh | sudo bash -s -- --install-docker --domain monitor.example.com --owner-email you@example.com --without-browser
```

On a **CX33 or CAX21** (8 GB RAM, with Lighthouse), omit `--without-browser`:

```sh
curl -fsSL https://heptapod.watch/install.sh | sudo bash -s -- --install-docker --domain monitor.example.com --owner-email you@example.com
```

- `--install-docker` installs Docker Engine, the Compose v5 plugin, `curl`, `jq`, and OpenSSL from Docker's apt repository. If Docker is already installed, it leaves it untouched.
- The installer prints the first Owner's generated password once. Save it in a password manager; public self-registration is disabled.

## Next steps

- Configure SMTP in `.env.prod` so email alerts, invitations, and password resets work: [Configuration](./configuration.md#email).
- Set up off-server backups and test a restore: [Backups](./backups.md).
- Configure an external [Watchdog](../watchdog.md) so you get alerted if the Hetzner server stops.
- Read [Updating](./updating.md) before your first release upgrade.
- To capture test mail on a disposable server without real SMTP, see the [Mailpit recipe](./operations.md#capture-mail-locally-with-mailpit).

## Fresh VPS prerequisites

See [Linux setups and install recovery: Fresh VPS prerequisites](./linux-and-recovery.md#fresh-vps-prerequisites).

## Other Linux distributions

See [Linux setups and install recovery: Other Linux distributions](./linux-and-recovery.md#other-linux-distributions).

## Recover a failed first install

See [Linux setups and install recovery: Recover a failed first install](./linux-and-recovery.md#recover-a-failed-first-install).
