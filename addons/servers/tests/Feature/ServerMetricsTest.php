<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Addons\Servers\Server;
use Heptapod\Contracts\InstanceFeature;
use Heptapod\Models\User;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../Pest.php';

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-27T07:00:00Z'));
    config(['heptapod.features.servers' => true]);
    InstanceFeature::Servers->turn(true);
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $this->actingAs($owner);
});

/** A reporting server, added $addedDaysAgo days ago (the roll-up starts on that day). */
function metricsServer(string $name, int $addedDaysAgo = 20, array $settings = []): Server
{
    $server = Server::named($name);
    $server->issueToken();
    $server->forceFill(['created_at' => now()->subDays($addedDaysAgo), 'last_report_at' => now(), 'settings' => $settings])->save();

    return $server;
}

/**
 * Samples as ingest stores them, on a 2-vCPU server with 1000-byte RAM and disks: cpu %, load per vCPU, RAM and disk used
 * in %, the pressure shares the agent sent (none: no PSI).
 *
 * @param  list<array{0: CarbonImmutable, 1: array{cpu?: float, load?: float, memory?: float, disks?: array<string, float>, pressure?: array<string, array{some: float}>|null}}>  $samples
 */
function metricsSamples(Server $server, array $samples): void
{
    DB::table('server_samples')->insert(array_map(static fn (array $sample): array => ['server_id' => $server->id, 'sample_id' => (string) Str::uuid(),
        'observed_at' => $sample[0]->format('Y-m-d H:i:s.uP'), 'received_at' => $sample[0]->format('Y-m-d H:i:s.uP'),
        'metrics' => json_encode(['cpu' => ['cores' => 2, 'used_percent' => $sample[1]['cpu'] ?? 20.0],
            'load' => ['1' => 0, '5' => 2 * ($sample[1]['load'] ?? 0.5), '15' => 0],
            'memory' => ['total_bytes' => 1000, 'available_bytes' => (int) round(1000 - 10 * ($sample[1]['memory'] ?? 50.0))],
            'filesystems' => array_map(static fn (string $mount, float $used): array => ['mount' => $mount, 'total_bytes' => 1000, 'free_bytes' => (int) round(1000 - 10 * $used)],
                array_keys($sample[1]['disks'] ?? ['/' => 50.0]), $sample[1]['disks'] ?? ['/' => 50.0]),
            'host' => ['uptime_seconds' => 3600, 'reboot_required' => false], 'updates' => ['pending' => 0, 'security' => 0]]
            + (($sample[1]['pressure'] ?? null) === null ? [] : ['pressure' => $sample[1]['pressure']]), JSON_THROW_ON_ERROR)], $samples));
}

/** One sample per hour over the 14 completed days before today, with the values $at returns for that hour. */
function metricsFortnight(Server $server, Closure $at): void
{
    $start = now()->utc()->startOfDay()->subDays(14)->toImmutable();
    metricsSamples($server, array_map(static fn (int $hour): array => [$start->addHours($hour), $at($hour % 24, intdiv($hour, 24))], range(0, 14 * 24 - 1)));
}

function rollUpEvent(): Event
{
    return collect(app(Schedule::class)->events())->sole(fn (Event $event): bool => $event->description === 'servers:roll-up-days');
}

