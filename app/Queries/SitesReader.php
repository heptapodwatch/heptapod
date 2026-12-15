<?php

declare(strict_types=1);

namespace Heptapod\Queries;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Heptapod\Checks\CauseSummary;
use Heptapod\Checks\CheckFreshness;
use Heptapod\Checks\CheckRunPresentations;
use Heptapod\Checks\FreshnessSnapshot;
use Heptapod\Checks\History\ListResponseReader;
use Heptapod\Checks\NoResultFreshness;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\CheckResult;
use Heptapod\Contracts\CheckRunPresentationData;
use Heptapod\Contracts\CheckRunPresentationInput;
use Heptapod\Contracts\DeployMarkerData;
use Heptapod\Contracts\InstanceFeature;
use Heptapod\Contracts\ListFilters;
use Heptapod\Contracts\ListPaging;
use Heptapod\Contracts\ListScore;
use Heptapod\Contracts\ListScoresProvider;
use Heptapod\Contracts\RunPhase;
use Heptapod\Contracts\SecurityAdvisoryIndex;
use Heptapod\Contracts\SecurityAdvisoryPackageData;
use Heptapod\Data\Ui\CheckRunStateData;
use Heptapod\Data\Ui\CheckStripData;
use Heptapod\Data\Ui\ClientData;
use Heptapod\Data\Ui\ResponsePointData;
use Heptapod\Data\Ui\SiteIdentityData;
use Heptapod\Data\Ui\SiteListSummaryData;
use Heptapod\Data\Ui\SiteRowData;
use Heptapod\Enums\BucketStatus;
use Heptapod\Enums\FreshnessSuppression;
use Heptapod\Enums\SiteIconBacking;
use Heptapod\Enums\SiteStatus;
use Heptapod\Incidents\SiteState;
use Heptapod\Incidents\UptimeDependencies;
use Heptapod\Models\Check;
use Heptapod\Models\CheckRun;
use Heptapod\Models\CheckRunAttempt;
use Heptapod\Models\Client;
use Heptapod\Models\Incident;
use Heptapod\Models\Site;
use Heptapod\Models\User;
use Heptapod\Policies\SitePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilderBase;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Spatie\QueryBuilder\AllowedSort;
use Spatie\QueryBuilder\QueryBuilder;
use Spatie\Tags\Tag;

/**
 * @phpstan-type ResponsePointProjection array{time: string, value: float|null, failure_count: int, error_count: int, warning_count: int, failure_status: value-of<BucketStatus>|null}
 * @phpstan-type SiteIdentityProjection array{id: int, name: string, url: string, client_id: int, state: value-of<SiteStatus>, icon_url: string|null, icon_backing: value-of<SiteIconBacking>, deleting: bool}
 * @phpstan-type CheckRunProjection array{check_id: int, phase: value-of<RunPhase>, attempt_id: int|null, queue: string|null, queue_position: int|null, progress_n: int|null, progress_total: int|null, phase_label: string|null, started_at: string|null, actor: string|null, due_at: string|null, can_cancel: bool, requested_at: string|null, actor_id?: int|null, origin?: string|null}
 * @phpstan-type CheckStripProjection array{pending_recheck: bool, freshness_suppressed_by: value-of<FreshnessSuppression>|null, freshness_suppression_label_key: string|null, dependency_headline_key: string|null, not_fresh: bool, state: value-of<SiteStatus>, id: int, key: value-of<CheckKey>, label_key: string, enabled: bool, result: value-of<CheckResult>, open_incident_id: int|null, open_incident_started_at: string|null, summary: string|null, summary_params: array<string, string|int|float|bool|null>, checked_at: string|null, snoozed_until: string|null, unavailable_reason: string|null, run: CheckRunProjection|null, open_incident_requires_complete_recovery: bool, uptime_parent_incident_id: int|null, affected_checks: list<string>, held_after_recovery: bool, next_run_at: string|null, presentation: array<array-key, mixed>|null}
 * @phpstan-type SiteHistoryProjection array{site_id: int, uptime: float|null, response: array{start: string, step_seconds: int, values: list<int|null>, marks: list<array{slot: int, failure_count: int, error_count: int, warning_count: int, failure_status: value-of<BucketStatus>|null}>}}
 * @phpstan-type SiteRowProjection array{id: int, name: string, url: string, client_id: int, tags: list<string>, state: value-of<SiteStatus>, uptime: float|null, response: list<ResponsePointProjection>, checks: list<CheckStripProjection>, checked_at: string|null, identity: SiteIdentityProjection, list_scores: list<array{label_key: string, score: int}>, deploy_attention: array<array-key, mixed>|null}
 */
