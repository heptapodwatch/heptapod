<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckResult;
use Heptapod\Enums\ClientScope;
use Heptapod\Models\Check;
use Heptapod\Models\CheckRun;
use Heptapod\Models\Client;
use Heptapod\Models\Event;
use Heptapod\Models\Incident;
use Heptapod\Models\MaintenancePeriod;
use Heptapod\Models\Site;
use Heptapod\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-29T12:00:00Z'));
    // Eloquent caches Event's guarded columns process-wide; exclude its one-time schema inspection.
    new Event()->isGuarded('payload');
});

it('scopes client list and detail summaries, sites and incidents without secrets', function (): void {
    $this->withoutVite();
    $this->travelTo(now()->startOfMinute());
    $allowed = Client::factory()->create();
    $hidden = Client::factory()->create();
    $user = User::factory()->create(['client_scope' => ClientScope::Restricted]);
    $user->assignRole('Member');
    $user->clients()->attach($allowed);
    $secret = 'client-page-real-secret';
    $site = Site::factory()->for($allowed)->create(['crawler_headers' => [['name' => 'Authorization', 'value' => $secret]]]);
    $check = Check::factory()->for($site)->create(['latest_run_result' => CheckResult::Failed]);
    $incident = Incident::factory()->for($check)->create(['evidence' => ['token' => $secret]]);
    CheckRun::factory()->for($check)->create(['started_at' => now()->subMinutes(2), 'ended_at' => now()->subMinute()]);
    $hiddenSite = Site::factory()->for($hidden)->create();
    Check::factory()->for($hiddenSite)->create(['latest_run_result' => CheckResult::Warning]);

    $list = $this->actingAs($user)->get('/clients')->assertInertia(fn (Assert $page): Assert => $page->component('clients/index')
        ->has('clients', 1)->where('clients.0.client.id', $allowed->id)->where('clients.0.summary.sites', 1)->where('clients.0.summary.down', 1)
        ->where('clients.0.summary.open_incidents', 1)->where('clients.0.summary.warning', 0)
        ->where('clients.0.summary.check_errors', 0)->where('clients.0.summary.uptime', null));
    $detail = $this->get('/clients/'.$allowed->id)->assertInertia(fn (Assert $page): Assert => $page->component('clients/show')
        ->where('client.id', $allowed->id)->where('summary.down', 1)->has('sites', 1)->where('sites.0.id', $site->id)
        ->has('incidents', 1)->where('incidents.0.incident.id', $incident->id));
    foreach ([$list, $detail] as $response) {
        expect(json_encode($response->inertiaProps(), JSON_THROW_ON_ERROR))->not->toContain($secret);
    }
    $this->get('/clients/'.$hidden->id)->assertNotFound();
});

it('keeps client summaries batched as the client count grows', function (int $count): void {
    $this->withoutVite();
    $user = User::factory()->create(['client_scope' => ClientScope::Restricted]);
    $user->assignRole('Member');
    $addClients = static function (int $clientCount) use ($user): void {
        $clients = Client::factory()->count($clientCount)->create();
        $user->clients()->attach($clients);
        foreach ($clients as $client) {
            $site = Site::factory()->for($client)->create(['url' => 'https://client-'.$client->id.'.example.test']);
            Check::factory()->for($site)->create(['latest_run_result' => CheckResult::Warning]);
        }
    };
    $measure = function (int $total): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $response = $this->get('/clients');
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();
        $response->assertInertia(fn (Assert $page): Assert => $page->has('clients', min(50, $total))->where('clients_pagination.total', $total)->where('clients.0.summary.warning', 1));

        return $queries;
    };
    $this->actingAs($user);
    $addClients(2);
    $few = $measure(2);
    $addClients($count - 2);
    $many = $measure($count);

    expect($many)->toBeLessThanOrEqual($few, 'the client list grew from '.$few.' to '.$many.' queries as clients grew from 2 to '.$count);
    // Upper budget: page shell and shell health (25458fc44/0a385128), the client page with batched summaries
    // and avatars (36aca5a1a), the viewer's own channels needing repair (N4a), the sidebar's inline late runs count and
    // Running now (visible sites, check runs, imports, backup).
    expect($few)->toBeLessThanOrEqual(28, 'the client list used '.$few.' queries, over its budget of 28');
})->with([30, 300]);

