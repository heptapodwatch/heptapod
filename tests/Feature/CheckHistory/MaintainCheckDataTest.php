<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Checks\History\CheckDataMaintenance;
use Heptapod\Contracts\RunResult;
use Heptapod\Models\Check;
use Heptapod\Models\CheckRun;
use Heptapod\Models\CheckRunRollupDaily;
use Heptapod\Models\CheckRunRollupHourly;
use Heptapod\Models\Incident;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

it('finalises a closed day within one rotation and drops it exactly when its end is a whole retention ago', function (): void {
    $ended = CarbonImmutable::parse('2026-02-10T01:00:00Z');
    $end = $ended->startOfDay()->addDay();
    $this->travelTo($ended);
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    $run = CheckRun::factory()->create(['started_at' => $ended->subSecond(), 'ended_at' => $ended,
        'result' => RunResult::Failed, 'metrics' => ['total_time_in_seconds' => 2], 'evidence' => ['status_code' => 503]]);
    $incident = Incident::factory()->create(['check_id' => $run->check_id, 'evidence' => $run->evidence]);
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    $hour = CheckRunRollupHourly::query()->where('check_id', $run->check_id)->sole();
    $day = CheckRunRollupDaily::query()->where('check_id', $run->check_id)->sole();
    expect($hour->computed_at->equalTo($ended))->toBeTrue();

    $this->travelTo($end->addMinutes(10)->subMicrosecond());
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    expect($hour->fresh()->computed_at->equalTo($ended))->toBeTrue();
    // With 30 days of retention the rotation proves each closed day in any 30 consecutive hourly runs.
    for ($at = $end->addMinutes(10); $at->lessThan($end->addMinutes(10)->addHours(30)); $at = $at->addHour()) {
        $this->travelTo($at);
        $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    }
    $finalisedAt = $hour->fresh()->computed_at;
    expect($finalisedAt->greaterThanOrEqualTo($end->addMinutes(10)))->toBeTrue();
    $finalised = $day->fresh()->getAttributes();

    $this->travelTo($end->addDays(30)->subMicrosecond());
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    expect(CheckRun::query()->forRun($run->reference())->exists())->toBeTrue();
    $this->travelTo($end->addDays(30));
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    expect(DB::selectOne("SELECT to_regclass('check_runs_2026_02_10') AS name")->name)->toBeNull()
        ->and(CheckRun::query()->forRun($run->reference())->exists())->toBeFalse()
        ->and(DB::selectOne("SELECT to_regclass('check_runs_2026_02_11') AS name")->name)->toBe('check_runs_2026_02_11')
        // A final day is not rolled up again.
        ->and($hour->fresh()->computed_at->equalTo($finalisedAt))->toBeTrue()
        ->and($day->fresh()->getAttributes())->toBe($finalised)
        ->and($incident->fresh()->evidence)->toBe(['status_code' => 503]);
});

it('writes JSON objects for metric-free hourly and daily rollups', function (): void {
    $now = CarbonImmutable::parse('2026-10-04T00:10:00Z');
    $this->travelTo($now);
    $ended = $now->subHour();
    $run = CheckRun::factory()->create(['started_at' => $ended->subSecond(), 'ended_at' => $ended, 'result' => RunResult::Errored, 'metrics' => null]);
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();

    foreach (['hourly', 'daily'] as $period) {
        $types = DB::selectOne("SELECT jsonb_typeof(metric_sums) AS sums, jsonb_typeof(metric_counts) AS counts, jsonb_typeof(metric_p95) AS p95 FROM check_run_rollups_{$period} WHERE check_id = ?", [$run->check_id]);
        expect((array) $types)->toBe(['sums' => 'object', 'counts' => 'object', 'p95' => 'object']);
    }
});

