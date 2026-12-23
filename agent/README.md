# Heptapod server agent

A small static Linux binary that reports one resource sample per minute from a server to a Heptapod instance.

## What it reads

Everything comes from files any user may read, `statfs`, and two read-only commands (`systemctl show`, and `apt-check` on Ubuntu). The agent needs no root.

| Value                            | Source                                           |
| -------------------------------- | ------------------------------------------------ |
| CPU used % and cores             | two readings of `/proc/stat`, one interval apart |
| Load (1, 5, 15 min)              | `/proc/loadavg`                                  |
| Memory total and available       | `MemTotal` and `MemAvailable` in `/proc/meminfo` |
| Uptime                           | `/proc/uptime`                                   |
| Pressure (PSI)                   | `/proc/pressure/{cpu,memory,io}`, see below      |
| Filesystems: size and free space | `/proc/self/mountinfo` plus `statfs` per mount   |
| Public IP addresses              | the network interfaces                           |
| Hostname, kernel, distribution   | `uname`, `/etc/os-release`                       |
| Reboot required                  | see below                                        |
| Pending and security updates     | see below                                        |
| Services with a problem          | `systemctl show`, see below                      |

- **Filesystems.** The agent reports at most 16 real filesystems, one per device. It skips tmpfs, devtmpfs, overlay, squashfs, proc, sysfs, cgroup and nsfs mounts, and everything under `/proc`, `/sys`, `/dev` and `/run`. It skips the boot partitions too (`/boot`, `/boot/efi` and anything else under `/boot`). It also skips automount points and network filesystems (NFS, CIFS/SMB, sshfs and other FUSE mounts, Ceph, GlusterFS, 9p). A disk that does not answer `statfs` within 3 seconds is left out, so a hung mount never stops the report. Mounts it cannot reach from its sandbox are left out, among them a separate `/home` (the unit sets `ProtectHome=yes`). A disk below a folder only root can open, such as `/var/lib/docker`, still works: `statfs` only needs access to the folder above it.
- **Pressure.** Per resource, the agent sends the percent of time some (`some`) or all (`full`) non-idle tasks waited since its previous read, from the kernel's cumulative totals and a monotonic clock. A resource is left out after the agent starts (no previous read), when its file is missing or unreadable in either read (Linux before 4.20, PSI switched off as on RHEL 8, some containers), or when a counter went down. Without any, the report has no `pressure`.
- **IP addresses.** The agent reports at most 16 public unicast addresses. Loopback, link-local, private (RFC 1918, IPv6 ULA) and shared (100.64.0.0/10) addresses are left out. The instance uses the addresses only to suggest which sites run on this server.
- **Reboot required.** If `/run/reboot-required` exists, the agent reports `true`. Ubuntu, and Debian with unattended-upgrades, create this file. On Ubuntu its absence means `false`. On Debian the agent also reports `true` when a `/boot/vmlinuz-*` newer than the running kernel is installed. Elsewhere the value is `null` (unknown).
- **Updates.** On Ubuntu the agent runs `/usr/lib/update-notifier/apt-check`. That is the script behind the login message. It runs again only after `/var/lib/dpkg/status` or `/var/lib/apt/lists` changes; a failed run is retried after 15 minutes. Debian and other distributions report both counts as `null`: they have no count that works without root and without network, and the agent never runs `apt update`.
- **Services.** For each report the agent runs `systemctl show` for the loaded services, with a time limit of 10 seconds, and sends only those with a problem: services that failed and services systemd restarted since the previous report. Never the full list, and not how many there are. Each entry has the unit name, `failed` or `restarting`, systemd's result (such as `exit-code`), when it failed, the number of automatic restarts since the previous report and whether a timer starts it. At most 16 are sent, failed ones first. A failed service that is starting again, and a timer's job that is running again, stays listed as failed until that run ends. A service that crashed and waits for its automatic restart (`RestartSec`) counts as failed too, since its first crash, until it has run for 15 minutes; one that restarts at least once between two reports is listed as restarting instead. The first report after the agent starts counts no restarts. The value is `null` (unknown) when systemd cannot be read: `systemctl` is missing, fails or takes too long, or the bus refuses the agent's user (see [Permissions](#permissions)). The agent logs the reason once, and `--dry-run` prints it.

