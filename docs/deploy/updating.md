---
title: Updating
description: Upgrade Heptapod safely with scripts/upgrade.sh, follow drain progress, and recover or roll back if needed.
---

**System → Updates & backups** shows your installed version, whether a newer release is available, and release notes for every skipped version (including security notices). When a release or security fix is waiting, Owners and Admins also see a pulsing Heptapod mark in the sidebar.

Upgrades run on the server with `scripts/upgrade.sh`. The script validates disk space and configuration, creates a pre-upgrade backup, runs migrations, swaps containers, and verifies every service before leaving maintenance mode.

## Before you upgrade

1. Read the release notes for every version between your installed release and the target under **System → Updates & backups** or on the [GitHub releases page](https://github.com/heptapodwatch/heptapod/releases).
2. Copy a recent backup off the server (see [Backups](./backups.md)). The upgrade script creates a local pre-upgrade archive on the same host, which protects against a failed upgrade but not host loss.
3. Plan for a short maintenance window. Draining the `worker` and `engine` containers waits for running crawls to finish, which can take up to about 21 minutes (`stop_grace_period: 1275s`). If you run an external [watchdog](../watchdog.md), expect a missed-heartbeat alert when an upgrade takes longer than the watchdog's grace time.

## Upgrade a hosted install

On a hosted installation (`/opt/heptapod`), upgrade to the latest published release:

```sh
cd /opt/heptapod
sudo ./scripts/upgrade.sh
```

To upgrade to a specific `vX.Y.Z` release tag instead of the latest:

```sh
cd /opt/heptapod
sudo ./scripts/upgrade.sh --to vX.Y.Z
```

What `scripts/upgrade.sh` does:

- Checks free disk space (at least 12 GiB plus twice the current database size), worker memory budgets (`heptapod:worker-memory`), and `.env.prod` configuration while the current stack stays online. If the release images are already pulled, the disk floor is 6 GiB instead of 12 GiB.
- Adds this release's Rust check engine list when `.env.prod` has no `HEPTAPOD_RUST_ENGINE_CHECK_TYPES` line. If the PHP worker pools still hold an installer default, it also sets `HEPTAPOD_FAST_CONCURRENCY=1`, `HEPTAPOD_CRAWL_CONCURRENCY=0`, `HEPTAPOD_CRAWL_MEMORY_LIMIT_MB=256`, and `WORKER_MEMORY_LIMIT=560m`. Other pool values stay, and the script prints the suggested ones. A set list, including an empty one, never changes (see [Configuration](./configuration.md#rust-check-engine)).
- Downloads and checksum-verifies the release bundle, unpacks it into `releases/<tag>`, pulls and verifies the release images, and pins immutable image digests in `.env.prod`.
- Turns on maintenance mode, stops `worker`, `dispatcher`, `scheduler`, and `engine` gracefully, and creates a local pre-upgrade encrypted backup (retaining the latest `HEPTAPOD_UPGRADE_BACKUP_KEEP` archives, default `3`).
- Runs database migrations, starts the new containers, waits until every service and supervised worker pool is `RUNNING`, and leaves maintenance mode.
- Prunes obsolete labeled images and older release folders, keeping the current and previous releases. Docker volumes are never removed.

## Upgrade a Git checkout

On a Git checkout (`$HOME/heptapod`, as a user in the `docker` group), check out the target release tag first, then run the upgrade script without `sudo`:

```sh
cd "$HOME/heptapod"
git fetch --tags
git checkout vX.Y.Z
./scripts/upgrade.sh
```

If you build images from source instead of pulling published images, pass `--build`:

```sh
./scripts/upgrade.sh --build
```

:::caution
Do not force-kill workers to speed up an upgrade. That can leave unfinished jobs behind. Follow drain progress in a second terminal with `sudo docker compose --env-file .env.prod logs --follow worker` (omit `sudo` on a Git checkout). If the Rust check engine handles crawls, also check `logs --follow engine`.
:::

## Recovery and rollback

If a failure happens before migrations start, `scripts/upgrade.sh` restores the previous configuration (including the worker pools), restarts the old services, and leaves maintenance mode.

If a failure happens during migrations, container swap, or worker startup, maintenance mode stays on and writer services stay stopped. Read the error and use the recovery commands printed by the script:

- **Resume forward** after fixing the reported cause:

    ```sh
    sudo ./scripts/upgrade.sh --resume
    ```

- **Roll back images and configuration only** when no database migrations ran:

    ```sh
    sudo ./scripts/rollback.sh
    ```

- **Roll back with the pre-upgrade backup** to restore the previous images, configuration, database, and local storage:

    ```sh
    sudo ./scripts/rollback.sh --restore-backup
    ```

    You can also pass the exact archive path printed by the failed upgrade run (`sudo ./scripts/rollback.sh --restore-backup /path/to/archive.zip`).

Once an upgrade reaches release acceptance (`artisan up`), `scripts/rollback.sh` refuses to run so it cannot discard data written after release. Returning to an older release after that point requires a manual [backup restore](./backups.md#restore) with the matching release files. Never run `php artisan migrate:rollback`.

## After the upgrade

Sign in, open a site, and run a check. Check **System → Health** (or run `sudo docker compose --env-file .env.prod exec app php artisan heptapod:system-health`) to confirm every service is healthy.

Preview and apply the check-schedule rebalance so scheduled checks stay evenly spread across the hour:

```sh
cd /opt/heptapod
sudo docker compose --env-file .env.prod exec app php artisan heptapod:checks:rebalance-schedule --dry-run
sudo docker compose --env-file .env.prod exec app php artisan heptapod:checks:rebalance-schedule
```

On a Git checkout (`$HOME/heptapod`), run the same commands without `sudo`.