it('counts each site state explicitly without treating inactive or failed sites as healthy', function (int $clientCount): void {
    $this->withoutVite();
    $this->travelTo(now()->startOfMinute());
    $user = User::factory()->create(['client_scope' => ClientScope::Restricted]);
    $user->assignRole('Member');
    $client = Client::factory()->create(['name' => 'All states']);
    $others = Client::factory()->count($clientCount - 1)->create(['name' => 'Other client']);
    $user->clients()->attach([$client->id, ...$others->modelKeys()]);
    Check::factory()->create(['latest_run_result' => CheckResult::Succeeded]);
    foreach (['down', 'failed', 'check-error', 'warning', 'pending', 'ok', 'maintenance', 'paused', 'disabled'] as $state) {
        $site = Site::factory()->for($client)->create(['paused_at' => $state === 'paused' ? now() : null]);
        if ($state === 'disabled') {
            continue;
        }
        if ($state === 'maintenance') {
            MaintenancePeriod::factory()->create(['site_id' => $site->id]);
        }
        $check = Check::factory()->for($site)->create([
            'type' => $state === 'failed' ? CheckKey::CertificateHealth : CheckKey::Uptime,
            'latest_run_result' => match ($state) {
                'down', 'failed' => CheckResult::Failed,
                'check-error' => CheckResult::Errored,
                'warning' => CheckResult::Warning,
                'pending' => CheckResult::Pending,
                default => CheckResult::Succeeded,
            },
        ]);
        if ($state === 'down') {
            Incident::factory()->for($check)->create();
        }
    }
    $this->actingAs($user);
    DB::enableQueryLog();
    DB::flushQueryLog();
    $response = $this->get('/clients')->assertOk();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    $rows = $response->inertiaProps()['clients'];
    expect($rows)->toHaveCount($clientCount);
    expect($rows[0]['client']['id'])->toBe($client->id);
    expect($rows[0]['summary']['sites'])->toBe(9);
    foreach (['down', 'failed', 'check_errors', 'warning', 'pending', 'ok', 'maintenance', 'paused', 'disabled'] as $key) {
        expect($rows[0]['summary'][$key] ?? null)->toBe(1);
        if ($clientCount > 1) {
            expect($rows[1]['summary'][$key] ?? null)->toBe(0);
        }
    }
    // The same upper budget as the client list above; growth with the client count is owned by that test.
    expect(count($queries))->toBeLessThanOrEqual(28, 'the client list used '.count($queries).' queries, over its budget of 28');
})->with([1, 50]);

it('sorts clients with failures first and filters attention across all pages', function (): void {
    $this->withoutVite();
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $healthy = Client::factory()->create(['name' => 'A healthy client']);
    $affected = Client::factory()->create(['name' => 'Z affected client']);
    Check::factory()->for(Site::factory()->for($healthy)->create())->create(['latest_run_result' => CheckResult::Succeeded]);
    Check::factory()->for(Site::factory()->for($affected)->create())->create(['latest_run_result' => CheckResult::Warning]);

    $this->actingAs($owner)->get('/clients')->assertInertia(fn (Assert $page): Assert => $page
        ->where('clients.0.client.id', $affected->id)->where('filters.state.value', 'all'));
    $this->get('/clients?filter[state]=attention')->assertInertia(fn (Assert $page): Assert => $page
        ->has('clients', 1)->where('clients.0.client.id', $affected->id)->where('filters.state.value', 'attention'));
    $this->get('/clients?filter[state]=invalid')->assertSessionHasErrors('filter.state');
});

it('finds No client by its translated label without exposing it outside the visible scope', function (string $locale, string $label): void {
    $this->withoutVite();
    $internal = Client::query()->where('is_internal', true)->firstOrFail();
    Site::factory()->for($internal)->create();
    $owner = User::factory()->owner()->create(['locale' => $locale]);
    $this->actingAs($owner)->get('/clients?'.http_build_query(['filter' => ['search' => $label]]))
        ->assertInertia(fn (Assert $page): Assert => $page->has('clients', 1)->where('clients.0.client.id', $internal->id));

    $member = User::factory()->member()->create(['locale' => $locale, 'client_scope' => ClientScope::Restricted]);
    $this->actingAs($member)->get('/clients?'.http_build_query(['filter' => ['search' => $label]]))
        ->assertInertia(fn (Assert $page): Assert => $page->has('clients', 0));
})->with(['en' => ['en', 'No client'], 'de' => ['de', 'Ohne Kunde']]);

it('denies roleless client reads', function (): void {
    $client = Client::factory()->create();
    $this->actingAs(User::factory()->create())->get('/clients')->assertForbidden();
    $this->get('/clients/'.$client->id)->assertForbidden();
});

it('paginates client sites with a fixed detail query budget', function (int $count): void {
    $this->withoutVite();
    $user = User::factory()->create();
    $user->assignRole('Owner');
    $client = Client::factory()->create();
    $addSites = static function (int $siteCount, int $offset) use ($client): void {
        foreach (Site::factory()->count($siteCount)->for($client)->sequence(fn ($sequence): array => ['url' => 'https://site-'.($offset + $sequence->index).'.example.test'])->create() as $site) {
            Check::factory()->for($site)->create(['latest_run_result' => CheckResult::Warning]);
        }
    };
    $measure = function (int $total) use ($client): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $response = $this->get('/clients/'.$client->id);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();
        $response->assertInertia(fn (Assert $page): Assert => $page->has('sites', min(50, $total))->where('sites_pagination.total', $total)->where('summary.warning', $total));

        return $queries;
    };
    $this->actingAs($user);
    $addSites(2, 0);
    $few = $measure(2);
    $addSites($count - 2, 2);
    $many = $measure($count);

    expect($many)->toBeLessThanOrEqual($few, 'the client detail grew from '.$few.' to '.$many.' queries as sites grew from 2 to '.$count);
    // Upper budget: page shell and shell health (25458fc44/0a385128), the client with batched avatars (36aca5a1a),
    // one page of sites with batched checks, states and dependency holds (bef4f4911), the sidebar's inline late runs count
    // and Running now (visible sites, check runs, imports, backup).
    expect($few)->toBeLessThanOrEqual(43, 'the client detail used '.$few.' queries, over its budget of 43');
})->with([30, 300]);