it('recomputes exact hourly and daily counts metrics and percentiles idempotently including late arrivals', function (): void {
    $day = CarbonImmutable::now('UTC')->startOfDay();
    $this->travelTo($day->addHours(3));
    $check = Check::factory()->create();
    foreach ([
        [RunResult::Succeeded, 0, ['total_time_in_seconds' => 1, 'curl' => ['total_time' => 1], 'status' => 'ok']],
        [RunResult::Warning, 1, ['total_time_in_seconds' => 3, 'optional' => null]],
        [RunResult::Failed, 2, ['total_time_in_seconds' => 5]],
        [RunResult::Errored, 3, null],
        [RunResult::Succeeded, 60, ['total_time_in_seconds' => 100]],
    ] as [$result, $minute, $metrics]) {
        $ended = $day->addMinutes($minute);
        CheckRun::factory()->create(['check_id' => $check->id, 'result' => $result, 'started_at' => $ended->subSecond(), 'ended_at' => $ended, 'metrics' => $metrics]);
    }
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    $hour = CheckRunRollupHourly::query()->where('check_id', $check->id)->orderBy('bucket_start')->firstOrFail();
    $daily = CheckRunRollupDaily::query()->where('check_id', $check->id)->sole();
    expect([$hour->succeeded_count, $hour->warning_count, $hour->failed_count, $hour->errored_count])->toBe([1, 1, 1, 1]);
    expect($hour->metric_sums)->toBe(['curl.total_time' => 1, 'total_time_in_seconds' => 9])
        ->and($hour->metric_counts)->toBe(['curl.total_time' => 1, 'total_time_in_seconds' => 3]);
    expect($hour->metric_p95['total_time_in_seconds'])->toEqualWithDelta(4.8, 0.00001);
    expect($daily->metric_sums['total_time_in_seconds'])->toBe(109)
        ->and($daily->metric_counts['total_time_in_seconds'])->toBe(4);
    expect($daily->metric_p95['total_time_in_seconds'])->toEqualWithDelta(85.75, 0.00001);
    $before = $daily->getAttributes();
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    expect($daily->fresh()->getAttributes())->toBe($before);
    expect(CheckRunRollupHourly::query()->count())->toBe(2);

    $ended = $day->addMinutes(4);
    CheckRun::factory()->create(['check_id' => $check->id, 'result' => RunResult::Warning, 'started_at' => $ended->subSecond(), 'ended_at' => $ended, 'metrics' => ['total_time_in_seconds' => 7]]);
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    $hour = $hour->fresh();
    $daily = $daily->fresh();
    expect($hour->warning_count)->toBe(2)
        ->and($hour->metric_sums['total_time_in_seconds'])->toBe(16)
        ->and($hour->metric_counts['total_time_in_seconds'])->toBe(4);
    expect($hour->metric_p95['total_time_in_seconds'])->toEqualWithDelta(6.7, 0.00001);
    expect($daily->metric_sums['total_time_in_seconds'])->toBe(116)
        ->and($daily->metric_counts['total_time_in_seconds'])->toBe(5);
    expect($daily->metric_p95['total_time_in_seconds'])->toEqualWithDelta(81.4, 0.00001);
    expect(CheckRunRollupHourly::query()->count())->toBe(2);
});

it('rolls a result recorded after midnight within the lease into the previous day', function (): void {
    $midnight = CarbonImmutable::parse('2026-10-05T00:00:00Z');
    $check = Check::factory()->create();
    $this->travelTo($midnight);
    CheckRun::factory()->create(['check_id' => $check->id, 'started_at' => $midnight->subHour(), 'ended_at' => $midnight->subHour()->addSecond(), 'metrics' => ['total_time_in_seconds' => 1]]);
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    // The attempt ended before midnight; its result is accepted at the end of the 390-second lease.
    $this->travelTo($midnight->addSeconds(390));
    CheckRun::factory()->create(['check_id' => $check->id, 'started_at' => $midnight->subSeconds(2), 'ended_at' => $midnight->subSecond(), 'metrics' => ['total_time_in_seconds' => 3]]);

    $this->travelTo($midnight->addHour());
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    $day = CheckRunRollupDaily::query()->where('check_id', $check->id)->sole();
    expect($day->bucket_start->equalTo($midnight->subDay()))->toBeTrue()
        ->and($day->succeeded_count)->toBe(2)
        ->and($day->metric_sums)->toBe(['total_time_in_seconds' => 4]);
});

it('catches up the previous day when maintenance resumes five hours after its last run', function (): void {
    $midnight = CarbonImmutable::parse('2026-10-05T00:00:00Z');
    $check = Check::factory()->create();
    $this->travelTo($midnight->subHour());
    CheckRun::factory()->create(['check_id' => $check->id, 'started_at' => $midnight->subMinutes(91), 'ended_at' => $midnight->subMinutes(90)]);
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    // Recorded while maintenance was down.
    $this->travelTo($midnight->subMinutes(30));
    CheckRun::factory()->create(['check_id' => $check->id, 'started_at' => $midnight->subMinutes(31), 'ended_at' => $midnight->subMinutes(30)]);

    $this->travelTo($midnight->addHours(4));
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    $day = CheckRunRollupDaily::query()->where('check_id', $check->id)->sole();
    expect($day->succeeded_count)->toBe(2)
        ->and($day->computed_at->equalTo($midnight->addHours(4)))->toBeTrue();
});

