<?php

declare(strict_types=1);

namespace Heptapod\Contracts\Notifications;

/**
 * How notification work leaves the process that found it. In production the engine sends: a wake asks it for a decide
 * run (php artisan heptapod:dispatch-notifications --once), and a due delivery is approved for it (System alerts are
 * sent here, never through the engine). Tests bind the PHP send, the parity reference of the engine's bytes.
 */
interface DeliveryHandOff
{
    /** New work may need deciding (a recorded event, a manual send): run the decide pass soon. */
    public function wake(): void;

    /** One due delivery: claim it, decide it again and send it or approve it for the engine. */
    public function handOff(int $deliveryId): void;
}
