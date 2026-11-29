<?php

declare(strict_types=1);

namespace Heptapod\Addons\Servers;

use Carbon\CarbonImmutable;
use Heptapod\Addons\Servers\Data\ServerMetricsData;
use Heptapod\Addons\Servers\Data\ServerRowData;
use Heptapod\Addons\Servers\Data\ServerThresholdsData;
use Heptapod\Addons\Servers\Data\ServerValuesData;
use Heptapod\Addons\Servers\Data\ServerVerdictData;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What the Servers list and the server page show beyond the newest sample. The last 24 hours come from the raw samples
 * through their (server_id, observed_at) index; the 7- and 14-day charts, the disk forecast and the verdicts from the
 * rolled-up days (ServerDailyStats). Every cut-off is in config servers.verdicts.
 *
 * @phpstan-import-type Hour from ServerDailyStats
 *
 * @phpstan-type Point array{at: string, cpu: float|null, load: float|null, memory: float|null, cpu_some: float|null, memory_some: float|null, io_some: float|null, disks: array<string, float>}
 * @phpstan-type History array{range: string, step_seconds: int, psi: bool, points: list<Point>, lows: array<string, list<array{at: string, used: float}>>}
 * @phpstan-type Settings array{thresholds: ServerThresholdsData, ignored: list<string>}
 */
