<?php

declare(strict_types=1);

namespace Heptapod\Addons\Servers\Data;

use Heptapod\Addons\Servers\ServerResource;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A server's last 24 hours as the list row and the server page's summary show them (ServerMetrics::summaries).
 * Waiting is the share of time processes waited for CPU, memory or disk I/O (Linux PSI), the largest of the three per
 * sample; without PSI the list falls back to the share of samples whose load per vCPU is at or above its threshold.
 * Held is the level the alert compares: the lowest value over the alert's duration up to the newest sample.
 */
#[TypeScript]
final class ServerMetricsData extends Data
{
    /**
     * @param  list<array{waiting: float|null, load: float|null}>  $series  48 half-hour peaks, oldest first; waiting in percent, load per vCPU
     * @param  list<array{mount: string, peak: float|null, held: float|null, full_in_days: int|null}>  $disks  every shown mount: its 24-hour peak, held level and forecast
     */
    public function __construct(
        public readonly int $server_id,
        /** Whether any sample of the 24 hours has a pressure share. */
        public readonly bool $psi,
        public readonly ?float $waiting_share,
        public readonly ?ServerResource $waiting_cause,
        /** The waiting line (config servers.verdicts.waiting_percent). */
        public readonly float $waiting_line,
        public readonly ?float $load_busy_share,
        /** The shown share is over the line in at least the "short" share of the samples: the sparkline takes the warning colour. */
        public readonly bool $short,
        public readonly array $series,
        public readonly ?float $memory_peak,
        public readonly ?float $memory_held,
        public readonly array $disks,
    ) {}
}
