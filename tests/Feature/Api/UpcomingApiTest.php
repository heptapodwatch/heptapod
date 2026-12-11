<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CronTaskStore;
use Heptapod\Enums\ClientScope;
use Heptapod\Models\Check;
use Heptapod\Models\Client;
use Heptapod\Models\MaintenancePeriod;
use Heptapod\Models\RecurringMaintenancePeriod;
use Heptapod\Models\Site;
use Heptapod\Models\User;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * GET /api/upcoming as a token of $user. ApiTestCase validates against the pinned Oh Dear spec, which has no upcoming
 * endpoint; call the kernel directly.
 *
 * @return array{int, array<string, mixed>}
 */
function upcomingApi(User $user, string $query = ''): array
{
    // One token per user: a cursor is bound to the token that read its first page.
    static $tokens = new WeakMap;
    $token = $tokens[$user] ??= $user->createToken('upcoming', ['upcoming:read'])->plainTextToken;
    app('auth')->forgetGuards();
    $response = app(HttpKernel::class)->handle(Request::create('/api/upcoming'.$query, server: [
        'HTTP_AUTHORIZATION' => 'Bearer '.$token, 'HTTP_ACCEPT' => 'application/json']));
    $body = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);

    return [$response->getStatusCode(), is_array($body) ? $body : []];
}

/** @return list<mixed> one field of every listed date */
function upcomingField(User $user, string $query, string $field): array
{
    [$status, $body] = upcomingApi($user, $query);
    expect($status)->toBe(200);

    return array_column($body['data'], $field);
}

/** @param array<string, mixed> $snapshot */
function upcomingSnapshot(Check $check, string $table, array $snapshot, int $runId, ?CarbonImmutable $endedAt = null): void
{
    DB::table($table)->insert(['site_id' => $check->site_id, 'check_id' => $check->id, 'run_id' => $runId, 'claim_token' => (string) Str::uuid(),
        'run_ended_at' => $endedAt ?? now(), 'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR), 'created_at' => $endedAt ?? now()]);
}

it('refuses upcoming maintenance to a user without a monitoring role like every other upcoming type', function (): void {
    $this->freezeTime();
    $window = MaintenancePeriod::factory()->create(['starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour()]);
    $roleless = User::factory()->create();

    expect(upcomingField(User::factory()->owner()->create(), '?type=maintenance', 'key'))->toBe(['maintenance:'.$window->id])
        ->and(upcomingApi($roleless)[0])->toBe(403)
        ->and(upcomingApi($roleless, '?type=maintenance')[0])->toBe(403);
});

it('filters upcoming dates by client without expanding member reach', function (string $role): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-04T00:30:00Z'));
    $user = User::factory()->create(['client_scope' => ClientScope::Restricted]);
    $user->assignRole($role);
    $first = Client::factory()->create();
    $second = Client::factory()->create();
    $foreign = Client::factory()->create();
    $user->clients()->attach([$first->id, $second->id]);
    $periods = [];
    foreach ([$first, $second, $foreign] as $client) {
        $site = Site::factory()->for($client)->create();
        $periods[$client->id] = MaintenancePeriod::factory()->create(['site_id' => $site->id, 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour()]);
    }

    expect(upcomingField($user, '?days=30&type=maintenance', 'key'))->toHaveCount($role === 'Owner' ? 3 : 2)
        ->and(upcomingField($user, '?days=30&type=maintenance&client_id='.$second->id, 'key'))->toBe(['maintenance:'.$periods[$second->id]->id])
        ->and(upcomingField($user, '?client_id='.$foreign->id, 'key'))->toHaveCount($role === 'Owner' ? 1 : 0)
        ->and(upcomingApi($user, '?client_id=0')[0])->toBe(422);
})->with(['Owner', 'Member']);

it('lists only scoped dated observations and maintenance in chronological order', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-04T00:30:00Z'));
    $visible = Client::factory()->create();
    $site = Site::factory()->for($visible)->create();
    $user = User::factory()->member()->create(['client_scope' => ClientScope::Restricted]);
    $user->clients()->attach($visible);
    $check = Check::factory()->for($site)->create(['type' => CheckKey::Domain]);
    $hiddenCheck = Check::factory()->for(Site::factory()->create())->create(['type' => CheckKey::Domain]);
    upcomingSnapshot($check, 'domain_snapshots', ['domain' => 'site.example', 'expires_at' => '2026-10-20T00:00:00Z', 'registrar' => 'Registrar'], $check->id);
    upcomingSnapshot($hiddenCheck, 'domain_snapshots', ['domain' => 'site.example', 'expires_at' => '2026-10-06T00:00:00Z', 'registrar' => 'Registrar'], $hiddenCheck->id);
    upcomingSnapshot($check, 'domain_snapshots', ['domain' => 'site.example', 'expires_at' => null, 'registrar' => null], 10001, now()->subMinute());
    MaintenancePeriod::factory()->create(['site_id' => $site->id, 'name' => 'Deploy', 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour()]);

    [, $body] = upcomingApi($user, '?days=30');
    expect(array_column($body['data'], 'type'))->toBe(['maintenance', 'domain'])
        ->and($body['data'][1]['site_ref'])->toBe('site:'.$site->id)->and($body['data'][1]['detail'])->toBe('Registrar')
        ->and(upcomingApi($user, '?days=300')[0])->toBe(422);
});

it('keeps Maintenance visibility while leaving paused, deleting and turned-off checks out of upcoming dates', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-04T00:30:00Z'));
    $owner = User::factory()->owner()->create();
    $active = Site::factory()->create();
    $paused = Site::factory()->create(['paused_at' => now()]);
    $deleting = Site::factory()->create(['paused_at' => now(), 'marked_for_deletion_at' => now()]);
    $enabled = Check::factory()->for($active)->create(['type' => CheckKey::Domain]);
    $disabled = Check::factory()->for($active)->create(['type' => CheckKey::CertificateHealth, 'enabled' => false]);
    upcomingSnapshot($enabled, 'domain_snapshots', ['expires_at' => '2026-10-10T00:30:00Z'], $enabled->id);
    upcomingSnapshot($disabled, 'certificate_health_snapshots', ['certificate_details' => ['valid_until' => '2026-10-10T00:30:00Z']], $disabled->id);
    foreach ([$active, $paused, $deleting] as $site) {
        MaintenancePeriod::factory()->create(['site_id' => $site->id, 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour()]);
    }

    expect(upcomingField($owner, '?days=14', 'type'))->toBe(['maintenance', 'maintenance', 'maintenance', 'domain']);
});

it('reads offsetless certificate and domain expiry in UTC under a non-UTC database session', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-04T00:30:00Z'));
    $owner = User::factory()->owner()->create();
    $site = Site::factory()->create();
    foreach ([[CheckKey::Domain, 'domain_snapshots', ['expires_at' => '2026-10-18T00:30:00']], [CheckKey::CertificateHealth, 'certificate_health_snapshots', ['certificate_details' => ['valid_until' => '2026-10-18T00:30:00']]]] as [$type, $table, $snapshot]) {
        $check = Check::factory()->for($site)->create(['type' => $type]);
        upcomingSnapshot($check, $table, $snapshot, $check->id);
    }
    $offsetCheck = Check::factory()->for(Site::factory()->create())->create(['type' => CheckKey::Domain]);
    upcomingSnapshot($offsetCheck, 'domain_snapshots', ['expires_at' => '2026-10-18T02:30:00+02:00'], $offsetCheck->id);
    DB::statement("SET LOCAL TIME ZONE 'Pacific/Honolulu'");
    expect(DB::scalar("SELECT current_setting('TimeZone')"))->toBe('Pacific/Honolulu');

    expect(upcomingField($owner, '?days=14', 'type'))->toBe(['certificate', 'domain', 'domain']);
});

