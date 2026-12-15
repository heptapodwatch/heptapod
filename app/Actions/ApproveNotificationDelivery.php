<?php

declare(strict_types=1);

namespace Heptapod\Actions;

use Heptapod\Contracts\Notifications\ChannelRegistry;
use Heptapod\Contracts\Notifications\DeliveryResult;
use Heptapod\Contracts\Notifications\DeliveryState;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * The decide half of a send the engine makes: the claim and the plan right before transmitting (SendNotificationDelivery),
 * then the content rendered now and stored on the claimed row for the engine, fenced by the claim token. The engine takes
 * it once, sends it and records the outcome; CompleteEngineOutcomes completes it. A channel that refuses before any
 * transport completes here, and a channel without an engine payload sends here.
 */
final readonly class ApproveNotificationDelivery
{
    public function __construct(private SendNotificationDelivery $send, private CompleteNotificationDelivery $complete, private ChannelRegistry $channels) {}

    public function __invoke(int $deliveryId): void
    {
        $claim = $this->send->claimSend($deliveryId);
        if ($claim === null) {
            return;
        }
        [$id, $token, $decision] = $claim;
        $destination = $decision->destination ?? throw new \LogicException('A Send decision names its channel.');
        $payload = $this->channels->enginePayload($destination->channel, $decision->recipient ?? throw new \LogicException('A Send decision names its recipient.'),
            $decision->notification ?? throw new \LogicException('A Send decision carries its payload.'));
        if ($payload === null) {
            ($this->complete)($id, $token, $this->send->transmit($decision));

            return;
        }
        if ($payload instanceof DeliveryResult) {
            ($this->complete)($id, $token, $payload);

            return;
        }
        // A claim that changed meanwhile (an expired lease, a suppression) keeps its own state; this content is dropped.
        DB::table('deliveries')->where('id', $id)->where('state', DeliveryState::Sending->value)->where('claim_token', $token)->where('suppressed', false)
            ->update(['send_payload' => Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR))]);
    }
}