it('rolls up runs recorded across a day end while maintenance was down within one rotation after it resumes', function (): void {
    // With three days of retention the rotation proves each closed day in any three consecutive hourly runs.
    config(['monitoring.raw_retention_days' => 3]);
    $dayEnd = CarbonImmutable::parse('2026-03-01T00:00:00Z');
    $check = Check::factory()->create();
    $this->travelTo($dayEnd->subHours(3));
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    CheckRun::factory()->create(['check_id' => $check->id, 'started_at' => $dayEnd->subMinutes(211), 'ended_at' => $dayEnd->subMinutes(210)]);
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    // Recorded while maintenance was down, on both sides of the day end.
    $this->travelTo($dayEnd->subMinutes(30));
    CheckRun::factory()->create(['check_id' => $check->id, 'started_at' => $dayEnd->subMinutes(31), 'ended_at' => $dayEnd->subMinutes(30)]);
    $this->travelTo($dayEnd->addHours(12));
    CheckRun::factory()->create(['check_id' => $check->id, 'started_at' => $dayEnd->addHours(12)->subSecond(), 'ended_at' => $dayEnd->addHours(12)]);

    foreach ([1, 2, 3] as $hour) {
        $this->travelTo($dayEnd->addDays(2)->addHours($hour));
        $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    }
    $daily = fn (CarbonImmutable $day): CheckRunRollupDaily => CheckRunRollupDaily::query()->where('check_id', $check->id)->where('bucket_start', $day)->sole();
    expect($daily($dayEnd->subDay())->succeeded_count)->toBe(2)
        ->and($daily($dayEnd)->succeeded_count)->toBe(1)
        ->and(CheckRunRollupHourly::query()->where('check_id', $check->id)->where('bucket_start', $dayEnd->subHour())->sole()->succeeded_count)->toBe(1);
});

it('drops an expired monthly partition of an earlier release only once wholly expired and keeps incident evidence and later runs', function (): void {
    $boundary = CarbonImmutable::parse('2026-03-31T00:00:00Z');
    $this->travelTo($boundary->subMicrosecond());
    foreach (['2026-02-01', '2026-03-01'] as $month) {
        $start = CarbonImmutable::parse($month.'T00:00:00Z');
        DB::statement('CREATE TABLE check_runs_'.$start->format('Y_m')." PARTITION OF check_runs FOR VALUES FROM ('{$start->toIso8601String()}') TO ('{$start->addMonth()->toIso8601String()}')");
    }
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    $check = Check::factory()->create();
    $ended = CarbonImmutable::parse('2026-02-28T23:59:59.999999Z');
    $run = CheckRun::factory()->create(['check_id' => $check->id, 'started_at' => $ended->subSecond(), 'ended_at' => $ended, 'result' => RunResult::Failed, 'metrics' => ['total_time_in_seconds' => 2], 'evidence' => ['status_code' => 503]]);
    $check->update(['latest_run_id' => $run->id, 'latest_run_ended_at' => $ended]);
    $incident = Incident::factory()->create(['check_id' => $check->id, 'evidence' => $run->evidence]);
    $atCutoff = CheckRun::factory()->create(['check_id' => $check->id, 'started_at' => $ended, 'ended_at' => $boundary->subDays(30)]);

    $this->artisan('heptapod:maintain-check-data', ['--recompute-range' => '2026-02-01T00:00:00Z,2026-03-01T00:00:00Z'])->assertSuccessful();
    expect(CheckRun::query()->forRun($run->reference())->exists())->toBeTrue();
    $this->travelTo($boundary);
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    expect(DB::selectOne("SELECT to_regclass('check_runs_2026_02') AS name")->name)->toBeNull();
    expect(CheckRun::query()->forRun($run->reference())->exists())->toBeFalse();
    expect(CheckRun::query()->forRun($atCutoff->reference())->exists())->toBeTrue();
    expect($incident->fresh()->evidence)->toBe(['status_code' => 503]);
    expect($check->fresh()->latest_run_id)->toBe($run->id);
    $hourly = CheckRunRollupHourly::query()->where('check_id', $check->id)->where('bucket_start', $ended->startOfHour()->format('Y-m-d H:i:s.uP'))->sole();
    $daily = CheckRunRollupDaily::query()->where('check_id', $check->id)->where('bucket_start', $ended->startOfDay()->format('Y-m-d H:i:s.uP'))->sole();
    expect($hourly->failed_count)->toBe(1)->and($daily->metric_sums)->toBe(['total_time_in_seconds' => 2]);
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    expect($daily->fresh()->getAttributes())->toBe($daily->getAttributes());
});

