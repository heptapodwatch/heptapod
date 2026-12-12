<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Actions\CreateApiToken;
use Heptapod\Addons\Channels\TemplateMail;
use Heptapod\Addons\Servers\Server;
use Heptapod\Addons\Servers\ServerIssue;
use Heptapod\Addons\Servers\ServerToken;
use Heptapod\Contracts\DiskSpaceReader;
use Heptapod\Contracts\InstanceFeature;
use Heptapod\Enums\HealthStatus;
use Heptapod\Models\Site;
use Heptapod\Models\SystemIssue;
use Heptapod\SystemHealth\DiskSpaceIssues;
use Heptapod\Testing\FakeDiskSpaceReader;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

require_once __DIR__.'/../Pest.php';
require_once __DIR__.'/../../../../tests/Support/SystemIssueRecipients.php';

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-11T07:00:00Z'));
    $this->agentDirectory = storage_path('framework/testing/host-agent-'.bin2hex(random_bytes(6)));
    File::ensureDirectoryExists($this->agentDirectory);
    // Production writes the token as the agent's group, which the token service runs with (compose.prod.yaml); a test
    // process may only hand a file to a group of its own.
    config(['servers.host_agent.directory' => $this->agentDirectory, 'servers.host_agent.group' => posix_getegid(), 'mail.default' => 'smtp']);
    Mail::fake();
});

afterEach(function (): void {
    File::deleteDirectory($this->agentDirectory);
});

/** The token the bundled agent reads, after the start-up provisioning wrote it. */
function hostAgentToken(TestCase $test): string
{
    $test->artisan('heptapod:host-agent')->assertSuccessful();

    return trim((string) file_get_contents(config()->string('servers.host_agent.directory').'/token'));
}

/**
 * One agent report as the bundled agent sends it: every mount of $disks at that share used, RAM 50 %, load 1 on 4 vCPU.
 *
 * @param  array<string, array{float|int, int}>  $disks  mount => [percent used, total bytes]
 * @param  array{uptime_seconds?: int, reboot_required?: bool|null}  $host  over up an hour without a reboot required
 */
function hostReport(TestCase $test, string $token, array $disks = ['/' => [50, 100_000_000_000]], array $host = []): TestResponse
{
    $sample = ['sample_id' => (string) Str::uuid(), 'observed_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
        'agent' => ['version' => '0.3.0', 'os' => 'linux', 'arch' => 'amd64', 'distro' => 'Debian 13', 'kernel' => '6.12.0-1-amd64'],
        'host' => ['hostname' => 'heptapod-host', 'uptime_seconds' => 3600, 'reboot_required' => false, 'ips' => [], ...$host],
        'cpu' => ['cores' => 4, 'used_percent' => 20], 'load' => ['1' => 1.0, '5' => 1.0, '15' => 1.0],
        'memory' => ['total_bytes' => 8_000_000_000, 'available_bytes' => 4_000_000_000],
        'filesystems' => array_map(static fn (string $mount, array $disk): array => ['mount' => $mount, 'total_bytes' => $disk[1],
            'free_bytes' => (int) round($disk[1] * (100 - $disk[0]) / 100)], array_keys($disks), $disks),
        'updates' => ['pending' => null, 'security' => null]];

    return $test->call('POST', '/agent/v1/report', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$token],
        content: json_encode($sample, JSON_THROW_ON_ERROR));
}

/**
 * Reports once a minute, $count times.
 *
 * @param  array<string, array{float|int, int}>  $disks
 */
function hostMinutes(TestCase $test, string $token, int $count, array $disks): void
{
    for ($i = 0; $i < $count; $i++) {
        hostReport($test, $token, $disks)->assertStatus(202);
        $test->travel(60)->seconds();
    }
}

/** A server added through "Add server", with its agent token. @return array{Server, string} */
function hostCustomerServer(string $name): array
{
    $server = Server::named($name);

    return [$server, $server->issueToken()->plainText()];
}