it('rolls days up from the day the server was added, keeps older days as written, and prunes them with the samples', function (): void {
    $server = metricsServer('web-1', addedDaysAgo: 3);
    $pressure = fn (float $cpu, float $io): array => ['cpu' => ['some' => $cpu, 'full' => 0], 'io' => ['some' => $io, 'full' => 0]];
    metricsSamples($server, [
        // The day before it was added: not rolled up.
        [CarbonImmutable::parse('2026-11-23T13:00:00Z'), ['cpu' => 99.0]],
        [CarbonImmutable::parse('2026-11-24T13:00:00Z'), ['cpu' => 30.0, 'load' => 0.5, 'memory' => 40.0, 'disks' => ['/' => 50.0], 'pressure' => $pressure(12.0, 2.0)]],
        [CarbonImmutable::parse('2026-11-24T13:30:00Z'), ['cpu' => 50.0, 'load' => 0.25, 'memory' => 60.0, 'disks' => ['/' => 55.0], 'pressure' => $pressure(4.0, 1.0)]],
        // No PSI, load 2.5 per vCPU (at or over its threshold of 2), RAM at its 90 %.
        [CarbonImmutable::parse('2026-11-26T10:00:00Z'), ['cpu' => 20.0, 'load' => 2.5, 'memory' => 90.0, 'disks' => ['/' => 60.0, '/srv' => 10.0]]],
        // Today so far.
        [CarbonImmutable::parse('2026-11-27T06:00:00Z'), ['cpu' => 10.0]],
    ]);
    expect(rollUpEvent()->expression)->toBe('5 * * * *');
    // Whatever the switch: the own host (HostServer) always reports.
    InstanceFeature::Servers->turn(false);
    expect(rollUpEvent()->filtersPass(app()))->toBeTrue();
    InstanceFeature::Servers->turn(true);

    rollUpEvent()->run(app());

    $days = fn (): array => DB::table('server_daily_stats')->orderBy('day')->get()->map(fn (object $day): array => [...(array) $day,
        'hours' => json_decode($day->hours, true), 'disk_lows' => json_decode($day->disk_lows, true), 'disk_samples' => json_decode($day->disk_samples, true)])->all();
    $empty = ['server_id' => $server->id, 'samples' => 0, 'pressure_samples' => 0, 'cpu_short' => 0, 'memory_short' => 0, 'io_short' => 0, 'load_over' => 0,
        'memory_over' => 0, 'hours' => [], 'disk_lows' => [], 'disk_samples' => []];
    expect($days())->toEqual([
        [...$empty, 'day' => '2026-11-24', 'samples' => 2, 'pressure_samples' => 2, 'cpu_short' => 1, 'hours' => [['at' => '2026-11-24T13:00:00+00:00',
            'cpu' => 50, 'load' => 0.5, 'memory' => 60, 'cpu_some' => 12, 'memory_some' => null, 'io_some' => 2, 'disks' => ['/' => 55]]], 'disk_lows' => ['/' => 50], 'disk_samples' => ['/' => 2]],
        [...$empty, 'day' => '2026-11-25'],
        [...$empty, 'day' => '2026-11-26', 'samples' => 1, 'load_over' => 1, 'memory_over' => 1, 'hours' => [['at' => '2026-11-26T10:00:00+00:00',
            'cpu' => 20, 'load' => 2.5, 'memory' => 90, 'cpu_some' => null, 'memory_some' => null, 'io_some' => null, 'disks' => ['/' => 60, '/srv' => 10]]],
            'disk_lows' => ['/' => 60, '/srv' => 10], 'disk_samples' => ['/' => 1, '/srv' => 1]],
        [...$empty, 'day' => '2026-11-27', 'samples' => 1, 'hours' => [['at' => '2026-11-27T06:00:00+00:00', 'cpu' => 10, 'load' => 0.5, 'memory' => 50,
            'cpu_some' => null, 'memory_some' => null, 'io_some' => null, 'disks' => ['/' => 50]]], 'disk_lows' => ['/' => 50], 'disk_samples' => ['/' => 1]],
    ]);

    // A later pass leaves days before yesterday as they are, even if a sample appeared for one of them.
    $before = $days();
    metricsSamples($server, [[CarbonImmutable::parse('2026-11-24T20:00:00Z'), ['cpu' => 100.0]]]);
    rollUpEvent()->run(app());
    expect($days())->toBe($before);

    // Fifteen days on, the prune drops the days before the retention window with the samples.
    $this->travelTo(CarbonImmutable::parse('2026-12-10T07:00:00Z'));
    collect(app(Schedule::class)->events())->sole(fn (Event $event): bool => $event->description === 'servers:prune-samples')->run(app());
    expect(DB::table('server_daily_stats')->orderBy('day')->pluck('day')->all())->toBe(['2026-11-26', '2026-11-27']);
});