it('starts daily partitions where the monthly ones of an earlier release end, across a month boundary, and expires each at its own end', function (): void {
    foreach (['2026-02-01', '2026-03-01'] as $month) {
        $start = CarbonImmutable::parse($month.'T00:00:00Z');
        DB::statement('CREATE TABLE check_runs_'.$start->format('Y_m')." PARTITION OF check_runs FOR VALUES FROM ('{$start->toIso8601String()}') TO ('{$start->addMonth()->toIso8601String()}')");
    }
    $partitions = fn (): array => array_values(array_filter(array_column(DB::select("SELECT inhrelid::regclass::text AS name FROM pg_inherits WHERE inhparent = 'check_runs'::regclass ORDER BY 1"), 'name'),
        static fn (string $name): bool => $name >= 'check_runs_2026_02' && $name < 'check_runs_2026_06'));

    $this->travelTo(CarbonImmutable::parse('2026-03-28T12:00:00Z'));
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    expect($partitions())->toBe(['check_runs_2026_02', 'check_runs_2026_03', 'check_runs_2026_04_01', 'check_runs_2026_04_02', 'check_runs_2026_04_03', 'check_runs_2026_04_04']);
    $march = CheckRun::factory()->create(['started_at' => '2026-03-31T23:59:58Z', 'ended_at' => '2026-03-31T23:59:59Z']);
    $april = CheckRun::factory()->create(['started_at' => '2026-04-01T00:00:00Z', 'ended_at' => '2026-04-01T00:00:01Z']);

    // March's monthly partition ends on April 1, the first daily one a day later.
    $this->travelTo(CarbonImmutable::parse('2026-05-01T00:00:00Z'));
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    expect(CheckRun::query()->forRun($march->reference())->exists())->toBeFalse()
        ->and(CheckRun::query()->forRun($april->reference())->exists())->toBeTrue()
        ->and($partitions())->toBe(['check_runs_2026_04_01', 'check_runs_2026_04_02', 'check_runs_2026_04_03', 'check_runs_2026_04_04',
            'check_runs_2026_04_30', 'check_runs_2026_05_01', 'check_runs_2026_05_02', 'check_runs_2026_05_03', 'check_runs_2026_05_04',
            'check_runs_2026_05_05', 'check_runs_2026_05_06', 'check_runs_2026_05_07', 'check_runs_2026_05_08']);
    $this->travelTo(CarbonImmutable::parse('2026-05-02T00:00:00Z'));
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    expect(CheckRun::query()->forRun($april->reference())->exists())->toBeFalse()
        ->and($partitions()[0])->toBe('check_runs_2026_04_02');
});

it('refuses to maintain check data beside a partition that is neither daily nor monthly', function (string $partition, string $name): void {
    DB::statement($partition);

    expect(fn (): int => Artisan::call('heptapod:maintain-check-data'))->toThrow(RuntimeException::class, 'Unexpected check_runs partition: '.$name);
})->with([
    'a week' => ["CREATE TABLE check_runs_2026_03_02 PARTITION OF check_runs FOR VALUES FROM ('2026-03-02T00:00:00Z') TO ('2026-03-09T00:00:00Z')", 'check_runs_2026_03_02'],
    'a day with a month name' => ["CREATE TABLE check_runs_2026_03 PARTITION OF check_runs FOR VALUES FROM ('2026-03-01T00:00:00Z') TO ('2026-03-02T00:00:00Z')", 'check_runs_2026_03'],
    'a default partition' => ['CREATE TABLE check_runs_default PARTITION OF check_runs DEFAULT', 'check_runs_default'],
]);

