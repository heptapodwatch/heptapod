<?php

declare(strict_types=1);

namespace Heptapod\Addons\Servers\Data;

use Spatie\LaravelData\Data;
use Spatie\LaravelData\Support\Lazy\ClosureLazy;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Props of GET /system/server: the host Heptapod runs on, as the server page shows a server (ServerPageData), without what does
 * not apply to it: no install command or token, no linked sites. Closures, so the page's polls evaluate only what they ask for.
 */
#[TypeScript]
final class HostServerPageData extends Data
{
    /**
     * @param  ClosureLazy|array{range: string, step_seconds: int, psi: bool, points: list<array{at: string, cpu: float|null, load: float|null, memory: float|null, cpu_some: float|null, memory_some: float|null, io_some: float|null, disks: array<string, float>}>, lows: array<string, list<array{at: string, used: float}>>}  $history  load per vCPU
     * @param  ClosureLazy|list<ServerVerdictData>  $verdicts
     */
    public function __construct(
        public readonly ClosureLazy|ServerRowData $server,
        public readonly ServerThresholdsData $defaults,
        public readonly ClosureLazy|array $history,
        public readonly ClosureLazy|ServerMetricsData|null $metrics,
        public readonly ClosureLazy|array $verdicts,
    ) {}
}