it('counts a report from just before midnight that arrives after the day was rolled up', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-28T00:05:00Z'));
    $server = metricsServer('web-1', addedDaysAgo: 2);
    metricsSamples($server, [[CarbonImmutable::parse('2026-11-27T23:58:00Z'), ['cpu' => 10.0]]]);
    rollUpEvent()->run(app());
    $yesterday = fn (): object => DB::table('server_daily_stats')->where('day', '2026-11-27')->sole();
    expect($yesterday()->samples)->toBe(1);

    // The agent was offline for a few minutes: its 23:59 sample arrives at 00:08, inside the ingest's ten minutes.
    $this->travelTo(CarbonImmutable::parse('2026-11-28T00:08:00Z'));
    metricsSamples($server, [[CarbonImmutable::parse('2026-11-27T23:59:00Z'), ['cpu' => 80.0]]]);
    $this->travelTo(CarbonImmutable::parse('2026-11-28T01:05:00Z'));
    rollUpEvent()->run(app());

    expect($yesterday()->samples)->toBe(2)
        ->and(json_decode($yesterday()->hours, true)[0]['cpu'])->toEqual(80);
});

it('words what 14 days of each resource say, and filters the list by it on the server', function (): void {
    // One sample an hour stands for a fully covered day here.
    config(['servers.interval_seconds' => 3600]);
    // CPU waits 30 % in the ten working hours: short. Disk I/O waits 2 %: neither tight nor unused.
    metricsFortnight(metricsServer('busy'), fn (int $hour): array => ['cpu' => 60.0,
        'pressure' => ['cpu' => ['some' => $hour >= 9 && $hour < 19 ? 30.0 : 1.0], 'memory' => ['some' => 0.0], 'io' => ['some' => 2.0]]]);
    // A healthy server with a nightly backup at 02:00: RAM up to 75 %, 7 % disk I/O waiting (under the 10 % line); CPU idle.
    metricsFortnight(metricsServer('backup'), fn (int $hour): array => ['cpu' => 10.0, 'memory' => $hour === 2 ? 75.0 : 50.0,
        'pressure' => ['cpu' => ['some' => 0.5], 'memory' => ['some' => 0.0], 'io' => ['some' => $hour === 2 ? 7.0 : 2.0]]]);
    // At 02:00 RAM 88 % (within 5 of its 90 %) and 12 % disk I/O waiting (over the line in 1 of 24 samples, under the short share).
    metricsFortnight(metricsServer('tight'), fn (int $hour): array => ['cpu' => 60.0, 'memory' => $hour === 2 ? 88.0 : 50.0,
        'pressure' => ['cpu' => ['some' => 1.0], 'memory' => ['some' => 0.0], 'io' => ['some' => $hour === 2 ? 12.0 : 2.0]]]);
    // No PSI: 3 per vCPU at 01:00 (1 of 24 samples, under the short share), the disk over its 90 % all day, RAM idle.
    metricsFortnight(metricsServer('legacy'), fn (int $hour): array => ['cpu' => 50.0, 'load' => $hour === 1 ? 3.0 : 0.5, 'memory' => 30.0, 'disks' => ['/' => 92.0]]);
    // /srv grows a point a day from 60 %: 73 % yesterday, full in 27 days.
    metricsFortnight(metricsServer('growing'), fn (int $hour, int $day): array => ['cpu' => 50.0, 'disks' => ['/srv' => 60.0 + $day]]);
    // One load spike on one day is no pattern; a nearly empty /boot/efi says nothing about the server.
    metricsFortnight(metricsServer('fine'), fn (int $hour, int $day): array => ['cpu' => 50.0, 'memory' => 60.0, 'load' => $day === 5 && $hour === 13 ? 3.0 : 0.5,
        'disks' => ['/' => 60.0, '/boot/efi' => 2.0]]);
    // A disk first mounted at 23:00 yesterday, already over 90 %: its one sample does not cover the day.
    metricsFortnight(metricsServer('mounted'), fn (int $hour, int $day): array => ['cpu' => 50.0, 'memory' => 60.0,
        'disks' => ['/' => 60.0, ...($day === 13 && $hour === 23 ? ['/mnt' => 95.0] : [])]]);
    // Installed yesterday evening: two samples with the disk over 90 % do not make a day over the threshold all day.
    metricsSamples(metricsServer('installed'), [[CarbonImmutable::parse('2026-11-26T22:00:00Z'), ['disks' => ['/' => 95.0]]],
        [CarbonImmutable::parse('2026-11-26T23:00:00Z'), ['disks' => ['/' => 95.0]]]]);
    rollUpEvent()->run(app());

    $verdicts = fn (string $name): array => $this->get('/servers/'.Server::query()->where('name', $name)->sole()->id)->inertiaProps('verdicts');
    $verdict = fn (string $resource, string $kind, array $extra = []): array => ['resource' => $resource, 'mount' => null, 'kind' => $kind, 'of_days' => 14,
        'percent' => null, 'days' => null, 'at' => null, ...$extra];
    expect($verdicts('busy'))->toBe([$verdict('cpu', 'short', ['percent' => 42])])
        ->and($verdicts('backup'))->toBe([$verdict('cpu', 'unused')])
        ->and($verdicts('tight'))->toBe([$verdict('memory', 'tight', ['days' => 14, 'at' => '2026-11-26T02:00:00+00:00']),
            $verdict('io', 'tight', ['days' => 14, 'at' => '2026-11-26T02:00:00+00:00'])])
        ->and($verdicts('legacy'))->toBe([$verdict('cpu', 'tight', ['days' => 14, 'at' => '2026-11-26T01:00:00+00:00']), $verdict('memory', 'unused'),
            $verdict('disk', 'over', ['mount' => '/', 'days' => 14])])
        ->and($verdicts('growing'))->toBe([$verdict('disk', 'full_in', ['mount' => '/srv', 'days' => 27])])
        ->and($verdicts('fine'))->toBe([])
        ->and($verdicts('installed'))->toBe([])
        ->and($verdicts('mounted'))->toBe([]);

    $names = fn (string $filter): array => collect($this->get('/servers?filter[verdict]='.$filter)->inertiaProps('servers'))->pluck('name')->all();
    expect($names('tight'))->toBe(['busy', 'growing', 'legacy', 'tight'])
        ->and($names('unused'))->toBe(['backup', 'legacy']);
    $this->get('/servers?filter[verdict]=tight')->assertInertia(fn (Assert $page): Assert => $page
        ->where('filters.verdict.value', 'tight')->where('servers_pagination.total', 4));
    $this->get('/servers?filter[verdict]=busy')->assertSessionHasErrors('filter.verdict');
});

