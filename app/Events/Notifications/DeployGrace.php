<?php

declare(strict_types=1);

namespace Heptapod\Events\Notifications;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\InstanceFeature;
use Heptapod\Contracts\Notifications\AlertSeverity;
use Heptapod\Models\Delivery;
use Heptapod\Models\Deploy;
use Heptapod\Models\Event;
use Illuminate\Support\Facades\DB;

/**
 * The send-time hold of a deploy (InstanceFeature::Deploys), one rule beside maintenance, snooze and confirmation: an
 * alert of the deploying site that comes due while one of its deploys' grace runs waits, and is looked at again each
 * minute until the grace ends. A deploy never rewrites deliveries; a finish only shortens its grace. Held, never muted:
 * an opener whose problem is gone by then is retired like any delayed opener (Delivery::openerRetiredBy), one whose
 * problem remains is sent with the incident's real start. Recoveries, reminders, digest items, manual sends and the alerts of
 * deploys themselves never wait.
 */
final class DeployGrace
{
    public const string Reason = 'deferred_by_deploy';

    /** Until when to hold this delivery now: the next minute, or the end of the site's active graces if sooner; null to go on. */
    public static function holdUntil(Delivery $delivery, Event $event, AlertSeverity $severity, CarbonImmutable $at): ?CarbonImmutable
    {
        if ($event->site_id === null || $delivery->digest || $delivery->origin === 'manual' || $severity === AlertSeverity::Recovered
            || in_array($event->type, ['incident.resolved', 'incident.still_down', ...Deploy::AlertTypes], true) || str_starts_with($event->type, 'client_message.')) {
            return null;
        }
        $until = self::activeUntil($event->site_id, $at);

        return $until?->min($at->addMinute());
    }

    /**
     * The latest grace end of the site's deploys running at $at, null without one or while deploys are off. Reads the
     * (site_id, grace_until) index: only the deploys whose grace has not ended yet.
     */
    public static function activeUntil(int $siteId, CarbonImmutable $at): ?CarbonImmutable
    {
        if (! InstanceFeature::Deploys->enabled()) {
            return null;
        }
        $timestamp = $at->format('Y-m-d H:i:s.uP');
        $until = DB::table('deploys')->where('site_id', $siteId)->where('grace_until', '>', $timestamp)->where('started_at', '<=', $timestamp)->max('grace_until');

        return is_string($until) ? CarbonImmutable::parse($until) : null;
    }
}