final readonly class SitesReader
{
    private const int AdvisoryPackageLimit = 100;

    public function __construct(private SitePolicy $policy, private SiteState $states, private ListResponseReader $history, private UptimeReader $uptime, private CauseSummary $summaries, private CheckRegistry $registry, private CheckRunsReader $checkRuns, private CheckRunPresentations $presentations, private CheckFreshness $freshness, private NoResultFreshness $noResultFreshness, private ListPaging $paging, private DeployReader $deploys) {}

    /** @return Builder<Site> */
    public function projected(User $user, bool $includeArchived = false): Builder
    {
        return $this->project($this->policy->visibleSites($user, $includeArchived));
    }

    /** @return list<int> */
    public function visibleSiteIds(User $user): array
    {
        return $this->policy->visibleSiteIds($user);
    }

    /**
     * Materialize authorized site identifiers before projecting status to avoid a nested client-membership join per site with stale statistics.
     *
     * @return Builder<Site>
     */
    public function projectedForSearch(User $user): Builder
    {
        $sites = Site::query();
        $sites->getQuery()->whereIntegerInRaw('sites.id', $this->policy->visibleSiteIds($user));

        return $this->project($sites);
    }

    /** @param Builder<Site> $sites
     * @return Builder<Site>
     */
    private function project(Builder $sites): Builder
    {
        $projected = $this->states->annotate($sites);
        $projected->getQuery()->selectRaw(Site::displayNameSql().' AS name');
        $query = Site::query();
        $query->getQuery()->fromSub($projected, 'sites');

        return $query;
    }

    public function identity(Site $site): SiteIdentityData
    {
        $name = $site->getAttribute('name');
        $state = $site->getAttribute('state');
        if (! is_string($name) || ! is_string($state)) {
            throw new \LogicException('Site projection must contain its name and state.');
        }

        return new SiteIdentityData($site->id, $name, $site->url, $site->client_id, SiteStatus::from($state), $site->iconUrl(), $site->icon_backing,
            $site->marked_for_deletion_at !== null);
    }

    /** @param Builder<Site> $query */
    public function orderByStatus(Builder $query, bool $descending = false): void
    {
        $rank = 'CASE state';
        $bindings = [];
        foreach (SiteStatus::cases() as $status) {
            $rank .= ' WHEN ? THEN ?';
            $bindings[] = $status->value;
            $bindings[] = $status->severity();
        }
        $query->getQuery()->orderByRaw($rank.' END'.($descending ? ' DESC' : ' ASC'), $bindings);
        $this->orderByName($query, false);
    }

    public static function collation(): string
    {
        $locale = app()->getLocale();
        if (! in_array($locale, config()->array('app.supported_locales'), true)) {
            return 'en-x-icu';
        }

        $tag = config()->array('app.locale_collation_tags')[$locale] ?? $locale;
        if (! is_string($tag) || preg_match('/^[a-z]{2}(-[A-Z]{2})?$/D', $tag) !== 1) {
            throw new \LogicException('Invalid ICU collation tag for locale '.$locale.'.');
        }

        return $tag.'-x-icu';
    }

    /**
     * @param  literal-string  $expression
     * @return Expression<float|int|literal-string>
     */
    public static function collated(string $expression): Expression
    {
        // The expression is static SQL; collation() only returns a format-checked ICU identifier.
        return new Expression($expression.' COLLATE "'.self::collation().'"'); // @phpstan-ignore argument.type
    }

    /** @param Builder<Site> $query */
    private function orderByName(Builder $query, bool $descending): void
    {
        $query->getQuery()->orderBy(self::collated('name'), $descending ? 'desc' : 'asc');
    }

    /**
     * By the client's display name, then the site name. A correlated primary-key lookup per visible site; the page
     * query already sorts every visible site for the name and status orders (EXPLAIN in the lane evidence).
     *
     * @param  Builder<Site>  $query
     */
    private function orderByClient(Builder $query, bool $descending): void
    {
        $query->getQuery()
            ->orderBy(self::collated('(SELECT '.Client::displayNameSql().' FROM clients WHERE clients.id = sites.client_id)'), $descending ? 'desc' : 'asc')
            ->addBinding(__('No client'), 'order');
        $this->orderByName($query, false);
    }

    /** The orders a sites list offers; a leading minus reverses one. */
    public const array Sorts = ['status', 'name', 'client', 'url'];

    /** The site states whose 30-day uptime is no value to sort by: the list shows the state word there. */
    private const array UptimeStatesWithoutRank = [SiteStatus::Disabled, SiteStatus::Paused, SiteStatus::Maintenance, SiteStatus::Pending];

    /**
     * By the 30-day uptime the list shows (UptimeReader::siteUptimeSql) over every filtered site, then the name. A site
     * without one (no uptime check or result, Off, Paused, Maintenance, Pending) comes last in both directions.
     *
     * @param  Builder<Site>  $query
     */
    private function orderByUptime(Builder $query, bool $descending): void
    {
        $until = CarbonImmutable::now('UTC');
        [$uptime, $bindings] = UptimeReader::siteUptimeSql('sites.id', $until->subDays(30), $until);
        $states = implode(', ', array_fill(0, count(self::UptimeStatesWithoutRank), '?'));
        $query->getQuery()->orderByRaw("CASE WHEN state IN ({$states}) THEN NULL ELSE {$uptime} END ".($descending ? 'DESC' : 'ASC').' NULLS LAST',
            [...array_map(static fn (SiteStatus $status): string => $status->value, self::UptimeStatesWithoutRank), ...$bindings]);
        $this->orderByName($query, false);
    }

    /**
     * By the deploys started in the last DeployReader::CadenceDays (most first), then the name; a site without one comes last in both
     * directions. An index-only (site_id, started_at) range per filtered site.
     *
     * @param  Builder<Site>  $query
     */
    private function orderByDeploys(Builder $query, bool $reversed): void
    {
        // `deploys` lists the most deploys first, as its column header first sorts (ListSort firstDirection); `-deploys` reverses.
        $query->getQuery()->orderByRaw('(SELECT nullif(count(*), 0) FROM deploys d WHERE d.site_id = sites.id AND d.started_at > ?::timestamptz) '
            .($reversed ? 'ASC' : 'DESC').' NULLS LAST', [CarbonImmutable::now('UTC')->subDays(DeployReader::CadenceDays)->format('Y-m-d H:i:s.uP')]);
        $this->orderByName($query, false);
    }

    /**
     * One page of the sites that need attention, as Status lists them: the Sites list's rows, order and page size, and
     * no filter but that one.
     *
     * @return LengthAwarePaginator<int, Site>
     */
    public function attentionPage(User $user, string $sort): LengthAwarePaginator
    {
        $query = $this->projected($user);
        $query->getQuery()->whereIn('state', SiteStatus::attention());
        $this->orderBy($query, $sort);

        /** @var LengthAwarePaginator<int, Site> $page */
        $page = $this->paging->paginate($query, 'sites', 'page');

        return $page;
    }

    /**
     * Orders projected sites as the Sites list does (Sorts, `uptime`, `deploys`; a leading minus reverses one), then by id.
     *
     * @param  Builder<Site>  $query
     */
    public function orderBy(Builder $query, string $sort): void
    {
        $descending = str_starts_with($sort, '-');
        match (ltrim($sort, '-')) {
            'status' => $this->orderByStatus($query, $descending),
            'name' => $this->orderByName($query, $descending),
            'client' => $this->orderByClient($query, $descending),
            'url' => $query->getQuery()->orderBy('url', $descending ? 'desc' : 'asc'),
            'uptime' => $this->orderByUptime($query, $descending),
            'deploys' => $this->orderByDeploys($query, $descending),
            default => throw new \InvalidArgumentException('Unknown sites order: '.$sort),
        };
        $query->getQuery()->orderBy('sites.id');
    }

    /**
     * The page and the filters it was read with: the similar matches (ListFilters::similar()) when the search matched nothing.
     *
     * @return array{page: LengthAwarePaginator<int, Site>, filters: ListFilters}
     */
    public function page(User $user, ListFilters $filters): array
    {
        // The Deploys 30d order exists only while its column does: deploys on, and some filtered site deployed lately.
        $sort = $filters->parameter('sort');
        if (is_string($sort) && ltrim($sort, '-') === 'deploys' && ! $this->anyRecentDeploys($user, $filters)) {
            $filters = $filters->withParameter('sort', null);
        }
        $read = fn (ListFilters $filters): LengthAwarePaginator => $this->paging->paginate($this->pageQuery($this->projected($user), $filters)->getEloquentBuilder(), 'sites', 'page');
        $page = $read($filters);
        $similar = $page->total() === 0 ? $filters->similar() : null;
        if ($similar instanceof ListFilters) {
            $similarPage = $read($similar);
            if ($similarPage->total() > 0) {
                [$page, $filters] = [$similarPage, $similar];
            }
        }

        /** @var LengthAwarePaginator<int, Site> $page */
        return ['page' => $page, 'filters' => $filters];
    }

    /** Whether a site the filters list started a deploy in the last DeployReader::CadenceDays; never while deploys are off. */
    private function anyRecentDeploys(User $user, ListFilters $filters): bool
    {
        if (! InstanceFeature::Deploys->enabled()) {
            return false;
        }
        $listed = $filters->query($this->projected($user))->getEloquentBuilder()->getQuery();
        $listed->whereExists(static fn (QueryBuilderBase $deploys) => $deploys->selectRaw('1')->from('deploys')->whereColumn('deploys.site_id', 'sites.id')
            ->where('deploys.started_at', '>', CarbonImmutable::now('UTC')->subDays(DeployReader::CadenceDays)->format('Y-m-d H:i:s.uP')));

        return $listed->exists();
    }

    /** @param Builder<Site> $query
     * @return QueryBuilder<Site>
     */
    private function pageQuery(Builder $query, ListFilters $filters): QueryBuilder
    {
        $sortName = $this->orderByName(...);
        $sortStatus = $this->orderByStatus(...);
        $sortClient = $this->orderByClient(...);
        $builder = $filters->query($query)
            ->allowedSorts(AllowedSort::callback('status', $sortStatus), AllowedSort::callback('name', $sortName), AllowedSort::callback('client', $sortClient), 'url',
                AllowedSort::callback('uptime', $this->orderByUptime(...)), AllowedSort::callback('deploys', $this->orderByDeploys(...)))
            ->defaultSort(AllowedSort::callback('status', $sortStatus));
        $builder->getEloquentBuilder()->getQuery()->orderBy('sites.id');

        return $builder;
    }

    /** @param Builder<Model> $query Spatie query filters pass the projected site query untyped. */
    public function advisoryFilter(Builder $query, ?string $package = null, ?string $advisoryId = null): void
    {
        $index = $this->advisoryIndex();
        $query->whereHas('checks', static function (Builder $checks) use ($index, $package, $advisoryId): void {
            $checks->getQuery()->where('enabled', true)->whereIn('checks.id', $index->affectedChecks($package, $advisoryId));
        });
    }

    /**
     * The picker lists the most severe packages; `more` tells it that others exist.
     *
     * @return array{packages: list<SecurityAdvisoryPackageData>, more: bool}
     */
    public function advisoryPackages(User $user): array
    {
        $checks = Check::query()->getQuery()->select('checks.id')
            ->where('type', CheckKey::ApplicationHealth->value)->where('enabled', true)
            ->whereIntegerInRaw('site_id', $this->policy->visibleSiteIds($user));
        $packages = $this->advisoryIndex()->packages($checks, self::AdvisoryPackageLimit + 1);

        return ['packages' => array_slice($packages, 0, self::AdvisoryPackageLimit), 'more' => count($packages) > self::AdvisoryPackageLimit];
    }

    private function advisoryIndex(): SecurityAdvisoryIndex
    {
        $index = $this->registry->get(CheckKey::ApplicationHealth)->persistence();
        if (! $index instanceof SecurityAdvisoryIndex) {
            throw new \LogicException('Application health persistence must implement SecurityAdvisoryIndex.');
        }

        return $index;
    }

    /**
     * The initial response needs summary and tiles together. A request-local materialized projection keeps their status
     * reads consistent without evaluating each site's state once per read. The rows come from page().
     *
     * @return array{summary: SiteListSummaryData, states: array<string, int>}
     */
    public function index(User $user): array
    {
        $visible = $this->projected($user)->getQuery()->select(['sites.id', 'sites.client_id', 'sites.name', 'sites.state']);
        $states = [];
        foreach (SiteStatus::cases() as $status) {
            $states[] = "count(*) FILTER (WHERE state = '".$status->value."')::int AS \"".$status->value.'"';
        }
        $stateSql = implode(', ', $states);
        /** @var object{total: int, clients: int} $row */
        $row = DB::selectOne(<<<SQL
            WITH visible AS MATERIALIZED ({$visible->toSql()})
            SELECT count(*)::int AS total, count(DISTINCT client_id)::int AS clients, {$stateSql}
            FROM visible
            SQL, $visible->getBindings())
            ?? throw new \LogicException('Sites index projection must return one row.');
        /** @var array<string, int> $counts */
        $counts = array_diff_key((array) $row, array_flip(['clients']));
        $attentionTotal = array_sum(array_map(static fn (SiteStatus $status): int => $counts[$status->value], SiteStatus::attention()));

        return ['summary' => new SiteListSummaryData($row->total, $attentionTotal, $counts['paused'], $row->clients), 'states' => $counts];
    }

    /**
     * @param  Collection<int, Site>  $sites  Sites from projected(), never an unscoped model collection.
     * @return list<SiteRowData>
     */
    public function rows(Collection $sites, bool $includeHistory = true, bool $includePresentations = false): array
    {
        return array_map(static function (array $row): SiteRowData {
            $row['response'] = array_map(static function (array $point): ResponsePointData {
                $point['failure_status'] = $point['failure_status'] === null ? null : BucketStatus::from($point['failure_status']);

                return new ResponsePointData(...$point);
            }, $row['response']);
            $row['checks'] = array_map(static function (array $check): CheckStripData {
                unset($check['state'], $check['freshness_suppression_label_key'], $check['dependency_headline_key']);
                $check['freshness_suppressed_by'] = $check['freshness_suppressed_by'] === null ? null : FreshnessSuppression::from($check['freshness_suppressed_by']);
                $check['key'] = CheckKey::from($check['key']);
                $check['result'] = CheckResult::from($check['result']);
                if ($check['run'] !== null) {
                    $run = $check['run'];
                    $run['phase'] = RunPhase::from($run['phase']);
                    $check['run'] = new CheckRunStateData(...$run);
                }

                $check['presentation'] = $check['presentation'] === null ? null : CheckRunPresentationData::from($check['presentation']);

                return new CheckStripData(...$check);
            }, $row['checks']);
            $row['state'] = SiteStatus::from($row['state']);
            $identity = $row['identity'];
            $identity['state'] = SiteStatus::from($identity['state']);
            $identity['icon_backing'] = SiteIconBacking::from($identity['icon_backing']);
            $row['identity'] = new SiteIdentityData(...$identity);
            $row['list_scores'] = array_map(static fn (array $score): ListScore => new ListScore(...$score), $row['list_scores']);
            $row['deploy_attention'] = $row['deploy_attention'] === null ? null : DeployMarkerData::from($row['deploy_attention']);

            return new SiteRowData(...$row);
        }, $this->payloads($sites, $includeHistory, $includePresentations));
    }

    /**
     * Rows of the Sites list page, without history. The list emits native arrays to avoid
     * transforming thousands of data objects. Other readers hydrate their data objects from this same projection
     * (rows()) so field semantics cannot split.
     *
     * @param  Collection<int, Site>  $page  Sites from projected(), never an unscoped model collection.
     * @return list<SiteRowProjection>
     */
    public function listRows(Collection $page): array
    {
        return $this->payloads($page, false, false);
    }

    /**
     * @param  Collection<int, Site>  $sites
     * @param  bool  $presentAll  Every check gets a presentation; otherwise only the checks that can name the site's cause.
     * @return list<SiteRowProjection>
     */
    private function payloads(Collection $sites, bool $includeHistory, bool $presentAll): array
    {
        $sites = new EloquentCollection($sites->all());
        $sites->load(['tags', 'checks.snoozes' => function (Relation $relation): void {
            $relation->getQuery()->getQuery()->whereNull('component_type')->whereNull('unsnoozed_at')->where('starts_at', '<=', now()->format('Y-m-d H:i:s.uP'))->where('ends_at', '>', now()->format('Y-m-d H:i:s.uP'));
        }, 'checks.incidents' => function (Relation $relation): void {
            $relation->getQuery()->getQuery()->whereNull('resolved_at');
        }]);
        $at = CarbonImmutable::now('UTC');
        $notFresh = new EloquentCollection;
        foreach ($sites as $site) {
            foreach ($site->checks as $check) {
                $check->setRelation('site', $site);
                if ($this->freshness->isNotFresh($check, $at)) {
                    $notFresh->push($check);
                }
            }
        }

        return $this->projectRows($sites, $includeHistory, $presentAll, $this->noResultFreshness->snapshot($notFresh, $at), array_fill_keys($notFresh->modelKeys(), true));
    }

    /**
     * @param  EloquentCollection<int, Site>  $sites
     * @param  array<array-key, true>  $notFreshIds
     * @return list<SiteRowProjection>
     */
    private function projectRows(EloquentCollection $sites, bool $includeHistory, bool $presentAll, FreshnessSnapshot $freshness, array $notFreshIds): array
    {
        $at = $freshness->at;
        $deployAttention = $this->deploys->attention(array_values($sites->modelKeys()), $at);
        $incidentIds = [];
        foreach ($sites as $site) {
            foreach ($site->checks as $check) {
                foreach ($check->incidents as $incident) {
                    $incidentIds[] = $incident->id;
                }
            }
        }
        $held = UptimeDependencies::heldAfterRecovery($incidentIds);
        // Only current claim tokens from this already-scoped page can hydrate active attempts.
        $claimTokens = $sites->flatMap(static fn (Site $site) => $site->checks)->pluck('claim_token')->filter()->all();
        $attempts = CheckRunAttempt::query()->with('actor');
        $attempts->getQuery()->whereIn('claim_token', $claimTokens)->whereIn('phase', ['queued', 'running']);
        $active = $attempts->get()->keyBy('check_id');
        $queuedIds = $active->where('phase', RunPhase::Queued)->modelKeys();
        /** @var array<int, int> $positions */
        $positions = $queuedIds === [] ? [] : DB::query()->fromSub(
            DB::table('check_run_attempts')->where('phase', 'queued')
                ->selectRaw('id, row_number() over (partition by queue order by id)::int as position'),
            'queued',
        )->whereIn('id', $queuedIds)->pluck('position', 'id')->all();
        $uptimeIds = [];
        foreach ($sites as $site) {
            $check = $site->checks->firstWhere('type', CheckKey::Uptime);
            if ($check instanceof Check) {
                $uptimeIds[$site->id] = $check->id;
            }
        }
        $until = CarbonImmutable::now('UTC');
        // The attention band only renders identities and check summaries, not charts or uptime.
        $samples = $includeHistory ? $this->history->read(array_values($uptimeIds), $until->subDay(), $until) : [];
        $uptimePercentages = $includeHistory ? $this->uptime->percentages(array_values($uptimeIds), $until->subDays(30), $until) : [];
        $runQuery = CheckRun::query();
        $runQuery->getQuery()->join('checks', function (JoinClause $join): void {
            $join->on('checks.latest_run_id', '=', 'check_runs.id')->on('checks.latest_run_ended_at', '=', 'check_runs.ended_at')->on('checks.id', '=', 'check_runs.check_id');
        })->whereIn('checks.site_id', $sites->modelKeys())->select('check_runs.*');
        $runs = $runQuery->get()->keyBy('check_id');
        $rows = [];
        $registeredKeys = $this->registry->keys();
        $checkMetadata = [];
        foreach ($sites as $site) {
            $series = $includeHistory && isset($uptimeIds[$site->id]) ? $samples[$uptimeIds[$site->id]] : [];
            $response = [];
            foreach ($series as $bucket) {
                $response[] = ['time' => $bucket['bucket_start'], 'value' => $bucket['maximum_ms'],
                    'failure_count' => $bucket['failed_count'], 'error_count' => $bucket['errored_count'], 'warning_count' => $bucket['warning_count'],
                    'failure_status' => $bucket['failure_status']?->value];
            }
            $strip = [];
            $listScores = [];
            // A site that needs attention names its worst check's cause in the same words as its site page, so its checks in an
            // attention state carry their presentation; a quiet or silenced site shows its state word only.
            $presentsCauses = in_array($site->getAttribute('state'), array_map(static fn (SiteStatus $status): string => $status->value, SiteStatus::attention()), true);
            $checkedAt = null;
            $checksById = $site->checks->keyBy('id');
            $openIncidents = $site->checks->flatMap(static fn (Check $check) => $check->incidents);
            foreach ($openIncidents as $openIncident) {
                $openIncident->setRelation('check', $checksById->get($openIncident->check_id));
            }
            foreach ($site->checks as $check) {
                $key = $check->type;
                $checkId = $check->id;
                $enabled = $check->enabled;
                $result = $check->latest_run_result;
                // Native dates avoid Carbon's repeated cast/UTC conversion work on every strip.
                /** @var string|null $rawEndedAt */
                $rawEndedAt = $check->getRawOriginal('latest_run_ended_at');
                $endedAt = $rawEndedAt === null ? null : new DateTimeImmutable($rawEndedAt);
                if ($endedAt instanceof DateTimeImmutable && (! $checkedAt instanceof DateTimeImmutable || $endedAt > $checkedAt)) {
                    $checkedAt = $endedAt;
                }
                $incident = $check->incidents->first();
                $incident?->setRelation('site', $site);
                $grouped = UptimeDependencies::isGrouped($incident);
                $run = $runs->get($checkId);
                // Once per type: the registry builds a type through the container on every ask.
                $checkMetadata[$key->value] ??= [
                    'label' => in_array($key, $registeredKeys, true) ? $this->registry->definition($key)->labelKey : 'checks.'.$key->value.'.label',
                    'unavailable_reason' => $this->registry->availability($key)->reason,
                    'scores' => $this->registry->implementation($key, ListScoresProvider::class),
                ];
                $metadata = $checkMetadata[$key->value];
                // The run is already loaded for the strip, so the scores cost no query.
                $scores = $enabled && $run instanceof CheckRun ? $metadata['scores']?->listScores($run->metrics) : null;
                if ($scores !== null && $scores !== []) {
                    $listScores = array_map(static fn (ListScore $score): array => ['label_key' => $score->label_key, 'score' => $score->score], $scores);
                }
                $summary = $this->summaries->project($check, $run);
                $pendingRecheck = $check->pending_reason !== null;
                $state = CheckStripData::stateOf($key, $enabled, $result, $metadata['unavailable_reason'], $pendingRecheck);
                $presentation = null;
                if ($presentAll || ($presentsCauses && in_array($state, SiteStatus::attention(), true))) {
                    $presentation = $incident instanceof Incident
                        ? $this->presentations->forIncident($incident, $run, isset($held[$incident->id]))
                        : ($run instanceof CheckRun ? $this->presentations->forInput($check, new CheckRunPresentationInput(
                            $run->result, $run->evidence, $run->metrics,
                            $summary['key'] ?? throw new \LogicException('A retained run needs a summary.'), $summary['params'],
                        )) : null);
                }
                $notFresh = isset($notFreshIds[$checkId]);
                $suppression = $notFresh ? $this->noResultFreshness->suppression($check, $at, $freshness)?->reason : null;
                $heldAfterRecovery = isset($held[$incident->id ?? 0]);
                $parentIncidentId = $grouped ? UptimeDependencies::parentId($incident) : null;
                /** @var string $nextRunAt */
                $nextRunAt = $check->getRawOriginal('next_run_at');
                $runState = $active->has($checkId) ? $this->checkRuns->state($check, $active->get($checkId), $positions) : null;
                // Arrays, not a CheckStripData per check: the object only derived its state, at a cost that dominated the list.
                $strip[] = [
                    'state' => $state->value,
                    'pending_recheck' => $pendingRecheck,
                    'id' => $checkId, 'key' => $key->value, 'label_key' => $metadata['label'],
                    'freshness_suppressed_by' => $suppression?->value,
                    'freshness_suppression_label_key' => $suppression?->labelKey(),
                    'dependency_headline_key' => UptimeDependencies::headlineKey($incident !== null, $heldAfterRecovery, $parentIncidentId),
                    'not_fresh' => $notFresh, 'enabled' => $enabled, 'result' => $result->value,
                    'open_incident_id' => $incident?->id, 'open_incident_started_at' => $incident?->first_failure_at->toIso8601String(),
                    'summary' => $summary['key'], 'summary_params' => $summary['params'],
                    'checked_at' => $this->timestamp($endedAt), 'snoozed_until' => $this->timestamp($check->snoozes->first()?->ends_at),
                    'unavailable_reason' => $metadata['unavailable_reason'],
                    'run' => $runState instanceof CheckRunStateData ? [
                        'check_id' => $runState->check_id, 'phase' => $runState->phase->value, 'attempt_id' => $runState->attempt_id,
                        'queue' => $runState->queue, 'queue_position' => $runState->queue_position, 'progress_n' => $runState->progress_n,
                        'progress_total' => $runState->progress_total, 'phase_label' => $runState->phase_label, 'started_at' => $runState->started_at,
                        'actor' => $runState->actor, 'due_at' => $runState->due_at, 'can_cancel' => $runState->can_cancel, 'requested_at' => $runState->requested_at,
                        'actor_id' => $runState->actor_id, 'origin' => $runState->origin,
                    ] : null,
                    'open_incident_requires_complete_recovery' => $incident?->requiresCompleteRecovery() ?? false,
                    'uptime_parent_incident_id' => $parentIncidentId,
                    'affected_checks' => $key === CheckKey::Uptime && $incident !== null
                        ? array_values($openIncidents->filter(static fn (Incident $dependent): bool => UptimeDependencies::isGrouped($dependent)
                            && UptimeDependencies::parentId($dependent) === $incident->id)
                            ->map(static fn (Incident $dependent): string => ($dependent->check ?? throw new \LogicException('Dependent check missing.'))->type->value)->all()) : [],
                    'held_after_recovery' => $heldAfterRecovery,
                    // Read only by the held headline ("next run :time").
                    'next_run_at' => $heldAfterRecovery ? $this->timestamp(new DateTimeImmutable($nextRunAt)) : null,
                    'presentation' => $presentation?->toArray(),
                ];
            }
            $tags = $site->tags->map(static function (Tag $tag): string {
                $name = $tag->getTranslation('name', 'en');
                if (! is_string($name)) {
                    throw new \LogicException('Canonical tag name must be a string.');
                }

                return $name;
            })->values()->all();
            $fields = $this->siteFields($site);
            $rows[] = [
                'id' => $fields['id'], 'name' => $fields['name'], 'url' => $fields['url'], 'client_id' => $fields['client_id'],
                'tags' => array_values($tags), 'state' => $fields['state'],
                'uptime' => isset($uptimeIds[$site->id]) ? ($uptimePercentages[$uptimeIds[$site->id]] ?? null) : null,
                'response' => $response, 'checks' => $strip, 'checked_at' => $this->timestamp($checkedAt),
                'identity' => $fields['identity'],
                'list_scores' => $listScores,
                'deploy_attention' => isset($deployAttention[$site->id]) ? DeployReader::marker($deployAttention[$site->id], $fields['name'], $at)->toArray() : null,
            ];
        }

        return $rows;
    }

    /**
     * The row fields that come from the site read itself, not from its checks.
     *
     * @return array{id: int, name: string, url: string, client_id: int, state: value-of<SiteStatus>, identity: SiteIdentityProjection}
     */
    private function siteFields(Site $site): array
    {
        $identity = $this->identity($site);
        $fields = ['id' => $identity->id, 'name' => $identity->name, 'url' => $identity->url, 'client_id' => $identity->client_id, 'state' => $identity->state->value];

        return [...$fields, 'identity' => [...$fields, 'icon_url' => $identity->icon_url, 'icon_backing' => $identity->icon_backing->value, 'deleting' => $identity->deleting]];
    }

    /**
     * The Sites list loads this after its rows: the 30-day uptime and the 24 h peak-response series as slots on the
     * list bucket grid, one entry per site (an empty series without an uptime check).
     *
     * @param  Collection<int, Site>  $sites  Sites from projected(), never an unscoped model collection.
     * @return list<SiteHistoryProjection>
     */
    public function history(Collection $sites): array
    {
        /** @var array<int, int> $uptimeIds */
        $uptimeIds = Check::query()->getQuery()->whereIn('site_id', $sites->map(static fn (Site $site): int => $site->id)->all())->where('type', CheckKey::Uptime->value)->pluck('id', 'site_id')->all();
        $until = CarbonImmutable::now('UTC');
        $from = $until->subDay();
        $samples = $this->history->read(array_values($uptimeIds), $from, $until);
        $uptimePercentages = $this->uptime->percentages(array_values($uptimeIds), $until->subDays(30), $until);
        $step = ListResponseReader::BucketSeconds;
        $start = (int) ceil($from->getTimestamp() / $step) * $step;
        $slots = intdiv($until->getTimestamp() - $start, $step) + 1;
        $rows = [];
        foreach ($sites as $site) {
            $values = array_fill(0, $slots, null);
            $marks = [];
            foreach (isset($uptimeIds[$site->id]) ? $samples[$uptimeIds[$site->id]] : [] as $bucket) {
                $slot = intdiv(new DateTimeImmutable($bucket['bucket_start'])->getTimestamp() - $start, $step);
                $values[$slot] = $bucket['maximum_ms'] === null ? null : (int) round($bucket['maximum_ms']);
                if ($bucket['failed_count'] > 0 || $bucket['errored_count'] > 0 || $bucket['warning_count'] > 0 || $bucket['failure_status'] !== null) {
                    $marks[] = ['slot' => $slot, 'failure_count' => $bucket['failed_count'], 'error_count' => $bucket['errored_count'],
                        'warning_count' => $bucket['warning_count'], 'failure_status' => $bucket['failure_status']?->value];
                }
            }
            $rows[] = ['site_id' => $site->id, 'uptime' => isset($uptimeIds[$site->id]) ? ($uptimePercentages[$uptimeIds[$site->id]] ?? null) : null,
                'response' => ['start' => gmdate('Y-m-d\TH:i:s\Z', $start), 'step_seconds' => $step, 'values' => array_values($values), 'marks' => $marks]];
        }

        return $rows;
    }

    private function timestamp(?DateTimeImmutable $at): ?string
    {
        if (! $at instanceof DateTimeImmutable) {
            return null;
        }
        $year = (int) $at->format('Y');
        // Carbon uses signed, six-digit ISO years outside the native four-digit format.
        if ($year < 0 || $year > 9999) {
            return CarbonImmutable::instance($at)->toISOString();
        }

        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }

    /** @return Builder<Client> */
    public function scopedClients(User $user, bool $includeArchived = false): Builder
    {
        return $this->policy->visibleClients($user, $includeArchived);
    }

    /** @return list<int> */
    public function clientIds(User $user): array
    {
        $clients = Client::forBrowsing($this->scopedClients($user));
        /** @var list<int> $ids */
        $ids = $clients->getQuery()->pluck('clients.id')->all();

        return $ids;
    }

    /** @return list<ClientData> */
    public function clients(User $user): array
    {
        return $this->clientOptions(Client::forBrowsing($this->scopedClients($user)));
    }

    /** @return list<ClientData> */
    public function clientChoices(User $user): array
    {
        return $this->clientOptions($this->scopedClients($user));
    }

    /** @param Builder<Client> $clients
     * @return list<ClientData>
     */
    private function clientOptions(Builder $clients): array
    {
        $clients->with(Client::AvatarRelations);
        $clients->getQuery()->orderByDesc('is_internal')->orderBy(self::collated('name'))->orderBy('id');
        $options = $clients->get()->map(fn (Client $client): ClientData => ClientData::fromClient($client))->all();

        return array_values($options);
    }
}
