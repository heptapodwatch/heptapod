<?php

declare(strict_types=1);

namespace Heptapod\Contracts;

/** Addon history whose detail rows only the newest snapshots of a check need; hourly maintenance compacts the rest. */
interface HistoryCompaction
{
    /**
     * Core calls this under the maintenance lock until it returns 0. One call is one bounded transaction: it removes the
     * detail rows of one finished snapshot that no reader needs any more and returns how many it removed. It never waits
     * for, or touches, a snapshot that a running attempt stages or a reader holds.
     */
    public function compactHistory(): int;
}
