<?php

declare(strict_types=1);

namespace Heptapod\SystemHealth;

use Heptapod\Contracts\DiskSpaceReader;
use Illuminate\Support\Facades\Log;
use RuntimeException;

final readonly class DiskSpaceIssues
{
    public function __construct(private DiskSpaceReader $reader) {}

    /** @return list<string> Required local writes, plus PostgreSQL only when visible or explicitly configured. */
    public function paths(): array
    {
        $paths = [storage_path(), '/backups'];
        $backupDisks = config()->array('backup.backup.destination.disks');
        foreach ($backupDisks as $disk) {
            if (is_string($disk) && config('filesystems.disks.'.$disk.'.driver') === 'local') {
                $paths[] = config()->string('filesystems.disks.'.$disk.'.root');
            }
        }
        // Spatie creates its temporary workspace only during a backup. Until then its existing parent owns the write.
        $workspace = config()->string('backup.backup.temporary_directory');
        while (! file_exists($workspace) && dirname($workspace) !== $workspace) {
            $workspace = dirname($workspace);
        }
        $paths[] = $workspace;
        $postgres = $this->postgresDataPath();
        if ($postgres !== null) {
            $paths[] = $postgres;
        }

        return array_values(array_unique($paths));
    }

    /** The configured PostgreSQL data path, else the default one when it is mounted into this container. */
    public function postgresDataPath(): ?string
    {
        $postgres = config('heptapod.system_issues.postgres_data_path');
        if (is_string($postgres) && $postgres !== '') {
            return $postgres;
        }

        return is_dir('/var/lib/postgresql/data') ? '/var/lib/postgresql/data' : null;
    }

    /**
     * Null while the path has enough free space, or while it lies on a filesystem the own host's agent measures
     * ($hostFilesystems, HostServer): that disk's server issue speaks for it (host_disk_full), at the threshold set in
     * System → Server. A path the agent does not see (a remote or separately mounted disk) keeps this check.
     *
     * @param  list<array{mount: string, total_bytes: int, free_bytes: int}>|null  $hostFilesystems
     * @return array<string, int|string|null>|null
     */
    public function detect(string $path, ?array $hostFilesystems = null): ?array
    {
        try {
            $space = $this->reader->read($path);
        } catch (RuntimeException $exception) {
            // Only the typed reason reaches UI and mail; any other read failure is the generic one, and the message stays in the log.
            $reason = $exception instanceof DiskReadException ? $exception->reason : DiskReadFailure::ReadFailed;
            Log::warning('Filesystem capacity unreadable.', ['path' => $path, 'reason' => $reason->value, 'error' => $exception->getMessage()]);

            return ['path' => $path, 'severity' => 'unreadable', 'reason' => $reason->value];
        }
        $percent = 100 * $space['free'] / $space['total'];
        if ($percent >= 20 || $this->onHostFilesystem($space, $hostFilesystems ?? [])) {
            return null;
        }

        return ['path' => $path, 'severity' => $percent < 10 ? 'critical' : 'warning',
            'free_percent' => number_format($percent, 2, '.', ''), 'free_bytes' => $space['free'], 'total_bytes' => $space['total']];
    }

    /**
     * The container sees no device ids the agent could match, and some filesystems give each part of themselves its own: one is the
     * same when it has exactly the same size and, a few minutes apart, nearly the same free space (within 1 % of its size).
     *
     * @param  array{free: int, total: int}  $space
     * @param  list<array{mount: string, total_bytes: int, free_bytes: int}>  $hostFilesystems
     */
    private function onHostFilesystem(array $space, array $hostFilesystems): bool
    {
        return array_any($hostFilesystems, static fn (array $filesystem): bool => $filesystem['total_bytes'] === $space['total']
            && abs($filesystem['free_bytes'] - $space['free']) <= $space['total'] / 100);
    }
}