function hostServersOn(bool $on): void
{
    config(['heptapod.features.servers' => $on]);
    InstanceFeature::Servers->turn($on);
}

it('gives the bundled agent its token without any step, readable by its group only, converging on the token file on every run', function (): void {
    $this->artisan('heptapod:host-agent')->doesntExpectOutputToContain('hpa_')->assertSuccessful();
    $token = trim((string) file_get_contents($this->agentDirectory.'/token'));
    $host = Server::query()->where('own_host', true)->sole();
    expect(ServerToken::parse($token)?->matches($host->token_hash))->toBeTrue()
        ->and(fileperms($this->agentDirectory.'/token') & 0777)->toBe(0640)
        ->and(filegroup($this->agentDirectory.'/token'))->toBe(config()->integer('servers.host_agent.group'))
        ->and(scandir($this->agentDirectory))->toBe(['.', '..', 'token']);

    // A rerun and a reseeded database keep the token the running agent read at its start.
    $this->artisan('heptapod:host-agent')->assertSuccessful();
    Server::query()->delete();
    $this->artisan('heptapod:host-agent')->assertSuccessful();
    expect(trim((string) file_get_contents($this->agentDirectory.'/token')))->toBe($token)
        ->and(Server::query()->where('own_host', true)->count())->toBe(1);
    hostReport($this, $token)->assertStatus(202);

    // A lost file gets a new token, and the old one stops working.
    unlink($this->agentDirectory.'/token');
    $this->travel(1)->minutes();
    $renewed = hostAgentToken($this);
    expect($renewed)->not->toBe($token);
    hostReport($this, $token)->assertUnauthorized();
    hostReport($this, $renewed)->assertStatus(202);
});

it('takes the own host\'s reports while servers are off, and still refuses every other server\'s', function (): void {
    hostServersOn(false);
    [, $customer] = hostCustomerServer('web-1');
    $token = hostAgentToken($this);

    hostReport($this, $token)->assertStatus(202);
    hostReport($this, $customer)->assertNotFound()->assertExactJson(['error' => 'not_found']);
    expect(Server::query()->where('own_host', true)->sole()->hostname)->toBe('heptapod-host');
});

it('keeps the own host out of the servers pages, the API, search, site linking and the server counts', function (): void {
    hostServersOn(true);
    $owner = systemIssueRecipient('Owner');
    [$customer] = hostCustomerServer('web-1');
    $token = hostAgentToken($this);
    // The own host opens a disk issue: it counts nowhere on the servers side.
    hostMinutes($this, $token, 16, ['/' => [95, 100_000_000_000]]);
    $host = Server::query()->where('own_host', true)->sole();
    expect(ServerIssue::query()->where('server_id', $host->id)->whereNull('resolved_at')->count())->toBe(1)
        ->and(DB::table('events')->where('type', 'server.issue_opened')->count())->toBe(0);
    $site = Site::factory()->create();
    $this->actingAs($owner);

    $this->get('/servers')->assertInertia(fn (Assert $page): Assert => $page->has('servers', 1)->where('servers.0.name', 'web-1'));
    $this->get("/servers/{$host->id}")->assertNotFound();
    $this->get('/status')->assertInertia(fn (Assert $page): Assert => $page->where('servers.total', 1)->where('servers.awaiting', 1)
        ->has('servers.issues', 0)->where('overallHealth.mark.servers_failed', 0));
    $this->get('/incidents?filter[type]=server&filter[period]=all')->assertInertia(fn (Assert $page): Assert => $page->has('incidents', 0));
    $this->getJson('/search?q=heptapod')->assertOk()->assertJsonPath('servers', []);
    $this->get("/sites/{$site->id}/settings")->assertInertia(fn (Assert $page): Assert => $page
        ->where('server.servers', [['id' => $customer->id, 'name' => 'web-1', 'ips' => []]]));
    $this->patch("/sites/{$site->id}", ['friendly_name' => $site->friendly_name, 'server_id' => $host->id])->assertSessionHasErrors('server_id');

    $api = app(CreateApiToken::class)($owner, 'tools', ['servers:read']);
    $this->withToken($api)->getJson('/api/servers')->assertOk()->assertJsonPath('data.*.name', ['web-1']);
    $this->withToken($api)->getJson("/api/servers/{$host->id}")->assertNotFound();
});

