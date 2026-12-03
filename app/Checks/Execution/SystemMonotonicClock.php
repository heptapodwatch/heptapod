<?php

declare(strict_types=1);

namespace Heptapod\Checks\Execution;

final readonly class SystemMonotonicClock implements MonotonicClock
{
    public function nanoseconds(): int
    {
        return hrtime(true);
    }
}