## Proxy

The agent honours `HTTPS_PROXY`, `HTTP_PROXY`, `ALL_PROXY` and `NO_PROXY` (upper or lower case) for its reports, through its HTTP library: the first of `ALL_PROXY`, `HTTPS_PROXY`, `HTTP_PROXY` that is set is used for the instance, whatever its scheme. An endpoint on `localhost` or a loopback address never goes through a proxy. The unit sets no proxy variables; add them with a drop-in if the server needs one.

## What it never does

- It runs no remote commands and opens no listening port. The only things it reads from the instance's response are the next interval and the `Retry-After` header.
- It does not update itself. You upgrade by re-running the install script.
- It sends no logs, process lists, lists of healthy services, package lists, file contents or traces.
- It runs no subprocess except `systemctl show` and, on Ubuntu, `apt-check`. It never starts, stops or restarts a service.
- It does not follow redirects, and it sends its token only over HTTPS. Plain HTTP is allowed only to `localhost`, for testing, and with `--host-root` to its one fixed address (see below).
- It never logs response bodies or the token.

## Permissions

The systemd unit is in [`packaging/heptapod-agent.service`](packaging/heptapod-agent.service). The binary prints the same unit with `heptapod-agent --print-unit`, so the install script and the binary always match. The unit sets:

- `User=heptapod-agent`: a permanent system account that the install script creates. It is locked: no password, no login shell, no home directory, no extra groups;
- `DynamicUser=yes`: kept for its sandbox, such as removing the service's IPC objects when it stops. Without the account, systemd falls back to a throwaway user of the same name;
- `NoNewPrivileges=yes` and an empty `CapabilityBoundingSet=`;
- `ProtectSystem=strict`, `ProtectHome=yes` and `PrivateTmp=yes`: the whole file system is read-only, and `/home` and `/root` are hidden;
- `PrivateDevices=yes`, `ProtectKernelModules=yes`, `ProtectKernelTunables=yes`, `ProtectKernelLogs=yes` and `RestrictSUIDSGID=yes`: no device nodes, no access to kernel modules, tunables or the kernel log, no setuid files;
- `RestrictAddressFamilies=AF_INET AF_INET6 AF_UNIX AF_NETLINK`: AF_NETLINK is only used to list the interface addresses;
- `LoadCredential=token:/etc/heptapod-agent/token`: systemd hands the root-only token to the service. The agent never reads it from arguments or environment variables.

**Why a permanent account.** `systemctl` asks systemd over the D-Bus system bus. `dbus-daemon`, the default on Debian and Ubuntu, refuses systemd's throwaway users, so an agent running as one cannot see services there. Versions of this agent without the account report everything except services. If the script cannot create the account, it prints a warning and installs the agent anyway; services then stay unknown wherever the bus refuses throwaway users.

The agent reads the endpoint URL from `/etc/heptapod-agent/endpoint`. The instance must be reachable from the server over HTTPS. If your instance is only reachable through a VPN, the server must be in that VPN too.

## Install, upgrade, uninstall

You need root, systemd, amd64 or arm64, `curl` and `sha256sum`. Heptapod shows the install command when you add a server. It has this form:

```sh
curl -fsSLO --proto '=https' https://github.com/heptapodwatch/heptapod/releases/download/vX.Y.Z/install.sh
sudo sh install.sh --version vX.Y.Z --endpoint https://heptapod.example.com/agent/v1/report
```

The script then asks for the agent token and hides your input. To pass the token from a file instead, redirect it to stdin:

```sh
sudo sh install.sh --version vX.Y.Z --endpoint https://heptapod.example.com/agent/v1/report < token.txt
```

`--token hpa_...` also works, but then the token ends up in your shell history and in sudo's log, so the script warns about it.

The script:

