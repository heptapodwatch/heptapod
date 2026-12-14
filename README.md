<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset=".github/assets/banner-dark.png">
    <img alt="Heptapod" src=".github/assets/banner-light.png" width="100%">
  </picture>
</p>

<p align="center">
  Self-hosted website monitoring for freelancers and small agencies.<br>
  Laravel, React, PostgreSQL and a Rust check engine in Docker Compose.<br>
  Still young and does not replace all of Oh Dear; read <a href="#limitations">Limitations</a> first.
</p>

<p align="center">
  <a href="https://heptapod.watch">Website</a> ·
  <a href="https://heptapod.watch/docs/">Docs</a> ·
  <a href="#install">Install</a> ·
  <a href="https://github.com/heptapodwatch/heptapod/releases">Changelog</a> ·
  <a href="https://heptapod.watch/docs/reference/api/">API</a>
</p>

<picture>
  <source media="(prefers-color-scheme: dark)" srcset=".github/assets/status-dark.png">
  <img alt="Status page for a demo agency with 18 sites: summary cards for Sites (7 of 18 need attention), Servers (All 6 are OK) and System (running normally), then the seven problem sites sorted worst first, led by an API down with HTTP 503." src=".github/assets/status-light.png">
</picture>

## Limitations

Heptapod is not a drop-in Oh Dear replacement. Some of these gaps will close; full parity is undecided and may never happen.

