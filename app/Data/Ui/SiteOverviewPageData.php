<?php

declare(strict_types=1);

namespace Heptapod\Data\Ui;

use Heptapod\Contracts\CheckHistoryData;
use Heptapod\Contracts\DeployMarkerData;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Support\Lazy\ClosureLazy;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** Props of GET /sites/{id}. Every prop is a closure so partial reloads evaluate only the requested keys. */
#[TypeScript]
final class SiteOverviewPageData extends Data
{
    /**
     * @param  ClosureLazy|array{rows: list<IncidentBriefData>, more: bool}  $incidents  the newest incidents and whether there are more
     * @param  ClosureLazy|list<UptimeBucketData>  $history
     * @param  ClosureLazy|list<RunAllCheckData>  $run_all_checks
     * @param  ClosureLazy|array{hours24: ?float, days7: ?float, days30: ?float, days90: ?float}  $uptime_ranges
     * @param  ClosureLazy|array{results: list<array{check_id: int, status: string, reason: string|null}>}|null  $run_all_result
     * @param  ClosureLazy|list<SiteRepositoryData>  $repositories
     */
    public function __construct(
        public readonly ClosureLazy|SiteRowData $site,
        public readonly ClosureLazy|SiteIdentityData $header,
        public readonly ClosureLazy|array $history,
        public readonly ClosureLazy|ClientData $client,
        public readonly ClosureLazy|array $run_all_checks,
        public readonly ClosureLazy|bool $can_manage,
        public readonly ClosureLazy|array $uptime_ranges,
        public readonly ClosureLazy|array|null $run_all_result,
        public readonly ClosureLazy|MaintenanceSiteHeaderData|null $maintenance,
        /** The Performance tab's latest hourly average for the Response card; null without an uptime check or a measured hour. */
        public readonly ClosureLazy|float|null $response_ms,
        public readonly ClosureLazy|array $incidents,
        /** The Lighthouse tab's own score history for the launchpad card; null without an enabled Lighthouse check. */
        public readonly ClosureLazy|CheckHistoryData|null $lighthouse,
        /** The mail delivery check's last mail for its launchpad card; null without an enabled mail delivery check. */
        public readonly ClosureLazy|CheckHistoryData|null $mail_delivery,
        public readonly ClosureLazy|bool $can_move = false,
        public readonly ClosureLazy|string|null $resume_at = null,
        public readonly ClosureLazy|array $repositories = [],
        /** The server the site runs on (the servers addon, SiteServers), only for those who may see servers; null while unlinked. */
        #[LiteralTypeScriptType('Heptapod.Addons.Servers.Data.ServerRowData | null')]
        public readonly ClosureLazy|Data|null $server = null,
        /** The site's newest deploy (InstanceFeature::Deploys); null while deploys are off or the site never reported one. */
        public readonly ClosureLazy|DeployMarkerData|null $last_deploy = null,
    ) {}
}