it('stores runs up to the partition horizon when maintenance has not run since', function (): void {
    $lastRun = CarbonImmutable::parse('2026-03-10T23:30:00Z');
    $this->travelTo($lastRun);
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();

    $horizon = $lastRun->startOfDay()->addDays(CheckDataMaintenance::PartitionDaysAhead + 1)->subMicrosecond();
    $this->travelTo($horizon);
    $run = CheckRun::factory()->create(['started_at' => $horizon->subSecond(), 'ended_at' => $horizon]);

    expect(CheckRun::query()->forRun($run->reference())->exists())->toBeTrue();
});

it('gives up partition changes behind a long reader of check_runs and creates the partitions on the next run', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-03-10T00:30:00Z'));
    // A backup's pg_dump holds ACCESS SHARE on check_runs for its whole dump.
    config(['database.connections.pgsql_backup' => config('database.connections.pgsql')]);
    $backup = DB::connection('pgsql_backup');
    $backup->beginTransaction();
    $backup->statement('LOCK TABLE check_runs IN ACCESS SHARE MODE');
    try {
        expect(fn (): int => Artisan::call('heptapod:maintain-check-data'))->toThrow(RuntimeException::class, 'waited longer than 3s for its lock on check_runs');
        expect(DB::selectOne("SELECT to_regclass('check_runs_2026_03_10') AS name")->name)->toBeNull();
    } finally {
        $backup->rollBack();
        DB::purge('pgsql_backup');
    }

    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    expect(DB::selectOne("SELECT to_regclass('check_runs_2026_03_10') AS name")->name)->toBe('check_runs_2026_03_10');
});

it('leaves observations older than the automatic windows unchanged until explicit range repair', function (): void {
    $day = CarbonImmutable::parse('2026-10-04T00:00:00Z');
    $this->travelTo($day->addHours(3));
    $old = $day->subDays(2);
    $check = Check::factory()->create();
    CheckRun::factory()->create(['check_id' => $check->id, 'started_at' => $old, 'ended_at' => $old->addMinute(), 'metrics' => ['total_time_in_seconds' => 1]]);
    $range = $old->addMinutes(15)->toIso8601String().','.$old->addMinutes(16)->toIso8601String();
    $this->artisan('heptapod:maintain-check-data', ['--recompute-range' => $range])->assertSuccessful();
    $hour = CheckRunRollupHourly::query()->where('check_id', $check->id)->sole();
    $daily = CheckRunRollupDaily::query()->where('check_id', $check->id)->sole();
    CheckRun::factory()->create(['check_id' => $check->id, 'started_at' => $old, 'ended_at' => $old->addMinutes(30), 'metrics' => ['total_time_in_seconds' => 3]]);

    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    expect($hour->fresh()->succeeded_count)->toBe(1)->and($daily->fresh()->metric_sums)->toBe(['total_time_in_seconds' => 1]);
    $this->artisan('heptapod:maintain-check-data', ['--recompute-range' => $range])->assertSuccessful();
    expect($hour->fresh()->succeeded_count)->toBe(2)->and($daily->fresh()->metric_sums)->toBe(['total_time_in_seconds' => 4]);
});

it('automatically rolls up an expired day that was never rolled up before dropping it', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-02-28T00:00:00Z'));
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    $ended = CarbonImmutable::parse('2026-02-28T23:59:59Z');
    $run = CheckRun::factory()->create(['started_at' => $ended->subSecond(), 'ended_at' => $ended, 'metrics' => ['total_time_in_seconds' => 2]]);

    $this->travelTo(CarbonImmutable::parse('2026-03-31T00:00:00Z'));
    expect(CheckRunRollupHourly::query()->count())->toBe(0);
    expect(CheckRunRollupDaily::query()->count())->toBe(0);
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    expect(app(CheckDataMaintenance::class)->maintain(CarbonImmutable::now('UTC')))->toBe([]);
    expect(DB::selectOne("SELECT to_regclass('check_runs_2026_02_28') AS name")->name)->toBeNull();
    expect(CheckRun::query()->forRun($run->reference())->exists())->toBeFalse();
    expect(CheckRunRollupHourly::query()->sole()->metric_counts)->toBe(['total_time_in_seconds' => 1]);
    expect(CheckRunRollupDaily::query()->sole()->metric_sums)->toBe(['total_time_in_seconds' => 2]);
});

