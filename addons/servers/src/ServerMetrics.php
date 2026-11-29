<?php

declare(strict_types=1);

namespace Heptapod\Addons\Servers;

use Carbon\CarbonImmutable;
use Heptapod\Addons\Servers\Data\ServerMetricsData;
use Heptapod\Addons\Servers\Data\ServerRowData;
use Heptapod\Addons\Servers\Data\ServerThresholdsData;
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
     * Per sample of server_samples `s`: CPU %, load per vCPU, RAM used % and the pressure shares the agent sent, null
     * where it sent none (no PSI, an older agent, the first read after an agent start).
     */
    public const string Values = "(s.metrics->'cpu'->>'used_percent')::float8 AS cpu,
        (s.metrics->'load'->>'5')::float8 / nullif((s.metrics->'cpu'->>'cores')::float8, 0) AS load,
        100 - 100 * (s.metrics->'memory'->>'available_bytes')::float8 / nullif((s.metrics->'memory'->>'total_bytes')::float8, 0) AS memory,
        (s.metrics->'pressure'->'cpu'->>'some')::float8 AS cpu_some, (s.metrics->'pressure'->'memory'->>'some')::float8 AS memory_some,
        (s.metrics->'pressure'->'io'->>'some')::float8 AS io_some";

    /** The used percent of a sample's filesystem `f`. */
    public const string DiskUsed = "100 - 100 * (f->>'free_bytes')::float8 / nullif((f->>'total_bytes')::float8, 0)";

    /** The detail chart ranges and their step; 7 and 14 days read the hourly peaks of the rolled-up days. */
    public const array Ranges = ['24h' => 300, '7d' => 3600, '14d' => 3600];

    private const int SeriesBuckets = 48;

    public function __construct(private ServerDailyStats $daily) {}

    /**
     * The numbers of the list's Waiting and RAM columns over the last 24 hours, as a lateral subquery of a query whose
     * servers are `servers`: the average waited share (the largest of the three per sample, over the samples with PSI)
     * and per resource, the share of those samples over the waiting line, the share of all samples whose load per vCPU is
     * at or above the server's threshold, and the RAM peak. The list sorts by exactly what summaries() shows.
     */
    public static function lastDay(CarbonImmutable $now): Builder
    {
        $waiting = 'greatest(cpu_some, memory_some, io_some)';

        return DB::query()->fromRaw('(SELECT '.self::Values.' FROM server_samples s WHERE s.server_id = servers.id AND s.observed_at > ?) v', [self::ts($now->subDay())])
            ->selectRaw("avg({$waiting}) AS waiting_share, avg(cpu_some) AS cpu_waiting, avg(memory_some) AS memory_waiting, avg(io_some) AS io_waiting,
                100 * avg(({$waiting} >= ?)::int)::float8 AS waiting_over_share,
                100 * avg((load >= coalesce((servers.settings->>'load_per_core')::float8, ?))::int)::float8 AS load_busy_share, max(memory) AS memory_peak",
                [self::waitingLine(), config()->float('servers.thresholds.load.per_core')]);
    }

    /**
     * The 24 hours of the shown servers that have reported: lastDay()'s numbers, 48 half-hour peaks, per shown mount the
     * 24-hour peak, the held level and the forecast, and RAM's held level. Five queries for the whole page.
     *
     * @param  list<ServerRowData>  $rows
     * @return list<ServerMetricsData> in the order of $rows
     */
    public function summaries(array $rows, CarbonImmutable $now): array
    {
        $rows = array_values(array_filter($rows, static fn (ServerRowData $row): bool => $row->values !== null));
        if ($rows === []) {
            return [];
        }
        $ids = '{'.implode(',', array_map(static fn (ServerRowData $row): int => $row->id, $rows)).'}';
        $since = self::ts($now->subDay());
        $lastDay = DB::table('servers')->whereRaw('servers.id = ANY(?::bigint[])', [$ids])->leftJoinLateral(self::lastDay($now), 'day')->select(['servers.id', 'day.*']);
        /** @var list<object{id: int, waiting_share: float|null, cpu_waiting: float|null, memory_waiting: float|null, io_waiting: float|null, waiting_over_share: float|null, load_busy_share: float|null, memory_peak: float|null}> $lastDays */
        $lastDays = DB::select($lastDay->toSql(), $lastDay->getBindings());
        $days = array_column($lastDays, null, 'id');
        $series = [];
        /** @var list<object{server_id: int, bucket: int, waiting: float|null, load: float|null}> $buckets */
        $buckets = DB::select('SELECT server_id, least(floor(extract(epoch FROM observed_at - ?::timestamptz) / ?)::int, ?) AS bucket,
                max(greatest(cpu_some, memory_some, io_some)) AS waiting, max(load) AS load
            FROM (SELECT s.server_id, s.observed_at, '.self::Values.' FROM server_samples s WHERE s.server_id = ANY(?::bigint[]) AND s.observed_at > ?) v
            GROUP BY 1, 2', [$since, 86400 / self::SeriesBuckets, self::SeriesBuckets - 1, $ids, $since]);
        foreach ($buckets as $bucket) {
            $series[$bucket->server_id][$bucket->bucket] = ['waiting' => self::round($bucket->waiting), 'load' => self::round($bucket->load)];
        }
        $peaks = [];
        /** @var list<object{server_id: int, mount: string, peak: float|null}> $mounts */
        $mounts = DB::select("SELECT s.server_id, f->>'mount' AS mount, max(".self::DiskUsed.") AS peak
            FROM server_samples s CROSS JOIN LATERAL jsonb_array_elements(s.metrics->'filesystems') f
            WHERE s.server_id = ANY(?::bigint[]) AND s.observed_at > ? GROUP BY 1, 2", [$ids, $since]);
        foreach ($mounts as $mount) {
            $peaks[$mount->server_id][$mount->mount] = self::round($mount->peak, 1);
        }
        $held = $this->held($rows, $ids);
        $lows = $this->dailyLows(array_map(static fn (ServerRowData $row): int => $row->id, $rows), $now);
        $short = config()->float('servers.verdicts.short_share_percent');
        $out = [];
        foreach ($rows as $row) {
            $day = $days[$row->id];
            $psi = $day->waiting_share !== null;
            $causes = array_filter(['cpu' => $day->cpu_waiting, 'memory' => $day->memory_waiting, 'io' => $day->io_waiting], static fn (?float $share): bool => $share !== null);
            arsort($causes);
            $cause = array_key_first($causes);
            $disks = [];
            foreach ($row->values->filesystems ?? [] as $filesystem) {
                $mount = $filesystem['mount'];
                $disks[] = ['mount' => $mount, 'peak' => $peaks[$row->id][$mount] ?? null, 'held' => $held[$row->id]['disks'][$mount] ?? null,
                    'full_in_days' => self::fullInDays($lows[$row->id][$mount] ?? [])];
            }
            $out[] = new ServerMetricsData($row->id, $psi, self::round($day->waiting_share), $cause === null ? null : ServerResource::from($cause), self::waitingLine(),
                self::round($day->load_busy_share, 1), (($psi ? $day->waiting_over_share : $day->load_busy_share) ?? 0.0) >= $short,
                array_map(static fn (int $bucket): array => $series[$row->id][$bucket] ?? ['waiting' => null, 'load' => null], range(0, self::SeriesBuckets - 1)),
                self::round($day->memory_peak, 1), $held[$row->id]['memory'] ?? null, $disks);
        }

        return $out;
    }

    /**
     * The level each alert compares, per shown server: the lowest value over the alert's duration up to the server's
     * newest sample (EvaluateServerIssues opens once every sample of the duration is at or above the threshold). RAM,
     * and disk per mount with its own duration.
     *
     * @param  list<ServerRowData>  $rows
     * @return array<int, array{memory?: float|null, disks?: array<string, float>}>
     */
    private function held(array $rows, string $ids): array
    {
        $longest = max(0, ...array_map(static fn (ServerRowData $row): int => max($row->thresholds->memory_minutes, $row->thresholds->disk_minutes,
            ...array_column($row->thresholds->mounts, 'minutes')), $rows));
        /** @var list<object{server_id: int, age: float, memory: float|null, filesystems: string}> $samples */
        $samples = DB::select('SELECT s.server_id, extract(epoch FROM newest.at - s.observed_at) / 60 AS age, '.self::Values.", s.metrics->'filesystems' AS filesystems
            FROM servers sv CROSS JOIN LATERAL (SELECT max(observed_at) AS at FROM server_samples WHERE server_id = sv.id) newest
            JOIN server_samples s ON s.server_id = sv.id AND s.observed_at >= newest.at - make_interval(mins => ?)
            WHERE sv.id = ANY(?::bigint[])", [$longest, $ids]);
        $thresholds = [];
        foreach ($rows as $row) {
            $thresholds[$row->id] = $row->thresholds;
        }
        $held = [];
        foreach ($samples as $sample) {
            $t = $thresholds[$sample->server_id];
            if ($sample->age <= $t->memory_minutes && $sample->memory !== null) {
                $held[$sample->server_id]['memory'] = self::round(min($held[$sample->server_id]['memory'] ?? 100.0, $sample->memory), 1);
            }
            /** @var list<array{mount: string, total_bytes: int, free_bytes: int}> $filesystems */
            $filesystems = json_decode($sample->filesystems, true, flags: JSON_THROW_ON_ERROR);
            foreach ($filesystems as $filesystem) {
                $mount = $filesystem['mount'];
                $minutes = array_find($t->mounts, static fn (array $custom): bool => $custom['mount'] === $mount)['minutes'] ?? $t->disk_minutes;
                if ($sample->age <= $minutes && $filesystem['total_bytes'] > 0) {
                    $used = 100 - 100 * $filesystem['free_bytes'] / $filesystem['total_bytes'];
                    $held[$sample->server_id]['disks'][$mount] = round(min($held[$sample->server_id]['disks'][$mount] ?? 100.0, $used), 1);
                }
            }
        }

        return $held;
    }

    /**
     * The lowest disk use per rolled-up day, per server and mount, oldest first.
     *
     * @param  list<int>  $ids
     * @return array<int, array<string, list<array{at: string, used: float}>>>
     */
    private function dailyLows(array $ids, CarbonImmutable $now): array
    {
        $lows = [];
        foreach ($this->days($ids, $now) as $day) {
            /** @var array<string, float> $mounts */
            $mounts = json_decode($day->disk_lows, true, flags: JSON_THROW_ON_ERROR);
            foreach ($mounts as $mount => $used) {
                $lows[$day->server_id][$mount][] = ['at' => CarbonImmutable::parse($day->day, 'UTC')->toIso8601String(), 'used' => $used];
            }
        }

        return $lows;
    }

    /**
     * The rolled-up days of the retention window with samples, per server oldest first: one index range per server.
     *
     * @param  list<int>  $ids
     * @return list<object{server_id: int, day: string, samples: int, pressure_samples: int, cpu_short: int, memory_short: int, io_short: int, load_over: int, memory_over: int, hours: string, disk_lows: string}>
     */
    private function days(array $ids, CarbonImmutable $now, ?int $lastDays = null): array
    {
        $today = $now->utc()->startOfDay();
        if ($ids === []) {
            return [];
        }

        /** @var list<object{server_id: int, day: string, samples: int, pressure_samples: int, cpu_short: int, memory_short: int, io_short: int, load_over: int, memory_over: int, hours: string, disk_lows: string}> */
        return DB::select('SELECT * FROM server_daily_stats WHERE server_id = ANY(?::bigint[]) AND samples > 0 AND day >= ? AND day < ? ORDER BY server_id, day',
            ['{'.implode(',', $ids).'}', $today->subDays($lastDays ?? config()->integer('servers.retention_days'))->toDateString(), $today->toDateString()]);
    }

    /**
     * Days until 100 % at the slope of the daily low points (least squares), once forecast_min_days of them show growth
     * and it is at most forecast_max_days away; null otherwise.
     *
     * @param  list<array{at: string, used: float}>  $lows  one per day, oldest first
     */
    private static function fullInDays(array $lows): ?int
    {
        $n = count($lows);
        if ($n < config()->integer('servers.verdicts.forecast_min_days')) {
            return null;
        }
        $used = array_column($lows, 'used');
        $meanX = ($n - 1) / 2;
        $meanY = array_sum($used) / $n;
        $num = 0.0;
        $den = 0.0;
        foreach ($used as $x => $y) {
            $num += ($x - $meanX) * ($y - $meanY);
            $den += ($x - $meanX) ** 2;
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
     * - Tight: an hourly peak within tight_within_points of the line (load per vCPU: at its threshold), on how many days
     *   and the hour of day it was tight most often.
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
     * @param  list<object{day: string, samples: int, pressure_samples: int, cpu_short: int, memory_short: int, io_short: int, load_over: int, memory_over: int, hours: string, disk_lows: string}>  $days
     * @param  list<string>  $ignored
     * @return list<ServerVerdictData>
     */
    private function verdictsOf(array $days, ServerThresholdsData $thresholds, array $ignored): array
    {
        if ($days === []) {
            return [];
        }
        $of = count($days);
        $hours = array_merge(...array_map(self::hours(...), $days));
        $sum = static fn (string $count): int => array_sum(array_column($days, $count));
        $share = static fn (int $part, int $whole): ?float => $whole === 0 ? null : 100 * $part / $whole;
        $samples = $sum('samples');
        $psiSamples = $sum('pressure_samples');
        $psi = $psiSamples > 0;
        $margin = config()->float('servers.verdicts.tight_within_points');
        $near = self::waitingLine() - $margin;
        $unused = static fn (string $resource): float => config()->float('servers.verdicts.unused_below.'.$resource);
        $verdicts = [
            $this->verdict(ServerResource::Cpu, null, $of, $psi ? $share($sum('cpu_short'), $psiSamples) : $share($sum('load_over'), $samples), $hours,
                static fn (array $hour): bool => $psi ? ($hour['cpu_some'] ?? 0.0) >= $near : ($hour['load'] ?? 0.0) >= $thresholds->load_per_core,
                static fn (array $hour): ?float => $hour['cpu'], $unused('cpu')),
            $this->verdict(ServerResource::Memory, null, $of, $psi ? $share($sum('memory_short'), $psiSamples) : $share($sum('memory_over'), $samples), $hours,
                static fn (array $hour): bool => ($hour['memory'] ?? 0.0) >= $thresholds->memory_percent - $margin || ($psi && ($hour['memory_some'] ?? 0.0) >= $near),
                static fn (array $hour): ?float => $hour['memory'], $unused('memory')),
        ];
        if ($psi) {
            $verdicts[] = $this->verdict(ServerResource::Io, null, $of, $share($sum('io_short'), $psiSamples), $hours,
                static fn (array $hour): bool => ($hour['io_some'] ?? 0.0) >= $near, static fn (array $hour): ?float => $hour['io_some'], $unused('io'));
        }
        /** @var array<string, float> $newest */
        $newest = json_decode($days[$of - 1]->disk_lows, true, flags: JSON_THROW_ON_ERROR);
        foreach (array_diff(array_keys($newest), $ignored) as $mount) {
            $limit = array_find($thresholds->mounts, static fn (array $custom): bool => $custom['mount'] === $mount)['percent'] ?? $thresholds->disk_percent;
            $lows = [];
            foreach ($days as $day) {
                /** @var array<string, float> $dayLows */
                $dayLows = json_decode($day->disk_lows, true, flags: JSON_THROW_ON_ERROR);
                if (isset($dayLows[$mount])) {
                    $lows[] = ['at' => $day->day, 'used' => $dayLows[$mount]];
                }
            }
            $fullIn = self::fullInDays($lows);
            $over = count(array_filter($lows, static fn (array $low): bool => $low['used'] >= $limit));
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
        if ($tightHours !== []) {
            // The hour of day that was tight most often, earlier hours first on a tie; its newest instance.
            $byHour = [];
            foreach ($tightHours as $hour) {
                $byHour[(int) substr($hour['at'], 11, 2)][] = $hour['at'];
            }
            ksort($byHour);
            $often = max(array_map(count(...), $byHour));
            $at = array_find($byHour, static fn (array $instances): bool => count($instances) === $often);

            return new ServerVerdictData($resource, $mount, ServerVerdictKind::Tight, $of, null,
                count(array_unique(array_map(static fn (array $hour): string => substr($hour['at'], 0, 10), $tightHours))), $at === null ? null : $at[count($at) - 1]);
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
            $hours = array_values(array_filter([...array_merge(...array_map(self::hours(...), $rolled)), ...$this->daily->day($row->id, $row->thresholds, $today, $now)['hours']],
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
        $disks = DB::select("SELECT {$bucket} AS bucket, f->>'mount' AS mount, max(".self::DiskUsed.") AS used
            FROM (SELECT observed_at, metrics FROM server_samples s WHERE s.server_id = ? AND s.observed_at > ? AND s.observed_at <= ?) s
            CROSS JOIN LATERAL jsonb_array_elements(s.metrics->'filesystems') f GROUP BY 1, 2", [$step, $step, ...$range]);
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
    private static function hours(object $day): array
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
