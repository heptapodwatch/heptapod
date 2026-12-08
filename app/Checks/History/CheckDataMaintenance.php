<?php

declare(strict_types=1);

namespace Heptapod\Checks\History;

use Carbon\CarbonImmutable;
use Closure;
use Heptapod\SystemHealth\CheckDataMaintenanceRecord;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final readonly class CheckDataMaintenance
{
    /**
     * Upper bound of check runs one rollup statement reads. Expanding metrics with jsonb_each per row costs
     * backend memory that PostgreSQL only frees at statement end (about 280 bytes per JSON leaf), so a whole
     * window in one statement grows with volume until the backend is OOM-killed. A single (check, bucket)
     * group is never split, because its p95 needs every sample.
     */
    private const int RunsPerRollupStatement = 5000;

    /**
     * Daily run partitions exist from yesterday to this many days ahead. Inserts outside every partition fail, so maintenance
     * may fail for this long before results are lost; maintenance_failed opens after two failed runs or three hours.
     */
    public const int PartitionDaysAhead = 7;

    /**
     * Longest wait for the partition change's lock on check_runs. A queued ACCESS EXCLUSIVE request blocks every later query on
     * the table, so behind a long reader (a backup's pg_dump) the change gives up and the next hourly run retries it.
     */
    private const string PartitionLockTimeout = '3s';

    public function __construct(private AddonHistoryRetention $addonHistory, private AttemptHistoryProjection $history, private CheckDataMaintenanceRecord $record, private HistoryRetention $retention) {}

    /** @return list<array{partition: string, missing_buckets: int, command: string}> */
    public function maintain(CarbonImmutable $at, ?CarbonImmutable $from = null, ?CarbonImmutable $until = null): array
    {
        $policy = RetentionPolicy::fromConfig();
        if ((! $from instanceof CarbonImmutable) !== (! $until instanceof CarbonImmutable) || ($from instanceof CarbonImmutable && $until instanceof CarbonImmutable && $from->greaterThanOrEqualTo($until))) {
            throw new InvalidArgumentException('Manual recomputation requires both bounds of a nonempty ordered window.');
        }

        // Partition creation commits before raw scans. The outcome is recorded before the unlock, so overlapping runs count
        // consecutive failures in run order.
        return $this->exclusively(function () use ($at, $from, $until, $policy): array {
            $started = hrtime(true);
            try {
                $skipped = $this->maintainLocked($at, $from, $until, $policy);
            } catch (Throwable $exception) {
                $failures = $this->record->recordFailure($at);
                Log::error('Check data maintenance failed.', ['consecutive_failures' => $failures, 'exception' => $exception->getMessage()]);

                throw $exception;
            }
            $this->record->recordSuccess($at, (hrtime(true) - $started) / 1e9);

            return $skipped;
        });
    }

    /**
     * Runs $work under the session lock that serializes maintenance with the edits of stored runs, so a rollup never
     * aggregates a run while it changes.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function exclusively(Closure $work): mixed
    {
        DB::select('SELECT pg_advisory_lock(73410201)');
        try {
            return $work();
        } finally {
            DB::select('SELECT pg_advisory_unlock(73410201)');
        }
    }

    /** Recomputes one check's hourly and daily rollups of the buckets a stored run ended in, after an edit under exclusively(). */
    public function recomputeRunBuckets(int $checkId, CarbonImmutable $endedAt, CarbonImmutable $at): void
    {
        foreach (['hourly' => 'hour', 'daily' => 'day'] as $period => $unit) {
            $bucket = $endedAt->utc()->startOf($unit);
            $this->rollupChecks($period, $unit, $at, $bucket, $bucket->add(1, $unit), [$checkId]);
        }
    }

    /** @return list<array{partition: string, missing_buckets: int, command: string}> */
    private function maintainLocked(CarbonImmutable $at, ?CarbonImmutable $from, ?CarbonImmutable $until, RetentionPolicy $policy): array
    {
        // First, so that no later step's failure keeps the partitions new runs need from being created.
        $partitions = $this->partitions();
        $today = $at->utc()->startOfDay();
        $created = [];
        $partitionLockMissed = false;
        for ($day = $today->subDay(); $day->lessThanOrEqualTo($today->addDays(self::PartitionDaysAhead)); $day = $day->addDay()) {
            // Daily partitions start where existing ones (monthly ones of earlier releases) end; those expire on their own.
            if (! array_any($partitions, static fn (array $partition): bool => $partition['start']->lessThanOrEqualTo($day) && $partition['end']->greaterThan($day))) {
                $name = 'check_runs_'.$day->format('Y_m_d');
                if ($this->withPartitionLock(static fn (): bool => DB::statement("CREATE TABLE IF NOT EXISTS {$name} PARTITION OF check_runs FOR VALUES FROM ('{$day->toIso8601String()}') TO ('{$day->addDay()->toIso8601String()}')")) === null) {
                    $partitionLockMissed = true;

                    break;
                }
                $created[] = $name;
            }
        }
        if ($created !== []) {
            $partitions = $this->partitions();
            $missing = array_diff($created, array_column($partitions, 'name'));
            if ($missing !== []) {
                throw new RuntimeException('Required tables are not check_runs partitions: '.implode(', ', $missing));
            }
        }

        do {
            $deletedAttempts = DB::transaction(function () use ($at, $policy): int {
                // Backfill and retention acquire overlapping attempt rows in ascending ID order.
                $expiredAttempts = DB::table('check_run_attempts')->where('requested_at', '<', $at->utc()->subDays($policy->attemptDays))
                    ->orderBy('id')->limit(1000)->lockForUpdate()->pluck('id')->all();

                return $expiredAttempts === [] ? 0 : DB::table('check_run_attempts')->whereIn('id', $expiredAttempts)->delete();
            }, 3);
        } while ($deletedAttempts === 1000);
        do {
            $deletedResponseBuckets = DB::affectingStatement(<<<'SQL'
                DELETE FROM list_response_buckets WHERE (check_id, bucket_start) IN (
                    SELECT check_id, bucket_start FROM list_response_buckets
                    WHERE bucket_start < ? ORDER BY bucket_start LIMIT 10000
                )
                SQL, [$at->utc()->subDays(2)->format('Y-m-d H:i:s.uP')]);
        } while ($deletedResponseBuckets === 10000);

        $retentionDays = $policy->rawDays;
        $cutoff = $at->utc()->subDays($retentionDays);
        $closed = [];
        $expired = [];
        foreach ($partitions as $partition) {
            if ($partition['end']->lessThanOrEqualTo($cutoff)) {
                $expired[] = $partition;
            } elseif ($partition['end']->addMinutes(10)->lessThanOrEqualTo($at)) {
                $closed[] = $partition;
            }
        }

        // Accepted attempts arrive within the 390-second lease budget. A closed partition is proven final after that margin
        // and proven again later, so an outage or a later edit is still rolled up. Every partition ends at a UTC midnight, and
        // the closed, unexpired ones end within the last R = retention days, so they have distinct end-day numbers mod R. A
        // run proves the one whose end-day number matches the hour mod R, so hourly runs prove every closed partition at least
        // once in any R consecutive hours, daily or monthly, however partitions close or expire, at one partition per run.
        // Every partition about to be dropped is rolled up here too. Each rollup statement commits on its own, so a failure
        // keeps earlier buckets; it must not stop retention below.
        $rollupFailure = null;
        try {
            $rotation = array_filter($closed, static fn (array $partition): bool => intdiv($partition['end']->getTimestamp(), 86400) % $retentionDays
                === intdiv($at->getTimestamp(), 3600) % $retentionDays);
            foreach ([...$expired, ...$rotation] as $partition) {
                if ($this->unfinalisedBuckets($partition['start'], $partition['end']) > 0) {
                    foreach (['hourly' => 'hour', 'daily' => 'day'] as $period => $unit) {
                        $this->rollup($period, $unit, $at, $partition['start'], $partition['end']);
                    }
                }
            }
            foreach (['hourly' => 'hour', 'daily' => 'day'] as $period => $unit) {
                $windowStart = $from ?? ($period === 'hourly' ? $at->subHours(3) : $at->subDay());
                $windowEnd = $until ?? $at->addMicrosecond();
                $start = $period === 'hourly' ? $windowStart->utc()->startOfHour() : $windowStart->utc()->startOfDay();
                $end = $period === 'hourly' ? $windowEnd->utc()->startOfHour() : $windowEnd->utc()->startOfDay();
                if ($end->lessThan($windowEnd)) {
                    $end = $period === 'hourly' ? $end->addHour() : $end->addDay();
                }
                $this->rollup($period, $unit, $at, $start, $end);
            }
        } catch (Throwable $exception) {
            $rollupFailure = $exception;
            Log::error('Check run rollup computation failed before retention.', ['exception' => $exception]);
        }

        $skipped = [];
        $dropped = [];
        foreach ($expired as $partition) {
            // The proof that authorizes the drop runs here, after every rollup and backfill above. The only edit of stored runs
            // (heptapod:reclassify-links) holds the maintenance lock and rolls its buckets up again, so none slips in after it.
            $missing = $this->unfinalisedBuckets($partition['start'], $partition['end']);
            if ($missing > 0) {
                $skipped[] = ['partition' => $partition['name'], 'missing_buckets' => $missing,
                    'command' => 'docker compose exec app php artisan heptapod:maintain-check-data --recompute-range='.$partition['start']->toIso8601String().','.$partition['end']->toIso8601String()];

                continue;
            }
            // An expired partition receives no more runs, so its checks can be read before the lock.
            /** @var list<object{check_id: int}> $affectedChecks */
            $affectedChecks = DB::select('SELECT DISTINCT check_id FROM '.$partition['qualified_name'].' ORDER BY check_id');
            $dropped[$partition['name']] = $this->withPartitionLock(function () use ($partition, $affectedChecks): bool {
                // Fence only the physical predecessor change and set-based projection repair.
                DB::statement('LOCK TABLE check_runs IN ACCESS EXCLUSIVE MODE');
                DB::statement('DROP TABLE '.$partition['qualified_name']);
                $this->history->repairAfterPruning(array_column($affectedChecks, 'check_id'), $partition['start'], $partition['end']);

                return true;
            }) ?? false;
            $partitionLockMissed = $partitionLockMissed || ! $dropped[$partition['name']];
        }
        // Addon history goes with its raw partition: up to the last day boundary on or before the cutoff, never past a raw
        // partition that is still retained. Pruning only after the drops means a failed drop keeps its partition's addon
        // history; a failed prune is repeated by every later run.
        $retained = array_values(array_filter($partitions, static fn (array $partition): bool => ! ($dropped[$partition['name']] ?? false)));
        $this->addonHistory->prune($cutoff->startOfDay()->min($retained[0]['start']));
        $this->addonHistory->compact();

        $retention = $this->retention->pruneHourly($at, $policy);
        Log::info('Hourly rollup retention completed.', $retention);

        if ($rollupFailure instanceof Throwable) {
            throw $rollupFailure;
        }
        if ($partitionLockMissed) {
            throw new RuntimeException('Partition maintenance waited longer than '.self::PartitionLockTimeout.' for its lock on check_runs (a long query or a backup holds it); the next run retries.');
        }

        return $skipped;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T|null null when the lock on check_runs was not granted within PartitionLockTimeout
     */
    private function withPartitionLock(Closure $change): mixed
    {
        try {
            return DB::transaction(static function () use ($change): mixed {
                DB::statement("SET LOCAL lock_timeout = '".self::PartitionLockTimeout."'");

                return $change();
            });
        } catch (QueryException $exception) {
            if ($exception->getCode() !== '55P03') {
                throw $exception;
            }

            return null;
        }
    }

    /** Whether a monthly partition of an earlier release is still retained; its rows stay up to a month past the retention. */
    public function retainsMonthlyPartitions(): bool
    {
        return array_any($this->partitions(), static fn (array $partition): bool => $partition['start']->addDay()->notEqualTo($partition['end']));
    }

    /** @return list<array{partition: string, missing_buckets: int}> */
    public function previewExpiredPartitions(CarbonImmutable $at, RetentionPolicy $policy): array
    {
        $result = [];
        foreach ($this->partitions() as $partition) {
            if ($partition['end']->lessThanOrEqualTo($at->utc()->subDays($policy->rawDays))) {
                $result[] = ['partition' => $partition['name'], 'missing_buckets' => $this->unfinalisedBuckets($partition['start'], $partition['end'])];
            }
        }

        return $result;
    }

    /** @return list<array{name: string, qualified_name: string, start: CarbonImmutable, end: CarbonImmutable}> */
    private function partitions(): array
    {
        /** @var list<object{name: string, bounds: string, qualified_name: string}> $partitions */
        $partitions = DB::select(<<<'SQL'
            SELECT child.relname AS name, pg_get_expr(child.relpartbound, child.oid) AS bounds,
                   quote_ident(namespace.nspname) || '.' || quote_ident(child.relname) AS qualified_name
            FROM pg_inherits
            JOIN pg_class child ON child.oid = inhrelid
            JOIN pg_namespace namespace ON namespace.oid = child.relnamespace
            WHERE inhparent = 'check_runs'::regclass
            SQL);
        $result = [];
        foreach ($partitions as $partition) {
            if (preg_match("/^FOR VALUES FROM \\('([^']+)'\\) TO \\('([^']+)'\\)$/D", $partition->bounds, $bounds) !== 1) {
                throw new RuntimeException('Unexpected check_runs partition: '.$partition->name);
            }
            $start = CarbonImmutable::parse($bounds[1], 'UTC')->utc();
            $end = CarbonImmutable::parse($bounds[2], 'UTC')->utc();
            // Daily partitions, or the monthly ones earlier releases created; nothing else.
            $expectedName = match (true) {
                $start->startOfDay()->equalTo($start) && $start->addDay()->equalTo($end) => 'check_runs_'.$start->format('Y_m_d'),
                $start->startOfMonth()->equalTo($start) && $start->addMonth()->equalTo($end) => 'check_runs_'.$start->format('Y_m'),
                default => null,
            };
            if ($partition->name !== $expectedName) {
                throw new RuntimeException('Unexpected check_runs partition: '.$partition->name);
            }
            $result[] = ['name' => $partition->name, 'qualified_name' => $partition->qualified_name, 'start' => $start, 'end' => $end];
        }
        usort($result, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);

        return $result;
    }

    private function unfinalisedBuckets(CarbonImmutable $start, CarbonImmutable $end): int
    {
        // Bounds bound into the run scan let the planner prune to one partition and estimate it from its statistics.
        $bounds = [$start->format('Y-m-d H:i:s.uP'), $end->format('Y-m-d H:i:s.uP')];
        /** @var object{missing_buckets: int} $proof */
        $proof = DB::selectOne(<<<'SQL'
            WITH observations AS MATERIALIZED (
                SELECT check_id, ended_at FROM check_runs WHERE ended_at >= ?::timestamptz AND ended_at < ?::timestamptz
            ), hours AS (SELECT DISTINCT check_id, date_trunc('hour', ended_at, 'UTC') AS bucket FROM observations),
            days AS (SELECT DISTINCT check_id, date_trunc('day', ended_at, 'UTC') AS bucket FROM observations)
            SELECT (
                SELECT count(*) FROM hours LEFT JOIN check_run_rollups_hourly rollup
                    ON rollup.check_id = hours.check_id AND rollup.bucket_start = bucket
                WHERE computed_at IS NULL OR computed_at < bucket + interval '1 hour 10 minutes'
                    OR computed_at < ?::timestamptz + interval '10 minutes'
            ) + (
                SELECT count(*) FROM days LEFT JOIN check_run_rollups_daily rollup
                    ON rollup.check_id = days.check_id AND rollup.bucket_start = bucket
                WHERE computed_at IS NULL OR computed_at < bucket + interval '1 day 10 minutes'
                    OR computed_at < ?::timestamptz + interval '10 minutes'
            ) AS missing_buckets
            SQL, [...$bounds, $bounds[1], $bounds[1]]);

        return $proof->missing_buckets;
    }

    /**
     * Recomputes every (check, bucket) group with runs in [from, until), one bucket at a time and at most
     * RunsPerRollupStatement runs per statement (more only when a single check exceeds it within one bucket).
     */
    private function rollup(string $period, string $unit, CarbonImmutable $at, CarbonImmutable $from, CarbonImmutable $until): void
    {
        for ($bucket = $from->utc()->startOf($unit); $bucket->lessThan($until); $bucket = $bucket->add(1, $unit)) {
            $sliceStart = $bucket->max($from);
            $sliceEnd = $bucket->add(1, $unit)->min($until);
            /** @var list<object{check_id: int, runs: int}> $checks */
            $checks = DB::select(
                'SELECT check_id, count(*) AS runs FROM check_runs WHERE ended_at >= ?::timestamptz AND ended_at < ?::timestamptz GROUP BY check_id ORDER BY check_id',
                [$sliceStart->format('Y-m-d H:i:s.uP'), $sliceEnd->format('Y-m-d H:i:s.uP')],
            );
            $chunk = [];
            $chunkRuns = 0;
            foreach ($checks as $check) {
                if ($chunk !== [] && $chunkRuns + $check->runs > self::RunsPerRollupStatement) {
                    $this->rollupChecks($period, $unit, $at, $sliceStart, $sliceEnd, $chunk);
                    $chunk = [];
                    $chunkRuns = 0;
                }
                $chunk[] = $check->check_id;
                $chunkRuns += $check->runs;
            }
            if ($chunk !== []) {
                $this->rollupChecks($period, $unit, $at, $sliceStart, $sliceEnd, $chunk);
            }
        }
    }

    /** @param non-empty-list<int> $checkIds */
    private function rollupChecks(string $period, string $unit, CarbonImmutable $at, CarbonImmutable $from, CarbonImmutable $until, array $checkIds): void
    {
        DB::transaction(function () use ($period, $unit, $at, $from, $until, $checkIds): void {
            // The recursive CTE's row estimate is far too high, so PostgreSQL would JIT-compile every chunk
            // (about 225 ms and tens of MB per statement in profiling) for a statement that runs in under 300 ms.
            DB::statement('SET LOCAL jit = off');
            DB::statement(<<<SQL
            WITH RECURSIVE samples AS MATERIALIZED (
                SELECT id, ended_at, check_id, result, metrics, date_trunc('{$unit}', ended_at, 'UTC') AS bucket
                FROM check_runs WHERE check_id = ANY(?::bigint[]) AND ended_at >= ?::timestamptz AND ended_at < ?::timestamptz
            ), counts AS (
                SELECT check_id, bucket,
                       count(*) FILTER (WHERE result = 'succeeded') AS succeeded_count,
                       count(*) FILTER (WHERE result = 'warning') AS warning_count,
                       count(*) FILTER (WHERE result = 'failed') AS failed_count,
                       count(*) FILTER (WHERE result = 'errored-or-timed-out') AS errored_count
                FROM samples GROUP BY check_id, bucket
            ), leaves AS (
                SELECT check_id, bucket, ARRAY[]::text[] AS path, metrics AS value FROM samples WHERE metrics IS NOT NULL
                UNION ALL
                SELECT leaves.check_id, leaves.bucket, leaves.path || item.key, item.value
                FROM leaves CROSS JOIN LATERAL jsonb_each(
                    CASE WHEN jsonb_typeof(leaves.value) = 'object' THEN leaves.value ELSE '{}'::jsonb END
                ) AS item
            ), metrics AS (
                SELECT check_id, bucket, array_to_string(path, '.') AS name,
                       sum(value::text::double precision) AS sum, count(*) AS count,
                       percentile_cont(0.95) WITHIN GROUP (ORDER BY value::text::double precision) AS p95
                FROM leaves WHERE jsonb_typeof(value) = 'number' GROUP BY check_id, bucket, path
            ), metric_objects AS (
                SELECT check_id, bucket, jsonb_object_agg(name, sum) AS sums,
                       jsonb_object_agg(name, count) AS counts, jsonb_object_agg(name, p95) AS p95
                FROM metrics GROUP BY check_id, bucket
            )
            INSERT INTO check_run_rollups_{$period}
                (check_id, bucket_start, succeeded_count, warning_count, failed_count, errored_count,
                 metric_sums, metric_counts, metric_p95, computed_at)
            SELECT counts.check_id, bucket, succeeded_count, warning_count, failed_count, errored_count,
                   coalesce(sums, '{}'::jsonb), coalesce(metric_objects.counts, '{}'::jsonb), coalesce(p95, '{}'::jsonb), ?::timestamptz
            FROM counts LEFT JOIN metric_objects USING (check_id, bucket)
            ON CONFLICT (check_id, bucket_start) DO UPDATE SET
                succeeded_count = EXCLUDED.succeeded_count, warning_count = EXCLUDED.warning_count,
                failed_count = EXCLUDED.failed_count, errored_count = EXCLUDED.errored_count,
                metric_sums = EXCLUDED.metric_sums, metric_counts = EXCLUDED.metric_counts,
                metric_p95 = EXCLUDED.metric_p95, computed_at = EXCLUDED.computed_at
            SQL, ['{'.implode(',', $checkIds).'}', $from->format('Y-m-d H:i:s.uP'), $until->format('Y-m-d H:i:s.uP'), $at->format('Y-m-d H:i:s.uP')]);
        });
    }
}