it('projects certified expiry and only rare scheduled tasks from addon facts', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-04T00:30:00Z'));
    $owner = User::factory()->owner()->create();
    $site = Site::factory()->create();
    $certificate = Check::factory()->for($site)->create(['type' => CheckKey::CertificateHealth]);
    $cron = Check::factory()->for($site)->create(['type' => CheckKey::Cron]);
    upcomingSnapshot($certificate, 'certificate_health_snapshots', ['certificate_details' => ['valid_until' => '2026-10-14T00:00:00Z', 'issuer' => 'Issuer']], 1001);
    upcomingSnapshot($certificate, 'certificate_health_snapshots', ['certificate_details' => null], 1002, now()->subMinute());
    $tasks = app(CronTaskStore::class);
    $tasks->create($cron->id, ['name' => 'Minute job', 'type' => 'simple', 'frequency_in_minutes' => 1]);
    $tasks->create($cron->id, ['name' => 'Monthly job', 'type' => 'cron', 'cron_expression' => '0 6 1 * *', 'server_timezone' => 'UTC']);

    expect(upcomingField($owner, '?days=30', 'type'))->toBe(['certificate', 'task'])
        ->and(upcomingField($owner, '?days=30', 'detail'))->toBe(['Issuer', 'Monthly job'])
        ->and(upcomingField($owner, '?type=task', 'detail'))->toBe(['Monthly job']);
});

