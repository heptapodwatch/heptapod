<?php

declare(strict_types=1);

namespace Heptapod\Testing;

use Heptapod\Contracts\Sleeper;

/** Records waits instead of blocking the test; a test that needs time to pass moves its clocks in the callback. */
final class FakeSleeper implements Sleeper
{
    /** @var list<int> */
    public array $slept = [];

    /** @param ?\Closure(int): void $onSleep */
    public function __construct(private readonly ?\Closure $onSleep = null) {}

    public function sleep(int $seconds): void
    {
        $this->slept[] = $seconds;
        if ($this->onSleep instanceof \Closure) {
            ($this->onSleep)($seconds);
        }
    }
}
