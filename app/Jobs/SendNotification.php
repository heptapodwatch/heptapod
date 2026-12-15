<?php

declare(strict_types=1);

namespace Heptapod\Jobs;

use Heptapod\Actions\SendNotificationDelivery;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Timeout;

/**
 * The PHP send of one delivery, kept as the parity reference tests run: the engine sends what PHP approves
 * (ApproveNotificationDelivery), and System alerts go out through SendNotificationDelivery itself. Only the tests' stand-in
 * for the engine queues it (Heptapod\Testing\PhpDeliveryHandOff).
 */
#[Timeout(60)]
final class SendNotification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $deliveryId) {}

    public function handle(SendNotificationDelivery $send): void
    {
        $send($this->deliveryId);
    }
}
