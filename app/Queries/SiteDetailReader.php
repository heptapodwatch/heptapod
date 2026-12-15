<?php

declare(strict_types=1);

namespace Heptapod\Queries;

use Carbon\CarbonImmutable;
use Heptapod\Checks\CauseSummary;
use Heptapod\Checks\CheckRunPresentations;
use Heptapod\Checks\CheckSettingsProjection;
use Heptapod\Checks\FreshnessSuppressionState;
use Heptapod\Checks\History\RollupReader;
use Heptapod\Checks\NoResultFreshness;
use Heptapod\Checks\PerformanceAvailability;
use Heptapod\Contracts\AlertPreviewRenderer;
use Heptapod\Contracts\BrokenLinkSettings;
use Heptapod\Contracts\CheckConfigAttention;
use Heptapod\Contracts\CheckDetailData;
use Heptapod\Contracts\CheckDetailProvider;
use Heptapod\Contracts\CheckHistoryData;
use Heptapod\Contracts\CheckHistoryProvider;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\CheckResult;
use Heptapod\Contracts\CheckRunPresentationData;
use Heptapod\Contracts\CheckRunPresentationPartData;
use Heptapod\Contracts\DailyMetricHistoryProvider;
use Heptapod\Contracts\DeployAttributionData;
use Heptapod\Contracts\DeployMarkerData;
use Heptapod\Contracts\Findings\FindingsView;
use Heptapod\Contracts\InstanceFeature;
use Heptapod\Contracts\LatestRunEvidence;
use Heptapod\Contracts\Mail\MailDesign;
use Heptapod\Contracts\PaginationData;
use Heptapod\Contracts\RunReference;
use Heptapod\Contracts\Schema\Schema;
use Heptapod\Contracts\ServersAccess;
use Heptapod\Contracts\SiteDeploys;
use Heptapod\Contracts\SiteServers;
use Heptapod\Data\Ui\AlertSensitivityData;
use Heptapod\Data\Ui\CheckOptionData;
use Heptapod\Data\Ui\CheckRunData;
use Heptapod\Data\Ui\CheckScheduleData;
use Heptapod\Data\Ui\CheckSettingsData;
use Heptapod\Data\Ui\CheckStripData;
use Heptapod\Data\Ui\CheckTabPageData;
use Heptapod\Data\Ui\ClientData;
use Heptapod\Data\Ui\DailyMetricHistoryData;
use Heptapod\Data\Ui\IncidentBlockData;
use Heptapod\Data\Ui\IncidentData;
use Heptapod\Data\Ui\IncidentDeliveryData;
use Heptapod\Data\Ui\IncidentEvidenceData;
use Heptapod\Data\Ui\IncidentNotificationPageData;
use Heptapod\Data\Ui\IncidentTimelineEntryData;
use Heptapod\Data\Ui\MaintenanceSiteHeaderData;
use Heptapod\Data\Ui\MetricSeriesData;
use Heptapod\Data\Ui\MonthlyUptimeData;
use Heptapod\Data\Ui\PerformanceNoiseData;
use Heptapod\Data\Ui\PerformanceSlowResponsesData;
use Heptapod\Data\Ui\ResponsePointData;
use Heptapod\Data\Ui\ResponseTimeSeriesData;
use Heptapod\Data\Ui\RunAllCheckData;
use Heptapod\Data\Ui\SiteIdentityData;
use Heptapod\Data\Ui\SiteOverviewPageData;
use Heptapod\Data\Ui\SiteRepositoryData;
use Heptapod\Data\Ui\SiteRowData;
use Heptapod\Data\Ui\SiteSettingsPageData;
use Heptapod\Enums\AlertSensitivity;
use Heptapod\Enums\Capability;
use Heptapod\Enums\DailyMetricRange;
use Heptapod\Enums\FreshnessSuppression;
use Heptapod\Enums\IncidentCause;
use Heptapod\Enums\ResponseTimeRange;
use Heptapod\Events\Notifications\EffectiveAlertSensitivity;
use Heptapod\Exceptions\UnknownCheckIncident;
use Heptapod\Models\Check;
use Heptapod\Models\CheckRun;
use Heptapod\Models\Client;
use Heptapod\Models\Incident;
use Heptapod\Models\Site;
use Heptapod\Models\User;
use Heptapod\Policies\SitePolicy;
use Heptapod\Settings\InstanceSettings;
use Heptapod\Support\RedactionContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Lazy;

