<?php

declare(strict_types=1);

namespace Heptapod\Addons\Servers\Data;

use Heptapod\Contracts\DeployMarkerData;
use Heptapod\Contracts\DirectorySiteData;
use Heptapod\Contracts\PaginationData;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Support\Lazy\ClosureLazy;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Props of GET /servers/{id}. Server, history and the linked sites are closures, so the page's polls evaluate only what
 * they ask for. The "Link site…" sheet reads its choices from GET /servers/{id}/sites.
 */
#[TypeScript]
final class ServerPageData extends Data
{
    /**
     * History: the peak per step over the retention window. Install: the agent comes from a GitHub release, never from
     * the instance; version is that release's tag, or null when no release is known.
     *
     * History: ServerMetrics::history() for the requested range (`?range=`, 24 hours by default). Metrics: the 24-hour
     * summary, null before the first report. Verdicts: per resource over the rolled-up days, the fine ones left out.
     *
     * @param  ClosureLazy|array{range: string, step_seconds: int, psi: bool, points: list<array{at: string, cpu: float|null, load: float|null, memory: float|null, cpu_some: float|null, memory_some: float|null, io_some: float|null, disks: array<string, float>}>, lows: array<string, list<array{at: string, used: float}>>}  $history  load per vCPU
     * @param  array{endpoint: string, installed_version: string, version: string|null, release_url: string|null}  $install
     * @param  ClosureLazy|list<DirectorySiteData>  $linked_sites  one page of the visible ones, problem sites first
     * @param  ClosureLazy|list<ServerVerdictData>  $verdicts
     * @param  ClosureLazy|list<ServerServiceData>  $services
     * @param  ClosureLazy|list<DeployMarkerData>  $deploys  of the visible linked sites, over the history's range (SiteDeploys)
     */
    public function __construct(
        public readonly ClosureLazy|ServerRowData $server,
        public readonly ServerThresholdsData $defaults,
        public readonly ClosureLazy|array $history,
        public readonly array $install,
        public readonly ClosureLazy|array $linked_sites,
        public readonly ClosureLazy|PaginationData $linked_sites_pagination,
        public readonly ClosureLazy|ServerMetricsData|null $metrics,
        public readonly ClosureLazy|array $verdicts,
        public readonly ClosureLazy|array $services,
        public readonly ClosureLazy|array $deploys,
    ) {}
}