it('summarises the last 24 hours per row and sorts by exactly the numbers it shows, PSI before load, rows without a number last either way', function (): void {
    $minutes = fn (int $count, array $values, int $from = 60): array => array_map(fn (int $minute): array => [now()->subMinutes($from - $minute)->toImmutable(), $values],
        range(0, $count - 1));
    $waits = fn (float $cpu, float $io): array => ['cpu' => ['some' => $cpu], 'memory' => ['some' => 0.0], 'io' => ['some' => $io]];
    // Waits 20 % for disk I/O in every sample: over the line all the time.
    metricsSamples(metricsServer('psi-high'), $minutes(30, ['pressure' => $waits(1.0, 20.0)]));
    // Waits 2 %, mostly CPU.
    metricsSamples(metricsServer('psi-low'), $minutes(30, ['pressure' => $waits(2.0, 0.5)]));
    // No PSI: at its load threshold in half of the samples.
    metricsSamples(metricsServer('nopsi-busy'), [...$minutes(15, ['load' => 2.0], 60), ...$minutes(15, ['load' => 0.5], 30)]);
    // No PSI, and RAM at 95 % until 6 minutes ago, then 50 %: the peak is 95, the level held for the 10-minute alert 50.
    metricsSamples(metricsServer('nopsi-idle'), [...$minutes(25, ['memory' => 95.0], 30), ...$minutes(5, ['memory' => 50.0], 5)]);
    Server::named('awaiting')->issueToken();
    // Last reported 30 hours ago at 70 % RAM: no 24-hour figures, so a dash, never its newest sample.
    metricsSamples(metricsServer('silent'), [[now()->subHours(30)->toImmutable(), ['memory' => 70.0]]]);

    // The name and the number each row shows (a server without metrics shows none), in the order of the page.
    $shown = function (string $sort): array {
        $page = $this->get('/servers?sort='.$sort);
        $metrics = collect($page->inertiaProps('metrics'))->keyBy('server_id');

        return collect($page->inertiaProps('servers'))->map(fn (array $server): array => [$server['name'], ltrim($sort, '-') === 'memory'
            ? $metrics[$server['id']]['memory_peak'] ?? null
            : $metrics[$server['id']]['waiting_share'] ?? $metrics[$server['id']]['load_busy_share'] ?? null])->all();
    };
    expect($shown('waiting'))->toEqual([['psi-high', 20], ['psi-low', 2], ['nopsi-busy', 50], ['nopsi-idle', 0], ['awaiting', null], ['silent', null]])
        ->and($shown('-waiting'))->toEqual([['psi-low', 2], ['psi-high', 20], ['nopsi-idle', 0], ['nopsi-busy', 50], ['awaiting', null], ['silent', null]])
        // RAM by the 24-hour peak, not the newest sample.
        ->and($shown('memory'))->toEqual([['nopsi-idle', 95], ['nopsi-busy', 50], ['psi-high', 50], ['psi-low', 50], ['awaiting', null], ['silent', null]])
        ->and($shown('-memory'))->toEqual([['nopsi-busy', 50], ['psi-high', 50], ['psi-low', 50], ['nopsi-idle', 95], ['awaiting', null], ['silent', null]]);

    $metrics = collect($this->get('/servers?sort=name')->inertiaProps('metrics'))->keyBy('server_id');
    $of = fn (string $name): array => $metrics[Server::query()->where('name', $name)->sole()->id];
    expect($metrics)->toHaveCount(5)
        ->and(Arr::only($of('silent'), ['waiting_share', 'load_busy_share', 'memory_peak', 'disks']))
        ->toEqual(['waiting_share' => null, 'load_busy_share' => null, 'memory_peak' => null, 'disks' => [['mount' => '/', 'peak' => null, 'full_in_days' => null]]])
        ->and(Arr::except($of('psi-high'), ['server_id', 'series']))->toEqual(['psi' => true, 'waiting_share' => 20, 'waiting_cause' => 'io', 'waiting_line' => 10,
            'load_busy_share' => 0, 'short' => true, 'memory_peak' => 50, 'disks' => [['mount' => '/', 'peak' => 50, 'full_in_days' => null]]])
        ->and($of('psi-low')['waiting_cause'])->toBe('cpu')
        ->and($of('psi-low')['short'])->toBeFalse()
        ->and(Arr::only($of('nopsi-busy'), ['psi', 'waiting_share', 'waiting_cause', 'load_busy_share', 'short']))
        ->toEqual(['psi' => false, 'waiting_share' => null, 'waiting_cause' => null, 'load_busy_share' => 50, 'short' => true])
        ->and($of('nopsi-idle')['memory_peak'])->toEqual(95)
        // 48 half-hour peaks, oldest first: the last hour is in the last two.
        ->and($of('nopsi-busy')['series'])->toHaveCount(48)
        ->and(array_slice($of('nopsi-busy')['series'], 45))->toEqual([['waiting' => null, 'load' => null], ['waiting' => null, 'load' => 2], ['waiting' => null, 'load' => 0.5]]);

    // The level each alert holds comes with the row (the meters' Warning): the lowest over the alert's duration, or none
    // while a missed report breaks the streak.
    $held = collect($this->get('/servers?sort=name')->inertiaProps('servers'))->pluck('held', 'name');
    expect($held['nopsi-idle'])->toEqual(['memory' => 50, 'disks' => ['/' => 50]])
        // RAM (10 minutes) is covered by the newest 15 samples; the disk's 15 minutes reach back over a 16-minute gap.
        ->and($held['nopsi-busy'])->toEqual(['memory' => 50, 'disks' => []])
        ->and($held['awaiting'])->toEqual(['memory' => null, 'disks' => []]);
});

