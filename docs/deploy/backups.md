---
title: Backups
description: Scheduled encrypted backups, off-server copies, retention policy, and tested database restoration.
---

Heptapod creates an encrypted backup every day at **02:30 UTC**, after running retention cleanup at **02:00 UTC**. Each archive is a password-encrypted ZIP containing a PostgreSQL dump and local files from `storage/app` (such as uploaded client logos).

By default, archives are written to the `backups` Docker volume on the same server (`/backups/Heptapod/`). A backup stored only on the same server does not survive server loss. Copy archives off the server on a schedule, or point `BACKUP_DISK=s3` at S3-compatible object storage (see [Configuration](./configuration.md)).

:::caution
If you store application files on S3 (`HEPTAPOD_STORAGE_DISK=s3`), objects in that S3 bucket are not included in the backup ZIP. Enable bucket versioning and separate backup or replication policies for that bucket.
:::

## Schedule and retention

Daily cleanup applies these defaults (configured in `.env.prod` and visible under **System → Settings → General**):

- Keep all backups for **7 days** (`BACKUP_KEEP_ALL_DAYS`)
- Keep daily backups for **16 days** (`BACKUP_KEEP_DAILY_DAYS`)
- Keep weekly backups for **8 weeks** (`BACKUP_KEEP_WEEKLY_WEEKS`)
- Keep monthly backups for **4 months** (`BACKUP_KEEP_MONTHLY_MONTHS`)
- Keep yearly backups for **2 years** (`BACKUP_KEEP_YEARLY_YEARS`)
- Delete the oldest backups once total size exceeds **5000 MB** (`BACKUP_MAX_MEGABYTES`)

Pre-upgrade backups created by `scripts/upgrade.sh` live separately under `/backups/upgrade-lifecycle` and retain the latest `3` archives by default (`HEPTAPOD_UPGRADE_BACKUP_KEEP`).

## View, run, and copy backups off-server

Owners see recent archives and run outcomes under **System → Updates & backups**, and can trigger an on-demand backup there. The web UI never restores a backup; restoration always runs on the server.

Commands below use a hosted installation in `/opt/heptapod` with `sudo` (on a Git checkout in `$HOME/heptapod`, omit `sudo`). To trigger a backup manually and copy archives off the Docker volume:

```sh
cd /opt/heptapod
sudo docker compose --env-file .env.prod exec app php artisan backup:run --no-interaction
sudo docker compose --env-file .env.prod cp app:/backups /srv/heptapod-backup-export
sudo chmod 700 /srv/heptapod-backup-export
```

Copy `/srv/heptapod-backup-export` to off-server storage (another server, an object bucket, or your regular backup tool).

## Keep encryption keys separately

A backup requires three things to restore:

1. The `.zip` archive
2. `BACKUP_ARCHIVE_PASSWORD`
3. `APP_KEY` (plus `APP_PREVIOUS_KEYS` if you ever rotated keys)

Store `.env.prod` in a password manager or separate secrets vault, not only beside the backup archives.

## Restore

Restore onto a fresh instance running the same Heptapod release with the same `APP_KEY` and `BACKUP_ARCHIVE_PASSWORD`, into an empty database. Never restore over live tables.

Run the steps below one at a time from `/opt/heptapod` (omit `sudo` on a Git checkout) and stop immediately if any command fails.

1. Stop all writers (`worker`, `dispatcher`, `scheduler`, and `engine`), put the app into maintenance mode, and copy the archive into the `app` container:

    ```sh
    cd /opt/heptapod
    sudo docker compose --env-file .env.prod stop worker dispatcher scheduler engine
    sudo docker compose --env-file .env.prod exec app php artisan down
    sudo docker compose --env-file .env.prod cp /srv/restore/backup.zip app:/tmp/restore.zip
    ```

2. Decrypt and extract the archive with the shipped recovery script (`scripts/restore-backup.php`). It reads `BACKUP_ARCHIVE_PASSWORD` from the container environment, keeping the password out of shell history. It also decrypts in 1 MiB chunks to stay within the `app` container's 384 MiB memory limit:

    ```sh
    sudo docker compose --env-file .env.prod exec app php scripts/restore-backup.php /tmp/restore.zip /tmp/restore
    ```

3. Check the extracted SQL dump filename in `/tmp/restore/db-dumps`:

    ```sh
    sudo docker compose --env-file .env.prod exec app ls /tmp/restore/db-dumps
    ```

    Replace `DUMP.sql` with that filename, then import the database dump, restore local `storage/app` files, and remove the temporary decrypted files:

    ```sh
    sudo docker compose --env-file .env.prod exec -T app cat /tmp/restore/db-dumps/DUMP.sql \
      | sudo docker compose --env-file .env.prod exec -T postgres sh -c 'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"'
    sudo docker compose --env-file .env.prod exec app cp -a /tmp/restore/storage/app/. /app/storage/app/
    sudo docker compose --env-file .env.prod exec app rm -rf /tmp/restore /tmp/restore.zip
    ```

4. Run migrations, leave maintenance mode, start the writer services, and verify system health:

    ```sh
    sudo docker compose --env-file .env.prod exec app php artisan migrate --force --no-interaction
    sudo docker compose --env-file .env.prod exec app php artisan up
    sudo docker compose --env-file .env.prod up -d worker dispatcher scheduler engine
    sudo docker compose --env-file .env.prod exec app php artisan heptapod:system-health
    ```

:::tip
Test a restore on a separate server before you need one. Verifying that an archive opens does not prove the SQL dump imports cleanly.
:::

## Backup health alerts

A failed backup opens the `backup_failed` system issue, and going **26 hours** without a successful backup opens `backup_stale`. Both appear under **System → System health** and notify Owners, opted-in Admins, and any team channels subscribed to System alerts.

A stopped server cannot report itself. Configure an external [watchdog](../watchdog.md) to alert you when the server or scheduler goes down.
