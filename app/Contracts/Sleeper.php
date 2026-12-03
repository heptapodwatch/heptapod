<?php

declare(strict_types=1);

namespace Heptapod\Contracts;

/** Blocking wait inside a check attempt; tests bind a fake so no test really sleeps. */
interface Sleeper
{
    public function sleep(int $seconds): void;
}