it('charts 24 hours from the samples and 7 or 14 days from the rolled-up days with today so far, without ignored mounts', function (): void {
    $server = metricsServer('web-1', settings: ['ignored_mounts' => ['/boot']]);
    $disks = fn (float $root): array => ['/' => $root, '/boot' => 30.0];
    metricsSamples($server, [
        [CarbonImmutable::parse('2026-11-20T10:00:00Z'), ['cpu' => 70.0, 'disks' => $disks(40.0)]],
        [CarbonImmutable::parse('2026-11-20T10:20:00Z'), ['cpu' => 30.0, 'disks' => $disks(41.0)]],
        // Older than 24 hours: only in the days.
        [CarbonImmutable::parse('2026-11-26T06:59:00Z'), ['cpu' => 90.0, 'disks' => $disks(42.0)]],
        [CarbonImmutable::parse('2026-11-27T06:01:00Z'), ['cpu' => 10.0, 'disks' => $disks(43.0), 'pressure' => ['io' => ['some' => 3.0]]]],
        [CarbonImmutable::parse('2026-11-27T06:03:00Z'), ['cpu' => 15.0, 'disks' => $disks(44.0)]],
    ]);
    rollUpEvent()->run(app());
    $history = fn (string $range = ''): array => $this->get("/servers/{$server->id}".($range === '' ? '' : '?range='.$range))->inertiaProps('history');
    $point = fn (string $at, float $cpu, float $root, ?float $io = null): array => ['at' => $at, 'cpu' => $cpu, 'load' => 0.5, 'memory' => 50,
        'cpu_some' => null, 'memory_some' => null, 'io_some' => $io, 'disks' => ['/' => $root]];

    expect($history())->toEqual(['range' => '24h', 'step_seconds' => 300, 'psi' => true,
        'points' => [$point('2026-11-27T06:00:00+00:00', 15, 44, 3)], 'lows' => []]);
    expect($history('7d'))->toEqual(['range' => '7d', 'step_seconds' => 3600, 'psi' => true, 'points' => [
        $point('2026-11-20T10:00:00+00:00', 70, 41), $point('2026-11-26T06:00:00+00:00', 90, 42), $point('2026-11-27T06:00:00+00:00', 15, 44, 3),
    ], 'lows' => ['/' => [['at' => '2026-11-20T00:00:00+00:00', 'used' => 40], ['at' => '2026-11-26T00:00:00+00:00', 'used' => 42]]]]);
    expect($history('14d')['points'])->toHaveCount(3);
    $this->get("/servers/{$server->id}?range=30d")->assertSessionHasErrors('range');
});