it('sorts every listed client by status, name, sites or open incidents in both directions and refuses an unknown sort', function (): void {
    $this->withoutVite();
    $owner = User::factory()->owner()->create();
    $alpha = Client::factory()->create(['name' => 'Alpha']);
    $beta = Client::factory()->create(['name' => 'Beta']);
    Client::factory()->create(['name' => 'Gamma']);
    foreach (range(1, 4) as $index) {
        Check::factory()->for(Site::factory()->for($alpha)->create())->create(['latest_run_result' => CheckResult::Succeeded]);
    }
    foreach (range(1, 2) as $index) {
        Incident::factory()->for(Check::factory()->for(Site::factory()->for($beta)->create())->create(['latest_run_result' => CheckResult::Warning]))->create();
    }
    // Held after its uptime parent recovered: the row does not count it, and neither does the sort.
    $held = Check::factory()->for(Site::factory()->for($beta)->create())->create(['latest_run_result' => CheckResult::Warning]);
    $parent = Incident::factory()->for($held)->create(['resolved_at' => now()]);
    Incident::factory()->for($held)->create(['evidence' => ['uptime_parent_incident_id' => $parent->id, 'uptime_recheck_after' => now()->addMinutes(4)->toIso8601String()]]);
    $this->actingAs($owner);
    $names = function (string $sort): array {
        $rows = $this->get('/clients?sort='.$sort)->assertOk()->assertInertia(fn (Assert $page): Assert => $page->where('sort', $sort))->inertiaProps('clients');

        return array_values(array_intersect(array_map(static fn (array $row): string => $row['client']['name'], $rows), ['Alpha', 'Beta', 'Gamma']));
    };

    expect($names('status'))->toBe(['Beta', 'Alpha', 'Gamma'])
        ->and($names('-status'))->toBe(['Alpha', 'Gamma', 'Beta'])
        ->and($names('name'))->toBe(['Alpha', 'Beta', 'Gamma'])
        ->and($names('-name'))->toBe(['Gamma', 'Beta', 'Alpha'])
        ->and($names('sites'))->toBe(['Alpha', 'Beta', 'Gamma'])
        ->and($names('-sites'))->toBe(['Gamma', 'Beta', 'Alpha'])
        ->and($names('open_incidents'))->toBe(['Beta', 'Alpha', 'Gamma'])
        ->and($names('-open_incidents'))->toBe(['Alpha', 'Gamma', 'Beta'])
        ->and($this->get('/clients')->inertiaProps('sort'))->toBe('status')
        ->and(collect($this->get('/clients?sort=open_incidents')->inertiaProps('clients'))->firstWhere('client.id', $beta->id)['summary']['open_incidents'])->toBe(2);
    $this->get('/clients?sort=uptime')->assertSessionHasErrors('sort');
});

it('sorts a client\'s sites as the Sites list does, lists by status where the table has no such column, and refuses an unknown sort', function (): void {
    $this->withoutVite();
    $client = Client::factory()->create();
    foreach (['Mango' => CheckResult::Succeeded, 'Apple' => CheckResult::Succeeded, 'Zucchini' => CheckResult::Failed] as $name => $result) {
        Check::factory()->for(Site::factory()->for($client)->create(['friendly_name' => $name]))->create(['latest_run_result' => $result]);
    }
    $this->actingAs(User::factory()->owner()->create());
    $read = function (string $query) use ($client): array {
        $props = $this->get('/clients/'.$client->id.$query)->assertOk()->inertiaProps();

        return [$props['sort'], array_column($props['sites'], 'name')];
    };

    expect($read(''))->toBe(['status', ['Zucchini', 'Apple', 'Mango']])
        ->and($read('?sort=name'))->toBe(['name', ['Apple', 'Mango', 'Zucchini']])
        ->and($read('?sort=-name'))->toBe(['-name', ['Zucchini', 'Mango', 'Apple']])
        // No site has an uptime figure: all last, by name.
        ->and($read('?sort=uptime'))->toBe(['uptime', ['Apple', 'Mango', 'Zucchini']])
        ->and($read('?sort=deploys'))->toBe(['status', ['Zucchini', 'Apple', 'Mango']])
        ->and($read('?sort=-client'))->toBe(['status', ['Zucchini', 'Apple', 'Mango']]);
    $this->get('/clients/'.$client->id.'?sort=checked_at')->assertSessionHasErrors('sort');
});
