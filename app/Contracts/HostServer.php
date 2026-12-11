<?php

declare(strict_types=1);

namespace Heptapod\Contracts;

use Carbon\CarbonImmutable;

/**
 * The host Heptapod runs on (the own host), from the servers addon: the agent bundled with every install reports it (the host-agent service),
 * System → Server shows it, and its problems are system issues. It is never one of the servers of the Servers pages, the
 * API, search, site linking or the server counts.
 */
interface HostServer
{
    /** Whether the own host is monitored. The one switch: on for every install, apart from InstanceFeature::Servers. */
    public function monitored(): bool;

    /**
     * The own host's open issues, for the system issues that mirror them. Kind is a server issue kind (`no_report`,
     * `disk_full`, `memory_low`, `load_high`), scope the mount of a disk issue and empty otherwise, details the facts the
     * system issue's title and alert name. Bounded: one open issue per kind and mount.
     *
     * @return list<array{kind: string, scope: string, details: array<string, int|float|string|null>}>
     */
    public function openIssues(): array;

    /**
     * The filesystems the own host's newest report measured, without the ignored mounts; null when no report arrived
     * within the last $freshMinutes, so a stopped agent never stands in for a disk it no longer watches.
     *
     * @return list<array{mount: string, total_bytes: int, free_bytes: int}>|null
     */
    public function filesystems(CarbonImmutable $now, int $freshMinutes): ?array;
}
