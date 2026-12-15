<?php

declare(strict_types=1);

namespace Heptapod\Checks\Execution;

use InvalidArgumentException;

/** The check claim budget; the engine's `ExecutionBudget` (engine/crates/core/src/budget.rs) mirrors it. */
final class ExecutionBudget
{
    public const int QueueWait = 60;

    public const int QueuedStaleTimeout = 600;

    public const int HeavyQueuedStaleTimeout = 1500;

    public const int Grace = 30;

    public const int MaximumTimeout = 1200;

    public static function queuedLease(int $timeout, string $queue): int
    {
        self::lease($timeout);

        return self::queuedStaleTimeout($queue);
    }

    public static function queuedStaleTimeout(string $queue): int
    {
        return match ($queue) {
            'checks-fast' => self::QueuedStaleTimeout,
            'checks-crawl', 'checks-browser' => self::HeavyQueuedStaleTimeout,
            default => throw new InvalidArgumentException('Unknown check queue.'),
        };
    }

    public static function runningLease(int $timeout): int
    {
        return self::lease($timeout) - self::QueueWait;
    }

    public static function lease(int $timeout): int
    {
        if ($timeout < 1 || $timeout > self::MaximumTimeout) {
            throw new InvalidArgumentException('Addon timeout must be between 1 and 1200 seconds.');
        }

        return self::QueueWait + $timeout + self::Grace;
    }
}
