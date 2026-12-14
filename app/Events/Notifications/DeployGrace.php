<?php

declare(strict_types=1);

namespace Heptapod\Events\Notifications;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\InstanceFeature;
use Heptapod\Contracts\Notifications\AlertSeverity;
use Heptapod\Models\Event;
use Illuminate\Support\Facades\DB;

/**
 * The alert hold of a deploy (InstanceFeature::Deploys): an alert of the deploying site that occurs inside one of its
 * deploys' grace waits until that grace ends, as an alert delay does. It is held, never muted: an opener whose problem
 * is gone by then is retired like any delayed opener (Delivery::openerRetiredBy), one whose problem remains is sent
 * with the incident's real start. Recoveries and reminders are not held.
 */
final class DeployGrace
{
    public static function notBefore(Event $event, AlertSeverity $severity): ?CarbonImmutable
    {
        // An explanation exemplar is not stored and has no deploy.
        if (! $event->exists || $event->site_id === null || $severity === AlertSeverity::Recovered
            || $event->type === 'incident.still_down' || ! InstanceFeature::Deploys->enabled()) {
            return null;
        }
        $at = $event->occurred_at->format('Y-m-d H:i:s.uP');
        $until = DB::table('deploys')->where('site_id', $event->site_id)->where('started_at', '<=', $at)->where('grace_until', '>', $at)->max('grace_until');

        return is_string($until) ? CarbonImmutable::parse($until) : null;
    }
}