it('proves each closed partition, daily or monthly, in every three consecutive hourly runs while one expires', function (): void {
    // Three days of raw history: on 2026-03-03 at 17:00 February (monthly), March 1 and March 2 are closed; February expires at midnight.
    config(['monitoring.raw_retention_days' => 3]);
    DB::statement("CREATE TABLE check_runs_2026_02 PARTITION OF check_runs FOR VALUES FROM ('2026-02-01T00:00:00Z') TO ('2026-03-01T00:00:00Z')");
    $this->travelTo(CarbonImmutable::parse('2026-03-01T00:00:00Z'));
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    $check = Check::factory()->create();
    $proofs = ['2026-02-01' => [], '2026-03-01' => [], '2026-03-02' => []];
    for ($hour = 0; $hour < 14; $hour++) {
        $this->travelTo(CarbonImmutable::parse('2026-03-03T17:00:00Z')->addHours($hour));
        $buckets = [];
        foreach (array_keys($proofs) as $start) {
            // February is dropped at the first run after midnight (hour 7).
            if ($start === '2026-02-01' && $hour >= 7) {
                continue;
            }
            // A new bucket outside the hourly window that no rollup covers yet; only a proof of its partition rolls it up.
            $buckets[$start] = CarbonImmutable::parse($start.'T00:00:00Z')->addHours($hour);
            CheckRun::factory()->create(['check_id' => $check->id, 'started_at' => $buckets[$start], 'ended_at' => $buckets[$start]->addMinute()]);
        }
        $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
        foreach ($buckets as $start => $bucket) {
            $proofs[$start][] = CheckRunRollupHourly::query()->where('check_id', $check->id)->where('bucket_start', $bucket)->exists();
        }
    }

    expect(DB::selectOne("SELECT to_regclass('check_runs_2026_02') AS name")->name)->toBeNull()
        ->and(array_map(count(...), $proofs))->toBe(['2026-02-01' => 7, '2026-03-01' => 14, '2026-03-02' => 14]);
    foreach ($proofs as $partitionProofs) {
        for ($window = 0; $window + 3 <= count($partitionProofs); $window++) {
            expect(in_array(true, array_slice($partitionProofs, $window, 3), true))->toBeTrue();
        }
    }
    // The hourly cost stays at one closed partition per run.
    for ($hour = 0; $hour < 14; $hour++) {
        expect(count(array_filter(array_column($proofs, $hour))))->toBeLessThanOrEqual(1);
    }
});

it('prunes addon history up to the day boundary of the dropped partition and keeps the retained day before the cutoff', function (): void {
    $check = Check::factory()->create();
    $this->travelTo(CarbonImmutable::parse('2026-03-14T00:00:00Z'));
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    foreach (['2026-03-14T12:00:00Z', '2026-03-15T06:00:00Z'] as $index => $ended) {
        DB::table('dns_observations')->insert(['site_id' => $check->site_id, 'check_id' => $check->id, 'run_id' => 900 + $index,
            'claim_token' => '00000000-0000-4000-8000-00000000001'.$index, 'run_ended_at' => $ended, 'snapshot' => '{}', 'expected' => '{}', 'created_at' => $ended]);
    }

    // The cutoff is March 15, 13:00: March 14 is dropped, March 15 is retained.
    $this->travelTo(CarbonImmutable::parse('2026-04-14T13:00:00Z'));
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();

    expect(DB::selectOne("SELECT to_regclass('check_runs_2026_03_14') AS name")->name)->toBeNull()
        ->and(DB::selectOne("SELECT to_regclass('check_runs_2026_03_15') AS name")->name)->toBe('check_runs_2026_03_15')
        ->and(DB::table('dns_observations')->pluck('run_id')->all())->toBe([901]);
});

it('prunes addon history only up to the start of a retained monthly partition of an earlier release', function (): void {
    DB::statement("CREATE TABLE check_runs_2026_02 PARTITION OF check_runs FOR VALUES FROM ('2026-02-01T00:00:00Z') TO ('2026-03-01T00:00:00Z')");
    $check = Check::factory()->create();
    foreach (['2026-01-31T12:00:00Z', '2026-02-05T12:00:00Z'] as $index => $ended) {
        DB::table('dns_observations')->insert(['site_id' => $check->site_id, 'check_id' => $check->id, 'run_id' => 900 + $index,
            'claim_token' => '00000000-0000-4000-8000-00000000001'.$index, 'run_ended_at' => $ended, 'snapshot' => '{}', 'expected' => '{}', 'created_at' => $ended]);
    }

    // The cutoff is February 13, but February's raw month is retained until March 31.
    $this->travelTo(CarbonImmutable::parse('2026-03-15T01:00:00Z'));
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();

    expect(DB::table('dns_observations')->pluck('run_id')->all())->toBe([901]);
});