it('reads any stored shape of a sample: other JSON types are no value, an incomplete disk is left out, the roll-up counts only what is there', function (): void {
    $server = metricsServer('legacy', addedDaysAgo: 2);
    $base = ['cpu' => ['cores' => 2, 'used_percent' => 20], 'load' => ['1' => 0, '5' => 1, '15' => 0], 'memory' => ['total_bytes' => 100, 'available_bytes' => 50],
        'host' => ['uptime_seconds' => 1, 'reboot_required' => null], 'updates' => ['pending' => null, 'security' => null]];
    $at = CarbonImmutable::parse('2026-11-26T10:00:00Z');
    $shapes = [
        [...$base, 'filesystems' => ['mount' => '/', 'total_bytes' => 100, 'free_bytes' => 50]],
        [...$base, 'cpu' => ['cores' => 'two', 'used_percent' => '20'], 'memory' => ['total_bytes' => '100', 'available_bytes' => 50], 'filesystems' => 'none'],
        [...$base, 'filesystems' => [['mount' => '/', 'total_bytes' => 100], ['total_bytes' => 100, 'free_bytes' => 50], ['mount' => '/data', 'total_bytes' => 100, 'free_bytes' => '50'],
            ['mount' => '/srv', 'total_bytes' => 100, 'free_bytes' => 25], ['mount' => 7, 'total_bytes' => 100, 'free_bytes' => 25], 'disk']],
        [...$base, 'pressure' => ['cpu' => ['some' => '5'], 'io' => ['some' => 2]], 'filesystems' => [['mount' => '/srv', 'total_bytes' => 100, 'free_bytes' => 50],
            ['mount' => '/srv', 'total_bytes' => 100, 'free_bytes' => 10]]],
    ];
    DB::table('server_samples')->insert(array_map(fn (array $metrics, int $minute): array => ['server_id' => $server->id, 'sample_id' => (string) Str::uuid(),
        'observed_at' => $at->addMinutes($minute)->format('Y-m-d H:i:s.uP'), 'received_at' => $at->addMinutes($minute)->format('Y-m-d H:i:s.uP'),
        'metrics' => json_encode($metrics, JSON_THROW_ON_ERROR)], $shapes, array_keys($shapes)));

    $columns = DB::table('server_samples')->orderBy('observed_at')->get(['cpu_percent', 'load_per_vcpu', 'memory_used_percent', 'pressure_cpu', 'pressure_io', 'waiting_percent', 'disk_used'])
        ->map(fn (object $row): array => [...(array) $row, 'disk_used' => json_decode($row->disk_used, true)])->all();
    expect($columns)->toEqual([
        ['cpu_percent' => 20, 'load_per_vcpu' => 0.5, 'memory_used_percent' => 50, 'pressure_cpu' => null, 'pressure_io' => null, 'waiting_percent' => null, 'disk_used' => []],
        ['cpu_percent' => null, 'load_per_vcpu' => null, 'memory_used_percent' => null, 'pressure_cpu' => null, 'pressure_io' => null, 'waiting_percent' => null, 'disk_used' => []],
        ['cpu_percent' => 20, 'load_per_vcpu' => 0.5, 'memory_used_percent' => 50, 'pressure_cpu' => null, 'pressure_io' => null, 'waiting_percent' => null, 'disk_used' => ['/srv' => 75]],
        // A mount named twice keeps one value.
        ['cpu_percent' => 20, 'load_per_vcpu' => 0.5, 'memory_used_percent' => 50, 'pressure_cpu' => null, 'pressure_io' => 2, 'waiting_percent' => 2, 'disk_used' => ['/srv' => 90]],
    ]);

    rollUpEvent()->run(app());
    $day = DB::table('server_daily_stats')->where('day', '2026-11-26')->sole();
    expect($day->samples)->toBe(4)
        ->and($day->pressure_samples)->toBe(1)
        ->and(json_decode($day->disk_samples, true))->toBe(['/srv' => 2])
        ->and(json_decode($day->disk_lows, true))->toEqual(['/srv' => 75]);
});