it('turns the own host\'s disk, memory, load and "No report" issues into system issues on Status, Incidents and System alerts', function (): void {
    $owner = systemIssueRecipient('Owner');
    $this->app->instance(DiskSpaceReader::class, FakeDiskSpaceReader::healthy());
    $token = hostAgentToken($this);
    hostMinutes($this, $token, 16, ['/' => [95, 100_000_000_000], '/srv' => [40, 50_000_000_000]]);
    $this->artisan('heptapod:evaluate-system-issues')->assertSuccessful();

    $issue = SystemIssue::open()->where('kind', 'host_disk_full')->sole();
    expect($issue->scope)->toBe('/')
        ->and($issue->details)->toEqual(['minutes' => 15, 'mount' => '/', 'threshold_percent' => 90, 'used_percent' => 95])
        ->and($issue->severity())->toBe(HealthStatus::Down);
    Mail::assertSent(TemplateMail::class, fn (TemplateMail $mail): bool => $mail->hasTo($owner->email)
        && str_contains($mail->model->subject, 'A disk of the Heptapod server is almost full') && str_contains($mail->render(), 'Used (%)'));
    // Other system issues of this bare test instance (no scheduler heartbeat) open beside it.
    $this->actingAs($owner)->get('/status')->assertInertia(fn (Assert $page): Assert => $page->where('system', fn (Collection $system): bool => $system
        ->contains(fn (array $open): bool => $open['kind'] === 'host_disk_full' && $open['title_key'] === 'system_issue.host_disk_full.title' && $open['details']['mount'] === '/')));
    $this->get('/incidents?filter[type]=system&filter[period]=all')->assertInertia(fn (Assert $page): Assert => $page
        ->where('incidents', fn (Collection $incidents): bool => $incidents->contains(fn (array $incident): bool => $incident['key'] === 'system:'.$issue->id
            && $incident['system_issue']['title_key'] === 'system_issue.host_disk_full.title')));

    // Below the threshold again: the server issue resolves at once, its system issue on the next evaluation.
    hostMinutes($this, $token, 1, ['/' => [60, 100_000_000_000], '/srv' => [40, 50_000_000_000]]);
    $this->artisan('heptapod:evaluate-system-issues')->assertSuccessful();
    expect(SystemIssue::open()->where('kind', 'host_disk_full')->count())->toBe(0);
    Mail::assertSent(TemplateMail::class, fn (TemplateMail $mail): bool => $mail->hasTo($owner->email) && str_contains($mail->model->subject, '[System recovered] A disk of the Heptapod server'));

    // The agent stops: "No report" once the scheduled pass sees it, a system issue on the next evaluation.
    $this->travel(10)->minutes();
    collect(app(Schedule::class)->events())->sole(fn ($event): bool => $event->description === 'servers:evaluate-no-report')->run($this->app);
    $this->artisan('heptapod:evaluate-system-issues')->assertSuccessful();
    expect(SystemIssue::open()->where('kind', 'host_no_report')->sole()->severity())->toBe(HealthStatus::Warn)
        ->and(DB::table('events')->where('type', 'server.issue_opened')->count())->toBe(0);
});

