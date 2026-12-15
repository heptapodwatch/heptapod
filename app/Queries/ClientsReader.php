<?php

declare(strict_types=1);

namespace Heptapod\Queries;

use Heptapod\Contracts\ListFilters;
use Heptapod\Contracts\ListPaging;
use Heptapod\Contracts\PaginationData;
use Heptapod\Data\Ui\ClientData;
use Heptapod\Data\Ui\ClientRowData;
use Heptapod\Data\Ui\DashboardTilesData;
use Heptapod\Data\Ui\IncidentListRowData;
use Heptapod\Data\Ui\SiteRowData;
use Heptapod\Enums\SiteStatus;
use Heptapod\Incidents\UptimeDependencies;
use Heptapod\Models\Client;
use Heptapod\Models\Site;
use Heptapod\Models\User;
use Heptapod\Policies\SitePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

final readonly class ClientsReader
{
    /**
     * The list's sort keys; `-key` reverses one. `status` lists the worst site state first, `sites` and `open_incidents`
     * the most first (open incidents as the row counts them: not held after recovery). Ties go by name, then id.
     */
    public const array Sorts = ['status', 'name', 'sites', 'open_incidents'];

    /** The orders of a client's Sites table: its sortable columns. */
    private const array SiteSorts = ['status', 'name', 'uptime'];

    public function __construct(private SitesReader $sites, private DashboardSummaryReader $summaries, private IncidentsReader $incidents, private SitePolicy $policy, private ListPaging $paging) {}

    /**
     * One page of clients and the filters it was read with: the similar matches (ListFilters::similar()) when the search matched nothing.
     * Every sort runs over every listed client before paging, from one grouped read of their visible sites (the rows' own scope).
     *
     * @param  string  $sort  a key of Sorts; a leading minus reverses it
     * @return array{clients: list<ClientRowData>, pagination: PaginationData, filters: ListFilters}
     */
    public function index(User $user, ListFilters $filters, string $sort): array
    {
        $archived = $filters->value('state') === 'archived';
        $clients = Client::forBrowsing($this->policy->visibleClients($user, $archived));
        $key = ltrim($sort, '-');
        $ranked = DB::query()->fromSub($this->sites->projected($user, $archived), 'scoped_sites')
            ->select('client_id')
            ->selectRaw('min('.SiteStatus::attentionRankSql('state').') AS attention_rank, count(*) AS site_count')
            ->groupBy('client_id');
        if ($key === 'open_incidents') {
            $open = DB::table('incidents')->whereNull('resolved_at')->whereRaw('NOT ('.UptimeDependencies::heldAfterRecoverySql('incidents').')')
                ->select('site_id')->selectRaw('count(*) AS open_count')->groupBy('site_id');
            $ranked->leftJoinSub($open, 'open', 'open.site_id', '=', 'scoped_sites.id')->selectRaw('coalesce(sum(open.open_count), 0) AS open_incidents');
        }
        $clients->getQuery()->leftJoinSub($ranked, 'attention', 'attention.client_id', '=', 'clients.id');
        $direction = str_starts_with($sort, '-') ? 'DESC' : 'ASC';
        $reversed = $direction === 'ASC' ? 'DESC' : 'ASC';
        $read = function (ListFilters $filters) use ($clients, $key, $direction, $reversed): LengthAwarePaginator {
            $query = $filters->query(clone $clients);
            $query->getEloquentBuilder()->with(Client::AvatarRelations);
            $order = $query->getEloquentBuilder()->getQuery();
            match ($key) {
                'status' => $order->orderByRaw('coalesce(attention.attention_rank, '.SiteStatus::quietRankLiteral().') '.$direction),
                'name' => null,
                'sites' => $order->orderByRaw('coalesce(attention.site_count, 0) '.$reversed),
                'open_incidents' => $order->orderByRaw('coalesce(attention.open_incidents, 0) '.$reversed),
                default => throw new \LogicException('Client sort must be validated.'),
            };
            // By the shown name: "No client" in the viewer's language.
            $order->orderBy(SitesReader::collated('('.Client::displayNameSql().')'), $key === 'name' ? strtolower($direction) : 'asc')
                ->addBinding(__('No client'), 'order')->orderBy('clients.id');

            return $this->paging->paginate($query->getEloquentBuilder(), 'clients', 'page');
        };
        $page = $read($filters);
        $similar = $page->total() === 0 ? $filters->similar() : null;
        if ($similar instanceof ListFilters) {
            $similarPage = $read($similar);
            if ($similarPage->total() > 0) {
                [$page, $filters] = [$similarPage, $similar];
            }
        }
        /** @var list<int> $ids */
        $ids = $page->getCollection()->pluck('id')->all();
        $summaries = $this->summaries->read($user, $ids, includeArchived: $archived, uptimeDays: 30);
        $rows = [];
        /** @var Client $client */
        foreach ($page as $client) {
            $rows[] = new ClientRowData(ClientData::fromClient($client), $summaries[$client->id]);
        }

        return ['clients' => $rows, 'pagination' => PaginationData::fromPaginator($page), 'filters' => $filters];
    }

    public function client(User $user, int $id): ClientData
    {
        $clients = $this->policy->visibleClients($user, includeArchived: true);
        $clients->getQuery()->where('id', $id);
        $client = $clients->firstOrFail()->load(Client::AvatarRelations);

        return ClientData::fromClient($client);
    }

    public function summary(User $user, int $id): DashboardTilesData
    {
        return $this->summaries->read($user, [$id], includeArchived: true, uptimeDays: 30)[$id];
    }

    /**
     * The client's sites in a Sites list order (SitesReader::orderBy); one this table has no column for (client, URL,
     * Deploys 30d) lists by status.
     *
     * @return array{sites: list<SiteRowData>, pagination: PaginationData, sort: string}
     */
    public function sitePage(User $user, int $id, string $sort): array
    {
        if (! in_array(ltrim($sort, '-'), self::SiteSorts, true)) {
            $sort = 'status';
        }
        $sites = $this->sites->projected($user, includeArchived: true);
        $sites->getQuery()->where('client_id', $id);
        $this->sites->orderBy($sites, $sort);
        $page = $this->paging->paginate($sites, 'client_sites', 'page');
        /** @var Collection<int, Site> $rows */
        $rows = $page->getCollection();

        return ['sites' => $this->sites->rows($rows),
            'pagination' => PaginationData::fromPaginator($page), 'sort' => $sort];
    }

    /** @return list<IncidentListRowData> the client's latest 20 incidents in the Incidents order: open first, then the newest start */
    public function incidents(User $user, int $id): array
    {
        $incidents = $this->incidents->scoped($user, includeArchived: true)->whereHas('site', static function (Builder $query) use ($id): void {
            $query->getQuery()->where('client_id', $id);
        });
        $incidents->getQuery()->orderByRaw('resolved_at IS NOT NULL')->orderByDesc('first_failure_at')->orderByDesc('id')->limit(20);

        return array_map(IncidentListRowData::forSite(...), $this->incidents->presentedRows($incidents->get()));
    }
}