final readonly class ServerMetrics
{
    /**
     * Per sample of server_samples `s`, from its generated columns (no jsonb parsed): CPU %, load per vCPU, RAM used %,
     * the pressure shares the agent sent and the largest of them (`waiting`), null where it sent none (no PSI, an older
     * agent, the first read after an agent start). Per-mount use is the small map `s.disk_used`.
     */
    public const string Values = 's.cpu_percent AS cpu, s.load_per_vcpu AS load, s.memory_used_percent AS memory, s.pressure_cpu AS cpu_some,
        s.pressure_memory AS memory_some, s.pressure_io AS io_some, s.waiting_percent AS waiting';

    /** The detail chart ranges and their step; 7 and 14 days read the hourly peaks of the rolled-up days. */
    public const array Ranges = ['24h' => 300, '7d' => 3600, '14d' => 3600];

    /** The list's 24-hour sparkline: one peak per half hour. */
    private const int SeriesBuckets = 48;

    public function __construct(private ServerDailyStats $daily) {}

    /**
     * The list's Waiting and RAM columns over the last 24 hours, as a lateral query below a query whose servers are
     * `servers`, in one pass over the samples: the average waited share (the largest of the three per sample, over the
     * samples with PSI) and per resource, the share of those samples over the waiting line, the share of the samples
     * whose load per vCPU is at or above the server's threshold, the RAM peak, the peak of the fullest shown mount
     * (`fullest_mount` of ServerReader's row) and the 48 half-hour peaks of waiting and load (`series`, [bucket, waiting,
     * load]). It reads columns only, and the small per-mount map.
     */
    private static function lastDay(string $since): Builder
    {
        $buckets = "(SELECT least(floor(extract(epoch FROM observed_at - ?::timestamptz) / ?)::int, ?) AS bucket, max(waiting) AS waiting, max(load) AS load,
                max(memory) AS memory, max(disk) AS disk, sum(waiting) AS waiting_sum, count(waiting) AS waiting_count, sum(cpu_some) AS cpu_sum, sum(memory_some) AS memory_sum,
                sum(io_some) AS io_sum, count(*) FILTER (WHERE waiting >= ?) AS waiting_over, count(load) AS load_count,
                count(*) FILTER (WHERE load >= coalesce((servers.settings->>'load_per_core')::float8, ?)) AS load_over
            FROM (SELECT s.observed_at, ".self::Values.', (s.disk_used->>servers.fullest_mount)::float8 AS disk
                FROM server_samples s WHERE s.server_id = servers.id AND s.observed_at > ?) v GROUP BY 1) b';

        return DB::query()->fromRaw($buckets, [$since, 86400 / self::SeriesBuckets, self::SeriesBuckets - 1, self::waitingLine(),
            config()->float('servers.thresholds.load.per_core'), $since])
            ->selectRaw('sum(waiting_sum) / nullif(sum(waiting_count), 0) AS waiting_share, sum(cpu_sum) / nullif(sum(waiting_count), 0) AS cpu_waiting,
                sum(memory_sum) / nullif(sum(waiting_count), 0) AS memory_waiting, sum(io_sum) / nullif(sum(waiting_count), 0) AS io_waiting,
                100 * sum(waiting_over)::float8 / nullif(sum(waiting_count), 0) AS waiting_over_share,
                100 * sum(load_over)::float8 / nullif(sum(load_count), 0) AS load_busy_share, max(memory) AS memory_peak, max(disk) AS fullest_disk_peak,
                jsonb_agg(jsonb_build_array(bucket, round(waiting::numeric, 2), round(load::numeric, 2)) ORDER BY bucket) AS series');
    }

    /**
     * Joins every figure the list and the server page show beyond the newest sample to a query whose servers are
     * `servers` (ServerReader's rows), in the same statement and with one cutoff: lastDay()'s numbers and series (`day`)
     * and the daily low points of the rolled-up days (`daily_lows`, for the forecast); for the server page also the
     * 24-hour peak of every mount (`disk_peaks`), the list shows only its fullest mount. The list sorts by these very
     * columns (ServerReader::SortKeys) and fromRow() shows them, so order and figures never part.
     */
    public static function join(Builder $query, CarbonImmutable $now, bool $everyMount): Builder
    {
        $since = self::ts($now->subDay());
        $today = $now->utc()->startOfDay();
        $peaks = DB::query()->fromRaw('(SELECT d.key AS mount, max(d.value::float8) AS peak
                FROM server_samples s CROSS JOIN LATERAL jsonb_each_text(s.disk_used) d
                WHERE s.server_id = servers.id AND s.observed_at > ? GROUP BY 1) d', [$since])
            ->selectRaw('jsonb_object_agg(mount, peak) AS disk_peaks');
        $lows = DB::table('server_daily_stats')->whereColumn('server_id', 'servers.id')->where('samples', '>', 0)
            ->where('day', '>=', $today->subDays(config()->integer('servers.retention_days'))->toDateString())->where('day', '<', $today->toDateString())
            ->selectRaw('jsonb_agg(jsonb_build_array(day, disk_lows) ORDER BY day) AS daily_lows');

        $query->leftJoinLateral(self::lastDay($since), 'day')->leftJoinLateral($lows, 'lows')->addSelect(['day.*', 'lows.daily_lows']);

        return $everyMount ? $query->leftJoinLateral($peaks, 'peaks')->addSelect('peaks.disk_peaks') : $query;
    }

    /**
     * The figures join() added to a row, for the server it describes; null before its first report. Shows exactly the
     * values the list sorts by: a number without samples in the 24 hours stays null.
     */
    public function fromRow(object $row, ServerRowData $server): ?ServerMetricsData
    {
        if (! $server->values instanceof ServerValuesData) {
            return null;
        }
        /** @var object{fullest_mount: string|null, waiting_share: float|null, cpu_waiting: float|null, memory_waiting: float|null, io_waiting: float|null, waiting_over_share: float|null, load_busy_share: float|null, memory_peak: float|null, fullest_disk_peak: float|null, series: string|null, disk_peaks?: string|null, daily_lows: string|null} $row */
        $psi = $row->waiting_share !== null;
        $causes = array_filter(['cpu' => $row->cpu_waiting, 'memory' => $row->memory_waiting, 'io' => $row->io_waiting], static fn (?float $share): bool => $share !== null);
        arsort($causes);
        $cause = array_key_first($causes);
        $series = array_fill(0, self::SeriesBuckets, ['waiting' => null, 'load' => null]);
        /** @var list<array{int, float|null, float|null}> $buckets */
        $buckets = $row->series === null ? [] : json_decode($row->series, true, flags: JSON_THROW_ON_ERROR);
        foreach ($buckets as [$bucket, $waiting, $load]) {
            $series[$bucket] = ['waiting' => $waiting, 'load' => $load];
        }
        $everyMount = property_exists($row, 'disk_peaks');
        /** @var array<string, float> $peaks */
        $peaks = $everyMount ? ($row->disk_peaks === null ? [] : json_decode($row->disk_peaks, true, flags: JSON_THROW_ON_ERROR))
            : ($row->fullest_mount === null || $row->fullest_disk_peak === null ? [] : [$row->fullest_mount => $row->fullest_disk_peak]);
        /** @var list<array{string, array<string, float>}> $days */
        $days = $row->daily_lows === null ? [] : json_decode($row->daily_lows, true, flags: JSON_THROW_ON_ERROR);
        $lows = [];
        foreach ($days as [$day, $mounts]) {
            foreach ($mounts as $mount => $used) {
                $lows[$mount][] = ['at' => $day, 'used' => $used];
            }
        }
        $disks = [];
        foreach ($server->values->filesystems as $filesystem) {
            $mount = $filesystem['mount'];
            if (! $everyMount && $mount !== $row->fullest_mount) {
                continue;
            }
            $disks[] = ['mount' => $mount, 'peak' => isset($peaks[$mount]) ? self::round($peaks[$mount], 1) : null,
                'full_in_days' => $this->fullInDays($lows[$mount] ?? [])];
        }

        return new ServerMetricsData($server->id, $psi, self::round($row->waiting_share), $cause === null ? null : ServerResource::from($cause), self::waitingLine(),
            self::round($row->load_busy_share, 1), (($psi ? $row->waiting_over_share : $row->load_busy_share) ?? 0.0) >= config()->float('servers.verdicts.short_share_percent'),
            array_values($series), self::round($row->memory_peak, 1), $disks);
    }

    /**
     * The rolled-up days of the retention window with samples, per server oldest first: one index range per server.
     *
     * @param  list<int>  $ids
     * @return list<object{server_id: int, day: string, samples: int, pressure_samples: int, cpu_short: int, memory_short: int, io_short: int, load_over: int, memory_over: int, hours: string, disk_lows: string, disk_samples: string}>
     */
    private function days(array $ids, CarbonImmutable $now, ?int $lastDays = null): array
    {
        $today = $now->utc()->startOfDay();
        if ($ids === []) {
            return [];
        }

        /** @var list<object{server_id: int, day: string, samples: int, pressure_samples: int, cpu_short: int, memory_short: int, io_short: int, load_over: int, memory_over: int, hours: string, disk_lows: string, disk_samples: string}> */
        return DB::select('SELECT * FROM server_daily_stats WHERE server_id = ANY(?::bigint[]) AND samples > 0 AND day >= ? AND day < ? ORDER BY server_id, day',
            ['{'.implode(',', $ids).'}', $today->subDays($lastDays ?? config()->integer('servers.retention_days'))->toDateString(), $today->toDateString()]);
    }

    /**
     * Days until 100 % at the slope of the daily low points (least squares over their dates, so a day without samples
     * is a gap, not growth; the chart's trend fits the same way), once forecast_min_days of them show growth and it is
     * at most forecast_max_days away; null otherwise.
     *
     * @param  list<array{at: string, used: float}>  $lows  one per day, oldest first
     */
    private function fullInDays(array $lows): ?int
    {
        $n = count($lows);
        if ($n < config()->integer('servers.verdicts.forecast_min_days')) {
            return null;
        }
        $first = CarbonImmutable::parse($lows[0]['at'], 'UTC');
        $x = array_map(static fn (array $low): float => $first->diffInDays(CarbonImmutable::parse($low['at'], 'UTC')), $lows);
        $used = array_column($lows, 'used');
        $meanX = array_sum($x) / $n;
        $meanY = array_sum($used) / $n;
        $num = 0.0;
        $den = 0.0;
        foreach ($used as $index => $y) {
            $num += ($x[$index] - $meanX) * ($y - $meanY);
            $den += ($x[$index] - $meanX) ** 2;
        }
        $slope = $num / $den;
        if ($slope <= 0) {
            return null;
        }
        $days = (int) ceil((100 - $used[$n - 1]) / $slope);

        return $days > config()->integer('servers.verdicts.forecast_max_days') ? null : $days;
    }

    /**
     * Per server, the verdict of each resource over the rolled-up days (at most the retention window, today not
     * included): CPU, memory, disk I/O (with PSI) and disk space per mount of the newest day; "fine" has none.
     *
     * - Short: over the line in at least short_share_percent of the samples (PSI: the waiting line; without PSI CPU and
     *   memory compare load per vCPU and RAM with the server's thresholds). Disk space is never short.
     * - Disk space only: FullIn once the daily low points forecast it; else Over, on the days whose lowest use was at or
     *   above the threshold.
     * - Tight: an hourly RAM or disk space peak within tight_within_points of its threshold, a waiting (PSI) or load per
     *   vCPU peak at its line, on at least tight_min_days days; on how many days and the hour of day it was tight most
     *   often.
     * - Unused: the 95th percentile of the hourly peaks stays under unused_below.
     *
     * @param  array<int, Settings>  $servers  by id
     * @return array<int, list<ServerVerdictData>> by id
     */
    public function verdicts(array $servers, CarbonImmutable $now): array
    {
        $byServer = [];
        foreach ($this->days(array_keys($servers), $now) as $day) {
            $byServer[$day->server_id][] = $day;
        }
        $out = [];
        foreach ($servers as $id => $server) {
            $out[$id] = $this->verdictsOf($byServer[$id] ?? [], $server['thresholds'], $server['ignored']);
        }

        return $out;
    }

    /**
     * The ids of every server with a verdict of the filter: `tight` any but Unused, `unused` an Unused one.
     *
     * @return list<int>
     */
    public function withVerdict(string $filter, CarbonImmutable $now): array
    {
        $servers = [];
        $all = Server::query();
        $all->getQuery()->orderBy('id');
        foreach ($all->get(['id', 'settings']) as $server) {
            $servers[$server->id] = ['thresholds' => ServerThresholdsData::of($server->settings), 'ignored' => $server->settings['ignored_mounts'] ?? []];
        }
        $matching = array_filter($this->verdicts($servers, $now), static fn (array $verdicts): bool => array_any($verdicts,
            static fn (ServerVerdictData $verdict): bool => ($verdict->kind === ServerVerdictKind::Unused) === ($filter === 'unused')));

        return array_keys($matching);
    }

    /**
     * @param  list<object{day: string, samples: int, pressure_samples: int, cpu_short: int, memory_short: int, io_short: int, load_over: int, memory_over: int, hours: string, disk_lows: string, disk_samples: string}>  $days
     * @param  list<string>  $ignored
     * @return list<ServerVerdictData>
     */
    private function verdictsOf(array $days, ServerThresholdsData $thresholds, array $ignored): array
    {
        if ($days === []) {
            return [];
        }
        $of = count($days);
        $hours = array_merge(...array_map($this->hours(...), $days));
        $sum = static fn (string $count): int => array_sum(array_column($days, $count));
        $share = static fn (int $part, int $whole): ?float => $whole === 0 ? null : 100 * $part / $whole;
        $samples = $sum('samples');
        $psiSamples = $sum('pressure_samples');
        $psi = $psiSamples > 0;
        $margin = config()->float('servers.verdicts.tight_within_points');
        $line = self::waitingLine();
        $covered = config()->float('servers.verdicts.day_coverage_percent') / 100 * 86400 / config()->integer('servers.interval_seconds');
        $unused = static fn (string $resource): float => config()->float('servers.verdicts.unused_below.'.$resource);
        $verdicts = [
            $this->verdict(ServerResource::Cpu, null, $of, $psi ? $share($sum('cpu_short'), $psiSamples) : $share($sum('load_over'), $samples), $hours,
                static fn (array $hour): bool => $psi ? ($hour['cpu_some'] ?? 0.0) >= $line : ($hour['load'] ?? 0.0) >= $thresholds->load_per_core,
                static fn (array $hour): ?float => $hour['cpu'], $unused('cpu')),
            $this->verdict(ServerResource::Memory, null, $of, $psi ? $share($sum('memory_short'), $psiSamples) : $share($sum('memory_over'), $samples), $hours,
                static fn (array $hour): bool => ($hour['memory'] ?? 0.0) >= $thresholds->memory_percent - $margin || ($psi && ($hour['memory_some'] ?? 0.0) >= $line),
                static fn (array $hour): ?float => $hour['memory'], $unused('memory')),
        ];
        if ($psi) {
            $verdicts[] = $this->verdict(ServerResource::Io, null, $of, $share($sum('io_short'), $psiSamples), $hours,
                static fn (array $hour): bool => ($hour['io_some'] ?? 0.0) >= $line, static fn (array $hour): ?float => $hour['io_some'], $unused('io'));
        }
        /** @var array<string, float> $newest */
        $newest = json_decode($days[$of - 1]->disk_lows, true, flags: JSON_THROW_ON_ERROR);
        foreach (array_diff(array_keys($newest), $ignored) as $mount) {
            $limit = array_find($thresholds->mounts, static fn (array $custom): bool => $custom['mount'] === $mount)['percent'] ?? $thresholds->disk_percent;
            $lows = [];
            $over = 0;
            foreach ($days as $day) {
                /** @var array<string, float> $dayLows */
                $dayLows = json_decode($day->disk_lows, true, flags: JSON_THROW_ON_ERROR);
                /** @var array<string, int> $daySamples */
                $daySamples = json_decode($day->disk_samples, true, flags: JSON_THROW_ON_ERROR);
                if (isset($dayLows[$mount])) {
                    $lows[] = ['at' => $day->day, 'used' => $dayLows[$mount]];
                    // Over all day only on a day this mount's samples cover: an install day, an outage or a disk mounted
                    // late in the day says nothing about the rest of it.
                    $over += $dayLows[$mount] >= $limit && ($daySamples[$mount] ?? 0) >= $covered ? 1 : 0;
                }
            }
            $fullIn = $this->fullInDays($lows);
            $verdicts[] = match (true) {
                $fullIn !== null => new ServerVerdictData(ServerResource::Disk, $mount, ServerVerdictKind::FullIn, $of, null, $fullIn, null),
                $over > 0 => new ServerVerdictData(ServerResource::Disk, $mount, ServerVerdictKind::Over, $of, null, $over, null),
                default => $this->verdict(ServerResource::Disk, $mount, $of, null, $hours, static fn (array $hour): bool => ($hour['disks'][$mount] ?? 0.0) >= $limit - $margin,
                    static fn (array $hour): ?float => $hour['disks'][$mount] ?? null, $unused('disk')),
            };
        }

        return array_values(array_filter($verdicts));
    }

    /**
     * @param  list<Hour>  $hours
     * @param  callable(Hour): bool  $tight
     * @param  callable(Hour): (float|null)  $usage
     */
    private function verdict(ServerResource $resource, ?string $mount, int $of, ?float $shortShare, array $hours, callable $tight, callable $usage, float $unusedBelow): ?ServerVerdictData
    {
        if ($shortShare !== null && $shortShare >= config()->float('servers.verdicts.short_share_percent')) {
            return new ServerVerdictData($resource, $mount, ServerVerdictKind::Short, $of, (int) round($shortShare), null, null);
        }
        $tightHours = array_values(array_filter($hours, $tight));
        $tightDays = count(array_unique(array_map(static fn (array $hour): string => substr($hour['at'], 0, 10), $tightHours)));
        if ($tightDays > 0 && $tightDays >= config()->integer('servers.verdicts.tight_min_days')) {
            // The hour of day that was tight most often, earlier hours first on a tie; its newest instance.
            $byHour = [];
            foreach ($tightHours as $hour) {
                $byHour[(int) substr($hour['at'], 11, 2)][] = $hour['at'];
            }
            ksort($byHour);
            $often = max(0, ...array_map(count(...), $byHour));
            $at = array_find($byHour, static fn (array $instances): bool => count($instances) === $often);

            return new ServerVerdictData($resource, $mount, ServerVerdictKind::Tight, $of, null, $tightDays, $at === null ? null : $at[count($at) - 1]);
        }
        $peaks = array_values(array_filter(array_map($usage, $hours), static fn (?float $peak): bool => $peak !== null));
        sort($peaks);
        if ($peaks !== [] && $peaks[(int) floor(0.95 * (count($peaks) - 1))] < $unusedBelow) {
            return new ServerVerdictData($resource, $mount, ServerVerdictKind::Unused, $of, null, null, null);
        }

        return null;
    }

    /**
     * The server page's charts: 24 hours of 5-minute peaks from the samples, or 7 or 14 days of hourly peaks from the
     * rolled-up days plus today so far, without the ignored mounts. With the daily low points per mount of the shown days.
     *
     * @return History
     */
    public function history(ServerRowData $row, string $range, CarbonImmutable $now): array
    {
        $step = self::Ranges[$range];
        if ($range === '24h') {
            $hours = $this->buckets($row->id, $now->subDay(), $now, $step);
            $lows = [];
        } else {
            $days = $range === '7d' ? 7 : 14;
            $since = $now->subDays($days);
            $rolled = $this->days([$row->id], $now, $days);
            $today = $now->utc()->startOfDay();
            $hours = array_values(array_filter([...array_merge(...array_map($this->hours(...), $rolled)), ...$this->daily->day($row->id, $row->thresholds, $today, $now)['hours']],
                static fn (array $hour): bool => CarbonImmutable::parse($hour['at'])->greaterThanOrEqualTo($since->startOfHour())));
            $lows = [];
            foreach ($rolled as $day) {
                /** @var array<string, float> $mounts */
                $mounts = json_decode($day->disk_lows, true, flags: JSON_THROW_ON_ERROR);
                foreach ($mounts as $mount => $used) {
                    if (! in_array($mount, $row->ignored_mounts, true)) {
                        $lows[$mount][] = ['at' => CarbonImmutable::parse($day->day, 'UTC')->toIso8601String(), 'used' => $used];
                    }
                }
            }
        }
        $points = array_map(static fn (array $hour): array => [...$hour,
            'disks' => array_diff_key($hour['disks'], array_flip($row->ignored_mounts))], $hours);
        $psi = array_any($points, static fn (array $point): bool => $point['cpu_some'] !== null || $point['memory_some'] !== null || $point['io_some'] !== null);

        return ['range' => $range, 'step_seconds' => $step, 'psi' => $psi, 'points' => $points, 'lows' => $lows];
    }

    /**
     * The peaks of each $step seconds of the raw samples since $since.
     *
     * @return list<Point>
     */
    private function buckets(int $serverId, CarbonImmutable $since, CarbonImmutable $now, int $step): array
    {
        $bucket = 'to_timestamp(floor(extract(epoch FROM observed_at) / ?) * ?)';
        $range = [$serverId, self::ts($since), self::ts($now)];
        /** @var list<object{bucket: string, cpu: float|null, load: float|null, memory: float|null, cpu_some: float|null, memory_some: float|null, io_some: float|null}> $values */
        $values = DB::select("SELECT {$bucket} AS bucket, max(cpu) AS cpu, max(load) AS load, max(memory) AS memory, max(cpu_some) AS cpu_some,
                max(memory_some) AS memory_some, max(io_some) AS io_some
            FROM (SELECT s.observed_at, ".self::Values.' FROM server_samples s WHERE s.server_id = ? AND s.observed_at > ? AND s.observed_at <= ?) v
            GROUP BY 1 ORDER BY 1', [$step, $step, ...$range]);
        /** @var list<object{bucket: string, mount: string, used: float|null}> $disks */
        $disks = DB::select("SELECT {$bucket} AS bucket, d.key AS mount, max(d.value::float8) AS used
            FROM (SELECT observed_at, disk_used FROM server_samples s WHERE s.server_id = ? AND s.observed_at > ? AND s.observed_at <= ?) s
            CROSS JOIN LATERAL jsonb_each_text(s.disk_used) d GROUP BY 1, 2", [$step, $step, ...$range]);
        $used = [];
        foreach ($disks as $disk) {
            if ($disk->used !== null) {
                $used[$disk->bucket][$disk->mount] = round($disk->used, 2);
            }
        }

        return array_map(static fn (object $value): array => ['at' => CarbonImmutable::parse($value->bucket)->utc()->toIso8601String(), 'cpu' => self::round($value->cpu),
            'load' => self::round($value->load), 'memory' => self::round($value->memory), 'cpu_some' => self::round($value->cpu_some),
            'memory_some' => self::round($value->memory_some), 'io_some' => self::round($value->io_some), 'disks' => $used[$value->bucket] ?? []], $values);
    }

    /**
     * The hourly peaks of a rolled-up day, as ServerDailyStats wrote them.
     *
     * @param  object{hours: string}  $day
     * @return list<Hour>
     */
    private function hours(object $day): array
    {
        /** @var list<Hour> */
        return json_decode($day->hours, true, flags: JSON_THROW_ON_ERROR);
    }

    private static function waitingLine(): float
    {
        return config()->float('servers.verdicts.waiting_percent');
    }

    private static function round(?float $value, int $precision = 2): ?float
    {
        return $value === null ? null : round($value, $precision);
    }

    private static function ts(CarbonImmutable $at): string
    {
        return $at->utc()->format('Y-m-d H:i:s.uP');
    }
}
