<?php

declare(strict_types=1);

namespace Heptapod\Checks\Execution;

use InvalidArgumentException;

/**
 * Memory budget of the worker container for its fixed pools: supervisord plus every queue:work process.
 *
 * Measured on the production image (2026-12-01): after a crawl and some fast jobs the idle worker cgroup charges
 * 472 MiB for supervisord (24 MiB) and 7 queue workers, 64 MiB per worker; a fresh worker starts at about 54 MiB.
 * Fast, browser and delivery jobs add at most 20 MiB each above idle (2026-10-20). Crawl memory grows with
 * the collected URL count (712 MiB RSS for 2,000 pages and 17,561 URLs), so crawl workers get their own PHP limit:
 * a larger crawl fails inside PHP with a recorded cause instead of a kernel kill of the whole container.
 */
final class WorkerMemoryBudget
{
    public const int IdleProcessMiB = 64;

    public const int ActiveJobsMiB = 64;

    /** Crawl worker PHP memory_limit (MiB) of the default profile (hosts with 6 GiB or more); WORKER_MEMORY_LIMIT 1640m. */
    public const int DefaultCrawlPhpLimitMiB = 768;

    /** Crawl worker PHP memory_limit (MiB) of the small profile (hosts below 6 GiB); WORKER_MEMORY_LIMIT 1320m. */
    public const int SmallCrawlPhpLimitMiB = 512;

    /** The setting operators raise when a crawl stops at its PHP limit. */
    public const string CrawlLimitSetting = 'HEPTAPOD_CRAWL_MEMORY_LIMIT_MB';

    /** Released after a memory_limit fatal so the worker can still record the errored run. */
    public const int RecordingReserveMiB = 32;

    public const int HeadroomPercent = 25;

    /**
     * Smallest container cap with the headroom over the modeled peak: supervisord and every worker idle, the non-crawl
     * jobs active, and every crawl worker at its PHP limit (heptapod.worker_memory.crawl_php_limit_mib) plus the recording
     * reserve. Extra processes are other long-running processes in the same container (the all-in-one role's dispatcher
     * and scheduler).
     *
     * @param  array<string, WorkerPool>  $pools
     */
    public static function requiredMiB(array $pools, int $crawlPhpLimitMiB, int $extraProcesses = 0): int
    {
        $processes = 1 + $extraProcesses;
        foreach ($pools as $pool) {
            $processes += $pool->processes;
        }
        $crawlWorkers = self::queueWorkers($pools, 'checks-crawl');
        $peak = $processes * self::IdleProcessMiB + self::ActiveJobsMiB
            + $crawlWorkers * ($crawlPhpLimitMiB + self::RecordingReserveMiB - self::IdleProcessMiB);

        return intdiv($peak * (100 + self::HeadroomPercent) + 99, 100);
    }

    /** @param  array<string, WorkerPool>  $pools */
    public static function queueWorkers(array $pools, string $queue): int
    {
        $workers = 0;
        foreach ($pools as $pool) {
            if ($pool->queues === [$queue]) {
                $workers += $pool->processes;
            }
        }

        return $workers;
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
