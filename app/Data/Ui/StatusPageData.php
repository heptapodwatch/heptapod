<?php

declare(strict_types=1);

namespace Heptapod\Data\Ui;

use Heptapod\Contracts\PaginationData;
use Heptapod\SystemHealth\SystemIssueData;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Support\Lazy\ClosureLazy;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** Status: what needs attention across the sites, the servers and the instance itself. */
#[TypeScript]
final class StatusPageData extends Data
{
    /**
     * @param  ClosureLazy|list<SiteRowData>  $sites  The sites that need attention, without uptime; that is in $sites_history.
     * @param  ClosureLazy|list<SiteHistoryData>  $sites_history
     * @param  ClosureLazy|list<ClientData>  $clients
     * @param  ClosureLazy|StatusServersData|null  $servers  Null for a viewer without Servers, or while servers are off.
     * @param  ClosureLazy|list<SystemIssueData>|null  $system  The open system issues; null for a viewer who cannot open System health.
     */
    public function __construct(
        public readonly ClosureLazy|array $sites,
        public readonly ClosureLazy|array $sites_history,
        public readonly ClosureLazy|PaginationData $sites_pagination,
        public readonly string $sort,
        public readonly ClosureLazy|array $clients,
        public readonly ClosureLazy|DashboardTilesData $tiles,
        public readonly ClosureLazy|int $attention_total,
        public readonly ClosureLazy|StatusServersData|null $servers,
        public readonly ClosureLazy|array|null $system,
        public readonly ClosureLazy|bool $can_create,
    ) {}
}
