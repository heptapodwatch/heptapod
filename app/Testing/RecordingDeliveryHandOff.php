<?php

declare(strict_types=1);

namespace Heptapod\Testing;

use Heptapod\Contracts\Notifications\DeliveryHandOff;

/** Records what the decide run hands off and how often it asks for another run, without sending anything. */
final class RecordingDeliveryHandOff implements DeliveryHandOff
{
    /** @var list<int> */
    public array $handedOff = [];

    public int $wakes = 0;

    public function wake(): void
    {
        $this->wakes++;
    }

    public function handOff(int $deliveryId): void
    {
        $this->handedOff[] = $deliveryId;
    }
}