it('shows a reboot the own host has needed for 14 days as a quiet system Warning: on System health and System → Server, no alert, not on Status, in Incidents or the mark', function (): void {
    $owner = systemIssueRecipient('Owner', systemOn: true);
    $this->app->instance(DiskSpaceReader::class, FakeDiskSpaceReader::healthy());
    $token = hostAgentToken($this);
    $since = now();
    hostReport($this, $token, host: ['reboot_required' => true])->assertStatus(202);
    $this->travel(14)->days();
    hostReport($this, $token, host: ['reboot_required' => true, 'uptime_seconds' => 15 * 86400])->assertStatus(202);
    $this->artisan('heptapod:evaluate-system-issues')->assertSuccessful();

    $issue = SystemIssue::open()->where('kind', 'host_reboot_pending')->sole();
    expect($issue->severity())->toBe(HealthStatus::Warn)
        ->and($issue->details)->toBe(['count' => 14, 'since' => $since->utc()->toIso8601String()])
        ->and(DB::table('deliveries')->join('events', 'events.id', '=', 'deliveries.event_id')->where('events.system_issue_id', $issue->id)->count())->toBe(0);
    $this->actingAs($owner)->get('/system')->assertInertia(fn (Assert $page): Assert => $page
        ->where('systemPage.health.systemIssues', fn (Collection $issues): bool => $issues->contains(fn (array $open): bool => $open['kind'] === 'host_reboot_pending'
            && $open['severity'] === 'warn' && $open['title_key'] === 'system_issue.host_reboot_pending.title')));
    $this->get('/system/server')->assertOk()->assertInertia(fn (Assert $page): Assert => $page->where('server.reboot_pending_since', $since->utc()->toIso8601String()));
    $openCount = SystemIssue::open()->count();
    $this->get('/status')->assertInertia(fn (Assert $page): Assert => $page
        ->where('system', fn (Collection $system): bool => ! $system->contains(fn (array $open): bool => $open['kind'] === 'host_reboot_pending'))
        ->where('overallHealth.mark.system_issues', $openCount - 1));
    $this->get('/incidents?filter[type]=system&filter[period]=all')->assertInertia(fn (Assert $page): Assert => $page
        ->where('incidents', fn (Collection $incidents): bool => ! $incidents->contains(fn (array $incident): bool => $incident['key'] === 'system:'.$issue->id)));

    // After a reboot it resolves on the next evaluation, without a recovery alert.
    $this->travel(5)->minutes();
    hostReport($this, $token, host: ['uptime_seconds' => 60])->assertStatus(202);
    $this->artisan('heptapod:evaluate-system-issues')->assertSuccessful();
    expect(SystemIssue::open()->where('kind', 'host_reboot_pending')->count())->toBe(0)
        ->and(DB::table('deliveries')->join('events', 'events.id', '=', 'deliveries.event_id')->where('events.system_issue_id', $issue->id)->count())->toBe(0);
});

it('keeps System health\'s own free-space check for every path while the own host reports the same disk', function (): void {
    $reader = new FakeDiskSpaceReader;
    $this->app->instance(DiskSpaceReader::class, $reader);
    // Every watched path is 85 % full: below 20 % free, short of the host's 90 % disk threshold.
    foreach (app(DiskSpaceIssues::class)->paths() as $path) {
        $reader->samples[$path] = ['free' => 15_000_000_000, 'total' => 100_000_000_000];
    }
    hostReport($this, hostAgentToken($this), ['/' => [85, 100_000_000_000]])->assertStatus(202);

    $this->artisan('heptapod:evaluate-system-issues')->assertSuccessful();
    expect(SystemIssue::open()->where('kind', 'disk_space_low')->count())->toBe(count(app(DiskSpaceIssues::class)->paths()));
});

it('opens "No report" for an own host whose agent never reported, after its start-up grace, and never for a new customer server', function (): void {
    hostServersOn(true);
    $this->app->instance(DiskSpaceReader::class, FakeDiskSpaceReader::healthy());
    [$customer] = hostCustomerServer('web-1');
    $this->artisan('heptapod:host-agent')->assertSuccessful();
    $host = Server::query()->where('own_host', true)->sole();
    $pass = fn () => collect(app(Schedule::class)->events())->sole(fn ($event): bool => $event->description === 'servers:evaluate-no-report')->run($this->app);

    // The grace (5 min) plus "No report after" (2 min) has not passed.
    $this->travel(6)->minutes();
    $pass();
    expect(ServerIssue::query()->count())->toBe(0);

    $this->travel(2)->minutes();
    $pass();
    $issue = ServerIssue::query()->sole();
    expect($issue->server_id)->toBe($host->id)
        ->and($issue->opened_at->equalTo($host->created_at->addMinutes(5 + 2)))->toBeTrue()
        ->and($issue->opened_values)->toBe(['minutes' => 2])
        ->and($customer->refresh()->last_report_at)->toBeNull();
    $this->artisan('heptapod:evaluate-system-issues')->assertSuccessful();
    expect(SystemIssue::open()->where('kind', 'host_no_report')->sole()->details)->toBe(['after_minutes' => 2, 'last_report_at' => null]);
});

