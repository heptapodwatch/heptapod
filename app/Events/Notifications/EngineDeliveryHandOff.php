<?php

declare(strict_types=1);

namespace Heptapod\Events\Notifications;

use Carbon\CarbonImmutable;
use Heptapod\Actions\ApproveNotificationDelivery;
use Heptapod\Actions\SendNotificationDelivery;
use Heptapod\Contracts\Notifications\DeliveryHandOff;
use Heptapod\Enums\NotificationCategory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Production: the engine sends. A wake sets the flag the engine polls (engine/crates/engine/src/notify.rs); it then runs
 * the decide pass at most every five seconds. System alerts are sent here in PHP, so they never depend on the engine.
 */
final readonly class EngineDeliveryHandOff implements DeliveryHandOff
{
    /** Read and cleared by the engine (GETDEL), in the Redis cache store. */
    public const string WakeKey = 'heptapod:notifications:wake';

    public function __construct(private ApproveNotificationDelivery $approve, private SendNotificationDelivery $send) {}

    public function wake(): void
    {
        Cache::store('redis')->forever(self::WakeKey, CarbonImmutable::now('UTC')->toIso8601String());
    }

    public function handOff(int $deliveryId): void
    {
        $category = DB::table('deliveries')->where('id', $deliveryId)->value('category');
        if ($category === NotificationCategory::System->value) {
            ($this->send)($deliveryId);

            return;
        }
        ($this->approve)($deliveryId);
    }
}
