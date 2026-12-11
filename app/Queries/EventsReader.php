<?php

declare(strict_types=1);

namespace Heptapod\Queries;

use Carbon\CarbonImmutable;
use Heptapod\Data\Ui\EventData;
use Heptapod\Events\EventPresenter;
use Heptapod\Models\CheckRun;
use Heptapod\Models\Client;
use Heptapod\Models\Event;
use Heptapod\Models\Site;
use Heptapod\Models\User;
use Heptapod\Policies\SitePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

final readonly class EventsReader
{
    public function __construct(private SitePolicy $policy, private EventPresenter $presenter) {}

    /** @param EloquentCollection<int, Event> $events
     * @return list<EventData>
     */
    public function present(EloquentCollection $events): array
    {
        // Only deleted-site events name their client through the event; live sites already carry site.client.
        $events->whereNull('site_id')->load('client');
        $references = [];
        foreach ($events as $event) {
            if (is_int($event->payload['run_id'] ?? null) && is_string($event->payload['run_ended_at'] ?? null)) {
                $references[] = [$event->payload['run_id'], $event->payload['run_ended_at'], $event->check_id];
            }
        }
        $runs = CheckRun::query()->where(function (Builder $query) use ($references): void {
            $query->getQuery()->whereRaw('false');
            foreach ($references as [$id, $endedAt, $checkId]) {
                $query->orWhere(function (Builder $query) use ($id, $endedAt, $checkId): void {
                    $query->getQuery()->where('id', $id)->where('ended_at', CarbonImmutable::parse($endedAt)->format('Y-m-d H:i:s.uP'))->where('check_id', $checkId);
                });
            }
        })->get();
        $rows = [];
        foreach ($events as $event) {
            $run = $runs->first(fn (CheckRun $run): bool => $run->id === ($event->payload['run_id'] ?? null)
                && $run->check_id === $event->check_id && $run->ended_at->format('Y-m-d\TH:i:s.uP') === ($event->payload['run_ended_at'] ?? null));
            $rows[] = $this->presenter->present($event, $run);
        }

        return $rows;
    }

    /** Persisted group identity avoids rebuilding the alternating sequence on each read. */
    public function activityGroups(User $user, CarbonImmutable $since, ?int $clientId, ?Event $cursor = null, ?int $limit = null): QueryBuilder
    {
        $base = $this->filtered($user, $since, $clientId)->getQuery()
            ->select(['events.id', 'events.site_id', 'events.check_id', 'events.flap_group_id', 'events.from_result', 'events.to_result', 'events.occurred_at']);
        $heads = DB::table('event_flap_groups as projection')
            ->joinSub(clone $base, 'latest', 'latest.id', '=', 'projection.latest_event_id')
            ->whereNotNull('latest.site_id')->whereNotNull('latest.check_id')->where('projection.last_at', '>', $since);
        // A head's last_at is its latest event's time.
        $heads = $this->limitActivityHeads($heads, 'projection.last_at', 'projection.latest_event_id', $cursor, $limit);
        $current = $this->activityHeadColumns($heads)
            ->orderByDesc('ended_at')->orderByDesc('latest_id');
        $deletedSites = (clone $base)->whereNull('events.site_id');
        $deletedChecks = (clone $base)->whereNotNull('events.site_id')->whereNull('events.check_id');
        $siteAudit = $this->activityAuditHeads($deletedSites, $cursor, $limit);
        $checkAudit = $this->activityAuditHeads($deletedChecks, $cursor, $limit);

        $selected = DB::query()->fromSub($current->unionAll($siteAudit)->unionAll($checkAudit), 'heads')
            ->orderByDesc('ended_at')->orderByDesc('latest_id');
        if ($limit !== null) {
            $selected->limit($limit);
        }

        // Count only the globally selected heads, not 21 heads independently in every branch.
        return $this->activityHeadStats(DB::query()->fromSub($selected, 'latest'), $base);
    }

    private function activityAuditHeads(QueryBuilder $audited, ?Event $cursor, ?int $limit): QueryBuilder
    {
        // Probe events directly by group and tuple, not a derived scan of all retained audit rows.
        $newerProbe = (clone $audited)->select('events.id')
            ->whereRaw('events.flap_group_id = coalesce(latest.flap_group_id, latest.id)')
            ->whereRaw('(events.occurred_at, events.id) > (latest.occurred_at, latest.id)')
            ->orderByDesc('events.occurred_at')->orderByDesc('events.id')->limit(1);
        $heads = DB::query()->fromSub($audited, 'latest')->whereNotExists($newerProbe);

        $heads = $this->limitActivityHeads($heads, 'latest.occurred_at', 'latest.id', $cursor, $limit);

        return $this->activityHeadColumns($heads)
            ->orderByDesc('ended_at')->orderByDesc('latest_id');
    }

    /** @param literal-string $endedAt
     * @param  literal-string  $eventId
     */
    private function limitActivityHeads(QueryBuilder $heads, string $endedAt, string $eventId, ?Event $cursor, ?int $limit): QueryBuilder
    {
        $heads->select('latest.*')->selectRaw($endedAt.' AS head_at');
        if ($cursor instanceof Event) {
            $heads->whereRaw('('.$endedAt.', '.$eventId.') < (?, ?)', [$cursor->occurred_at->format('Y-m-d H:i:s.uP'), $cursor->id]);
        }
        $heads->orderByDesc($endedAt)->orderByDesc($eventId);
        if ($limit !== null) {
            $heads->limit($limit);
        }

        return DB::query()->fromSub($heads, 'latest');
    }

    private function activityHeadColumns(QueryBuilder $heads): QueryBuilder
    {
        return $heads->selectRaw('coalesce(latest.flap_group_id, latest.id) AS id, latest.id AS latest_id,
            latest.check_id, latest.head_at AS ended_at, latest.to_result AS current_state');
    }

    private function activityHeadStats(QueryBuilder $heads, QueryBuilder $base): QueryBuilder
    {
        $members = DB::query()->fromSub(clone $base, 'member')
            ->whereRaw('(member.flap_group_id = latest.id OR member.id = latest.id)')
            ->selectRaw('count(*)::int AS event_count, min(member.occurred_at) AS started_at,
                min(member.from_result) AS first_state, max(member.to_result) AS second_state');

        return $heads->joinLateral($members, 'stats')
            ->selectRaw('latest.id, latest.latest_id, latest.check_id, latest.ended_at, latest.current_state,
                stats.event_count, stats.started_at, stats.first_state, stats.second_state');
    }

    public function activityCursor(User $user, int $id, CarbonImmutable $since, ?int $clientId): Event
    {
        $query = $this->filtered($user, $since, $clientId);
        $query->getQuery()->where('events.id', $id);

        return $query->firstOrFail();
    }

    /**
     * The head events of activity rows, read after the rows and again limited to what $user sees: a site that moved out of
     * the user's scope in between must not show its new client. Callers drop the rows whose head is missing.
     *
     * @param  list<int>  $eventIds
     * @return EloquentCollection<int, Event>
     */
    public function activityHeadEvents(User $user, array $eventIds): EloquentCollection
    {
        $query = $this->filtered($user, null);
        $query->getQuery()->whereIn('events.id', $eventIds);

        // The site and its client are eager-loaded by later statements; a site that moved in between no longer matches the
        // event's client (moves rewrite both in one transaction), so the presented identity stays the one authorized.
        return $query->get()->filter(static fn (Event $event): bool => $event->site === null || $event->site->client_id === $event->client_id)->keyBy('id');
    }

    /** @return Builder<Event> the feed events of visible sites, and of deleted sites of visible clients */
    private function filtered(User $user, ?CarbonImmutable $since, ?int $clientId = null): Builder
    {
        $sites = $this->policy->visibleSites($user)->getQuery()->select('sites.id');
        $query = Event::feedVisible()->with(['site.client', 'check', 'incident']);
        $clients = $this->policy->visibleClients($user)->getQuery()->select('clients.id');
        $query->where(function (Builder $scope) use ($sites, $clients): void {
            $scope->getQuery()->whereIn('site_id', $sites);
            $scope->orWhere(function (Builder $deleted) use ($clients): void {
                $deleted->getQuery()->whereNull('site_id')->whereIn('client_id', $clients);
            });
        });
        if ($since instanceof CarbonImmutable) {
            $query->getQuery()->where('occurred_at', '>', $since);
        }
        if ($clientId !== null) {
            $query->where(function (Builder $match) use ($clientId): void {
                $match->whereHas('site', static fn (Builder $site): Builder => $site->where('client_id', $clientId))
                    ->orWhere(function (Builder $deleted) use ($clientId): void {
                        $deleted->getQuery()->whereNull('site_id')->where('client_id', $clientId);
                    });
            });
        }

        return $query;
    }
}
