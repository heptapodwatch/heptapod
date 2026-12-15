<?php

declare(strict_types=1);

namespace Heptapod\Checks\Execution;

use InvalidArgumentException;

/**
 * Memory budget of the worker container for its fixed pools: supervisord plus every queue:work process.
 *
 * Measured on the production image (2026-12-01): the idle worker cgroup charges 64 MiB per queue worker; a fresh worker
 * starts at about 54 MiB. The crawl limit and the recording reserve size RunCheck, the PHP check parity reference that tests
 * run; no worker runs checks or sends notifications (the engine does, and PHP's short-lived runs send System alerts).
 */
final class WorkerMemoryBudget
{
    public const int IdleProcessMiB = 64;

    public const int ActiveJobsMiB = 64;

    /** Crawl PHP memory_limit (MiB) of RunCheck without HEPTAPOD_CRAWL_MEMORY_LIMIT_MB. */
    public const int DefaultCrawlPhpLimitMiB = 768;

    /** The setting operators raise when a crawl stops at its PHP limit. */
    public const string CrawlLimitSetting = 'HEPTAPOD_CRAWL_MEMORY_LIMIT_MB';

    /** Released after a memory_limit fatal so the worker can still record the errored run. */
    public const int RecordingReserveMiB = 32;

    public const int HeadroomPercent = 25;

    /**
     * Smallest container cap with the headroom over the modeled peak: supervisord and every worker idle, plus the jobs
     * active. Extra processes are other long-running processes in the same container (the all-in-one role's scheduler).
     *
     * @param  array<string, WorkerPool>  $pools
     */
    public static function requiredMiB(array $pools, int $extraProcesses = 0): int
    {
        $processes = 1 + $extraProcesses;
        foreach ($pools as $pool) {
            $processes += $pool->processes;
        }
        $peak = $processes * self::IdleProcessMiB + self::ActiveJobsMiB;

        return intdiv($peak * (100 + self::HeadroomPercent) + 99, 100);
    }

    /** PHP shorthand bytes (memory_limit) in MiB; -1 means unlimited and is not a valid worker limit. */
    public static function phpLimitMiB(string $value): int
    {
        if (preg_match('/^(\d+)([KMG]?)$/i', trim($value), $match) !== 1) {
            throw new InvalidArgumentException("PHP memory_limit {$value} is not a fixed size.");
        }

        return match (strtoupper($match[2])) {
            'G' => (int) $match[1] * 1024,
            'M' => (int) $match[1],
            'K' => intdiv((int) $match[1], 1024),
            default => intdiv((int) $match[1], 1024 * 1024),
        };
    }
}
