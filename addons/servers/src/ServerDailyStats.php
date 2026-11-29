<?php

declare(strict_types=1);

namespace Heptapod\Addons\Servers;

use Carbon\CarbonImmutable;
use Heptapod\Addons\Servers\Data\ServerThresholdsData;
use Illuminate\Support\Facades\DB;

/**
 * Rolls a server's raw samples up into one server_daily_stats row per UTC day. Every pass recomputes today and
 * yesterday in full (a late report is at most ten minutes old, so two days always hold it) and writes each older day of
 * the retention window that has no row yet, from the day the server was added: the first pass fills in what the
 * samples still hold, older days never change after. Passes that overlap or repeat converge on the same rows; a day
 * without samples gets an empty row, so it is not read again.
 *
 * @phpstan-type Hour array{at: string, cpu: float|null, load: float|null, memory: float|null, cpu_some: float|null, memory_some: float|null, io_some: float|null, disks: array<string, float>}
 * @phpstan-type Day array{samples: int, pressure_samples: int, cpu_short: int, memory_short: int, io_short: int, load_over: int, memory_over: int, hours: list<Hour>, disk_lows: array<string, float>, disk_samples: array<string, int>}
 */
final readonly class ServerDailyStats
{
    /** @return int the rows written */
    public function __invoke(CarbonImmutable $now): int
    {
        $today = $now->utc()->startOfDay();
        $yesterday = $today->subDay();
        $first = $today->subDays(config()->integer('servers.retention_days'));
        $written = 0;
        $servers = Server::query();
        $servers->getQuery()->orderBy('id');
        foreach ($servers->get(['id', 'settings', 'created_at']) as $server) {
            $from = $first->max($server->created_at->utc()->startOfDay());
            /** @var list<string> $have */
            $have = DB::table('server_daily_stats')->where('server_id', $server->id)->where('day', '>=', $from->toDateString())->pluck('day')->all();
            $thresholds = ServerThresholdsData::of($server->settings);
            for ($day = $from; $day->lessThanOrEqualTo($today); $day = $day->addDay()) {
                $recent = $day->greaterThanOrEqualTo($yesterday);
                if (! $recent && in_array($day->toDateString(), $have, true)) {
                    continue;
                }
                $stats = $this->day($server->id, $thresholds, $day, $day->addDay());
                $row = ['server_id' => $server->id, 'day' => $day->toDateString(), ...$stats,
                    'hours' => json_encode($stats['hours'], JSON_THROW_ON_ERROR), 'disk_lows' => json_encode((object) $stats['disk_lows'], JSON_THROW_ON_ERROR),
                    'disk_samples' => json_encode((object) $stats['disk_samples'], JSON_THROW_ON_ERROR)];
                $written += $recent
                    ? DB::table('server_daily_stats')->upsert($row, ['server_id', 'day'], array_keys(array_diff_key($row, ['server_id' => 0, 'day' => 0])))
                    : DB::table('server_daily_stats')->insertOrIgnore($row);
            }
        }

        return $written;
    }

    /**
     * One server's samples from $from up to before $until (at most a day, through the (server_id, observed_at) index),
     * in one statement so every number comes from the same snapshot: the counts, the hourly peaks, and per mount the
     * lowest disk use and the samples that reported it. The over counts compare with the server's thresholds at the time of the roll-up; the short counts
     * with the waiting line.
     *
     * @return Day
     */
    public function day(int $serverId, ServerThresholdsData $thresholds, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $line = config()->float('servers.verdicts.waiting_percent');
        /** @var list<object{hour: string, samples: int, pressure_samples: int, cpu_short: int, memory_short: int, io_short: int, load_over: int, memory_over: int, cpu: float|null, load: float|null, memory: float|null, cpu_some: float|null, memory_some: float|null, io_some: float|null, disks: string|null}> $hours */
        $hours = DB::select("WITH s AS (SELECT observed_at, metrics FROM server_samples WHERE server_id = ? AND observed_at >= ? AND observed_at < ?),
            h AS (SELECT date_trunc('hour', observed_at, 'UTC') AS hour, count(*) AS samples,
                    count(greatest(cpu_some, memory_some, io_some)) AS pressure_samples, count(*) FILTER (WHERE cpu_some >= ?) AS cpu_short,
                    count(*) FILTER (WHERE memory_some >= ?) AS memory_short, count(*) FILTER (WHERE io_some >= ?) AS io_short,
                    count(*) FILTER (WHERE load >= ?) AS load_over, count(*) FILTER (WHERE memory >= ?) AS memory_over,
                    max(cpu) AS cpu, max(load) AS load, max(memory) AS memory, max(cpu_some) AS cpu_some, max(memory_some) AS memory_some, max(io_some) AS io_some
                FROM (SELECT s.observed_at, ".ServerMetrics::Values." FROM s) v GROUP BY 1),
            d AS (SELECT date_trunc('hour', s.observed_at, 'UTC') AS hour, f->>'mount' AS mount, max(".ServerMetrics::DiskUsed.') AS peak,
                    min('.ServerMetrics::DiskUsed.') AS low, count('.ServerMetrics::DiskUsed.") AS samples
                FROM s CROSS JOIN LATERAL jsonb_array_elements(s.metrics->'filesystems') f GROUP BY 1, 2)
            SELECT h.*, (SELECT jsonb_object_agg(d.mount, jsonb_build_array(d.peak, d.low, d.samples)) FROM d WHERE d.hour = h.hour AND d.peak IS NOT NULL) AS disks
            FROM h ORDER BY h.hour", [$serverId, $from->utc()->format('Y-m-d H:i:s.uP'), $until->utc()->format('Y-m-d H:i:s.uP'),
            $line, $line, $line, $thresholds->load_per_core, $thresholds->memory_percent]);
        $round = static fn (float|int|null $value): ?float => $value === null ? null : round((float) $value, 2);
        $lows = [];
        $mountSamples = [];
        $out = [];
        foreach ($hours as $hour) {
            /** @var array<string, array{float|int, float|int, int}> $disks */
            $disks = $hour->disks === null ? [] : json_decode($hour->disks, true, flags: JSON_THROW_ON_ERROR);
            foreach ($disks as $mount => [, $low, $samples]) {
                $lows[$mount] = round(min($lows[$mount] ?? 100.0, (float) $low), 2);
                $mountSamples[$mount] = ($mountSamples[$mount] ?? 0) + $samples;
            }
            $out[] = ['at' => CarbonImmutable::parse($hour->hour)->utc()->toIso8601String(), 'cpu' => $round($hour->cpu), 'load' => $round($hour->load),
                'memory' => $round($hour->memory), 'cpu_some' => $round($hour->cpu_some), 'memory_some' => $round($hour->memory_some),
                'io_some' => $round($hour->io_some), 'disks' => array_map(static fn (array $peakLow): float => round((float) $peakLow[0], 2), $disks)];
        }
        $sum = static fn (string $count): int => array_sum(array_column($hours, $count));

        return ['samples' => $sum('samples'), 'pressure_samples' => $sum('pressure_samples'), 'cpu_short' => $sum('cpu_short'),
            'memory_short' => $sum('memory_short'), 'io_short' => $sum('io_short'), 'load_over' => $sum('load_over'), 'memory_over' => $sum('memory_over'),
            'hours' => $out, 'disk_lows' => $lows, 'disk_samples' => $mountSamples];
    }
}
