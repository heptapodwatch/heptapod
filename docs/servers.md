---
title: Servers
description: Monitor disk, memory, CPU pressure, failed services, and availability of your Linux servers with a lightweight agent, and link them to the sites they host.
---

When a site slows down or stops responding, the fastest way to narrow down the cause is knowing whether the server itself ran out of disk space, memory, or CPU. Servers adds a lightweight host monitoring layer next to your site checks. Install a small read-only Linux agent on each host, link its sites, and get alerted before a full disk or runaway process takes them offline.

## What Servers monitors

The Rust agent sends one small metric sample every minute over HTTPS and keeps 14 days of history in Heptapod:

- **Resources:** Disk usage per mount (up to 16 local filesystems), RAM usage and 24-hour peaks, CPU usage, and 5-minute load average. Reports Linux pressure stall information (PSI) where the kernel supports it.
- **Services:** systemd services that failed or keep restarting. The agent sends only services with a problem, never the full list.
- **System facts:** Uptime, hostname, OS and kernel version, and agent version. Also reports reboot-required status (Ubuntu and Debian), pending OS and security updates (Ubuntu), and public IPs (used only to suggest site links).
- **Capacity trends:** Automatic 14-day usage verdicts per resource and disk-full forecasts once a mount grows steadily for a week.

The agent is strictly outbound and read-only:

- It does not open any listening ports, accept remote commands, or update itself automatically.
- It is not an APM tool: it does not collect logs, traces, process lists, or file contents.
- It does not run as root. The installer creates a locked system account, `heptapod-agent`, without a password, login shell, or home directory.