it('proves an expired day again right before its drop, after the rollups of the same run', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-02-15T00:00:00Z'));
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    $check = Check::factory()->create();
    $ended = CarbonImmutable::parse('2026-02-15T23:59:59Z');
    CheckRun::factory()->create(['check_id' => $check->id, 'started_at' => $ended->subSecond(), 'ended_at' => $ended]);
    $this->travelTo(CarbonImmutable::parse('2026-02-17T00:00:00Z'));
    $this->artisan('heptapod:maintain-check-data', ['--recompute-range' => '2026-02-15T00:00:00Z,2026-02-16T00:00:00Z'])->assertSuccessful();
    $this->travelTo(CarbonImmutable::parse('2026-03-17T23:00:00Z'));
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    $this->travelTo(CarbonImmutable::parse('2026-03-18T00:00:00Z'));
    CheckRun::factory()->create(['check_id' => $check->id, 'started_at' => now()->subMinutes(2), 'ended_at' => now()->subMinute()]);
    // A backfill into February 15 while this run rolls up the recent window, after the day was first proven final.
    DB::unprepared(<<<SQL
        CREATE FUNCTION backfill_february() RETURNS trigger LANGUAGE plpgsql AS \$\$
        BEGIN
            INSERT INTO check_runs (check_id, check_type, result, started_at, ended_at, summary, metrics)
            SELECT {$check->id}, 'uptime', 'succeeded', '2026-02-15T11:59:59Z', '2026-02-15T12:00:00Z', 'checks.uptime.succeeded', '{}'
            WHERE NOT EXISTS (SELECT 1 FROM check_runs WHERE ended_at = '2026-02-15T12:00:00Z');
            RETURN NEW;
        END; \$\$;
        CREATE TRIGGER backfill_february AFTER INSERT ON check_run_rollups_hourly FOR EACH ROW EXECUTE FUNCTION backfill_february();
        SQL);

    $this->artisan('heptapod:maintain-check-data')->expectsOutputToContain('check_runs_2026_02_15')->assertSuccessful();

    expect(DB::selectOne("SELECT to_regclass('check_runs_2026_02_15') AS name")->name)->toBe('check_runs_2026_02_15')
        ->and(CheckRun::query()->where('ended_at', '2026-02-15T12:00:00Z')->exists())->toBeTrue();
});

it('rolls up a run edited after its day was proven final again before the day is dropped', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-03-01T00:00:00Z'));
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    $ended = CarbonImmutable::parse('2026-03-01T12:00:00Z');
    $run = CheckRun::factory()->create(['started_at' => $ended->subSecond(), 'ended_at' => $ended, 'metrics' => ['total_time_in_seconds' => 1]]);
    $this->travelTo(CarbonImmutable::parse('2026-03-02T01:00:00Z'));
    $this->artisan('heptapod:maintain-check-data', ['--recompute-range' => '2026-03-01T00:00:00Z,2026-03-02T00:00:00Z'])->assertSuccessful();
    // Days later the stored run changes, as link reclassification changes the result and metrics of a run.
    $this->travelTo(CarbonImmutable::parse('2026-03-05T10:00:00Z'));
    $run->update(['result' => RunResult::Failed, 'metrics' => ['total_time_in_seconds' => 4]]);

    $this->travelTo(CarbonImmutable::parse('2026-04-01T00:00:00Z'));
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();

    expect(DB::selectOne("SELECT to_regclass('check_runs_2026_03_01') AS name")->name)->toBeNull();
    foreach ([CheckRunRollupHourly::query()->sole(), CheckRunRollupDaily::query()->sole()] as $rollup) {
        expect([$rollup->succeeded_count, $rollup->failed_count])->toBe([0, 1])
            ->and($rollup->metric_sums)->toBe(['total_time_in_seconds' => 4]);
    }
});

