<?php

declare(strict_types=1);

namespace Heptapod\Testing;

use Heptapod\Contracts\Sleeper;

/** Records waits instead of blocking the test; a given fake monotonic clock moves by the waited time. */
final class FakeSleeper implements Sleeper
{
    /** @var list<int> */
    public array $slept = [];

    public function __construct(private readonly ?FakeMonotonicClock $clock = null) {}

    public function sleep(int $seconds): void
    {
        $this->slept[] = $seconds;
        $this->clock?->advanceSeconds($seconds);
    }
}
