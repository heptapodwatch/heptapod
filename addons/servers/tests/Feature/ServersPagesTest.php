<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Addons\Servers\Server;
use Heptapod\Contracts\InstanceFeature;
use Heptapod\Models\Site;
use Heptapod\Models\User;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Support\SessionKey;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../Pest.php';

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-27T07:00:00Z'));
});

function serversUser(string $role): User
{
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

/** A stored sample as ingest writes it (ingest only takes the last 10 minutes, so history is staged here). */
function storeServerSample(Server $server, CarbonImmutable $observedAt, float $cpu = 20.0, int $rootFreeBytes = 50, int $availableBytes = 50): void
{
    DB::table('server_samples')->insert(['server_id' => $server->id, 'sample_id' => (string) Str::uuid(),
        'observed_at' => $observedAt->format('Y-m-d H:i:s.uP'), 'received_at' => $observedAt->format('Y-m-d H:i:s.uP'),
        'metrics' => json_encode(['cpu' => ['cores' => 2, 'used_percent' => $cpu], 'load' => ['1' => 0.5, '5' => 1.0, '15' => 1.5],
            'memory' => ['total_bytes' => 100, 'available_bytes' => $availableBytes], 'filesystems' => [['mount' => '/', 'total_bytes' => 100, 'free_bytes' => $rootFreeBytes]],
            'host' => ['uptime_seconds' => 3600, 'reboot_required' => null], 'updates' => ['pending' => null, 'security' => null]], JSON_THROW_ON_ERROR)]);
}

it('shows servers to Owners and Admins only', function (string $role, bool $allowed): void {
    $this->actingAs(serversUser($role));

    $this->get('/servers')->assertStatus($allowed ? 200 : 403);
    $this->post('/servers', ['name' => 'web-1'])->assertStatus($allowed ? 302 : 403);
    $this->get('/settings/profile')->assertInertia(fn (Assert $page): Assert => $page->where('auth.canViewServers', $allowed));
})->with([['Owner', true], ['Admin', true], ['Member', false]]);

it('moves the stored servers switch into the instance features and back, keeping its value on every rerun', function (): void {
    $stored = static fn (): array => DB::table('settings')->where(static fn ($query) => $query->where(['group' => 'servers', 'name' => 'enabled'])
        ->orWhere(['group' => 'features', 'name' => 'servers']))->orderBy('group')->get(['group', 'name', 'payload'])
        ->map(static fn (object $row): string => "{$row->group}.{$row->name}={$row->payload}")->all();
    // The switch as v0.22.0 stored it, on like reef's.
    DB::table('settings')->where(['group' => 'features', 'name' => 'servers'])->delete();
    DB::table('settings')->insert(['group' => 'servers', 'name' => 'enabled', 'payload' => 'true', 'locked' => false]);
    $migration = require dirname(__DIR__, 2).'/database/migrations/2026_11_29_500000_move_servers_switch_to_instance_features.php';

    $migration->up();
    $migration->up();
    expect($stored())->toBe(['features.servers=true']);
    $this->actingAs(serversUser('Owner'))->get('/servers')->assertOk();

    $migration->down();
    $migration->down();
    expect($stored())->toBe(['servers.enabled=true']);

    // Neither key (a settings table that lost it): servers start off, and the way back still works.
    DB::table('settings')->where(['group' => 'servers', 'name' => 'enabled'])->delete();
    $migration->up();
    $migration->up();
    expect($stored())->toBe(['features.servers=false']);
    $migration->down();
    expect($stored())->toBe(['servers.enabled=false']);
});

it('drops the stored servers switch, so servers are on whatever it held, and restores it off on the way back', function (): void {
    $stored = static fn (): array => DB::table('settings')->where(['group' => 'features', 'name' => 'servers'])->pluck('payload')->all();
    DB::table('settings')->insert(['group' => 'features', 'name' => 'servers', 'payload' => 'false', 'locked' => false]);
    // Tolerated on read until the migration runs.
    $this->actingAs(serversUser('Owner'))->get('/servers')->assertOk();
    $migration = require dirname(__DIR__, 2).'/database/migrations/2026_12_14_100000_drop_servers_switch.php';

    $migration->up();
    $migration->up();
    expect($stored())->toBe([]);
    $this->get('/servers')->assertOk();

    $migration->down();
    $migration->down();
    expect($stored())->toBe(['false']);
});

it('opens a new server awaiting its first report with the install command parts and a token shown once', function (): void {
    config(['heptapod.version' => 'v0.19.0', 'app.url' => 'https://monitor.example.com']);
    $this->actingAs(serversUser('Admin'));

    $response = $this->post('/servers', ['name' => 'solitary-darkness']);
    $server = Server::query()->sole();
    $response->assertRedirect("/servers/{$server->id}");
    $token = session(SessionKey::FLASH_DATA)['server_token'];
    expect($token)->toMatch('/^hpa_'.$server->public_id.'_[A-Za-z0-9_-]{43}$/')
        ->and($server->token_hash)->toBe(hash('sha256', substr($token, strlen('hpa_'.$server->public_id.'_'))));

    $this->get("/servers/{$server->id}")->assertInertia(fn (Assert $page): Assert => $page->component('servers/show')
        ->where('server.state', 'awaiting')->where('server.values', null)->where('history.points', [])
        ->where('install', ['endpoint' => 'https://monitor.example.com/agent/v1/report', 'installed_version' => 'v0.19.0', 'version' => 'v0.19.0',
            'release_url' => 'https://github.com/heptapodwatch/heptapod/releases/download/v0.19.0']));
    // The token is never part of a page; only the one redirect after creating or rotating carries it.
    expect(session(SessionKey::FLASH_DATA))->toBeNull();
});

it('lists every server with its state from the newest sample, "No report" after two missed intervals', function (): void {
    $this->actingAs(serversUser('Owner'));
    foreach (['awaiting', 'quiet', 'reporting'] as $name) {
        $this->post('/servers', ['name' => $name]);
    }
    $quiet = Server::query()->where('name', 'quiet')->sole();
    $reporting = Server::query()->where('name', 'reporting')->sole();
    $quiet->forceFill(['last_report_at' => now()->subSeconds(121)])->save();
    storeServerSample($quiet, now()->subSeconds(121), rootFreeBytes: 8);
    $reporting->forceFill(['last_report_at' => now()->subSeconds(30)])->save();
    storeServerSample($reporting, now()->subMinutes(2), cpu: 10.0);
    storeServerSample($reporting, now()->subSeconds(30), cpu: 55.5);

    // Problems first by default: No report, then Awaiting, then Reporting.
    $this->get('/servers')->assertInertia(fn (Assert $page): Assert => $page->component('servers/index')
        ->where('servers.0.name', 'quiet')->where('servers.0.state', 'no_report')
        ->where('servers.0.values.filesystems.0.free_bytes', 8)
        ->where('servers.1.name', 'awaiting')->where('servers.1.state', 'awaiting')->where('servers.1.values', null)
        ->where('servers.2.state', 'reporting')->where('servers.2.values.cpu_used_percent', 55.5)
        ->where('defaults', ['disk_percent' => 90, 'disk_minutes' => 15, 'mounts' => [], 'memory_percent' => 90, 'memory_minutes' => 10,
            'load_per_core' => 2, 'load_minutes' => 15, 'no_report_minutes' => 2, 'reboot_pending_days' => 14])
        // The 5-minute load, the one its alert threshold reads.
        ->where('servers.2.values.load_5', 1)
        ->where('servers.2.thresholds.no_report_minutes', 2));
});

it('refreshes the values without recomputing the charts', function (): void {
    $this->actingAs(serversUser('Owner'));
    $this->post('/servers', ['name' => 'web-1']);
    $server = Server::query()->sole();
    storeServerSample($server, now());
    $version = $this->get("/servers/{$server->id}")->inertiaPage()['version'];

    DB::enableQueryLog();
    $this->get("/servers/{$server->id}", ['X-Inertia' => 'true', 'X-Inertia-Version' => $version,
        'X-Inertia-Partial-Component' => 'servers/show', 'X-Inertia-Partial-Data' => 'server'])
        ->assertOk()->assertJsonPath('props.server.values.cpu_used_percent', 20)->assertJsonMissingPath('props.history');

    expect(collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'to_timestamp')))->toBeEmpty();
});