it('includes a recurring maintenance window on the next local day within the UTC range', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-04T15:00:00Z'));
    $owner = User::factory()->owner()->create();
    RecurringMaintenancePeriod::factory()->create(['site_id' => Site::factory()->create()->id, 'timezone' => 'Pacific/Auckland', 'start_time' => '02:00', 'end_time' => '03:00']);

    $dates = upcomingField($owner, '?days=30&type=maintenance', 'at');
    expect($dates)->toHaveCount(30)->and($dates[29])->toBe('2026-11-03T13:00:00.000000Z');
});

it('keeps standalone maintenance pages disjoint when equal start times cross digit boundaries', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-04T00:30:00Z'));
    $owner = User::factory()->owner()->create();
    $site = Site::factory()->create();
    $startsAt = CarbonImmutable::parse('2026-10-10T02:00:00Z');
    // 15 standalone windows with identical starts_at (IDs crossing 9 -> 10): SQL and merge must use the same key order.
    foreach (range(1, 15) as $index) {
        MaintenancePeriod::factory()->create(['site_id' => $site->id, 'target_type' => 'site', 'target_id' => $site->id,
            'name' => 'Window '.$index, 'starts_at' => $startsAt, 'ends_at' => $startsAt->addHour()]);
    }

    [, $first] = upcomingApi($owner, '?type=maintenance&limit=10');
    [, $second] = upcomingApi($owner, '?type=maintenance&limit=10&cursor='.urlencode((string) $first['next_cursor']));
    $page1 = array_column($first['data'], 'key');
    $page2 = array_column($second['data'], 'key');
    expect($page1)->toHaveCount(10)->and($page2)->toHaveCount(5)->and($second['next_cursor'])->toBeNull()
        ->and(array_intersect($page1, $page2))->toBe([])->and(array_unique([...$page1, ...$page2]))->toHaveCount(15);
});

it('ignores a stale certificate or domain expiry once a newer accepted observation has none', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-04T00:30:00Z'));
    $owner = User::factory()->owner()->create();
    $site = Site::factory()->create();
    $certificate = Check::factory()->for($site)->create(['type' => CheckKey::CertificateHealth]);
    upcomingSnapshot($certificate, 'certificate_health_snapshots', ['certificate_details' => ['valid_until' => '2026-10-14T00:00:00Z', 'issuer' => 'Old Issuer']], 1001);
    upcomingSnapshot($certificate, 'certificate_health_snapshots', ['certificate_details' => null], 1002, now()->addMinute());
    $domain = Check::factory()->for($site)->create(['type' => CheckKey::Domain]);
    upcomingSnapshot($domain, 'domain_snapshots', ['domain' => 'site.example', 'expires_at' => '2026-10-14T00:00:00Z', 'registrar' => 'Old Registrar'], 1003);
    upcomingSnapshot($domain, 'domain_snapshots', ['domain' => 'site.example', 'expires_at' => null, 'registrar' => 'New Registrar'], 1004, now()->addMinute());

    expect(upcomingField($owner, '?days=30&type=certificate', 'key'))->toBe([])
        ->and(upcomingField($owner, '?days=30&type=domain', 'key'))->toBe([]);
});

it('keeps daily cron entries in Upcoming across DST transitions while excluding sub-daily schedules', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-03-27T12:00:00Z'));
    $owner = User::factory()->owner()->create();
    $cron = Check::factory()->for(Site::factory()->create())->create(['type' => CheckKey::Cron]);
    $tasks = app(CronTaskStore::class);
    $tasks->create($cron->id, ['name' => 'Daily Berlin 03:00', 'type' => 'cron', 'cron_expression' => '0 3 * * *', 'server_timezone' => 'Europe/Berlin']);
    $tasks->create($cron->id, ['name' => 'Twice daily Berlin', 'type' => 'cron', 'cron_expression' => '0 3,15 * * *', 'server_timezone' => 'Europe/Berlin']);

    expect(upcomingField($owner, '?days=14&type=task', 'detail'))->toBe(['Daily Berlin 03:00']);

    // Fall-back day (25h in Europe/Berlin): a 00:00 & 23:00 task spans 24 UTC hours but still runs twice daily.
    $this->travelTo(CarbonImmutable::parse('2026-10-24T21:30:00Z'));
    $fallCron = Check::factory()->for(Site::factory()->create())->create(['type' => CheckKey::Cron]);
    $tasks->create($fallCron->id, ['name' => 'Twice on fallback', 'type' => 'cron', 'cron_expression' => '0 0,23 * * *', 'server_timezone' => 'Europe/Berlin']);
    $tasks->create($fallCron->id, ['name' => 'Daily 02:30 fallback', 'type' => 'cron', 'cron_expression' => '30 2 * * *', 'server_timezone' => 'Europe/Berlin']);

    expect(upcomingField($owner, '?days=14&type=task', 'detail'))->toBe(['Daily 02:30 fallback']);
});
