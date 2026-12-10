<?php

declare(strict_types=1);

namespace Heptapod\Events\Notifications;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\RunResult;
use Heptapod\Enums\IncidentCause;
use Heptapod\Models\Check;
use Heptapod\Models\Event;
use Heptapod\Models\Site;
use Heptapod\Settings\InstanceSettings;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * The one "next run decides" step. Alert sensitivity for checks other than uptime: a Failed or Check error (an incident
 * opening or a cause change) alerts only when the next run shows the same problem. A maintenance catch-up, for every check
 * type, alerts only when the first run that starts after the window still shows the problem of one of its incidents.
 * Incidents and check results are recorded as usual; only the alert waits, and one the next run does not confirm is never sent.
 */
final class AlertConfirmation
{
    public const string SuppressionReason = 'recovered_before_confirmation';

    public const string Pending = 'pending';

    public const string Confirmed = 'confirmed';

    public const string Refuted = 'refuted';

    /** Hourly and daily checks re-run this soon after the first bad result instead of waiting a full interval. */
    public const int RerunAfterSeconds = 600;

    public static function rerunAfterSeconds(Check $check): int
    {
        return $check->interval_seconds >= 3600 ? self::RerunAfterSeconds : $check->interval_seconds;
    }

    public static function required(Check $check, Site $site): bool
    {
        return $check->type !== CheckKey::Uptime && EffectiveAlertSensitivity::for($site, app(InstanceSettings::class))->confirmsOtherChecks;
    }

    public static function appliesTo(Event $event): bool
    {
        if ($event->type === 'maintenance.catch_up') {
            return $event->check instanceof Check;
        }

        return in_array($event->type, ['incident.opened', 'incident.cause_changed'], true) && $event->cause instanceof IncidentCause
            && $event->check instanceof Check && $event->site instanceof Site && self::required($event->check, $event->site);
    }

    /** Pending until the next run after the alerting observation; Confirmed when that run shows the same problem, else Refuted. */
    public static function state(Event $event): string
    {
        if ($event->type === 'maintenance.catch_up') {
            return self::catchUpState($event);
        }
        $at = self::observedAt($event);
        if (! $at instanceof CarbonImmutable) {
            return self::Pending;
        }
        $next = DB::table('check_runs')->where('check_id', $event->check_id)->where('ended_at', '>', $at->format('Y-m-d H:i:s.uP'))
            ->orderBy('ended_at')->orderBy('id')->value('result');

        return self::decide($event->cause, $next);
    }

    /** When the confirming run is expected; null once the alert is no longer waiting for it. */
    public static function notBefore(Event $event): ?CarbonImmutable
    {
        if (! self::appliesTo($event) || self::state($event) !== self::Pending) {
            return null;
        }

        return (self::observedAt($event) ?? CarbonImmutable::now('UTC'))
            ->addSeconds(self::rerunAfterSeconds($event->check ?? throw new \LogicException('A confirmation needs its check.')));
    }

    /** Whether the check's next run decides a pending alert: such a run must observe the site again, never reuse cached evidence. */
    public static function awaitsConfirmingRun(Check $check, Site $site): bool
    {
        if (self::awaitsCatchUpRun($check)) {
            return true;
        }
        if (! self::required($check, $site)) {
            return false;
        }
        $query = Event::query()->where('check_id', $check->id);
        $query->getQuery()->whereIn('type', ['incident.opened', 'incident.cause_changed'])->where('suppressed', false)
            ->whereIn('incident_id', DB::table('incidents')->select('id')->where('check_id', $check->id)->whereNull('resolved_at'))
            ->orderByDesc('occurred_at')->orderByDesc('id');
        $latest = $query->first();

        return $latest instanceof Event && self::state($latest->setRelation('check', $check)->setRelation('site', $site)) === self::Pending;
    }

    /**
     * Whether an open incident of the check is reported by a catch-up that no run of the check has confirmed yet: no run started
     * at or after the catch-up (the window's end). Mirrored by the engine's awaits_confirming_run.
     */
    public static function awaitsCatchUpRun(Check $check): bool
    {
        return DB::table('maintenance_catch_up_incidents as link')->join('events as catch_up', 'catch_up.id', '=', 'link.event_id')
            ->join('incidents as incident', 'incident.id', '=', 'link.incident_id')
            ->where('incident.check_id', $check->id)->whereNull('incident.resolved_at')->where('catch_up.type', 'maintenance.catch_up')
            ->whereNotExists(static fn (QueryBuilder $runs): QueryBuilder => self::runAfterCatchUp($runs->selectRaw('1'), 'incident.check_id'))
            ->exists();
    }

    /**
     * Each monitored incident the catch-up reports is decided by its check's first run that started at or after the catch-up
     * (a run still in flight from the window says nothing about after it). Pending while one open incident still waits; then
     * Confirmed if one still shows its problem, else Refuted. A check type that cannot run now is not monitored, so it cannot hold.
     */
    private static function catchUpState(Event $event): string
    {
        $unavailable = array_map(static fn (CheckKey $key): string => $key->value, app(CheckRegistry::class)->unavailableKeys());
        $incidents = DB::table('maintenance_catch_up_incidents as link')->join('incidents as incident', 'incident.id', '=', 'link.incident_id')
            ->join('checks', 'checks.id', '=', 'incident.check_id')->join('events as catch_up', 'catch_up.id', '=', 'link.event_id')
            ->where('link.event_id', $event->id)->whereNotIn('checks.type', $unavailable)
            ->select(['incident.cause', 'incident.resolved_at'])
            ->selectSub(static fn (QueryBuilder $runs): QueryBuilder => self::runAfterCatchUp($runs->select('check_runs.result'), 'incident.check_id')
                ->orderBy('check_runs.ended_at')->orderBy('check_runs.id')->limit(1), 'first_result')
            ->get();
        $states = $incidents->map(static fn (object $incident): string => match (true) {
            is_string($incident->first_result ?? null) => self::decide(IncidentCause::from(is_string($incident->cause) ? $incident->cause : ''), $incident->first_result),
            ($incident->resolved_at ?? null) === null => self::Pending,
            default => self::Refuted,
        });

        return match (true) {
            $states->contains(self::Pending) => self::Pending,
            $states->contains(self::Confirmed) => self::Confirmed,
            default => self::Refuted,
        };
    }

    /** Runs of the check in $checkColumn that started at or after the catch-up joined as `catch_up` (ended_at prunes partitions). */
    private static function runAfterCatchUp(QueryBuilder $runs, string $checkColumn): QueryBuilder
    {
        return $runs->from('check_runs')->whereColumn('check_runs.check_id', $checkColumn)
            ->whereColumn('check_runs.ended_at', '>', 'catch_up.occurred_at')->whereColumn('check_runs.started_at', '>=', 'catch_up.occurred_at');
    }

    private static function decide(?IncidentCause $cause, mixed $nextResult): string
    {
        $expected = $cause === IncidentCause::Errored ? RunResult::Errored : RunResult::Failed;

        return match ($nextResult) {
            null => self::Pending,
            $expected->value => self::Confirmed,
            default => self::Refuted,
        };
    }

    /**
     * The observation that raised the alert. Catch-up routing rewrites an opening's occurrence time to the window end,
     * so an opening anchors on its incident; a catch-up anchors on its own occurrence (the window's end); an explanation
     * exemplar has none.
     */
    private static function observedAt(Event $event): ?CarbonImmutable
    {
        if (! $event->exists) {
            return null;
        }

        return $event->type === 'incident.opened' ? ($event->incident->opened_at ?? $event->occurred_at) : $event->occurred_at;
    }
}
