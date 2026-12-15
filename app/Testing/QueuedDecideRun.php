<?php

declare(strict_types=1);

namespace Heptapod\Testing;

use Heptapod\Actions\DispatchNotifications;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** The decide run a wake asks for, queued in tests (PhpDeliveryHandOff); production runs the command from the engine. */
final class QueuedDecideRun implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        app()->call(new DispatchNotifications()->handle(...));
    }
}
