<?php

declare(strict_types=1);

namespace Heptapod\Testing;

use Heptapod\Actions\DispatchNotifications;
use Heptapod\Actions\SendNotificationDelivery;
use Heptapod\Contracts\Notifications\DeliveryHandOff;
use Illuminate\Support\Facades\DB;

/** The tests' stand-in for the engine: a wake runs the decide pass after the commit, and a due delivery is sent at once through the PHP send. */
final class SynchronousDeliveryHandOff implements DeliveryHandOff
{
    public function wake(): void
    {
        DB::afterCommit(static fn () => app()->call(new DispatchNotifications()->handle(...)));
    }

    public function handOff(int $deliveryId): void
    {
        app(SendNotificationDelivery::class)($deliveryId);
    }
}
