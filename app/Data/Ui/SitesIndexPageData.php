<?php

declare(strict_types=1);

namespace Heptapod\Data\Ui;

use Heptapod\Contracts\ListFilterData;
use Heptapod\Contracts\PaginationData;
use Heptapod\Contracts\SecurityAdvisoryPackageData;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Support\Lazy\ClosureLazy;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** Props of GET /sites. Every prop is a closure so partial reloads evaluate only the requested keys. */
#[TypeScript]
final class SitesIndexPageData extends Data
{
    /**
     * @param  ClosureLazy|array<string, ListFilterData>  $filters
     * @param  ClosureLazy|list<SiteRowData>  $sites  Rows without uptime and response; those are in $sites_history.
     * @param  ClosureLazy|list<SiteHistoryData>  $sites_history
     * @param  ClosureLazy|list<ClientData>  $clients
     * @param  ClosureLazy|list<TagData>  $tags
     * @param  ClosureLazy|list<SecurityAdvisoryPackageData>  $advisory_packages
     * @param  ClosureLazy|list<array{site_id: int, count: int}>  $site_deploys  the page's sites that started a deploy in the last 30 days, with how many (InstanceFeature::Deploys); empty while off
     */
    public function __construct(
        public readonly ClosureLazy|array $sites,
        public readonly ClosureLazy|array $sites_history,
        public readonly ClosureLazy|PaginationData $sites_pagination,
        public readonly ClosureLazy|array $filters,
        public readonly ClosureLazy|string $sort,
        public readonly ClosureLazy|array $clients,
        public readonly ClosureLazy|array $tags,
        public readonly ClosureLazy|SiteListSummaryData $summary,
        public readonly ClosureLazy|bool $can_create,
        public readonly ClosureLazy|DashboardTilesData $tiles,
        public readonly ClosureLazy|array $advisory_packages,
        public readonly ClosureLazy|bool $more_advisory_packages,
        public readonly ClosureLazy|array $site_deploys = [],
    ) {}
}
