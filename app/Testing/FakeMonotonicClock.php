<?php

declare(strict_types=1);

namespace Heptapod\Testing;

use Heptapod\Checks\Execution\MonotonicClock;

/** Elapsed time that moves only when a test advances it, so throttles expire without real sleeps. */
final class FakeMonotonicClock implements MonotonicClock
{
    private int $nanoseconds = 0;

    public static function use(): self
    {
        $clock = new self;
        app()->instance(MonotonicClock::class, $clock);

        return $clock;
    }

    public function nanoseconds(): int
    {
        return $this->nanoseconds;
    }

    public function advanceSeconds(int $seconds): void
    {
        $this->nanoseconds += $seconds * 1_000_000_000;
    }
}
