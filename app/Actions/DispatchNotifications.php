<?php

declare(strict_types=1);

namespace Heptapod\Actions;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\Notifications\DeliveryHandOff;
use Heptapod\Contracts\Notifications\DeliveryState;
use Heptapod\Events\Notifications\UptimeAlertEpisode;
use Heptapod\Models\Delivery;
use Heptapod\Models\Event;
use Heptapod\Models\Incident;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * The decide run (php artisan heptapod:dispatch-notifications --once): completes the engine's sends, routes events, runs
 * the housekeeping sweeps and hands every due delivery off (DeliveryHandOff). Durable scans recover lost wake-ups;
 * deliveries dedupe overlapping runs. Each item and step runs on its own: one that throws is reported and cannot hold back
 * the others; the run fails afterwards, and notifications_stalled tells the Owner if work stays stuck.
 */
final readonly class DispatchNotifications
{
    public const int Batch = 100;

    /** No pass starts after this; a wake carries the rest into the next run, inside the process's own timeout. */
    public const int PassBudgetSeconds = 45;

    public function __construct(public bool $continuation = false) {}

    /**
     * Deliveries the dispatcher hands off when due at $at, oldest due first so retries of a dead channel cannot crowd out
     * fresh alerts. A send the engine made waits for its completion instead.
     *
     * @return Builder<Delivery>
     */
    public static function due(CarbonImmutable $at): Builder
    {
        $deliveries = Delivery::query()->where('suppressed', false)->where('digest', false)
            ->where(function (Builder $query) use ($at): void {
                $query->where(function (Builder $q) use ($at): void {
                    $q->getQuery()->whereIn('state', [DeliveryState::Pending->value, DeliveryState::Failed->value])->where('next_attempt_at', '<=', $at->format('Y-m-d H:i:s.uP'));
                })->orWhere(fn (Builder $q) => $q->where('state', DeliveryState::Sending->value)->where('lease_until', '<=', $at->format('Y-m-d H:i:s.uP')));
            });
        $deliveries->getQuery()->whereRaw('(last_reason IS NULL OR last_reason NOT IN (?, ?))', [UptimeAlertEpisode::WaitingReason, ClaimNotificationDelivery::SystemProbeReason])
            ->whereNull('send_outcome')->orderBy('next_attempt_at')->orderBy('id');

        return $deliveries;
    }

    public function handle(PlanNotificationEvent $plan, EmitIncidentReminders $reminders, EmitNotificationDigests $digests,
        EmitMaintenanceCatchUps $catchUps, CompleteEngineOutcomes $outcomes, DeliveryHandOff $handOff, RecordDeployAlerts $deployAlerts): void
    {
        $started = hrtime(true);
        $continuation = $this->continuation;
        // A full batch or bounded housekeeping backlog continues at once; continuation passes resume only active sweeps.
        while ($this->pass($plan, $reminders, $digests, $catchUps, $outcomes, $handOff, $deployAlerts, $continuation)) {
            $continuation = true;
            if ((hrtime(true) - $started) / 1e9 >= self::PassBudgetSeconds) {
                $handOff->wake();

                return;
            }
        }
    }

    /** @return bool whether a batch was full or a sweep has more */
    private function pass(PlanNotificationEvent $plan, EmitIncidentReminders $reminders, EmitNotificationDigests $digests,
        EmitMaintenanceCatchUps $catchUps, CompleteEngineOutcomes $outcomes, DeliveryHandOff $handOff, RecordDeployAlerts $deployAlerts, bool $continuation): bool
    {
        $failure = null;
        $isolated = static function (callable $step) use (&$failure): mixed {
            try {
                return $step();
            } catch (Throwable $exception) {
                if (! $failure instanceof Throwable) {
                    $failure = $exception;
                } else {
                    report($exception);
                }

                return null;
            }
        };
        /** @var list<int> $handedOffIds */
        $handedOffIds = [];
        $handOffDue = static function () use (&$handedOffIds, $handOff, $isolated): int {
            $remaining = self::Batch - count($handedOffIds);
            if ($remaining <= 0) {
                return 0;
            }
            $due = self::due(CarbonImmutable::now('UTC'));
            if ($handedOffIds !== []) {
                $due->getQuery()->whereNotIn('id', $handedOffIds);
            }
            $due->getQuery()->limit($remaining);
            $deliveries = $due->get(['id']);
            foreach ($deliveries as $delivery) {
                $handedOffIds[] = $delivery->id;
                $isolated(fn () => $handOff->handOff($delivery->id));
            }

            return $deliveries->count();
        };

        // Completions first: a finished send must not count as stalled or wait behind planning work.
        $completed = $outcomes(self::Batch, $isolated);
        // Send already-due alerts first so a housekeeping backlog or error can never delay ready deliveries.
        $handOffDue();
        $requests = Incident::query();
        $requests->getQuery()->whereNotNull('routing_reconcile_requested_at')->orderBy('id')->limit(self::Batch);
        $incidents = $requests->get(['id']);
        foreach ($incidents as $incident) {
            $isolated(fn () => $plan->reconcileActiveEpisode($incident->id));
        }
        $catchUpsMore = $isolated($catchUps) === true;
        $remindersMore = $isolated(fn (): bool => $reminders($continuation)) === true;
        // A failed deploy that a deploy without a finish cleared (an end the engine found, a grace that passed) recovers
        // here, before routing, so its recovery is routed in this pass.
        $isolated(fn (): int => $deployAlerts->sweep());
        $events = Event::query();
        $events->getQuery()->whereNull('notification_routed_at')->orderBy('id')->limit(self::Batch);
        $unrouted = $events->get(['id']);
        foreach ($unrouted as $event) {
            $isolated(fn () => $plan($event->id));
        }
        $digestsMore = $isolated(fn (): bool => $digests($continuation)) === true;
        $handOffDue();

        if ($failure instanceof Throwable) {
            throw $failure;
        }

        return $catchUpsMore || $remindersMore || $digestsMore
            || in_array(self::Batch, [$completed, $incidents->count(), $unrouted->count(), count($handedOffIds)], true);
    }
}
