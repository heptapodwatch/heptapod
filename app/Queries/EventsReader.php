<?php

declare(strict_types=1);

namespace Heptapod\Queries;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\CheckResult;
use Heptapod\Contracts\InstanceFeature;
use Heptapod\Contracts\ListPaging;
use Heptapod\Contracts\Notifications\AlertSeverity;
use Heptapod\Contracts\PaginationData;
use Heptapod\Contracts\ServersAccess;
use Heptapod\Contracts\ServerSearch;
use Heptapod\Contracts\TextSearch;
use Heptapod\Data\Ui\ActivityGroupData;
use Heptapod\Data\Ui\EventData;
use Heptapod\Events\EventPresenter;
use Heptapod\Exceptions\ExpectedRefusal;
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

/** @phpstan-type ActivityGroupRow \stdClass&object{id: int, latest_id: int, check_id: int|null, event_count: int, started_at: string, ended_at: string, first_state: string|null, second_state: string|null, current_state: string|null} */
final readonly class EventsReader
{
    public function __construct(private SitePolicy $policy, private EventPresenter $presenter, private ListPaging $paging, private ServersAccess $servers, private ServerSearch $serverSearch, private bool $serverIssues = false) {}

    /** This reader with server issues (servers addon) in the cross-site lists, for Owners and Admins while servers are on: the Activity page. */
    public function withServerIssues(): self
    {
        return clone ($this, ['serverIssues' => true]);
    }

    /**
     * What an Activity search matches, resolved on the small tables first so the events are then read by indexed ids: the
     * visible sites (SiteSearch) and, with server issues, the issues of the matching servers (ServerSearch). Strict while
     * anything matches strictly; else similar when that finds a site or server. Deleted-site events keep only their
     * snapshot, which matches strictly, bounded by the period.
     */
    public function activitySearch(User $user, TextSearch $search): ActivitySearch
    {
        $strict = $search->withSimilar(false);
        $visibleSiteIds = $this->policy->visibleSiteIds($user);
        $match = $this->activityMatches($user, $visibleSiteIds, $strict, false);
        if ($match->siteIds === [] && $match->serverIssueIds === []) {
            $similar = $this->activityMatches($user, $visibleSiteIds, $strict, true);
            if ($similar->siteIds !== [] || $similar->serverIssueIds !== []) {
                return $similar;
            }
        }

        return $match;
    }

    /** @param list<int> $visibleSiteIds */
    private function activityMatches(User $user, array $visibleSiteIds, TextSearch $strict, bool $similar): ActivitySearch
    {
        $sites = Site::query()->getQuery()->select('sites.id')->whereIntegerInRaw('sites.id', $visibleSiteIds);
        SiteSearch::where($sites, $strict->withSimilar($similar));
        /** @var list<int> $siteIds */
        $siteIds = $sites->pluck('sites.id')->all();

        return new ActivitySearch($strict, $siteIds, $this->serverIssuesShown($user) ? $this->serverSearch->issueIds($strict->withSimilar($similar)) : [], $similar);
    }

    /** Server issues have no site or client: shown only in the cross-site lists of withServerIssues(), to who may see servers. */
    private function serverIssuesShown(User $user): bool
    {
        return $this->serverIssues && InstanceFeature::Servers->enabled() && $this->servers->allows($user);
    }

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
    public function activityGroups(User $user, CarbonImmutable $since, ?ActivitySearch $search, ?int $clientId, ?string $type, ?int $groupId = null, ?Event $cursor = null, bool $newer = false, ?int $limit = null): QueryBuilder
    {
        $base = $this->filtered($user, null, $since, $search, $clientId, $type)->getQuery()
            ->select(['events.id', 'events.site_id', 'events.check_id', 'events.flap_group_id', 'events.from_result', 'events.to_result', 'events.occurred_at']);
        $heads = DB::table('event_flap_groups as projection')
            ->joinSub(clone $base, 'latest', 'latest.id', '=', 'projection.latest_event_id')
            ->whereNotNull('latest.site_id')->whereNotNull('latest.check_id')->where('projection.last_at', '>', $since);
        if ($groupId !== null) {
            $heads->where('projection.id', $groupId);
        }
        // A head's last_at is its latest event's time. A search selects few events: ordering by the event lets the plan start
        // from them instead of walking every group for the first matches.
        $heads = $search instanceof ActivitySearch
            ? $this->limitActivityHeads($heads, 'latest.occurred_at', 'latest.id', $cursor, $newer, $groupId === null ? $limit : 1)
            : $this->limitActivityHeads($heads, 'projection.last_at', 'projection.latest_event_id', $cursor, $newer, $groupId === null ? $limit : 1);
        $current = $this->activityHeadColumns($heads)
            ->orderByDesc('ended_at')->orderByDesc('latest_id');
        $deletedSites = (clone $base)->whereNull('events.site_id');
        $deletedChecks = (clone $base)->whereNotNull('events.site_id')->whereNull('events.check_id');
        $siteAudit = $this->activityAuditHeads($deletedSites, $groupId, $cursor, $newer, $limit);
        $checkAudit = $this->activityAuditHeads($deletedChecks, $groupId, $cursor, $newer, $limit);

        $selected = DB::query()->fromSub($current->unionAll($siteAudit)->unionAll($checkAudit), 'heads')
            ->orderBy('ended_at', $newer ? 'asc' : 'desc')->orderBy('latest_id', $newer ? 'asc' : 'desc');
        if ($groupId !== null || $limit !== null) {
            $selected->limit($groupId !== null ? 1 : $limit);
        }

        // Count only the globally selected heads, not 21 heads independently in every branch.
        return $this->activityHeadStats(DB::query()->fromSub($selected, 'latest'), $base);
    }

    private function activityAuditHeads(QueryBuilder $audited, ?int $groupId, ?Event $cursor, bool $newer, ?int $limit): QueryBuilder
    {
        if ($groupId !== null) {
            $audited->where(static function (QueryBuilder $members) use ($groupId): void {
                $members->where('events.flap_group_id', $groupId)->orWhere('events.id', $groupId);
            });
        }
        // Probe events directly by group and tuple, not a derived scan of all retained audit rows.
        $newerProbe = (clone $audited)->select('events.id')
            ->whereRaw('events.flap_group_id = coalesce(latest.flap_group_id, latest.id)')
            ->whereRaw('(events.occurred_at, events.id) > (latest.occurred_at, latest.id)')
            ->orderByDesc('events.occurred_at')->orderByDesc('events.id')->limit(1);
        $heads = DB::query()->fromSub($audited, 'latest')->whereNotExists($newerProbe);

        $heads = $this->limitActivityHeads($heads, 'latest.occurred_at', 'latest.id', $cursor, $newer, $groupId === null ? $limit : 1);

        return $this->activityHeadColumns($heads)
            ->orderByDesc('ended_at')->orderByDesc('latest_id');
    }

    /** @param literal-string $endedAt
     * @param  literal-string  $eventId
     */
    private function limitActivityHeads(QueryBuilder $heads, string $endedAt, string $eventId, ?Event $cursor, bool $newer, ?int $limit): QueryBuilder
    {
        $heads->select('latest.*')->selectRaw($endedAt.' AS head_at');
        if ($cursor instanceof Event) {
            $heads->whereRaw('('.$endedAt.', '.$eventId.') '.($newer ? '>' : '<').' (?, ?)',
                [$cursor->occurred_at->format('Y-m-d H:i:s.uP'), $cursor->id]);
        }
        $heads->orderBy($endedAt, $newer ? 'asc' : 'desc')->orderBy($eventId, $newer ? 'asc' : 'desc');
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

    public function activityCursor(User $user, int $id, CarbonImmutable $since, ?ActivitySearch $search, ?int $clientId, ?string $type): Event
    {
        $query = $this->filtered($user, null, $since, $search, $clientId, $type);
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
        $query = $this->filtered($user, null, null);
        $query->getQuery()->whereIn('events.id', $eventIds);

        // The site and its client are eager-loaded by later statements; a site that moved in between no longer matches the
        // event's client (moves rewrite both in one transaction), so the presented identity stays the one authorized.
        return $query->get()->filter(static fn (Event $event): bool => $event->site === null || $event->site->client_id === $event->client_id)->keyBy('id');
    }

    /**
     * One Activity batch, newest first: up to $limit groups older than $cursor. A recovery directly after its own
     * failure becomes one row carrying that failure as `earlier`: one event each, the same check (and component), the
     * recovery leaving exactly the state the failure entered, never an administrative close. A recovery without its own
     * duration takes the pair's elapsed time. The batch reads
     * two groups past $limit, so a pair is never split across batches: when the last row it takes is a recovery whose
     * failure would open the next batch, the failure joins this one, and `older` continues after it.
     *
     * @return array{groups: list<ActivityGroupData>, older: int|null}
     */
    public function activityBatch(User $user, QueryBuilder $groups, ?Event $cursor, int $limit): array
    {
        $query = DB::query()->fromSub($groups, 'groups');
        if ($cursor instanceof Event) {
            $query->whereRowValues(['ended_at', 'latest_id'], '<', [$cursor->occurred_at->format('Y-m-d H:i:s.uP'), $cursor->id]);
        }
        /** @var list<ActivityGroupRow> $rows */
        $rows = $query->orderByDesc('ended_at')->orderByDesc('latest_id')->limit($limit + 2)->get()->all();
        $models = $this->activityHeadEvents($user, array_map(static fn (object $row): int => $row->latest_id, $rows));
        $rows = array_values(array_filter($rows, static fn (object $row): bool => $models->has($row->latest_id)));
        $events = $this->present($models->values());
        $byId = [];
        foreach ($events as $event) {
            $byId[$event->id] = $event;
        }
        $result = [];
        $taken = 0;
        while ($taken < $limit && $taken < count($rows)) {
            $row = $rows[$taken];
            $next = $rows[$taken + 1] ?? null;
            $latest = $byId[$row->latest_id];
            $earlier = $next === null ? null : $byId[$next->latest_id];
            $recovery = $models->get($row->latest_id) ?? throw new \LogicException('Activity head event missing.');
            $failure = $next === null ? null : ($models->get($next->latest_id) ?? throw new \LogicException('Activity head event missing.'));
            $paired = $next !== null && $earlier !== null && $failure !== null && $row->event_count === 1 && $next->event_count === 1
                && $this->recovers($recovery, $failure)
                && $latest->severity === AlertSeverity::Recovered && ($latest->message_params['administrative_resolution'] ?? false) !== true
                && ! in_array($earlier->severity, [AlertSeverity::Recovered, AlertSeverity::Info], true);
            if ($paired && $latest->duration_seconds === null) {
                $latest = $latest->withDuration((int) $failure->occurred_at->diffInSeconds($recovery->occurred_at));
            }
            $startedAt = $paired ? $next->started_at : $row->started_at;
            $result[] = new ActivityGroupData($row->id, $latest, $row->event_count,
                CarbonImmutable::parse($startedAt)->toIso8601String(), CarbonImmutable::parse($row->ended_at)->toIso8601String(),
                $row->first_state === null ? null : CheckResult::from($row->first_state),
                $row->second_state === null ? null : CheckResult::from($row->second_state),
                $row->current_state === null ? null : CheckResult::from($row->current_state),
                $paired ? $earlier : null);
            $taken += $paired ? 2 : 1;
        }

        return ['groups' => $result, 'older' => count($rows) > $taken ? $rows[$taken - 1]->latest_id : null];
    }

    /** The recovery ends exactly this failure: same check and component, back from the state the failure entered. */
    private function recovers(Event $recovery, Event $failure): bool
    {
        return $recovery->check_id !== null && $recovery->check_id === $failure->check_id
            && $recovery->component_type === $failure->component_type && $recovery->component_id === $failure->component_id
            && $failure->to_result !== null && $failure->to_result !== CheckResult::Succeeded
            && $recovery->from_result === $failure->to_result && $recovery->to_result === CheckResult::Succeeded;
    }

    /** @return array{events: list<EventData>, pagination: PaginationData} One page of a flapping group's own events (list `activity_events`). */
    public function activityDetails(User $user, int $id, CarbonImmutable $since, ?ActivitySearch $search, ?int $clientId, ?string $type): array
    {
        /** @var ActivityGroupRow|null $group */
        $group = $this->activityGroups($user, $since, $search, $clientId, $type, $id)
            ->orderByDesc('ended_at')->orderByDesc('latest_id')->limit(1)->first();
        if ($group === null) {
            throw new ExpectedRefusal(
                status: 404,
                messageKey: 'errors.activity.group_pruned',
                errorCode: 'activity_group_pruned',
                tone: 'info',
            );
        }
        $query = $this->filtered($user, $group->check_id, $since, $search, $clientId, $type);
        $query->getQuery()->where(static function (QueryBuilder $members) use ($id): void {
            $members->where('flap_group_id', $id)->orWhere('id', $id);
        })->orderByDesc('occurred_at')->orderByDesc('id');
        $page = $this->paging->paginate($query, 'activity_events');
        /** @var list<Event> $items */
        $items = $page->items();
        $events = new EloquentCollection($items);

        return ['events' => $this->present($events), 'pagination' => PaginationData::fromPaginator($page)];
    }

    /** @return Builder<Event> */
    private function filtered(User $user, ?int $checkId, ?CarbonImmutable $since, ?ActivitySearch $search = null, ?int $clientId = null, ?string $type = null): Builder
    {
        $sites = $this->policy->visibleSites($user)->getQuery()->select('sites.id');
        $query = Event::feedVisible()->with(['site.client', 'check', 'incident']);
        if ($checkId !== null) {
            $query->getQuery()->where('check_id', $checkId);
        }
        $clients = $this->policy->visibleClients($user)->getQuery()->select('clients.id');
        $servers = $this->serverIssuesShown($user);
        $query->where(function (Builder $scope) use ($sites, $clients, $servers): void {
            $scope->getQuery()->whereIn('site_id', $sites);
            $scope->orWhere(function (Builder $deleted) use ($clients): void {
                $deleted->getQuery()->whereNull('site_id')->whereIn('client_id', $clients);
            });
            if ($servers) {
                $scope->getQuery()->orWhereNotNull('server_issue_id');
            }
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
        if ($type !== null) {
            $query->where(function (Builder $match) use ($type): void {
                $match->whereHas('check', static fn (Builder $check): Builder => $check->where('type', $type))
                    ->orWhere(function (Builder $deleted) use ($type): void {
                        $deleted->getQuery()->whereNull('check_id')->where('check_type', $type);
                    });
            });
        }
        if ($search instanceof ActivitySearch) {
            $query->getQuery()->where(static function (QueryBuilder $match) use ($search): void {
                $match->whereIntegerInRaw('site_id', $search->siteIds)->orWhereIntegerInRaw('server_issue_id', $search->serverIssueIds)
                    ->orWhere(static function (QueryBuilder $deleted) use ($search): void {
                        $deleted->whereNull('site_id')->whereNull('server_issue_id');
                        $search->snapshot->where($deleted, ['ARRAY[events.site_name, '.Site::addressSql('events.site_url').', events.client_name,
                            (SELECT ?::text FROM clients WHERE clients.id = events.client_id AND clients.is_internal)]', [__('No client')]]);
                    });
            });
        }

        return $query;
    }
}
