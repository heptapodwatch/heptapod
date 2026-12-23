<?php

declare(strict_types=1);

namespace Heptapod\Addons\Servers;

use Carbon\CarbonImmutable;
use Heptapod\Addons\Servers\Actions\EvaluateServerIssues;
use Heptapod\Addons\Servers\Data\ServerIssueData;
use Heptapod\Addons\Servers\Data\ServerMetricsData;
use Heptapod\Addons\Servers\Data\ServerRowData;
use Heptapod\Addons\Servers\Data\ServerServiceData;
use Heptapod\Addons\Servers\Data\ServerThresholdsData;
use Heptapod\Addons\Servers\Data\ServerValuesData;
use Heptapod\Contracts\ListFilters;
use Heptapod\Contracts\ListPaging;
use Heptapod\Contracts\PaginationData;
use Heptapod\Contracts\ServerSearchData;
use Heptapod\Contracts\TextSearch;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

final readonly class ServerReader
{
    /**
     * The list's sort keys and their SQL order; `-key` reverses one. The first click puts what needs attention on top:
     * status an open issue, No report, Warning (a reboot pending for long), Awaiting, Reporting; disk (the fullest shown mount now), RAM (the 24-hour peak) and
     * Waiting highest first; last report oldest first. Waiting sorts by the number the column shows: the waited share,
     * and after every server with PSI the others by their share of samples over the load threshold. Servers without the
     * value come last either way; ties go by name.
     */
    public const array SortKeys = [
        'name' => ['lower(name)'],
        'status' => ["CASE WHEN needs_attention THEN 0 WHEN state = 'no_report' THEN 1 WHEN reboot_pending THEN 2 WHEN state = 'awaiting' THEN 3 ELSE 4 END"],
        // The used share of the first of `disks`: the very mount and number the Disk column shows.
        'disk' => ["-((disks->0->>'used')::float8)"],
        'memory' => ['-memory_peak'],
        'waiting' => ['-waiting_share', '-load_busy_share'],
        'sites' => ['-site_count'],
        'last_report' => ['last_report_at'],
    ];

    /** The server's state from its own row: "No report" once the newest report is older than its "No report after" (stateBindings). */
    private const string StateSql = "CASE WHEN servers.last_report_at IS NULL THEN 'awaiting'
        WHEN servers.last_report_at < ?::timestamptz - make_interval(mins => coalesce((servers.settings->>'no_report_minutes')::int, ?)) THEN 'no_report'
        ELSE 'reporting' END";

    /**
     * The Warning "Reboot pending" as the server shows it: the agent has reported a required reboot for the server's
     * reboot_pending_days or longer (0 never), and nothing ranks above it (an open issue, No report, Awaiting); the
     * bindings are rebootBindings(). The status sort, the Warning filter and the badge all read it.
     */
    private const string RebootPendingSql = "coalesce(servers.reboot_required_since <= ?::timestamptz - make_interval(days => coalesce((servers.settings->>'reboot_pending_days')::int, ?))
        AND coalesce((servers.settings->>'reboot_pending_days')::int, ?) > 0, false)
        AND NOT EXISTS (SELECT 1 FROM server_issues WHERE server_id = servers.id AND resolved_at IS NULL) AND (".self::StateSql.") = 'reporting'";

    /** The list filter for servers in the Warning (RebootPendingSql). */
    public const string Warning = 'warning';

    /** The list filter for servers with an open issue ("Needs attention"). */
    public const string NeedsAttention = 'attention';

    /** The verdict filter's options: `tight` any verdict but Mostly unused (tight, short, over, a forecast), `unused` Mostly unused. */
    public const array VerdictFilters = ['tight' => 'servers.list.verdict_tight', 'unused' => 'servers.list.verdict_unused'];

    public function __construct(private ListPaging $paging, private ServerMetrics $metrics) {}

    /**
     * One page of the list, filtered and sorted in SQL over every server with its newest sample (one index probe each)
     * and its 24-hour figures (ServerMetrics::join): rows, their order and the figures they show come from one statement
     * with one cutoff. A search that matched nothing lists its similar matches instead (ListFilters::similar(), `filters`).
     *
     * @return array{servers: list<ServerRowData>, metrics: list<ServerMetricsData>, pagination: PaginationData, filters: ListFilters}
     */
    public function page(CarbonImmutable $now, ListFilters $filters, string $sort): array
    {
        $page = $this->pageQuery($now, $filters, $sort);
        $similar = $page->total() === 0 ? $filters->similar() : null;
        if ($similar instanceof ListFilters) {
            $similarPage = $this->pageQuery($now, $similar, $sort);
            if ($similarPage->total() > 0) {
                [$page, $filters] = [$similarPage, $similar];
            }
        }
        /** @var list<object{id: int}> $items */
        $items = array_values($page->items());
        $rows = array_map($this->row(...), $items);
        $metrics = array_values(array_filter(array_map($this->metrics->fromRow(...), $items, $rows)));

        return ['servers' => $rows, 'metrics' => $metrics, 'pagination' => PaginationData::fromPaginator($page), 'filters' => $filters];
    }

    /** @return LengthAwarePaginator<int, mixed> */
    private function pageQuery(CarbonImmutable $now, ListFilters $filters, string $sort): LengthAwarePaginator
    {
        $servers = Server::query();
        $servers->getQuery()->fromSub($this->query($now), 'servers');
        $query = ServerMetrics::join($filters->query($servers)->getEloquentBuilder()->toBase()->select('servers.*'), $now, everyMount: false);
        $key = ltrim($sort, '-');
        $descending = str_starts_with($sort, '-');
        // A leading minus on a numeric expression puts the highest first in the ascending order.
        foreach (self::SortKeys[$key] as $expression) {
            $query->orderByRaw($expression.($descending ? ' DESC' : ' ASC').' NULLS LAST');
        }
        $query->orderByRaw('lower(name)')->orderBy('id');

        return $this->paging->paginate($query, 'servers');
    }

    /**
     * Every server with its newest sample, in $state if given (a ServerState, or `attention` for an open issue), for the
     * API; the caller orders and bounds it.
     */
    public function filtered(CarbonImmutable $now, ?string $state): Builder
    {
        $query = DB::query()->fromSub($this->query($now), 'servers');
        if ($state !== null) {
            $this->filterState($query, $state);
        }

        return $query;
    }

    public function filterState(Builder $query, string $state): void
    {
        if ($state === self::NeedsAttention) {
            $query->where('needs_attention', true);
        } elseif ($state === self::Warning) {
            $query->where('reboot_pending', true);
        } elseif ($state === ServerState::Reporting->value) {
            // A server in the Warning shows as that, not as Reporting.
            $query->where('state', $state)->where('reboot_pending', false);
        } else {
            $query->where('state', $state);
        }
    }

    /** Only the servers with a verdict of the filter (VerdictFilters), over the rolled-up days of every server. */
    public function filterVerdict(Builder $query, string $filter): void
    {
        $query->whereIn('servers.id', $this->metrics->withVerdict($filter, CarbonImmutable::now()));
    }

    /**
     * The servers the command palette shows for a search, best match first, then what needs attention: one query over
     * the servers table and the open issues (server_issues_one_open), limited before the open issues of each shown server
     * are read; no samples.
     *
     * @return list<ServerSearchData>
     */
    public function matching(CarbonImmutable $now, TextSearch $search, int $limit): array
    {
        $open = DB::table('server_issues')->whereNull('resolved_at')->distinct()->select('server_id');
        $matches = Server::customers(DB::table('servers'))->leftJoinSub($open, 'open', 'open.server_id', '=', 'servers.id')
            ->select(['servers.id', 'servers.name', 'servers.hostname', 'servers.ips', 'servers.snoozed_until'])
            ->selectRaw('open.server_id IS NOT NULL AS needs_attention')->selectRaw(self::StateSql.' AS state', $this->stateBindings($now))
            ->selectRaw(self::RebootPendingSql.' AS reboot_pending', $this->rebootBindings($now));
        $this->search($matches, $search);
        [$rank, $rankBindings] = $search->rank($this->searchFields());
        $matches->selectRaw($rank.' AS search_rank', $rankBindings);
        $order = static fn (Builder $query): Builder => $query->orderByDesc('search_rank')->orderByRaw(self::SortKeys['status'][0])->orderByRaw('lower(name)')->orderBy('id');
        $shown = $order(DB::query()->fromSub($matches, 'matches'))->limit($limit);
        $rows = $order(DB::query()->fromSub($shown, 'shown')->select('shown.*')
            ->selectRaw("(SELECT coalesce(jsonb_agg(jsonb_build_object('kind', i.kind) ORDER BY array_position(?::text[], i.kind::text), i.scope), '[]')
                FROM server_issues i WHERE i.server_id = shown.id AND i.resolved_at IS NULL) AS issues", [$this->kindOrder()]))->get();

        return array_values($rows->map($this->searchRow(...))->all());
    }

    private function searchRow(object $row): ServerSearchData
    {
        /** @var object{id: int, name: string, hostname: string|null, ips: string|null, snoozed_until: string|null, state: string, issues: string} $row */
        /** @var list<string> $ips */
        $ips = $row->ips === null ? [] : json_decode($row->ips, true, flags: JSON_THROW_ON_ERROR);
        /** @var list<array{kind: string}> $issues */
        $issues = json_decode($row->issues, true, flags: JSON_THROW_ON_ERROR);

        return new ServerSearchData($row->id, $row->name, $row->hostname, $ips, $row->state, $issues,
            $row->snoozed_until === null ? null : CarbonImmutable::parse($row->snoozed_until)->toIso8601String());
    }

    /** Every word matches the name, the host name or an IP address (TextSearch); on a query whose servers are `servers`. */
    public function search(Builder $query, TextSearch $search): void
    {
        $search->where($query, $this->searchFields());
    }

    /** @return array{0: literal-string, 1: list<mixed>} */
    private function searchFields(): array
    {
        // Each IP address is a field of its own, so one can equal the search.
        return ['ARRAY[servers.name, servers.hostname] || ARRAY(SELECT jsonb_array_elements_text(servers.ips))', []];
    }

    /**
     * The bindings of StateSql: now, and the default "No report after".
     *
     * @return list<string|int>
     */
    private function stateBindings(CarbonImmutable $now): array
    {
        return [$now->utc()->format('Y-m-d H:i:s.uP'), config()->integer('servers.thresholds.no_report_minutes')];
    }

    /**
     * The bindings of RebootPendingSql: now and the default reboot_pending_days twice, then the bindings of StateSql.
     *
     * @return list<string|int>
     */
    private function rebootBindings(CarbonImmutable $now): array
    {
        $days = config()->integer('servers.thresholds.reboot_pending_days');

        return [$now->utc()->format('Y-m-d H:i:s.uP'), $days, $days, ...$this->stateBindings($now)];
    }

    /** ServerIssueKind order as a Postgres array, for array_position. */
    private function kindOrder(): string
    {
        return '{'.implode(',', array_column(ServerIssueKind::cases(), 'value')).'}';
    }

    /**
     * @param  array<array-key, mixed>  $items  rows of filtered()
     * @return list<ServerRowData>
     */
    public function rows(array $items): array
    {
        /** @var list<object{id: int}> $items */
        $items = array_values($items);

        return array_map($this->row(...), $items);
    }

    /** The one server, with its newest sample. */
    public function server(CarbonImmutable $now, int $serverId): ServerRowData
    {
        return $this->row($this->query($now)->where('servers.id', $serverId)->sole());
    }

    /**
     * The one server with its 24-hour figures from the same statement (the server page), the figures null before its
     * first report.
     *
     * @return array{ServerRowData, ServerMetricsData|null}
     */
    public function serverWithMetrics(CarbonImmutable $now, int $serverId): array
    {
        $item = ServerMetrics::join(DB::query()->fromSub($this->query($now)->where('servers.id', $serverId), 'servers')->select('servers.*'), $now, everyMount: true)->sole();
        $row = $this->row($item);

        return [$row, $this->metrics->fromRow($item, $row)];
    }

    /**
     * The own host with its 24-hour figures (System → Server), like serverWithMetrics(); null until it is recorded
     * (ProvisionHostAgent).
     *
     * @return array{ServerRowData, ServerMetricsData|null}|null
     */
    public function hostWithMetrics(CarbonImmutable $now): ?array
    {
        $item = ServerMetrics::join(DB::query()->fromSub($this->query($now, ownHost: true), 'servers')->select('servers.*'), $now, everyMount: true)->first();
        if ($item === null) {
            return null;
        }
        $row = $this->row($item);

        return [$row, $this->metrics->fromRow($item, $row)];
    }

    /**
     * The Services section of the server page: the services of the newest sample's list (only those with a problem), those
     * with an open issue and the ignored ones; what needs attention first, ignored ones last. While the newest sample has
     * no list, only an open issue still says what is wrong.
     *
     * @return list<ServerServiceData>
     */
    public function services(ServerRowData $server): array
    {
        $values = $server->values;
        if (! $values instanceof ServerValuesData) {
            return [];
        }
        $reported = array_column($values->services ?? [], null, 'unit');
        $issues = [];
        foreach ($server->issues as $issue) {
            if ($issue->kind === ServerIssueKind::ServiceFailing) {
                $issues[$issue->scope] = $issue;
            }
        }
        $units = array_unique([...array_keys($issues), ...array_keys($reported), ...$server->ignored_services]);
        if ($units === []) {
            return [];
        }
        $observedAt = CarbonImmutable::parse($values->observed_at);
        $restarts = EvaluateServerIssues::recentRestarts(EvaluateServerIssues::restartHistory($server->id, $observedAt), $observedAt);
        $failures = DB::table('servers')->where('id', $server->id)->value('service_failures');
        /** @var array<string, array{failed_at: string, count: int}> $failures */
        $failures = is_string($failures) ? json_decode($failures, true, flags: JSON_THROW_ON_ERROR) : [];
        $services = array_map(static function (string $unit) use ($server, $values, $reported, $issues, $restarts, $failures): ServerServiceData {
            $service = $reported[$unit] ?? null;
            $issue = $issues[$unit] ?? null;
            $failedAt = $service === null ? $issue->values['failed_at'] ?? null : $service['failed_at'];
            $state = match (true) {
                $service === null && $issue === null => $values->services === null ? null : ServerServiceState::Fine,
                $failedAt === null => ServerServiceState::Restarting,
                $issue === null && $service['timer'] && ($failures[$unit]['count'] ?? 1) < EvaluateServerIssues::ServiceFailuresInARow => ServerServiceState::FailedOnce,
                default => ServerServiceState::Failed,
            };
            $since = $failedAt ?? $issue->opened_at ?? ($state === ServerServiceState::Restarting ? $restarts[$unit]['since'] ?? null : null);

            return new ServerServiceData($unit, $state, $since === null ? null : CarbonImmutable::parse($since)->toIso8601String(), $restarts[$unit]['count'] ?? 0,
                $service['timer'] ?? false, in_array($unit, $server->ignored_services, true), $issue?->opened_at);
        }, array_values($units));
        usort($services, static fn (ServerServiceData $a, ServerServiceData $b): int => [$a->ignored, $a->issue_opened_at === null, $a->unit] <=> [$b->ignored, $b->issue_opened_at === null, $b->unit]);

        return $services;
    }

    /** The server the site runs on; null while it is not linked. */
    public function ofSite(CarbonImmutable $now, int $siteId): ?ServerRowData
    {
        $row = $this->query($now)->whereRaw('servers.id = (SELECT server_id FROM server_sites WHERE site_id = ?)', [$siteId])->first();

        return $row === null ? null : $this->row($row);
    }

    /** The server's issues, open and resolved, newest opening first, through the server_issues_history index; the caller pages it. */
    public function issues(int $serverId): Builder
    {
        return DB::table('server_issues')->where('server_id', $serverId)->orderByDesc('opened_at')->orderByDesc('id')
            ->select(['id', 'kind', 'scope', 'opened_at', 'resolved_at', 'opened_values', 'resolved_values']);
    }

    /**
     * The sites linked to the server, oldest link first.
     *
     * @return list<int>
     */
    public function linkedSiteIds(int $serverId): array
    {
        /** @var list<int> */
        return DB::table('server_sites')->where('server_id', $serverId)->orderBy('created_at')->orderBy('site_id')->pluck('site_id')->all();
    }

    /**
     * Every server with its newest sample, its state and the values the list sorts by. "No report" once the newest
     * report is older than the server's "No report after". Only the own host (HostServer) with $ownHost, else never it.
     */
    private function query(CarbonImmutable $now, bool $ownHost = false): Builder
    {
        $latest = DB::table('server_samples')->select(['observed_at', 'metrics', 'disk_used'])->whereColumn('server_id', 'servers.id')
            ->orderByDesc('observed_at')->limit(1);

        // The samples of the server's longest alert duration (plus one missed report) up to the newest, newest first, for
        // the held levels; aggregated, so it stays one index range per server.
        $held = DB::query()->fromRaw("(SELECT observed_at, memory_used_percent, disk_used FROM server_samples WHERE server_id = servers.id
                AND observed_at >= latest.observed_at - make_interval(secs => ? + 60 * greatest(coalesce((servers.settings->>'memory_minutes')::int, ?), ?,
                    coalesce((SELECT max((m->>'minutes')::int) FROM jsonb_array_elements(coalesce(servers.settings->'mounts', '[]'::jsonb)) m), 0)))) s",
            [EvaluateServerIssues::GapSeconds, config()->integer('servers.thresholds.memory.minutes'), config()->integer('servers.thresholds.disk.minutes')])
            ->selectRaw("coalesce(jsonb_agg(jsonb_build_object('at', observed_at, 'memory', memory_used_percent, 'disks', disk_used)
                ORDER BY observed_at DESC), '[]') AS held_samples");

        $servers = $ownHost ? DB::table('servers')->where('servers.own_host', true) : Server::customers(DB::table('servers'));

        return $servers->leftJoinLateral($latest, 'latest')->leftJoinLateral($held, 'held')
            ->select(['servers.id', 'servers.name', 'servers.last_report_at', 'servers.agent_version', 'servers.settings', 'servers.hostname',
                'servers.agent_os', 'servers.agent_arch', 'servers.agent_distro', 'servers.agent_kernel', 'servers.ips', 'latest.observed_at', 'latest.metrics',
                'held.held_samples'])
            ->selectRaw('(SELECT count(*) FROM server_sites WHERE server_id = servers.id) AS site_count')
            ->addSelect('servers.snoozed_until')
            // The open issues in ServerIssueKind order, through the server_issues_one_open index.
            ->selectRaw('EXISTS (SELECT 1 FROM server_issues WHERE server_id = servers.id AND resolved_at IS NULL) AS needs_attention')
            ->selectRaw("(SELECT coalesce(jsonb_agg(jsonb_build_object('id', i.id, 'kind', i.kind, 'scope', i.scope, 'opened_at', i.opened_at, 'values', i.opened_values)
                ORDER BY array_position(?::text[], i.kind::text), i.scope), '[]') FROM server_issues i WHERE i.server_id = servers.id AND i.resolved_at IS NULL) AS issues",
                [$this->kindOrder()])
            ->selectRaw(self::StateSql.' AS state', $this->stateBindings($now))
            ->addSelect('servers.reboot_required_since')->selectRaw(self::RebootPendingSql.' AS reboot_pending', $this->rebootBindings($now))
            // The newest sample's shown disks (its disk_used map without the ignored mounts), fullest first, ties by name.
            ->selectRaw("(SELECT coalesce(jsonb_agg(jsonb_build_object('mount', d.key, 'used', d.value::float8) ORDER BY d.value::float8 DESC, d.key), '[]')
                FROM jsonb_each_text(latest.disk_used) d WHERE NOT jsonb_exists(coalesce(servers.settings->'ignored_mounts', '[]'::jsonb), d.key)) AS disks");
    }

    /**
     * The level each alert compares, from the samples of the longest alert duration up to the newest one (query()'s
     * held_samples, newest first): RAM, and disk per mount of the newest sample with its own duration, through
     * EvaluateServerIssues::heldLevel. Null or left out while a missed report or too short a history breaks the streak.
     *
     * @return array{memory: float|null, disks: array<string, float>}
     */
    private function held(string $samplesJson, ServerThresholdsData $t): array
    {
        /** @var list<array{at: string, memory: float|int|null, disks: array<string, float|int>}> $samples */
        $samples = json_decode($samplesJson, true, flags: JSON_THROW_ON_ERROR);
        if ($samples === []) {
            return ['memory' => null, 'disks' => []];
        }
        $newest = CarbonImmutable::parse($samples[0]['at']);
        $memory = [];
        $mounts = array_fill_keys(array_map(strval(...), array_keys($samples[0]['disks'])), []);
        foreach ($samples as $sample) {
            $at = CarbonImmutable::parse($sample['at']);
            $memory[] = ['at' => $at, 'value' => $sample['memory'] === null ? null : (float) $sample['memory']];
            foreach (array_keys($mounts) as $mount) {
                $mounts[$mount][] = ['at' => $at, 'value' => isset($sample['disks'][$mount]) ? (float) $sample['disks'][$mount] : null];
            }
        }
        $disks = [];
        foreach ($mounts as $mount => $series) {
            $level = EvaluateServerIssues::heldLevel($series, $newest,
                array_find($t->mounts, static fn (array $custom): bool => $custom['mount'] === $mount)['minutes'] ?? $t->disk_minutes);
            if ($level !== null) {
                $disks[$mount] = $level;
            }
        }

        return ['memory' => EvaluateServerIssues::heldLevel($memory, $newest, $t->memory_minutes), 'disks' => $disks];
    }

    private function row(object $row): ServerRowData
    {
        /** @var object{id: int, name: string, last_report_at: string|null, agent_version: string|null, settings: string, held_samples: string, disks: string, site_count: int, hostname: string|null, agent_os: string|null, agent_arch: string|null, agent_distro: string|null, agent_kernel: string|null, ips: string|null, observed_at: string|null, metrics: string|null, state: string, snoozed_until: string|null, issues: string, reboot_required_since: string|null, reboot_pending: bool} $row */
        /** @var list<array{id: int, kind: string, scope: string, opened_at: string, values: array<string, string|int|float>}> $open */
        $open = json_decode($row->issues, true, flags: JSON_THROW_ON_ERROR);
        $issues = array_map(static fn (array $issue): ServerIssueData => new ServerIssueData($issue['id'], ServerIssueKind::from($issue['kind']), $issue['scope'],
            CarbonImmutable::parse($issue['opened_at'])->toIso8601String(), $issue['values']), $open);
        /** @var array{mounts?: list<array{mount: string, percent?: int, minutes?: int}>, memory_percent?: int, memory_minutes?: int, load_per_core?: int|float, load_minutes?: int, no_report_minutes?: int, reboot_pending_days?: int, ignored_mounts?: list<string>, ignored_services?: list<string>} $settings */
        $settings = json_decode($row->settings, true, flags: JSON_THROW_ON_ERROR);
        $rebootRequiredSince = $row->reboot_required_since === null ? null : CarbonImmutable::parse($row->reboot_required_since)->toIso8601String();
        $ignored = $settings['ignored_mounts'] ?? [];
        /** @var list<string> $ips */
        $ips = $row->ips === null ? [] : json_decode($row->ips, true, flags: JSON_THROW_ON_ERROR);

        return new ServerRowData($row->id, $row->name, ServerState::from($row->state),
            $row->last_report_at === null ? null : CarbonImmutable::parse($row->last_report_at)->toIso8601String(), $row->agent_version,
            $row->observed_at === null || $row->metrics === null ? null : ServerValuesData::fromSample($row->observed_at, $row->metrics, $ignored),
            ServerThresholdsData::of($settings), $ignored, $settings['ignored_services'] ?? [], $row->site_count, $row->hostname, $row->agent_os, $row->agent_arch, $row->agent_distro,
            $row->agent_kernel, $ips, $issues, $row->snoozed_until === null ? null : CarbonImmutable::parse($row->snoozed_until)->toIso8601String(),
            $this->held($row->held_samples, ServerThresholdsData::of($settings)), $this->disks($row->disks),
            $row->reboot_pending ? $rebootRequiredSince : null, $rebootRequiredSince);
    }

    /**
     * @return list<array{mount: string, used: float}>
     */
    private function disks(string $json): array
    {
        /** @var list<array{mount: string, used: float|int}> $disks */
        $disks = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        return array_map(static fn (array $disk): array => ['mount' => $disk['mount'], 'used' => (float) $disk['used']], $disks);
    }
}
