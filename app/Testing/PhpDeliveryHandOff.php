<?php

declare(strict_types=1);

namespace Heptapod\Testing;

use Heptapod\Contracts\Notifications\DeliveryHandOff;
use Heptapod\Jobs\SendNotification;

/**
 * The tests' stand-in for the engine, on the test queue as the former delivery worker's jobs were: a wake queues the
 * decide run after the commit, and a due delivery queues the PHP send, the parity reference of the engine's bytes. The
 * synchronous test queue runs both at once; Queue::fake() holds them.
 */
final class PhpDeliveryHandOff implements DeliveryHandOff
{
    public function wake(): void
    {
        QueuedDecideRun::dispatch()->afterCommit();
    }

    public function handOff(int $deliveryId): void
    {
        SendNotification::dispatch($deliveryId);
    }
}