See the [agent README](https://github.com/heptapodwatch/heptapod/blob/main/agent/README.md) for the exact files read, filesystem exclusions, proxy environment variables, and systemd sandboxing rules.

## Add a server and install the agent

**Servers** is in the sidebar for Owners and Admins. Members do not see servers, server alerts, or the server card on sites.

Each host needs Linux with systemd on `amd64` or `arm64`, `curl`, `sha256sum`, and outbound HTTPS access to your Heptapod instance.

1. Open **Servers** and select **Add server**.
2. Enter a name for the server and select **Add server**.
3. Under **Install the agent**, copy the **Install command** and run it on the target host.
4. When prompted, paste the **Agent token** shown on the page (input is hidden, and the token is displayed only once).

The install command follows this shape:

```sh
d=$(mktemp -d) \
  && cd "$d" \
  && curl -fsSLO --proto '=https' https://github.com/heptapodwatch/heptapod/releases/download/vX.Y.Z/install.sh \
  && sudo sh install.sh --version vX.Y.Z --endpoint https://monitor.example.com/agent/v1/report
```

Once the first sample arrives, the server switches from **Awaiting first report** to **Reporting** and metrics appear on the page.

### Verifying downloads

The installer script and binary always download from the matching GitHub release, never from your Heptapod instance. The script verifies `SHA256SUMS` automatically, and **Download, verify the checksum, then run** on the server page shows a variant that checks the script's checksum before running it.

If you have the [GitHub CLI](https://cli.github.com/), you can also verify build provenance before running `install.sh` and after installing the binary:

```sh
gh attestation verify install.sh --repo heptapodwatch/heptapod \
  --signer-workflow heptapodwatch/heptapod/.github/workflows/release-bundle.yml

gh attestation verify /usr/local/bin/heptapod-agent --repo heptapodwatch/heptapod \
  --signer-workflow heptapodwatch/heptapod/.github/workflows/release-bundle.yml
```

### Upgrading, rotating tokens, and troubleshooting

- **Upgrade the agent:** Run the install command on the host again with the new version. It installs the agent release that matches your Heptapod version; press Enter at the token prompt to keep the existing token.
- **See services on an existing server:** Run the install command on the host again. Older agents do not report services. The installer also creates the `heptapod-agent` account, because the message bus on Debian and Ubuntu refuses the temporary user older installs run as. Until then, **Services** on the server page says **Unknown** and shows the command.

    Services that failed long ago send an alert with the first report after the upgrade. To avoid a burst, snooze the server first, ignore the services you do not need, then end the snooze. Only the issues still open then send an alert.

- **Rotate a token:** Select **Rotate token…** on the server page, then re-run the installer with the new token. The old token stops working immediately.
- **Inspect agent logs or test a sample:**

    ```sh
    heptapod-agent --once --dry-run   # print the sample that would be sent, then exit
    heptapod-agent --version
    journalctl -u heptapod-agent      # delivery status, rejections, and retry backoff
    ```

- **Remove a server and uninstall:** Select **Remove server…** on the server page to delete the server, unlink its sites, delete its 14 days of samples, and revoke its token immediately. Then remove the binary, config, systemd unit, and account on the host with:

    ```sh
    sudo sh install.sh --uninstall
    ```

## Link sites

Link each site to the server it runs on so every site page shows its host card and each server page lists its hosted sites with problem sites sorted first.

- Select **Link site…** on a server page, or choose **Server** in a site's settings.
- Each site belongs to one server at a time; linking it to another server moves it there.
- **Suggested from DNS** lists unlinked sites whose DNS check resolves to a public IP address reported by the server. Sites behind a CDN resolve to the CDN's IP instead and will not appear in suggestions.

## Reading server metrics

The **Servers** list summarizes each host over the last 24 hours. Opening a server adds 7-day and 14-day charts plus capacity summaries.

- **Waiting (PSI):** Shows the share of the last 24 hours processes waited for CPU, memory, or disk I/O, with the main bottleneck and a 10% dashed line. On kernels without PSI, Heptapod falls back to 5-minute load per vCPU (as the share of the day at or above threshold) and sorts those hosts after PSI-capable ones.
- **RAM peak and Disk used:** **RAM peak** shows the highest RAM usage in the last 24 hours, with a ring marking current usage. **Disk used** shows current usage on the fullest watched mount, with a ring marking its 24-hour peak.
- **Meter colors:** Grey means healthy. Orange (**Near threshold**) means the level sustained across the alert's duration is within 10 percentage points of the alert threshold—brief spikes do not turn a meter orange. Red (**Low memory** or **Almost full**) means an alert is open.
- **Disk-full forecast:** Once a mount's daily low point rises for at least 7 consecutive days, Heptapod estimates how many days remain until the disk fills at that rate.
- **14-day usage summaries:** Each server page summarizes every resource over the last 14 days (for example, _mostly unused_, _tight at peaks_, _short_, or _over the threshold all day_). Use **Usage over 14 days** on the Servers list to filter hosts that are running tight or have spare capacity.

:::note
PSI requires Linux 4.20 or later (or a kernel with PSI backported). RHEL 8 and AlmaLinux 8 include PSI but disable it by default—add `psi=1` to your kernel boot parameters there if you want **Waiting** metrics. Load averages are always reported regardless of kernel version.
:::

## Alerts, thresholds, and snoozing

A resource issue opens when every sample across the configured duration stays at or above the threshold. A missed report breaks the streak, and the first sample back below the threshold resolves the issue.

| Issue                            | Default threshold         | Allowed threshold | Default duration | Allowed duration |
| -------------------------------- | ------------------------- | ----------------- | ---------------- | ---------------- |
| **Disk almost full** (per mount) | `90%` used                | `1–100%`          | `15 min`         | `1–1,440 min`    |
| **Low memory**                   | `90%` of RAM used         | `1–100%`          | `10 min`         | `1–1,440 min`    |
| **High load**                    | `2.0 × vCPU` (5-min load) | `0.1–100 × vCPU`  | `15 min`         | `1–1,440 min`    |
| **No report**                    | `2 min` without a report  | `2–60 min`        | —                | —                |

To customize thresholds for a single server, select **Settings…** on its page. Under **Alert thresholds**, edit any value or duration (each disk mount can have its own threshold) or select **Reset** to restore the default. Under **Mounts**, clear a mount's checkbox to ignore it; ignored mounts stop alerting and close any open disk issue without sending a recovery alert.

Heptapod checks for missing reports every 5 minutes, and the next arriving report resolves **No report**.

### Failed and restarting services

A **Service failing** issue opens for each systemd service with a lasting problem. The limits are fixed:

| Service            | Opens                                                        | Resolves                           |
| ------------------ | ------------------------------------------------------------ | ---------------------------------- |
| Runs continuously  | After it has been failed for 5 minutes                       | When it runs again                 |
| Started by a timer | When 2 runs in a row failed, so one bad night sends no alert | After a run that succeeded         |
| Keeps restarting   | After 5 automatic restarts within 15 minutes                 | After 15 minutes without a restart |

- **One issue per service:** a service that keeps restarting until systemd gives up stays one issue.
- **Long waits between restarts:** a service that crashes again after each restart counts as failed since its first crash, even if systemd waits minutes before each restart.
- **Services section:** the server page lists every service with a problem, with its state, since when, and its restarts in the last 15 minutes. A timer's job that failed once shows as **Failed once** there, without an issue.
- **Ignore a service:** select **Ignore** next to it, or clear it under **Services** in **Settings…**. Its open issue closes without a recovery alert, and it never opens another one. It stays listed as ignored; select **Stop ignoring** to undo it.
- **After a reboot:** systemd forgets that a timer's job failed. Its issue closes without a recovery alert, and opens again if the next 2 runs fail.
- **Agent restarts:** if the agent restarts while a failing timer's job is running, that issue can resolve early, and it opens again after 2 more failures.
- **At most 16 services:** the agent reports no more at once, ignored ones included. Clear old failures with `systemctl reset-failed <service>`.
- **Unknown:** when the agent cannot read systemd, **Services** says **Unknown**. Nothing opens or resolves until it can.

To find the cause, run `systemctl status <service>` and `journalctl -u <service>` on the server.

### Pending reboot

A server shows the **Warning** **Reboot pending for N days** once its agent has reported a required reboot for 14 days in a row. It is not an issue: it sends no alert, is not counted on **Status** or by the Heptapod mark, and does not appear in **Incidents**. The server page and the **Servers** list show it; the list's **Status** filter has a **Warning** option for it.

- **Shorter than that:** the server page and the list show **Reboot required** as a fact. Updates that need a reboot are routine, and most servers reboot within a few days.
- **When it ends:** the first report after a reboot ends it at once; if the rebooted server still needs a reboot, a new count starts. Without a reboot it ends only after an hour of reports, one a minute without a gap, that say no reboot is needed. A single report, a report that cannot tell, or a pause in reporting never resets the count.
- **Precedence:** an open issue or **No report** shows instead of the Warning, and the **Warning** filter lists only servers that show it.
- **Change it:** under **Settings…**, set **Warn about a pending reboot after** (`0–365` days, default `14`). `0` turns it off.

:::note
**Heptapod downtime grace window:** If Heptapod goes down for over 90 seconds or enters maintenance mode during an upgrade, **No report** pauses briefly. After Heptapod returns, it waits at least 3 minutes (or the server's own threshold, if longer) before alerting. This grace window relies on the container healthcheck and applies to outages up to 15 minutes. Keep your agents upgraded so they retry within one minute after an outage.
:::

### Snooze a server

Select **Snooze** on a server page to silence alerts for 1 hour, 1 day, 7 days, or **Until a date…** (select **End snooze** to cancel early). Samples continue arriving and issues still open and resolve normally:

- Any issue still open when the snooze ends sends its alert at that time.
- Issues that resolve before the snooze ends do not send a recovery alert.

### Who gets server alerts

Server alerts are controlled by the **Servers** category in notification settings (**Immediately**, **Digest**, or **Off**):

| Channel                                | Servers category        |
| -------------------------------------- | ----------------------- |
| Personal channels of Owners and Admins | On by default           |
| Team channels (all sites)              | Off by default (opt in) |
| Team channels scoped to one client     | Not available           |
| Client channels and Members' channels  | Not available           |

Quiet hours hold server alerts until quiet hours end, and digests group server alerts alongside site alerts; see [Notifications](./notifications.md). Recovery alerts go to every channel that received the original problem immediately. For webhook payloads, see [Webhook receivers](./webhook-receivers.md).

## API access

Owner and Admin API tokens scoped to all clients can read servers and issues (`servers:read`) and snooze or unsnooze server alerts (`servers:snooze`), such as around a deployment. See the [API guide](./api.md) and the [API endpoint reference](https://heptapod.watch/docs/reference/api/endpoints/) for request and response schemas.

## Heptapod's own server

Heptapod monitors the server it runs on with the same agent and the same alert thresholds, on every install. Nothing needs to be installed or added: installing or upgrading Heptapod starts the agent as the `host-agent` service.

- **Where:** Owners and Admins open it under **System → Server**. It shows the same values, charts, 14-day summaries and disk-full forecasts as a server page. There is nothing to link, rename, remove or snooze.
- **Settings:** the settings button on that page (**Server settings**) changes its thresholds and the mounts it shows, as **Settings…** does for a server.
- **Services:** not reported, because its agent runs in a container and cannot read systemd.
- **Alerts:** its problems are system issues, not server issues. A disk at its threshold, low memory, high load and no report from its agent each open one. It shows in the **System** box on Status and under **System** in **Incidents**. Its System alert goes to Owners, opted-in Admins and team channels subscribed to System alerts.
- **Not a server:** it is not listed under **Servers** and does not appear in the servers API, search, the server counts or a site's **Server** field.
- **No report:** if its agent never starts or stops reporting, **No report from the Heptapod server's agent** opens as a system issue a few minutes later.
- **Pending reboot:** a reboot it has needed for 14 days (or the days set in **Server settings**) shows the same **Warning** on **System → Server** as on a server page. It opens no system issue and sends no alert.
- **Reported values:** public IP addresses are not reported, because the agent runs in a container. Pending and security updates come from the count Ubuntu shows at login (update-notifier); on other distributions they stay unknown.
- **Free disk space:** System health keeps its own low free-space check of the folders Heptapod writes to (warning below 20 % free, critical below 10 %). A disk can therefore open both that issue and this server's disk issue.