it('shows and sorts a server whose disks all report no size as having no disk figure, last either way', function (): void {
    metricsSamples(metricsServer('full'), [[now()->subMinute()->toImmutable(), ['disks' => ['/' => 95.0]]]]);
    metricsSamples(metricsServer('half'), [[now()->subMinute()->toImmutable(), ['disks' => ['/' => 50.0]]]]);
    $empty = metricsServer('sizeless');
    DB::table('server_samples')->insert(['server_id' => $empty->id, 'sample_id' => (string) Str::uuid(), 'observed_at' => now()->subMinute()->format('Y-m-d H:i:s.uP'),
        'received_at' => now()->subMinute()->format('Y-m-d H:i:s.uP'), 'metrics' => json_encode(['cpu' => ['cores' => 2, 'used_percent' => 20],
            'load' => ['1' => 0, '5' => 1, '15' => 0], 'memory' => ['total_bytes' => 100, 'available_bytes' => 50],
            'filesystems' => [['mount' => '/', 'total_bytes' => 0, 'free_bytes' => 0]],
            'host' => ['uptime_seconds' => 1, 'reboot_required' => null], 'updates' => ['pending' => null, 'security' => null]], JSON_THROW_ON_ERROR)]);

    $shown = fn (string $sort): array => collect($this->get('/servers?sort='.$sort)->inertiaProps('servers'))
        ->map(fn (array $server): array => [$server['name'], $server['disks'][0] ?? null])->all();
    expect($shown('disk'))->toEqual([['full', ['mount' => '/', 'used' => 95]], ['half', ['mount' => '/', 'used' => 50]], ['sizeless', null]])
        ->and($shown('-disk'))->toEqual([['half', ['mount' => '/', 'used' => 50]], ['full', ['mount' => '/', 'used' => 95]], ['sizeless', null]]);
});