- Checks run from your one server, not multiple regions. Heptapod cannot alert you when that server goes down, so use an external [watchdog](https://heptapod.watch/docs/running-it/watchdog/).
- No status pages, and no scheduled monthly email or PDF reports. You can send a client an incident summary or current findings by hand.
- Websites over HTTP/HTTPS only, plus Linux servers through an experimental agent. No ping, TCP, port, DNS blocklist or AI checks.
- No Zoom, PagerDuty, Opsgenie or SMS. [Supported channels](https://heptapod.watch/docs/alerts/channels/) are email, Slack (bot token or incoming webhook), Microsoft Teams (Workflows URL), Discord (bot or webhook), Google Chat, Telegram (your own bot), Pushover, ntfy and signed JSON webhooks.
- Routing works by category (outage, failure, check error, warning, expiring, recovery, changes, system, servers) plus an optional check-type filter per channel. One channel cannot set different categories per check (such as uptime recoveries without DNS recoveries) or pick a single event inside a category.

### Oh Dear import

Import an Oh Dear account with a read-only API token in Settings → Import or from the CLI.

- Brings over HTTP monitors as sites (with tags and supported check settings), cron checks (each gets a new Heptapod ping URL you have to put into your jobs), one-off and recurring maintenance periods, and supported notification channels (keeping their active or paused state).
- In Settings → Import you assign new sites and tag or tag-group channels to clients. The CLI puts new sites in No client and skips tag and tag-group channels.
- Skips monitor-level destinations, unsupported channel types (Telegram, old Office 365 Teams connectors, Zoom, PagerDuty, Opsgenie, SMS), status pages and check history. Checks this server cannot run (such as Lighthouse without the browser service) and settings with no equivalent (crawl speed, probe locations) are skipped too.
- Report settings are stored for the Oh Dear-compatible API, though Heptapod sends no scheduled reports.
- The dry-run plan lists every skipped check, setting and destination before writing anything. After a UI import, a follow-up checklist covers cron ping URLs, status pages and history.

<details>
<summary>Rerunning the import</summary>

- Pick which sections to import: Sites and checks, Maintenance, Cron checks, Notification channels (`--only=sites,maintenance,cron,channels` on the CLI). Leave Sites and checks unchecked to keep local edits and avoid recreating deleted sites.
- Sites and channels match by Oh Dear ID, so reruns update in place without duplicates.
- When Sites and checks runs, Oh Dear overwrites local settings on imported sites and toggles checks to match. A check with invalid Oh Dear settings keeps its Heptapod settings.
- An imported site deleted in Heptapod is recreated. A site you added manually with the same URL is skipped, not taken over.
- Sites removed from Oh Dear stay in Heptapod.
- Existing sites keep their client assignment, and cron tasks keep their ping URLs.

</details>

More details in the [import reference](https://heptapod.watch/docs/reference/api/#import-monitors-from-an-oh-dear-account).

## Overview

Heptapod runs on your own server with Docker Compose and keeps results in PostgreSQL, with no per-site fees or hosted account. A Rust engine runs every check except Lighthouse and mail delivery, keeping container memory caps around 2.3 GiB without the browser service (a 4 GB VPS is enough) and about 4 GiB with Lighthouse.

The Status page shows only what needs attention, worst first, with the cause inline. Sites belong to clients, and each client can have its own alert channels, silent until you turn a category on. You can also email a client an incident summary or current findings by hand in their language and time zone. Alert sensitivity waits out short blips, and maintenance windows mute planned work with an optional catch-up alert afterward. If your monitoring server loses DNS or internet access, an outage guard probes independent targets and records Check error instead of flooding you with false Down alerts.

Every instance exposes a REST API with scoped tokens and serves OpenAPI 3.1 at `/api/openapi.json`. The docs are also published as Markdown at [llms.txt](https://heptapod.watch/llms.txt), alongside a [coding agent skill](https://heptapod.watch/docs/reference/coding-agents/) for Claude Code, Codex and others. A tested subset matches the Oh Dear API format, so `spatie/laravel-health`, `spatie/laravel-schedule-monitor` and the Oh Dear PHP SDK work against your instance.

## What it checks

- [Uptime](https://heptapod.watch/docs/checks/uptime/): status codes, body text or JSON assertions, response headers and redirects.
- [Performance](https://heptapod.watch/docs/checks/performance/): slow-response warnings and latency trends from uptime timings, with no extra requests.
- [Certificates](https://heptapod.watch/docs/checks/certificates/): TLS chain checks, expiry warnings and issuer changes.
- [Domain and DNS](https://heptapod.watch/docs/checks/domain-and-dns/): registration expiry via RDAP or WHOIS, and hourly DNS diffs against a baseline you accept.
- [Broken links and mixed content](https://heptapod.watch/docs/checks/broken-links-and-mixed-content/): one daily HTML crawl for dead links and `http://` assets on HTTPS pages.
- [Lighthouse](https://heptapod.watch/docs/checks/lighthouse/): daily headless Chromium audits for performance, accessibility, best practices and SEO (optional browser container).
- [Cron jobs](https://heptapod.watch/docs/checks/cron-heartbeats/): private ping URLs for scheduled tasks; warns on late finishes and fails on missed runs or non-zero exits.
- [Application health](https://heptapod.watch/docs/checks/application-health/): polls a `spatie/laravel-health` JSON endpoint, including Composer security advisories.
- [Sitemap](https://heptapod.watch/docs/checks/sitemap/): validates XML sitemaps and indexes, rotating through listed URLs on large sites.
- [Servers](https://heptapod.watch/docs/checks/servers/) (experimental, off by default): disk, memory, CPU and Linux PSI pressure from a read-only agent, linked to hosted sites.
- [Mail delivery](https://heptapod.watch/docs/checks/mail-delivery/) (experimental, off by default): scheduled canary emails checked through a mail relay for arrival, SPF, DKIM and DMARC.

<table>
  <tr>
    <td width="50%" valign="top">
      <picture>
        <source media="(prefers-color-scheme: dark)" srcset=".github/assets/check-dark.png">
        <img alt="Uptime check page for Kestrel Mobility's API, down with HTTP 503 Service Unavailable, showing the site's checks on the left, 24-hour response times and monthly uptime." src=".github/assets/check-light.png">
      </picture>
      Uptime check detail with the current failure, 24-hour response times and monthly uptime.
    </td>
    <td width="50%" valign="top">
      <picture>
        <source media="(prefers-color-scheme: dark)" srcset=".github/assets/incidents-dark.png">
        <img alt="Incidents page with a 30-day summary of 23 site incidents, four open incidents (broken links, scheduled tasks, security advisories and an HTTP 503 outage) and resolved uptime outages." src=".github/assets/incidents-light.png">
      </picture>
      Open and resolved incidents across sites, with cause, start time and duration.
    </td>
  </tr>
  <tr>
    <td width="50%" valign="top">
      <picture>
        <source media="(prefers-color-scheme: dark)" srcset=".github/assets/client-dark.png">
        <img alt="Client page for Kestrel Mobility listing three sites (one down with HTTP 503, one failed with 15 security advisories, one OK), 30-day uptime and the client's incidents." src=".github/assets/client-light.png">
      </picture>
      Client page with its sites, 30-day uptime and incident history.
    </td>
    <td width="50%" valign="top">
      <picture>
        <source media="(prefers-color-scheme: dark)" srcset=".github/assets/server-dark.png">
        <img alt="Experimental server page for web-busy showing 15% PSI waiting time, 73% 24-hour RAM peak, 62% root disk use and 24-hour charts for waiting, load per vCPU, CPU and RAM." src=".github/assets/server-light.png">
      </picture>
      Experimental server page with PSI waiting time, RAM, disk and 24-hour charts.
    </td>
  </tr>
</table>

## Install

```sh
curl -fsSL https://heptapod.watch/install.sh | sudo bash -s -- --domain monitor.example.com --owner-email owner@example.com --without-browser
```

Tested on Ubuntu and Debian (`amd64` and `arm64`) with a DNS record pointing to the server and inbound TCP 80/443. Without Lighthouse, 2 vCPU, 4 GB RAM and 40 GB disk are enough; with Lighthouse, drop `--without-browser` and use 4 vCPU, 8 GB RAM and 80 GB disk.

The installer verifies the bundle checksum, unpacks it into `/opt/heptapod`, writes `.env.prod`, starts the stack and creates the first Owner (printing a generated password once). Add `--install-docker` on Ubuntu or Debian if Docker is missing. Upgrade with `cd /opt/heptapod && sudo ./scripts/upgrade.sh`.

- [Install guide](https://heptapod.watch/docs/getting-started/install/) for all flags and running behind an existing reverse proxy.
- [Git checkout install](docs/deploy/operations.md#install-from-a-git-checkout) for other Linux distributions or building from source.
- [Operations guide](docs/deploy/operations.md) for upgrades, backups, memory limits and troubleshooting, plus a [Hetzner setup example](docs/deploy/hetzner.md).

## Documentation

The `docs/` directory is the reference for this release and is also published at https://heptapod.watch/docs/:

- Checks: [runs and queues](docs/checks/runs.md), [broken links and mixed content](docs/checks/broken-links-and-mixed-content.md), [performance](docs/checks/performance.md), [sitemap limits](docs/checks/sitemap.md), [servers](docs/servers.md) (experimental) and [mail delivery](docs/checks/mail-delivery.md) (experimental).
- Alerts and workflow: [notifications](docs/notifications.md), [channels](docs/channels.md), [webhook receivers](docs/webhook-receivers.md), [maintenance](docs/maintenance.md), [Oh Dear migration](docs/migrate-from-oh-dear.md), [API](docs/api.md) and [UI behavior](docs/ui.md).

The app itself does not serve `/docs/api`; read `docs/api.md` or fetch `/api/openapi.json` from any running instance.

## Contributing

Read [CONTRIBUTING.md](CONTRIBUTING.md) before opening a pull request and [DEVELOPMENT.md](DEVELOPMENT.md) to run Heptapod locally in Docker Compose. Participation follows the [Code of Conduct](.github/CODE_OF_CONDUCT.md). Report security issues privately via the [security policy](.github/SECURITY.md).

## Acknowledgements

Heptapod owes a lot to [Oh Dear](https://ohdear.app). Their focus on what actually matters when maintaining client sites shaped much of how this works. If you want monitoring outside your own infrastructure with checks from multiple regions, use Oh Dear. Thanks to Mattias Geniar and Freek Van der Herten for building it, and to [Spatie](https://spatie.be) for the open-source packages Heptapod depends on. Heptapod is an independent project and is not affiliated with or endorsed by Oh Dear.

## License

[AGPL-3.0-or-later](LICENSE). The Heptapod name and logo are not covered by the AGPL. Pull requests require a signed [Contributor License Agreement](CLA.md).