1. downloads `heptapod-agent-linux-<arch>` and `SHA256SUMS` from the GitHub release `vX.Y.Z` over HTTPS only (redirects included), and checks the checksum;
2. checks the endpoint and the token with the new binary (`heptapod-agent --check-config`) before it changes anything;
3. creates the locked system account `heptapod-agent` if it is missing;
4. installs the binary as `/usr/local/bin/heptapod-agent`;
5. writes the endpoint (`/etc/heptapod-agent/endpoint`) and the token (`/etc/heptapod-agent/token`, mode 0600, root only);
6. prints a dry-run sample, then installs, enables and starts `heptapod-agent.service`;
7. waits up to 90 seconds for the service's first accepted report.

If an account or group named `heptapod-agent` exists that the script did not create, it stops before it changes anything.

The binary and the script come from the GitHub release, never from your Heptapod instance. The instance only hands out the endpoint and the token.

**Upgrade.** Download the new version's `install.sh` and run it with the new `--version`. Without `--endpoint`, it keeps the installed endpoint. At the token prompt, press Enter to keep the installed token.

**Uninstall.**

```sh
sudo sh install.sh --uninstall
```

This stops and disables the service and removes the unit, the binary, `/etc/heptapod-agent` and the account `heptapod-agent`, if the script created it. The agent keeps no other state.

## Verifying the download

The checksum check inside the script only catches damaged downloads: `SHA256SUMS` comes from the same place as the binary. To check that `install.sh` and the binary were built from this repository by its release workflow, verify their GitHub artifact attestations with the [GitHub CLI](https://cli.github.com/). Check the script before you run it with `sudo`:

```sh
gh attestation verify install.sh --repo heptapodwatch/heptapod \
  --signer-workflow heptapodwatch/heptapod/.github/workflows/release-bundle.yml
```

After the install, check the binary the same way:

```sh
gh attestation verify /usr/local/bin/heptapod-agent --repo heptapodwatch/heptapod \
  --signer-workflow heptapodwatch/heptapod/.github/workflows/release-bundle.yml
```

## Heptapod's own host

Every Heptapod install runs this agent as its `host-agent` service to monitor the host it runs on (System → Server). There it runs in a container with `--host-root /host`, the host's `/` bind-mounted recursively and read-only at `/host`, as a slave of the host's mounts:

- it reads every file below `/host` instead of `/`, and the host's mounts from its own mount table below `/host`, renamed to their host paths;
- at its start it refuses to report while any mount below `/host` that it can reach is writable (`--allow-writable-host-mounts` lifts that for rootless Podman development stacks, which cannot mount recursively read-only);
- the host name comes from `/host/etc/hostname`;
- it never runs `apt-check`; on Ubuntu it reads the update counts from `/host/var/lib/update-notifier/updates-available`, the login message's text that update-notifier writes (as root, in the C locale: "5 updates can be applied immediately.", "3 of these updates are standard security updates.", or the older "12 packages can be updated.", "7 updates are security updates."). It reads the file again only after it changed; a missing or unreadable file leaves both counts `null`;
- the container's own network interfaces have no public addresses to report;
- it cannot reach systemd, so the services are always `null` (unknown);
- it reports only to `http://app:8081/agent/v1/report`, a fixed address on the Compose project's internal network, never through a proxy, and reads no endpoint file.

The app writes the token into a volume the container reads at `/etc/heptapod-agent` (`CREDENTIALS_DIRECTORY` points there). Until the token is there, the agent waits and looks again every minute.

## Debugging

```sh
heptapod-agent --once --dry-run   # print the sample that would be sent, then exit
heptapod-agent --version
journalctl -u heptapod-agent      # sends, rejections and back-off
```

The agent logs the first accepted report and every change of state. A rejected token (HTTP 401) is logged once and retried every 10 minutes. A removed server (404) is retried every 15 minutes. Instance errors are retried after 30 seconds, then every minute. A 503 with `Retry-After` (maintenance) is retried at that time, but the agent never sleeps longer than a minute before the next try. A 429 waits for its `Retry-After`, at most one hour. During an outage the agent keeps at most one unsent sample.

## Development

```sh
cd agent
cargo clippy --locked --all-targets -- -D warnings && cargo test --locked
sh build.sh 0.0.0-dev /tmp/heptapod-agent   # requires musl rustup targets + zig/cargo-zigbuild (or agent/Dockerfile)
```

The request and response format is ingest contract v1. The tests check every response row with a fake instance, and every collector with fixture files in `testdata/`.