it('removes a server with its samples', function (): void {
    $this->actingAs(serversUser('Owner'));
    $this->post('/servers', ['name' => 'web-1']);
    $server = Server::query()->sole();
    storeServerSample($server, now());

    $this->delete("/servers/{$server->id}")->assertRedirect('/servers')->assertInertiaFlash('toast.message', 'web-1 removed.');

    expect(Server::query()->count())->toBe(0)->and(DB::table('server_samples')->count())->toBe(0);
});

it('deletes only samples older than 14 days on its hourly schedule', function (): void {
    $this->actingAs(serversUser('Owner'));
    $this->post('/servers', ['name' => 'web-1']);
    $server = Server::query()->sole();
    storeServerSample($server, now()->subDays(14)->subSecond());
    storeServerSample($server, now()->subDays(14)->addSecond());
    $prune = collect(app(Schedule::class)->events())->sole(fn (Event $event): bool => $event->description === 'servers:prune-samples');
    expect($prune->expression)->toBe('0 * * * *');

    $prune->run(app());

    expect(DB::table('server_samples')->pluck('observed_at')->map(fn (string $at): string => CarbonImmutable::parse($at)->toIso8601String())->all())
        ->toBe([now()->subDays(14)->addSecond()->toIso8601String()]);
});

it('adds no layout query on a server table for Members and at most one for Owners', function (string $role): void {
    $this->actingAs(serversUser($role))->get('/settings/profile')->assertOk();
    DB::enableQueryLog();
    DB::flushQueryLog();
    $this->get('/settings/profile')->assertOk();
    $serverQueries = array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $query): bool => preg_match('/\bserver(s|_issues|_samples)\b/', $query) === 1);
    DB::disableQueryLog();

    expect(count($serverQueries))->toBeLessThanOrEqual($role === 'Member' ? 0 : 1);
})->with(['Owner', 'Member']);

