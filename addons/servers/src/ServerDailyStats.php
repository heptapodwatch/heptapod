<?php

declare(strict_types=1);

namespace Heptapod\Addons\Servers;

use Carbon\CarbonImmutable;
use Heptapod\Addons\Servers\Data\ServerThresholdsData;
use Illuminate\Support\Facades\DB;

/**
 * Rolls a server's raw samples up into one server_daily_stats row per UTC day. The scheduled pass writes every completed
 * day of the retention window that has no row yet, from the day the server was added: its first run backfills what the
 * samples still hold, later runs add yesterday. A day is written once (insertOrIgnore), so passes that overlap or repeat
 * converge on the same rows; a day without samples gets an empty row, so it is not read again.
 *
 * @phpstan-type Hour array{at: string, cpu: float|null, load: float|null, memory: float|null, cpu_some: float|null, memory_some: float|null, io_some: float|null, disks: array<string, float>}
 * @phpstan-type Day array{samples: int, pressure_samples: int, cpu_short: int, memory_short: int, io_short: int, load_over: int, memory_over: int, hours: list<Hour>, disk_lows: array<string, float>}
 */
final readonly class ServerDailyStats
{
    /** @return int the rows written */
    public function __invoke(CarbonImmutable $now): int
    {
        $today = $now->utc()->startOfDay();
        $first = $today->subDays(config()->integer('servers.retention_days'));
        $written = 0;
        $servers = Server::query();
        $servers->getQuery()->orderBy('id');
        foreach ($servers->get(['id', 'settings', 'created_at']) as $server) {
            $from = $first->max($server->created_at->utc()->startOfDay());
            /** @var list<string> $have */
            $have = DB::table('server_daily_stats')->where('server_id', $server->id)->where('day', '>=', $from->toDateString())->pluck('day')->all();
            $thresholds = ServerThresholdsData::of($server->settings);
            for ($day = $from; $day->lessThan($today); $day = $day->addDay()) {
                if (in_array($day->toDateString(), $have, true)) {
                    continue;
                }
                $stats = $this->day($server->id, $thresholds, $day, $day->addDay());
                $written += DB::table('server_daily_stats')->insertOrIgnore(['server_id' => $server->id, 'day' => $day->toDateString(), ...$stats,
                    'hours' => json_encode($stats['hours'], JSON_THROW_ON_ERROR), 'disk_lows' => json_encode((object) $stats['disk_lows'], JSON_THROW_ON_ERROR)]);
            }
        }

        return $written;
    }

    /**
     * One server's samples from $from up to before $until (at most a day, through the (server_id, observed_at) index):
     * the counts, the hourly peaks and the lowest disk use per mount. The over counts compare with the server's
     * thresholds at the time of the roll-up; the short counts with the waiting line.
     *
     * @return Day
     */
    public function day(int $serverId, ServerThresholdsData $thresholds, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $range = [$serverId, $from->utc()->format('Y-m-d H:i:s.uP'), $until->utc()->format('Y-m-d H:i:s.uP')];
        $line = config()->float('servers.verdicts.waiting_percent');
        /** @var list<object{hour: string, samples: int, pressure_samples: int, cpu_short: int, memory_short: int, io_short: int, load_over: int, memory_over: int, cpu: float|null, load: float|null, memory: float|null, cpu_some: float|null, memory_some: float|null, io_some: float|null}> $hours */
        $hours = DB::select("SELECT date_trunc('hour', observed_at, 'UTC') AS hour, count(*) AS samples,
                count(greatest(cpu_some, memory_some, io_some)) AS pressure_samples, count(*) FILTER (WHERE cpu_some >= ?) AS cpu_short,
                count(*) FILTER (WHERE memory_some >= ?) AS memory_short, count(*) FILTER (WHERE io_some >= ?) AS io_short,
                count(*) FILTER (WHERE load >= ?) AS load_over, count(*) FILTER (WHERE memory >= ?) AS memory_over,
                max(cpu) AS cpu, max(load) AS load, max(memory) AS memory, max(cpu_some) AS cpu_some, max(memory_some) AS memory_some, max(io_some) AS io_some
            FROM (SELECT s.observed_at, ".ServerMetrics::Values.' FROM server_samples s WHERE s.server_id = ? AND s.observed_at >= ? AND s.observed_at < ?) v
            GROUP BY 1 ORDER BY 1', [$line, $line, $line, $thresholds->load_per_core, $thresholds->memory_percent, ...$range]);
        /** @var list<object{hour: string, mount: string, peak: float|null, low: float|null}> $disks */
        $disks = DB::select("SELECT date_trunc('hour', s.observed_at, 'UTC') AS hour, f->>'mount' AS mount, max(".ServerMetrics::DiskUsed.') AS peak,
                min('.ServerMetrics::DiskUsed.') AS low
            FROM server_samples s CROSS JOIN LATERAL jsonb_array_elements(s.metrics->\'filesystems\') f
            WHERE s.server_id = ? AND s.observed_at >= ? AND s.observed_at < ? GROUP BY 1, 2', $range);
        $peaks = [];
        $lows = [];
        foreach ($disks as $disk) {
            if ($disk->peak !== null && $disk->low !== null) {
                $peaks[$disk->hour][$disk->mount] = round($disk->peak, 2);
                $lows[$disk->mount] = round(min($lows[$disk->mount] ?? 100.0, $disk->low), 2);
            }
        }
        $round = static fn (?float $value): ?float => $value === null ? null : round($value, 2);
        $sum = static fn (string $count): int => array_sum(array_column($hours, $count));

        return ['samples' => $sum('samples'), 'pressure_samples' => $sum('pressure_samples'), 'cpu_short' => $sum('cpu_short'),
            'memory_short' => $sum('memory_short'), 'io_short' => $sum('io_short'), 'load_over' => $sum('load_over'), 'memory_over' => $sum('memory_over'),
            'hours' => array_map(static fn (object $hour): array => ['at' => CarbonImmutable::parse($hour->hour)->utc()->toIso8601String(),
                'cpu' => $round($hour->cpu), 'load' => $round($hour->load), 'memory' => $round($hour->memory), 'cpu_some' => $round($hour->cpu_some),
                'memory_some' => $round($hour->memory_some), 'io_some' => $round($hour->io_some), 'disks' => $peaks[$hour->hour] ?? []], $hours),
            'disk_lows' => $lows];
    }
}
