<?php

declare(strict_types=1);

namespace Heptapod\Checks\Execution;

/**
 * Memory budget of the worker container for its fixed pools: supervisord plus every queue:work process.
 *
 * Measured on the production image (2026-12-01): the idle worker cgroup charges 64 MiB per queue worker; a fresh worker
 * starts at about 54 MiB. No worker runs checks or sends notifications (the engine does, and PHP's short-lived runs send
 * System alerts).
 */
final class WorkerMemoryBudget
{
    public const int IdleProcessMiB = 64;

    public const int ActiveJobsMiB = 64;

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
}
