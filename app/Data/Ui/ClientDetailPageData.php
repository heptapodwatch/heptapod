<?php

declare(strict_types=1);

namespace Heptapod\Data\Ui;

use Heptapod\Contracts\PaginationData;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Support\Lazy\ClosureLazy;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** Props of GET /clients/{id}. Every prop is a closure so partial reloads evaluate only the requested keys. */
#[TypeScript]
final class ClientDetailPageData extends Data
{
    /**
     * @param  ClosureLazy|list<SiteRowData>  $sites
     * @param  ClosureLazy|list<IncidentListRowData>  $incidents
     */
    public function __construct(
        public readonly ClosureLazy|ClientData $client,
        public readonly ClosureLazy|DashboardTilesData $summary,
        public readonly ClosureLazy|array $sites,
        public readonly ClosureLazy|PaginationData $sites_pagination,
        /** The sites' order (a SitesReader order). */
        public readonly ClosureLazy|string $sort,
        public readonly ClosureLazy|array $incidents,
        public readonly ClosureLazy|bool $can_manage,
    ) {}
}
