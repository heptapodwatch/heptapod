<?php

declare(strict_types=1);

namespace Heptapod\Actions;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\Notifications\DeliveryResult;
use Heptapod\Contracts\Notifications\DeliveryState;
use Heptapod\SystemHealth\MailTransportRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Completes the engine's sends: every transport outcome the engine recorded (deliveries.send_outcome, fenced by the claim
 * token) goes through CompleteNotificationDelivery at the time the transport answered, so retries and give-up keep their
 * schedule. An outcome whose claim was released meanwhile is dropped, as a late PHP acknowledgement is.
 */
final readonly class CompleteEngineOutcomes
{
    public function __construct(private CompleteNotificationDelivery $complete, private MailTransportRecord $mailTransport) {}

    /**
     * One bounded batch, oldest first; each outcome on its own, so one that throws cannot hold back the others.
     *
     * @param  callable(callable(): mixed): mixed  $isolated
     * @return int the outcomes read, so a full batch continues
     */
    public function __invoke(int $limit, callable $isolated): int
    {
        $rows = DB::table('deliveries')->join('notification_destinations', 'notification_destinations.id', '=', 'deliveries.destination_id')
            ->whereNotNull('deliveries.send_outcome')->orderBy('deliveries.id')->limit($limit)
            ->get(['deliveries.id', 'deliveries.claim_token', 'deliveries.send_outcome', 'notification_destinations.channel']);
        foreach ($rows as $row) {
            $isolated(fn () => $this->completeOne($row));
        }

        return $rows->count();
    }

    private function completeOne(object $row): void
    {
        /** @var object{id: int, claim_token: string|null, send_outcome: string, channel: string} $row */
        /** @var array{status: string, reason: string|null, diagnosis: string|null, provider_message_id: string|null, at: string} $outcome */
        $outcome = json_decode($row->send_outcome, true, flags: JSON_THROW_ON_ERROR);
        $result = new DeliveryResult(DeliveryState::from($outcome['status']), $outcome['reason'], $outcome['provider_message_id'], $outcome['diagnosis']);
        $at = CarbonImmutable::parse($outcome['at'])->utc();
        if ($row->claim_token === null || ! ($this->complete)($row->id, $row->claim_token, $result, $at)) {
            Log::warning('Engine send outcome dropped: its claim was released.', ['delivery_id' => $row->id, 'status' => $outcome['status']]);
            // Exactly the outcome read (its transport time is part of it): a newer claim's outcome, recorded since this run
            // read the row, must survive, or that send would be reclaimed and sent again.
            DB::table('deliveries')->where('id', $row->id)->whereRaw('send_outcome = ?::jsonb', [$row->send_outcome])->update(['send_outcome' => null]);

            return;
        }
        // PHP's own mail sends record success from the MessageSent event; the engine's arrive here.
        if ($row->channel === 'mail' && $result->status === DeliveryState::Sent) {
            $this->mailTransport->recordSuccess($at);
        }
    }
}
