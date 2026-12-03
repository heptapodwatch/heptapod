<?php

declare(strict_types=1);

namespace Heptapod\Checks\Execution;

use Heptapod\Contracts\Sleeper;
use Illuminate\Support\Sleep;

final readonly class SystemSleeper implements Sleeper
{
    public function sleep(int $seconds): void
    {
        Sleep::for($seconds)->seconds();
    }
}