it('marks the deploys of the linked sites the viewer can see on the server page, and none while deploys are off', function (): void {
    config(['heptapod.features.deploys' => true]);
    InstanceFeature::Deploys->turn(true);
    $this->actingAs(serversUser('Owner'));
    $this->post('/servers', ['name' => 'web-1']);
    $server = Server::query()->sole();
    $linked = Site::factory()->create(['friendly_name' => 'Shop']);
    $elsewhere = Site::factory()->create();
    DB::table('server_sites')->insert(['site_id' => $linked->id, 'server_id' => $server->id, 'created_at' => now()]);
    foreach ([$linked, $elsewhere] as $site) {
        DB::table('deploys')->insert(['site_id' => $site->id, 'started_at' => now()->subHours(2), 'finished_at' => now()->subHours(2)->addMinutes(3),
            'grace_until' => now()->subHours(2)->addMinutes(4), 'ref' => 'a1b2c3']);
    }
    // Older than the 24-hour range: left out until the 7-day range is chosen.
    DB::table('deploys')->insert(['site_id' => $linked->id, 'started_at' => now()->subDays(3), 'grace_until' => now()->subDays(3)->addMinutes(5)]);

    $this->get("/servers/{$server->id}")->assertOk()->assertInertia(fn (Assert $page): Assert => $page->has('deploys', 1)
        ->where('deploys.0.site_name', 'Shop')->where('deploys.0.ref', 'a1b2c3')->where('deploys.0.finished_at', '2026-11-27T05:03:00+00:00'));
    $this->get("/servers/{$server->id}?range=7d")->assertOk()->assertInertia(fn (Assert $page): Assert => $page->has('deploys', 2));

    InstanceFeature::Deploys->turn(false);
    $this->get("/servers/{$server->id}")->assertOk()->assertInertia(fn (Assert $page): Assert => $page->has('deploys', 0));
});