it('keeps the own host when its token cannot be written, so System → Server shows it and "No report" opens after the grace', function (): void {
    $this->app->instance(DiskSpaceReader::class, FakeDiskSpaceReader::healthy());
    config(['servers.host_agent.directory' => $this->agentDirectory.'/missing']);

    expect(fn () => $this->artisan('heptapod:host-agent'))->toThrow(ErrorException::class);
    $host = Server::query()->where('own_host', true)->sole();
    $this->actingAs(systemIssueRecipient('Owner'))->get('/system/server')->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page->component('system/server')->where('server.state', 'awaiting'));

    // Past the grace (5 min) plus "No report after" (2 min).
    $this->travel(8)->minutes();
    collect(app(Schedule::class)->events())->sole(fn ($event): bool => $event->description === 'servers:evaluate-no-report')->run($this->app);
    $this->artisan('heptapod:evaluate-system-issues')->assertSuccessful();
    expect(ServerIssue::query()->sole()->server_id)->toBe($host->id)
        ->and(SystemIssue::open()->where('kind', 'host_no_report')->count())->toBe(1);
});

it('removes the own host with its issues when the migration is rolled back, so no release before it lists it', function (): void {
    $token = hostAgentToken($this);
    hostMinutes($this, $token, 16, ['/' => [95, 100_000_000_000]]);
    [$customer] = hostCustomerServer('web-1');
    $migration = require __DIR__.'/../../database/migrations/2026_12_11_100000_add_own_host_to_servers.php';

    $migration->down();
    expect(DB::table('servers')->pluck('id')->all())->toBe([$customer->id])
        ->and(DB::table('server_issues')->count())->toBe(0)
        ->and(DB::table('server_samples')->count())->toBe(0);
    $migration->up();
});

it('shows the own host under System to those who may see System health, with its Settings but without a name to change', function (string $role, bool $allowed): void {
    $user = systemIssueRecipient($role);
    $token = hostAgentToken($this);
    hostReport($this, $token)->assertStatus(202);
    $this->actingAs($user);

    if (! $allowed) {
        $this->get('/system/server')->assertForbidden();
        $this->get('/system/runs')->assertInertia(fn (Assert $page): Assert => $page->where('auth.canViewHostServer', false));

        return;
    }
    $this->get('/system/server')->assertOk()->assertInertia(fn (Assert $page): Assert => $page->component('system/server')
        ->where('auth.canViewHostServer', true)->where('server.hostname', 'heptapod-host')->where('server.state', 'reporting')
        ->where('server.values.filesystems.0.mount', '/')->has('metrics')->has('history')->has('verdicts')
        ->missing('install')->missing('linked_sites'));
    $this->patch('/system/server', ['name' => 'renamed', 'mounts' => [['mount' => '/', 'percent' => 80, 'minutes' => 15]], 'ignored_mounts' => [],
        'memory_percent' => 90, 'memory_minutes' => 10, 'load_per_core' => 2, 'load_minutes' => 15, 'no_report_minutes' => 2, 'reboot_pending_days' => 14])->assertRedirect();
    expect(Server::query()->where('own_host', true)->sole())->toMatchArray(['name' => 'Heptapod', 'settings' => ['mounts' => [['mount' => '/', 'percent' => 80]]]]);
})->with([['Owner', true], ['Admin', true], ['Member', false]]);