it('keeps an expired day\'s addon history while its partition drop fails and prunes it after the drop', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-02-28T00:00:00Z'));
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    $ended = CarbonImmutable::parse('2026-02-28T23:59:59Z');
    $run = CheckRun::factory()->create(['started_at' => $ended->subSecond(), 'ended_at' => $ended]);
    DB::table('dns_observations')->insert(['site_id' => $run->check->site_id, 'check_id' => $run->check_id, 'run_id' => $run->id,
        'claim_token' => '00000000-0000-4000-8000-000000000002', 'run_ended_at' => $ended, 'snapshot' => '{}', 'expected' => '{}', 'created_at' => $ended]);
    $this->travelTo(CarbonImmutable::parse('2026-03-31T00:00:00Z'));
    // A dependent view makes DROP TABLE fail after the day was proven final.
    DB::statement('CREATE VIEW february_runs AS SELECT id FROM check_runs_2026_02_28');

    expect(fn (): int => Artisan::call('heptapod:maintain-check-data'))->toThrow(QueryException::class, 'february_runs');
    expect(DB::selectOne("SELECT to_regclass('check_runs_2026_02_28') AS name")->name)->toBe('check_runs_2026_02_28')
        ->and(DB::table('dns_observations')->count())->toBe(1);

    DB::statement('DROP VIEW february_runs');
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    expect(DB::selectOne("SELECT to_regclass('check_runs_2026_02_28') AS name")->name)->toBeNull()
        ->and(DB::table('dns_observations')->count())->toBe(0);
});

it('requires finalisation at least ten minutes after the partition end before dropping raw data', function (int $microseconds, bool $finalised): void {
    // With one day of retention every hourly run proves every closed partition, and the day expires a day after its end.
    config(['monitoring.raw_retention_days' => 1]);
    $dayEnd = CarbonImmutable::parse('2026-03-01T00:00:00Z');
    $this->travelTo($dayEnd->subHour());
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    $ended = $dayEnd->subSecond();
    $run = CheckRun::factory()->create(['started_at' => $ended->subSecond(), 'ended_at' => $ended]);
    $this->travelTo($dayEnd->addMicroseconds($microseconds));
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    $this->travelTo($dayEnd->addDay());

    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    expect(CheckRun::query()->forRun($run->reference())->exists())->toBeFalse();
    $finalisedAt = $finalised ? $dayEnd->addMicroseconds($microseconds) : $dayEnd->addDay();
    expect(CheckRunRollupHourly::query()->sole()->computed_at->equalTo($finalisedAt))->toBeTrue()
        ->and(CheckRunRollupDaily::query()->sole()->computed_at->equalTo($finalisedAt))->toBeTrue();
    expect(CheckRunRollupHourly::query()->sole()->succeeded_count)->toBe(1);
    expect(CheckRunRollupDaily::query()->sole()->succeeded_count)->toBe(1);
})->with(['before safety margin' => [599999999, false], 'at safety margin' => [600000000, true]]);

it('rejects malformed empty and reversed manual repair ranges', function (string $range): void {
    expect(fn () => Artisan::call('heptapod:maintain-check-data', ['--recompute-range' => $range]))->toThrow(InvalidArgumentException::class);
})->with(['missing bound' => ['2026-02-01'], 'empty bound' => ['2026-02-01,'], 'three bounds' => ['2026-02-01,2026-02-02,2026-02-03'], 'reversed' => ['2026-02-02,2026-02-01'], 'empty range' => ['2026-02-01,2026-02-01']]);

it('fails loudly before rollups or pruning when a required partition name belongs to an ordinary table', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-03-01T00:00:00Z'));
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    $ended = CarbonImmutable::parse('2026-03-01T12:00:00Z');
    $run = CheckRun::factory()->create(['started_at' => $ended->subSecond(), 'ended_at' => $ended]);
    DB::statement('CREATE TABLE check_runs_2026_04_08 (id bigint)');

    $this->travelTo(CarbonImmutable::parse('2026-04-01T00:00:00Z'));
    expect(fn () => Artisan::call('heptapod:maintain-check-data'))->toThrow(RuntimeException::class, 'Required tables are not check_runs partitions: check_runs_2026_04_08');
    expect(CheckRun::query()->forRun($run->reference())->exists())->toBeTrue();
    expect(CheckRunRollupHourly::query()->count())->toBe(0);
    expect(CheckRunRollupDaily::query()->count())->toBe(0);
});
