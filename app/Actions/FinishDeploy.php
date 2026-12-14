<?php

declare(strict_types=1);

namespace Heptapod\Actions;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\Notifications\DeliveryState;
use Heptapod\Events\Notifications\NotificationLocks;
use Heptapod\Models\Delivery;
use Heptapod\Models\Deploy;
use Illuminate\Support\Facades\DB;

/**
 * Records the end of a deploy: its grace now ends a minute after the finish, never later than the maximum fixed at the
 * start. Alerts it held move to that new end; the send-time rules still apply their own delays (quiet hours, alert
 * sensitivity). A repeated finish changes nothing.
 */
final readonly class FinishDeploy
{
    /** Called inside the caller's site write (AuthorizeSiteWrite). */
    public function __invoke(Deploy $deploy): Deploy
    {
        // NotificationLocks level 6, then the deliveries (level 9): the planner cannot plan an alert of the site meanwhile.
        NotificationLocks::sites([$deploy->site_id]);
        $deploy->refresh();
        if ($deploy->finished_at !== null) {
            return $deploy;
        }
        $at = CarbonImmutable::now('UTC');
        $held = $deploy->grace_until;
        $deploy->update(['finished_at' => $at, 'grace_until' => min($held, $at->addMinute())]);
        // Another deploy of the site may still hold the same alerts.
        $other = DB::table('deploys')->where('site_id', $deploy->site_id)->where('id', '<>', $deploy->id)
            ->where('started_at', '<=', $at->format('Y-m-d H:i:s.uP'))->max('grace_until');
        $until = is_string($other) ? max($deploy->grace_until, CarbonImmutable::parse($other)) : $deploy->grace_until;
        if ($until->greaterThanOrEqualTo($held)) {
            return $deploy;
        }
        $released = DB::table('deliveries')->select('deliveries.id')->join('events', 'events.id', '=', 'deliveries.event_id')
            ->where('events.site_id', $deploy->site_id)
            ->where('events.occurred_at', '>=', $deploy->started_at->format('Y-m-d H:i:s.uP'))->where('events.occurred_at', '<', $held->format('Y-m-d H:i:s.uP'))
            ->where('deliveries.state', DeliveryState::Pending->value)->where('deliveries.suppressed', false)->where('deliveries.digest', false)
            ->where('deliveries.attempts', 0)->where('deliveries.next_attempt_at', '>', $until->format('Y-m-d H:i:s.uP'))
            ->where('deliveries.next_attempt_at', '<=', $held->format('Y-m-d H:i:s.uP'));
        NotificationLocks::deliveriesMatching($released);
        /** @var list<int> $events */
        $events = DB::table('deliveries')->whereIn('id', $released)->distinct()->pluck('event_id')->all();
        DB::table('deliveries')->whereIn('id', $released)->update(['next_attempt_at' => $until]);
        Delivery::announceEvents($events);

        return $deploy;
    }
}