final readonly class SiteDetailReader
{
    public function __construct(private SitesReader $sites, private HistoryReader $history, private IncidentsReader $incidents, private RollupReader $rollupReader, private CheckRegistry $registry, private CauseSummary $summaries, private CheckRunPresentations $presentations, private SitePolicy $policy, private CheckRunsReader $checkRuns, private UptimeReader $uptime, private MaintenanceReader $maintenanceReader, private NoResultFreshness $freshness, private PerformanceAvailability $performanceAvailability, private InstanceSettings $instanceSettings) {}

    public function site(User $user, int $siteId): SiteRowData
    {
        return $this->sites->rows(collect([$this->storedSite($user, $siteId)]), includePresentations: true)[0];
    }

    private function storedSite(User $user, int $siteId): Site
    {
        $query = $this->sites->projected($user, includeArchived: true);
        $query->getQuery()->where('sites.id', $siteId);

        return $query->firstOrFail();
    }

    public function header(User $user, int $siteId): SiteIdentityData
    {
        $query = $this->sites->projected($user, includeArchived: true);
        $query->getQuery()->select('sites.id', 'sites.name', 'sites.url', 'sites.client_id', 'sites.state', 'sites.icon_hash', 'sites.icon_backing')->where('sites.id', $siteId);

        return $this->sites->identity($query->firstOrFail());
    }

    public function client(User $user, SiteRowData $site): ClientData
    {
        $client = $this->policy->visibleClients($user, includeArchived: true)->whereKey($site->client_id)->firstOrFail()->load(Client::AvatarRelations);

        return ClientData::fromClient($client);
    }

    public function settings(User $user, int $siteId): SiteSettingsPageData
    {
        $site = $this->site($user, $siteId);
        $stored = Site::query()->findOrFail($siteId);
        Gate::forUser($user)->authorize('move', $stored);

        $redirectQuery = Check::query()->where('site_id', $siteId)->where('enabled', true);
        $redirectQuery->getQuery()->whereIn('type', [CheckKey::BrokenLinks->value, CheckKey::MixedContent->value])
            ->whereNotNull('latest_run_ended_at')->orderByDesc('latest_run_ended_at')->orderByDesc('id');
        $redirect = $redirectQuery->first();
        $redirectSummary = $redirect !== null && in_array($redirect->summary, ['crawl.start_redirect_off_site', 'crawl.start_redirect_credentials_origin'], true)
            ? $redirect->summary : null;
        $redirectTarget = null;
        if ($redirectSummary !== null) {
            $redirectTarget = $redirect?->summary_params['start_redirect_target_url'] ?? null;
            if (! is_string($redirectTarget)) {
                throw new \LogicException('Crawl redirect target must be text.');
            }
        }

        $checksQuery = Check::query();
        $checksQuery->getQuery()->where('site_id', $siteId)->orderBy('id');
        $checks = array_values($checksQuery->get()->all());

        return new SiteSettingsPageData($site, $this->client($user, $site),
            DB::table('checks')->where('site_id', $siteId)->count(),
            DB::table('incidents')->where('site_id', $siteId)->count(),
            AlertSensitivityData::fromEffective(EffectiveAlertSensitivity::for($stored, $this->instanceSettings)),
            AlertSensitivityData::fromEffective(EffectiveAlertSensitivity::team($this->instanceSettings)),
            AlertSensitivityData::presets(), AlertSensitivity::bounds(), Lazy::inertia(fn (): int => $this->resultCount($user, $siteId)),
            $this->maintenance($user, $stored), $stored->icon_fetched_at?->toIso8601String(), $stored->icon_manual_result, $redirectTarget, $redirectSummary, \DateTimeZone::listIdentifiers(),
            $this->checkSettings($site, $checks, static fn (Check $check): bool => Gate::forUser($user)->allows('update', $check)),
            array_map(fn (CheckKey $key): CheckOptionData => CheckOptionData::fromType($this->registry->get($key)), $this->registry->offeredKeys()),
            SiteRepositoryData::forSite($siteId), $this->siteServers($user)?->choices($siteId),
            InstanceFeature::Deploys->enabled() ? $stored->deploy_grace_minutes : null);
    }

    /** The site link of the servers addon, when it is installed and the user may see servers. */
    public function siteServers(User $user): ?SiteServers
    {
        $access = app(ServersAccess::class);

        return app()->bound(SiteServers::class) && $access->allows($user) ? app(SiteServers::class) : null;
    }

    /**
     * The settings sheet contract of each given check of one site, in the site's check order.
     *
     * @param  list<Check>  $checks
     * @param  \Closure(Check): bool  $mayUpdate  the check update policy
     * @return list<CheckSettingsData>
     */
    public function checkSettings(SiteRowData $site, array $checks, \Closure $mayUpdate): array
    {
        if ($checks === []) {
            return [];
        }
        // CheckPolicy::update is the policy of the check's site, so one evaluation covers every check of this site.
        $canUpdate = $mayUpdate($checks[0]);
        $byId = [];
        foreach ($checks as $check) {
            if ($check->site_id !== $site->id) {
                throw new \LogicException('Check settings belong to one site.');
            }
            $byId[$check->id] = $check;
        }
        $settings = [];
        foreach ($site->checks as $strip) {
            $check = $byId[$strip->id] ?? null;
            if (! $check instanceof Check) {
                continue;
            }
            $type = in_array($check->type, $this->registry->keys(), true) ? $this->registry->get($check->type) : null;
            $attentionReason = $type instanceof CheckConfigAttention
                ? $type->configAttentionReason($check->executionConfig())
                : null;
            $definition = $type?->definition();
            $settings[] = new CheckSettingsData($site->id, $check->id, $check->type, $strip->label_key, $check->enabled,
                $check->interval_seconds, $definition->configSchema ?? new Schema([]),
                (object) CheckSettingsProjection::masked($check), $canUpdate, $attentionReason, $definition->intervalPresetsMinutes ?? [],
                $definition->fixedInterval ?? false);
        }

        return $settings;
    }

    public function maintenance(User $user, Site $site): ?MaintenanceSiteHeaderData
    {
        return $this->maintenanceReader->siteHeader($user, $site);
    }

    public function resultCount(User $user, int $siteId): int
    {
        $site = Site::query()->findOrFail($siteId);
        Gate::forUser($user)->authorize('update', $site);
        $checkIds = DB::table('checks')->where('site_id', $siteId)->select('id');

        return DB::table('check_runs')->whereIn('check_id', $checkIds)->count();
    }

    public function overviewPage(User $user, int $siteId): SiteOverviewPageData
    {
        $query = $this->sites->projected($user, includeArchived: true);
        $query->getQuery()->where('sites.id', $siteId);
        $storedSite = $query->firstOrFail();
        $site = $this->sites->rows(collect([$storedSite]), includePresentations: true)[0];
        $client = null;
        $getClient = function () use ($user, $site, &$client): ClientData {
            return $client ??= $this->client($user, $site);
        };
        $uptime = array_find($site->checks, static fn (CheckStripData $check): bool => $check->key === CheckKey::Uptime);
        // The row projection loaded the site's checks: the alert line and the launchpad cards reuse them with this site.
        $storedCheck = static function (CheckStripData $strip) use ($storedSite): Check {
            $check = $storedSite->checks->firstWhere('id', $strip->id) ?? throw new \LogicException('Site row must hold its checks.');

            return $check->setRelation('site', $storedSite);
        };
        $lighthouse = array_find($site->checks, static fn (CheckStripData $check): bool => $check->key === CheckKey::Lighthouse && $check->enabled);
        $mailDelivery = array_find($site->checks, static fn (CheckStripData $check): bool => $check->key === CheckKey::MailDelivery && $check->enabled);

        return new SiteOverviewPageData(
            site: Lazy::closure(static fn (): SiteRowData => $site),
            header: Lazy::closure(fn (): SiteIdentityData => $this->header($user, $siteId)),
            history: Lazy::closure(fn (): array => $this->history->read($user, $siteId)),
            client: Lazy::closure(static fn (): ClientData => $getClient()),
            run_all_checks: Lazy::closure(fn (): array => $this->runAllChecks($site)),
            can_manage: Lazy::closure(static fn (): bool => Gate::forUser($user)->allows('update', $storedSite)),
            uptime_ranges: Lazy::closure(fn (): array => $this->uptimeRanges($site)),
            run_all_result: Lazy::closure(static function (): ?array {
                $result = request()->session()->get('run_all');
                if ($result !== null && ! is_array($result)) {
                    throw new \LogicException('Run-all result must be an array.');
                }

                return $result;
            }),
            maintenance: Lazy::closure(fn (): ?MaintenanceSiteHeaderData => $this->maintenance($user, $storedSite)),
            response_ms: Lazy::closure(fn (): ?float => $uptime instanceof CheckStripData ? $this->latestHourlyResponse($uptime->id) : null),
            incidents: Lazy::closure(fn (): array => $this->incidents->recent($site->id)),
            lighthouse: Lazy::closure(fn (): ?CheckHistoryData => $lighthouse instanceof CheckStripData
                ? $this->checkHistory($user, $storedCheck($lighthouse)) : null),
            mail_delivery: Lazy::closure(fn (): ?CheckHistoryData => $mailDelivery instanceof CheckStripData
                ? $this->checkHistory($user, $storedCheck($mailDelivery)) : null),
            can_move: Lazy::closure(static fn (): bool => Gate::forUser($user)->allows('move', $storedSite)),
            resume_at: Lazy::closure(static fn (): ?string => $storedSite->resume_at?->toIso8601String()),
            repositories: Lazy::closure(static fn (): array => SiteRepositoryData::forSite($siteId)),
            server: Lazy::closure(fn (): ?Data => $this->siteServers($user)?->ofSite($siteId)),
            last_deploy: Lazy::closure(static function () use ($storedSite): ?DeployMarkerData {
                $latest = app(DeployReader::class)->latest([$storedSite->id])[$storedSite->id] ?? null;

                return $latest === null ? null : DeployReader::marker($latest, $storedSite->displayName(), CarbonImmutable::now('UTC'));
            }),
        );
    }

    /** The Performance tab's figure for the Response card: the newest measured hour of its last 24 hourly averages. */
    private function latestHourlyResponse(int $uptimeCheckId): ?float
    {
        $hours = array_slice($this->hourlyResponses($uptimeCheckId)['average']->points, -24);

        return array_find(array_reverse($hours), static fn (ResponsePointData $point): bool => $point->value !== null)?->value;
    }

    /** @return list<RunAllCheckData> */
    private function runAllChecks(SiteRowData $site): array
    {
        $checks = [];
        foreach ($site->checks as $check) {
            if (! $check->enabled || ! in_array($check->key, $this->registry->keys(), true)) {
                continue;
            }
            $definition = $this->registry->get($check->key)->definition();
            $checks[] = new RunAllCheckData($check->id, $check->key, $definition->queue, $definition->timeout,
                $this->registry->availability($check->key)->reason === null);
        }

        return $checks;
    }

    /** @return array{hours24: ?float, days7: ?float, days30: ?float, days90: ?float} */
    private function uptimeRanges(SiteRowData $site): array
    {
        $uptimeIds = array_values(array_map(static fn (CheckStripData $check): int => $check->id,
            array_filter($site->checks, static fn (CheckStripData $check): bool => $check->key === CheckKey::Uptime)));
        $now = CarbonImmutable::now('UTC');
        // One uptime snapshot for the three ranges; 30 days comes with the site row.
        $ranges = $this->uptime->percentagesForRanges($uptimeIds, ['hours24' => $now->subDay(), 'days7' => $now->subDays(7), 'days90' => $now->subDays(90)], $now);

        return ['hours24' => $ranges['hours24'], 'days7' => $ranges['days7'], 'days30' => $site->uptime, 'days90' => $ranges['days90']];
    }

    /**
     * @param  ?int  $incidentId  An incident of this check (`?incident=`); without it the block shows the check's open incident.
     * @param  array{group: string, cursor: ?string, required: bool}|null  $notifications  The expanded notification group of the block's timeline.
     *
     * @throws UnknownCheckIncident when `$incidentId` names no incident of this check
     */
    public function checkPage(User $user, int $siteId, int $checkId, ResponseTimeRange $responseRange = ResponseTimeRange::Hours24, DailyMetricRange $metricRange = DailyMetricRange::Days30, FindingsView $findingsView = FindingsView::Current, ?int $incidentId = null, ?array $notifications = null): CheckTabPageData
    {
        $storedSite = $this->storedSite($user, $siteId);
        $checkQuery = Check::query();
        $checkQuery->getQuery()->where('site_id', $siteId)->where('id', $checkId);
        $check = $checkQuery->firstOrFail();
        // Only after the site and check are authorized: an unknown incident must not tell a hidden site from a missing one.
        $incident = $incidentId === null ? null
            : Incident::query()->where('site_id', $siteId)->where('check_id', $checkId)->whereKey($incidentId)->first() ?? throw new UnknownCheckIncident;
        $site = $this->sites->rows(collect([$storedSite]), includePresentations: true)[0];
        $blockIncident = $incident ?? array_find($site->checks, static fn (CheckStripData $item): bool => $item->id === $checkId)?->open_incident_id;
        // Performance is derived from uptime observations, so its percentile must use that same source.
        $p95CheckId = $check->type === CheckKey::Performance
            ? array_find($site->checks, static fn (CheckStripData $item): bool => $item->key === CheckKey::Uptime)?->id
            : $checkId;
        $suppression = $this->freshness->suppression($check, CarbonImmutable::now('UTC'));
        $canUpdate = null;
        $getCanUpdate = static function () use ($user, $check, &$canUpdate): bool {
            return $canUpdate ??= Gate::forUser($user)->allows('update', $check);
        };
        $runs = null;
        $getRuns = function () use ($checkId, &$runs): array {
            return $runs ??= $this->runs($checkId);
        };
        $metrics = null;
        $hourly = null;
        $getHourly = function () use ($p95CheckId, &$hourly): ?array {
            return $p95CheckId === null ? null : ($hourly ??= $this->hourlyResponses($p95CheckId));
        };
        $getMetrics = function () use ($checkId, $check, &$metrics, $getHourly): array {
            if ($metrics === null) {
                $metrics = $this->metrics($checkId, $check->type === CheckKey::Uptime);
                $stats = $check->type === CheckKey::Performance ? $getHourly() : null;
                if ($stats !== null) {
                    $metrics[] = $stats['average'];
                }
            }

            return $metrics;
        };

        return new CheckTabPageData(
            site: Lazy::closure(static fn (): SiteRowData => $site),
            header: Lazy::closure(fn (): SiteIdentityData => $this->header($user, $siteId)),
            check: Lazy::closure(function () use ($site, $checkId, $check): CheckStripData {
                $strip = array_find($site->checks, static fn (CheckStripData $item): bool => $item->id === $checkId);
                if (! $strip instanceof CheckStripData) {
                    throw new \LogicException('Scoped site projection must contain its check.');
                }

                return $strip->withPresentation($this->currentPresentation($check));
            }),
            can_run: Lazy::closure(static fn (): bool => $getCanUpdate()),
            schedule: Lazy::closure(fn (): CheckScheduleData => $this->checkRuns->schedule($check)),
            failure_threshold: Lazy::closure(static fn (): int => $check->failure_threshold),
            runs: Lazy::closure(static fn (): array => $getRuns()),
            // Only the performance evidence reads the raw series; the uptime page charts phase_series instead.
            metrics: Lazy::closure(static fn (): array => $check->type === CheckKey::Performance ? $getMetrics() : []),
            check_settings: Lazy::closure(fn (): CheckSettingsData => $this->checkSettings($site, [$check], static fn (): bool => $getCanUpdate())[0]
                ?? throw new \LogicException('Scoped site projection must contain its check.')),
            detail: Lazy::closure(fn (): ?CheckDetailData => $this->detail($check)),
            monthly_uptime: Lazy::closure(fn (): ?MonthlyUptimeData => $check->type === CheckKey::Uptime ? $this->history->monthlyUptime($check, $user->resolvedTimezone()) : null),
            response_time: Lazy::closure(fn (): ?ResponseTimeSeriesData => $check->type === CheckKey::Uptime ? $this->history->responseTime($checkId, $siteId, $responseRange) : null),
            daily_metric_history: Lazy::closure(function () use ($check, $metricRange): ?DailyMetricHistoryData {
                $type = in_array($check->type, $this->registry->keys(), true) ? $this->registry->get($check->type) : null;

                return $type instanceof DailyMetricHistoryProvider
                    ? $this->history->dailyMetricHistory($check->id, $type->dailyHistoryMetrics(), $metricRange) : null;
            }),
            phase_series: Lazy::closure(fn (): array => $check->type === CheckKey::Uptime ? $this->checkPhases($getMetrics()) : []),
            response_p95_hourly: Lazy::closure(static fn (): ?MetricSeriesData => $getHourly()['p95'] ?? null),
            client: Lazy::closure(fn (): ClientData => $this->client($user, $site)),
            history: Lazy::closure(fn (): ?CheckHistoryData => $this->checkHistory($user, $check, charts: true, findingsView: $findingsView)),
            maintenance: Lazy::closure(fn (): ?MaintenanceSiteHeaderData => $this->maintenance($user, $storedSite)),
            performance_noise: Lazy::closure(fn (): ?PerformanceNoiseData => $check->type === CheckKey::Performance ? $this->performanceNoise($check, $getRuns()) : null),
            performance_slow_responses: Lazy::closure(fn (): ?PerformanceSlowResponsesData => $check->type === CheckKey::Performance && $p95CheckId !== null
                ? $this->performanceSlowResponses($check, $p95CheckId) : null),
            performance_unavailable: Lazy::closure(fn (): ?CheckRunPresentationPartData => $this->performanceAvailability->forCheck($check, $suppression)),
            freshness_suppressed_by: Lazy::closure(static fn (): ?FreshnessSuppression => $suppression?->reason),
            freshness_suppressed_since: Lazy::closure(static fn (): ?string => $suppression?->sinceAt()?->toIso8601String()),
            freshness_latest_error_at: Lazy::closure(static fn (): ?string => $suppression?->latestErrorAt()?->toIso8601String()),
            freshness_suppression: Lazy::closure(static fn (): ?CheckRunPresentationPartData => $suppression instanceof FreshnessSuppressionState ? new CheckRunPresentationPartData(
                $suppression->headlineKey($check->type), ['date' => $suppression->at->toIso8601String()],
            ) : null),
            mail_design: Lazy::closure(fn (): MailDesign => $this->instanceSettings->mail_design),
            incidents: Lazy::closure(fn (): array => $this->incidents->recent($storedSite->id, $check->id)),
            can_move: Lazy::closure(static fn (): bool => Gate::forUser($user)->allows('move', $storedSite)),
            incident_block: $blockIncident === null ? null : $this->incidentBlock($user, $storedSite, $check, $blockIncident, $notifications),
        );
    }

    /**
     * @param  Incident|int  $incident  The incident, or the id of the check's open incident.
     * @param  array{group: string, cursor: ?string, required: bool}|null  $notifications
     */
    private function incidentBlock(User $user, Site $site, Check $check, Incident|int $incident, ?array $notifications): IncidentBlockData
    {
        $checkId = $check->id;
        // The page already holds the site and the check: the block's copies reuse them instead of loading them again.
        $check = (clone $check)->setRelation('site', $site);
        $loaded = null;
        $getIncident = static function () use ($incident, $site, $check, &$loaded): Incident {
            if (! $loaded instanceof Incident) {
                $loaded = $incident instanceof Incident ? $incident : Incident::query()->where('check_id', $check->id)->findOrFail($incident);
                $loaded->setRelation('site', $site)->setRelation('check', $check);
            }

            return $loaded;
        };
        $getCheck = static fn (): Check => $check;
        $isOpen = static fn (): bool => $getIncident()->resolved_at === null;
        $otherDeliveries = null;
        /** @return array{rows: list<IncidentDeliveryData>, pagination: PaginationData} */
        $getOtherDeliveries = function () use ($user, $getIncident, &$otherDeliveries): array {
            return $otherDeliveries ??= $this->incidents->deliveries($user, $getIncident(), IncidentsReader::TimelineEventTypes);
        };

        return new IncidentBlockData(
            incident: Lazy::closure(fn (): IncidentData => $this->incidents->presentedRows(collect([$getIncident()]))[0]),
            runs: Lazy::closure(fn (): array => $this->runs($checkId, $getIncident()->first_failure_at, $getIncident()->resolved_at)),
            internal_note: Lazy::closure(static fn (): ?string => $getIncident()->notes),
            note_author: Lazy::closure(static fn (): ?string => $getIncident()->noteAuthor?->name),
            note_updated_at: Lazy::closure(static fn (): ?string => $getIncident()->note_updated_at?->toIso8601String()),
            other_deliveries: Lazy::closure(static fn (): array => $getOtherDeliveries()['rows']),
            other_deliveries_pagination: Lazy::closure(static fn (): PaginationData => $getOtherDeliveries()['pagination']),
            evidence: Lazy::closure(fn (): IncidentEvidenceData => $this->incidents->evidence($getIncident())),
            alert_preview_available: Lazy::closure(static fn (): bool => Capability::Manage->allows($user) && app()->bound(AlertPreviewRenderer::class)),
            opened_during_maintenance: Lazy::closure(static fn (): bool => $getIncident()->opened_during_maintenance_window_id !== null),
            opening_presentation: Lazy::closure(fn (): ?CheckRunPresentationData => $this->presentations->atOpening($getIncident())),
            timeline: Lazy::closure(fn (): array => $this->timelineWithDeploys($user, $getIncident())),
            expanded_notifications: Lazy::closure(fn (): ?IncidentNotificationPageData => $notifications === null ? null
                : $this->incidents->expandedNotifications($user, $getIncident(), $notifications['group'], $notifications['cursor'], requireGroup: $notifications['required'])),
            can_snooze: Lazy::closure(static fn (): bool => $isOpen() && $getCheck()->type === CheckKey::Uptime && $getIncident()->cause === IncidentCause::Failed
                && $getCheck()->latest_run_result === CheckResult::Failed && $getCheck()->isActive() && config('notifications.renotify_intervals_seconds') !== null
                && Gate::forUser($user)->allows('snooze', $getCheck())),
            can_unsnooze: Lazy::closure(static fn (): bool => $isOpen() && $getIncident()->snoozed_until?->isFuture() === true && Gate::forUser($user)->allows('snooze', $getCheck())),
            deploy_attribution: Lazy::closure(static fn (): ?DeployAttributionData => app(DeployReader::class)->attribution($getIncident()->site_id, $getIncident()->first_failure_at)),
        );
    }

    /**
     * The incident's timeline and, as context, the site's deploys from an hour before its first failure until it resolved.
     *
     * @return list<IncidentTimelineEntryData>
     */
    private function timelineWithDeploys(User $user, Incident $incident): array
    {
        $entries = $this->incidents->timeline($user, $incident);
        $deploys = app(SiteDeploys::class)->markers([$incident->site_id], $incident->first_failure_at->subHour(), $incident->resolved_at ?? CarbonImmutable::now('UTC'));
        if ($deploys === []) {
            return $entries;
        }
        foreach ($deploys as $deploy) {
            $entries[] = new IncidentTimelineEntryData('deploy:'.$deploy->id, $deploy->started_at, deploy: $deploy);
        }
        // Stable: an entry keeps its place among those of the same instant.
        usort($entries, static fn (IncidentTimelineEntryData $a, IncidentTimelineEntryData $b): int => CarbonImmutable::parse($a->time)->getPreciseTimestamp() <=> CarbonImmutable::parse($b->time)->getPreciseTimestamp());

        return $entries;
    }

    /** @param list<CheckRunData> $runs */
    private function performanceNoise(Check $check, array $runs): PerformanceNoiseData
    {
        $minimum = $this->registry->get($check->type)->definition()->minimumIncreaseInMs
            ?? throw new \LogicException('Performance needs its minimum increase.');
        $points = [];
        $seen = [];
        foreach ($runs as $run) {
            $hour = CarbonImmutable::parse($run->ended_at)->utc()->startOfHour()->toIso8601String();
            if (isset($seen[$hour])) {
                continue;
            }
            $seen[$hour] = true;
            $params = $run->summary_params;
            // Confirmation/success summaries do not retain a p90/median threshold. Do not borrow older facts for that hour.
            if (! isset($params['median'], $params['baseline'], $params['p90'], $params['relative_threshold'])) {
                continue;
            }
            foreach (['median', 'baseline', 'p90', 'relative_threshold'] as $name) {
                if (! is_int($params[$name]) && ! is_float($params[$name])) {
                    throw new \LogicException('Retained performance thresholds must be numeric.');
                }
            }
            $baseline = (float) $params['baseline'];
            $median = (float) $params['median'];
            $relativeThreshold = (float) $params['relative_threshold'];
            $points[] = ['time' => $hour, 'baseline' => $baseline, 'median' => $median,
                'threshold' => max($relativeThreshold, $baseline + $minimum),
                'marked' => $median > $relativeThreshold && $minimum <= $median - $baseline];
        }

        return new PerformanceNoiseData($minimum, $points);
    }

    private function performanceSlowResponses(Check $check, int $uptimeCheckId): PerformanceSlowResponsesData
    {
        $limit = $check->config['slow_response_limit_in_ms']
            ?? $this->registry->get(CheckKey::Performance)->definition()->configSchema->defaults()['slow_response_limit_in_ms'];
        if (! is_int($limit)) {
            throw new \LogicException('Performance slow response limit must be an integer.');
        }
        $until = CarbonImmutable::now('UTC');
        $slow = $this->rollupReader->slowResponses($uptimeCheckId, $until->subDay(), $until, $limit);

        return new PerformanceSlowResponsesData($limit, $slow['sample_count'], $slow['slow_count'], $slow['slowest']);
    }

    /** @return list<MetricSeriesData> */
    private function metrics(int $checkId, bool $timingPeaks): array
    {
        $until = CarbonImmutable::now('UTC');
        $samples = $timingPeaks
            ? $this->rollupReader->responsePeaks([$checkId], $until->subDay(), $until)[$checkId]
            : $this->rollupReader->recentMany([$checkId], $until->subDay(), $until)[$checkId];
        $points = [];
        foreach ($samples as $bucket) {
            if (array_key_exists('metric_maxima', $bucket)) {
                $values = $bucket['metric_maxima'];
            } else {
                $values = $bucket['metric_averages'];
            }
            foreach ($values as $key => $value) {
                $points[$key][] = new ResponsePointData($bucket['bucket_start']->toIso8601String(), $value,
                    $bucket['failed_count'], $bucket['errored_count'], $bucket['warning_count']);
            }
        }
        $metrics = [];
        foreach ($points as $key => $values) {
            $metrics[] = new MetricSeriesData($key, str_ends_with($key, '_in_seconds') ? 's' : '', $values);
        }

        return $metrics;
    }

    /** @param list<MetricSeriesData> $metrics
     * @return list<MetricSeriesData>
     */
    private function checkPhases(array $metrics): array
    {
        $keys = ['dns_time_in_seconds', 'tcp_time_in_seconds', 'ssl_handshake_time_in_seconds', 'remote_server_processing_time_in_seconds', 'download_time_in_seconds'];
        $phases = [];
        foreach ($metrics as $series) {
            if (! in_array($series->key, $keys, true)) {
                continue;
            }
            $phases[] = new MetricSeriesData($series->key, 'ms', array_map(
                static fn (ResponsePointData $point): ResponsePointData => new ResponsePointData($point->time, $point->value === null ? null : $point->value * 1000,
                    $point->failure_count, $point->error_count, $point->warning_count),
                $series->points,
            ));
        }

        return $phases;
    }

    /** @return array{average: MetricSeriesData, p95: MetricSeriesData} */
    private function hourlyResponses(int $checkId): array
    {
        $end = CarbonImmutable::now('UTC')->startOfHour();
        $p95 = [];
        $average = [];
        foreach ($this->rollupReader->read($checkId, 'hourly', $end->subDays(7), $end) as $bucket) {
            $value = $bucket['metric_p95']['total_time_in_seconds'] ?? null;
            $p95[] = new ResponsePointData($bucket['bucket_start']->toIso8601String(), $value === null ? null : 1000 * $value);
            $mean = $bucket['metric_averages']['total_time_in_seconds'] ?? null;
            $average[] = new ResponsePointData($bucket['bucket_start']->toIso8601String(), $mean === null ? null : 1000 * $mean);
        }

        return ['p95' => new MetricSeriesData('total_time_in_seconds', 'ms', $p95),
            'average' => new MetricSeriesData('performance.hourly_average', 'ms', $average)];
    }

    public function currentPresentation(Check $check): ?CheckRunPresentationData
    {
        $run = $check->latest_run_id === null || $check->latest_run_ended_at === null ? null
            : CheckRun::forRun(new RunReference($check->latest_run_id, $check->latest_run_ended_at))
                ->where('check_id', $check->id)->first();

        return $this->presentations->forRun($check, $run);
    }

    /** @param  bool  $charts  Includes the projection's lazy chart series (the check tab draws them, the overview does not). */
    public function checkHistory(User $user, Check $check, bool $charts = false, FindingsView $findingsView = FindingsView::Current): ?CheckHistoryData
    {
        $type = in_array($check->type, $this->registry->keys(), true) ? $this->registry->get($check->type) : null;
        if (! $type instanceof CheckHistoryProvider) {
            return null;
        }
        $canUpdate = Gate::forUser($user)->allows('update', $check);
        $projection = $type instanceof BrokenLinkSettings ? $type->history($check->id, $canUpdate, $findingsView) : $type->history($check->id, $canUpdate);
        $site = $check->site ?? throw new \LogicException('A check must belong to a site.');
        $context = RedactionContext::forSite($site, $check);

        return ($charts ? $projection->include('*') : $projection)->redacted($context->secrets, $context->urls);
    }

    public function detail(Check $check): ?CheckDetailData
    {
        $latestRun = null;
        if ($check->latest_run_id !== null && $check->latest_run_ended_at !== null) {
            $run = CheckRun::forRun(new RunReference($check->latest_run_id, $check->latest_run_ended_at))
                ->where('check_id', $check->id)->first();
            if ($run instanceof CheckRun) {
                $latestRun = new LatestRunEvidence($run->reference(), $run->result, $run->evidence);
            }
        }

        $type = in_array($check->type, $this->registry->keys(), true) ? $this->registry->get($check->type) : null;
        $detail = $type instanceof CheckDetailProvider ? $type->detail($check->id, $latestRun) : null;
        if (! $detail instanceof CheckDetailData) {
            return null;
        }
        $site = $check->site ?? throw new \LogicException('A check must belong to a site.');
        $context = RedactionContext::forSite($site, $check);

        return $detail->redacted($context->secrets, $context->urls);
    }

    /** @return list<CheckRunData> */
    public function runs(int $checkId, ?CarbonImmutable $from = null, ?CarbonImmutable $until = null): array
    {
        $query = CheckRun::query()->with('check.site');
        $query->getQuery()->where('check_id', $checkId)->orderByDesc('ended_at')->orderByDesc('id')->limit(20);
        if ($from instanceof CarbonImmutable) {
            $query->getQuery()->where('ended_at', '>=', $from);
        }
        if ($until instanceof CarbonImmutable) {
            $query->getQuery()->where('ended_at', '<=', $until);
        }
        $runs = [];
        foreach ($query->get() as $run) {
            $check = $run->check ?? throw new \LogicException('A retained run must have a check.');
            $summary = $this->summaries->project($check, $run);
            $runs[] = new CheckRunData($run->id, CheckResult::from($run->result->value), $run->started_at?->toIso8601String(),
                $run->ended_at->toIso8601String(), $summary['key'] ?? throw new \LogicException('A run must have a summary.'), $summary['params'], $this->presentations->forRun($check, $run));
        }

        return $runs;
    }
}
