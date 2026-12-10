<?php

declare(strict_types=1);

namespace Heptapod\Data\Ui;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** The site's uptime responses of the last 24 hours that took longer than the performance check's slow response limit. */
#[TypeScript]
final class PerformanceSlowResponsesData extends Data
{
    /** @param list<array{time: string, ms: float}> $slowest At most five, slowest first. */
    public function __construct(
        public readonly int $limit_ms,
        public readonly int $sample_count,
        public readonly int $slow_count,
        public readonly array $slowest,
    ) {}
}
