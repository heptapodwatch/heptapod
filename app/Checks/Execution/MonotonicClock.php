<?php

declare(strict_types=1);

namespace Heptapod\Checks\Execution;

/** Elapsed time for in-process throttles; unlike the app clock it never steps back or freezes. */
interface MonotonicClock
{
    public function nanoseconds(): int;
}
