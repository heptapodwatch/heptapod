<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckResult;
use Heptapod\Contracts\RunResult;
use Heptapod\Contracts\SuppressionComponent;
use Heptapod\Enums\ClientScope;
use Heptapod\Events\Notifications\NotificationMessage;
use Heptapod\Models\Check;
use Heptapod\Models\CheckRun;
use Heptapod\Models\CheckSnooze;
use Heptapod\Models\Client;
use Heptapod\Models\Event;
use Heptapod\Models\Incident;
use Heptapod\Models\MaintenancePeriod;
use Heptapod\Models\Site;
use Heptapod\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Tags\Tag;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-03T12:00:00Z'));
});

it('requires authentication and an instance role for the sites list', function (): void {
    $this->get('/sites')->assertRedirect('/login');
    $this->actingAs(User::factory()->create())->get('/sites')->assertForbidden();
});

it('sorts site names using the viewer’s configured regional collation', function (): void {
    config(['app.supported_locales' => [...config()->array('app.supported_locales'), 'sv-SE']]);
    $viewer = User::factory()->owner()->create(['locale' => 'sv-SE']);
    Site::factory()->create(['friendly_name' => 'Åland']);
    Site::factory()->create(['friendly_name' => 'Zulu']);

    $this->withoutVite()->actingAs($viewer)->get('/sites?sort=name')->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->where('sites.0.name', 'Zulu')->where('sites.1.name', 'Åland'));
});

it('orders sites by severity then locale-aware name and permits explicit sorting and filters', function (): void {
    $user = User::factory()->create(['locale' => 'de']);
    $user->assignRole('Owner');
    // Fixed client name and addresses: the search below must find exactly one site.
    $client = Client::factory()->create(['name' => 'Acme']);
    $rows = [
        ['Zulu', CheckResult::Succeeded, false, 'zulu'],
        ['Alpha', CheckResult::Pending, false, 'alpha'],
        ['Warning', CheckResult::Warning, false, 'warning'],
        ['Error', CheckResult::Errored, false, 'error'],
        ['Down', CheckResult::Failed, true, 'down'],
        ['Äpfel', CheckResult::Succeeded, false, 'aepfel'],
    ];
    foreach ($rows as [$name, $result, $incident, $host]) {
        $site = Site::factory()->for($client)->create(['friendly_name' => $name, 'url' => 'https://'.$host.'.test']);
        $check = Check::factory()->for($site)->create(['latest_run_result' => $result]);
        if ($incident) {
            Incident::factory()->for($check)->create();
        }
    }

    $this->actingAs($user)->get('/sites')->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->component('sites/index')
        ->where('sites_pagination.per_page', 50)->where('sites_pagination.total', 6)->where('sort', 'status')
        ->where('summary.total', 6)->where('summary.attention', 3)->where('summary.paused', 0)
        ->has('sites', 6)->has('sites_history', 6)
        ->where('sites.0.name', 'Down')->where('sites.0.checks.0.open_incident_id', Incident::query()->sole()->id)
        ->where('sites.1.state', 'check-error')->where('sites.2.state', 'warning')
        ->where('sites.3.state', 'pending')->where('sites.4.name', 'Äpfel')->where('sites.5.name', 'Zulu'));
    $this->get('/sites?sort=name&filter[state]=ok')->assertInertia(fn (Assert $page): Assert => $page
        ->has('sites', 2)->where('sites.0.name', 'Äpfel')->where('sites.1.name', 'Zulu'));
    $this->get('/sites?filter[search]=Down&filter[client_id]='.$client->id)->assertInertia(fn (Assert $page): Assert => $page
        ->has('sites', 1)->where('sites.0.name', 'Down'));
    $this->get('/sites?filter[attention]=1')->assertInertia(fn (Assert $page): Assert => $page
        ->where('summary.total', 6)->where('summary.attention', 3)->where('summary.paused', 0)->where('filters.attention.value', '1')
        ->has('sites', 3));
    $down = Site::query()->where('friendly_name', 'Down')->sole();
    $down->attachTag(Tag::findOrCreate('production', 'sites', 'en'));
    $this->get('/sites?filter[tag]=production')->assertInertia(fn (Assert $page): Assert => $page
        ->where('tags.0.name', 'production')
        ->has('sites', 1)->where('sites.0.name', 'Down'));
    Check::factory()->for($down)->create(['type' => CheckKey::Performance]);
    $this->get('/sites?filter[check]=performance')->assertInertia(fn (Assert $page): Assert => $page
        ->where('filters.check.value', 'performance')
        ->has('sites', 1)->where('sites.0.name', 'Down'));
    $this->get('/sites?filter[check]=cron')->assertInertia(fn (Assert $page): Assert => $page
        ->has('sites', 0));
    $this->get('/sites?filter[check]=unknown')->assertSessionHasErrors('filter.check');
    $this->get('/sites?sort=unexpected')->assertStatus(400);
    $this->get('/sites?filter[state]=not-a-state')->assertSessionHasErrors('filter.state');
    $this->get('/sites?filter[attention]=not-a-boolean')->assertSessionHasErrors('filter.attention');
});

it('scopes sites and client filter options and never exposes stored secrets', function (): void {
    $allowed = Client::factory()->create();
    $hidden = Client::factory()->create();
    $user = User::factory()->create(['client_scope' => ClientScope::Restricted]);
    $user->assignRole('Member');
    $user->clients()->attach($allowed);
    $secret = 'site-list-private-token';
    $site = Site::factory()->for($allowed)->create(['crawler_headers' => [['name' => 'Authorization', 'value' => $secret]]]);
    $check = Check::factory()->for($site)->create(['latest_run_result' => CheckResult::Failed]);
    Incident::factory()->for($check)->create();
    $check->forceFill(['config_secrets' => ['token' => $secret]])->save();
    $site->attachTag(Tag::findOrCreate('public-tag', 'sites', 'en'));
    Site::factory()->for($hidden)->create()->attachTag(Tag::findOrCreate('secret-tag', 'sites', 'en'));

    $response = $this->actingAs($user)->get('/sites')->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->has('sites', 1)->where('sites.0.id', $site->id)->has('clients', 1)->where('clients.0.id', $allowed->id)
        ->where('sites_pagination.total', 1)->where('sites_pagination.per_page', 50)
        ->where('summary.total', 1)->where('summary.attention', 1)
        ->where('tags.0.name', 'public-tag')->where('can_create', false)
        ->has('tiles'));
    expect(json_encode($response->inertiaProps(), JSON_THROW_ON_ERROR))->not->toContain($secret);
    expect($site->refresh()->crawler_headers[0]['value'])->toBe($secret);
    $this->get('/sites?filter[client_id]='.$hidden->id)->assertInertia(fn (Assert $page): Assert => $page
        ->where('sites_pagination.total', 0)
        ->has('sites', 0));
    $this->get('/sites', [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => $response->inertiaPage()['version'],
        'X-Inertia-Partial-Component' => 'sites/index',
        'X-Inertia-Partial-Data' => 'sites',
    ])->assertOk()->assertJsonPath('component', 'sites/index')->assertJsonCount(1, 'props.sites')
        ->assertJsonPath('props.sites.0.id', $site->id)->assertJsonMissingPath('props.clients')->assertJsonMissingPath('props.pagination')
        ->assertDontSee($secret);
});

it('omits paused and currently maintained Lighthouse sites from attention but includes planned maintenance', function (): void {
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $visible = [];
    foreach (['active', 'paused', 'maintenance', 'planned'] as $state) {
        $site = Site::factory()->create(match ($state) {
            'paused' => ['paused_at' => now()->subMinute()],
            default => [],
        });
        Check::factory()->for($site)->create(['type' => CheckKey::Lighthouse, 'summary' => 'checks.engine.errored',
            'latest_run_result' => CheckResult::Errored]);
        if (in_array($state, ['maintenance', 'planned'], true)) {
            MaintenancePeriod::factory()->create(['site_id' => $site->id, 'starts_at' => $state === 'planned' ? now()->addHour() : now()->subHour(),
                'ends_at' => now()->addHours(2)]);
        }
        if (in_array($state, ['active', 'planned'], true)) {
            $visible[] = $site->id;
        }
    }

    $props = $this->actingAs($owner)->get('/sites?filter[attention]=1')->assertOk()->inertiaProps();

    expect($props['summary']['attention'])->toBe(2)
        ->and(array_column($props['sites'], 'id'))->toEqualCanonicalizing($visible);
});

it('counts a site marked for deletion as paused instead of needing attention', function (): void {
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $site = Site::factory()->create(['paused_at' => now()->subMinute(), 'marked_for_deletion_at' => now()->subMinute()]);
    Check::factory()->for($site)->create(['type' => CheckKey::Lighthouse, 'summary' => 'checks.engine.errored',
        'latest_run_result' => CheckResult::Errored]);

    $props = $this->actingAs($owner)->get('/sites')->assertOk()->inertiaProps();

    expect($props['summary']['attention'])->toBe(0)
        ->and($props['summary']['paused'])->toBe(1);
    $this->get('/sites')->assertInertia(fn (Assert $page): Assert => $page
        ->has('sites', 1)->where('sites.0.id', $site->id)->where('sites.0.state', 'paused'));
});

it('presents scoped Lighthouse summaries and masks cause text in the site rows', function (): void {
    $allowed = Client::factory()->create();
    $hidden = Client::factory()->create();
    $member = User::factory()->create(['client_scope' => ClientScope::Restricted]);
    $member->assignRole('Member');
    $member->clients()->attach($allowed);
    $expected = [];
    foreach ([['lighthouse.warning', ['category' => 'seo'], CheckResult::Warning, true, $allowed],
        ['lighthouse.warning', ['category' => 'seo'], CheckResult::Warning, true, $allowed],
        ['checks.engine.errored', [], CheckResult::Errored, true, $allowed],
        ['lighthouse.warning', ['category' => 'seo'], CheckResult::Warning, true, $hidden],
        ['lighthouse.warning', ['category' => 'seo'], CheckResult::Warning, false, $allowed],
        ['lighthouse.succeeded', [], CheckResult::Succeeded, true, $allowed],
    ] as [$key, $params, $result, $enabled, $client]) {
        $site = Site::factory()->for($client)->create();
        $check = Check::factory()->for($site)->create(['type' => CheckKey::Lighthouse, 'summary' => $key, 'summary_params' => $params,
            'latest_run_result' => $result, 'enabled' => $enabled]);
        if ($enabled && $client->is($allowed) && $result !== CheckResult::Succeeded) {
            $expected[$check->id] = ['key' => $key, 'params' => $params];
        }
    }
    $secretSite = Site::factory()->for($allowed)->create(['crawler_headers' => [['name' => 'Authorization', 'value' => 'private-lighthouse-token']]]);
    $secretCheck = Check::factory()->for($secretSite)->create(['type' => CheckKey::Lighthouse, 'summary' => 'lighthouse.warning',
        'summary_params' => ['detail' => 'private-lighthouse-token'], 'latest_run_result' => CheckResult::Warning]);
    $expected[$secretCheck->id] = ['key' => 'lighthouse.warning', 'params' => ['detail' => '[redacted]']];

    $response = $this->actingAs($member)->get('/sites')->assertOk();
    $props = $response->inertiaProps();

    expect($props['summary']['attention'])->toBe(4);
    $summaries = [];
    foreach ($props['sites'] as $site) {
        foreach ($site['checks'] as $check) {
            $summaries[$check['id']] = ['key' => $check['summary'], 'params' => $check['summary_params']];
        }
    }
    expect(array_intersect_key($summaries, $expected))->toEqual($expected)
        ->and(json_encode($props, JSON_THROW_ON_ERROR))->not->toContain('private-lighthouse-token');
    $response->assertInertia(fn (Assert $page): Assert => $page
        ->has('sites', 6)->where('sites', function (Collection $sites) use ($secretCheck): bool {
            $checks = $sites->flatMap(fn (array $site): array => $site['checks'])->keyBy('id');
            expect($checks[$secretCheck->id]['summary'])->toBe('lighthouse.warning')
                ->and($checks[$secretCheck->id]['summary_params'])->toBe(['detail' => '[redacted]'])
                ->and(json_encode($sites, JSON_THROW_ON_ERROR))->not->toContain('private-lighthouse-token');

            return true;
        }));
});

it('does not display a component snooze as a whole-check snooze', function (): void {
    $this->travelTo(now()->startOfMinute());
    $user = User::factory()->create();
    $user->assignRole('Owner');
    $check = Check::factory()->create(['type' => CheckKey::Cron]);
    CheckSnooze::factory()->for($check)->create(['component_type' => SuppressionComponent::Cron, 'component_id' => 1]);

    $this->actingAs($user)->get('/sites')->assertInertia(fn (Assert $page): Assert => $page
        ->where('sites.0.checks.0.snoozed_until', null));
    $wholeCheck = CheckSnooze::factory()->for($check)->create();
    $this->get('/sites')->assertInertia(fn (Assert $page): Assert => $page
        ->where('sites.0.checks.0.snoozed_until', $wholeCheck->ends_at->toISOString()));
});

it('batches the check strip and recent sparkline within a fixed query budget', function (int $count): void {
    $this->travelTo(now()->startOfMinute());
    $client = Client::factory()->create();
    $user = User::factory()->create();
    $user->assignRole('Owner');
    $sites = Site::factory()->count($count)->for($client)->create();
    foreach ($sites as $index => $site) {
        $check = Check::factory()->for($site)->create(['type' => CheckKey::Uptime, 'latest_run_result' => CheckResult::Succeeded]);
        CheckRun::factory()->for($check)->create(['started_at' => now()->subMinutes(2), 'ended_at' => now()->subMinute(), 'result' => RunResult::Succeeded, 'metrics' => ['total_time_in_seconds' => ($index + 1) / 1000]]);
    }
    $this->actingAs($user)->get('/sites')->assertInertia(fn (Assert $page): Assert => $page
        ->has('sites', 50)->has('sites_history', 50)->where('sites_pagination.total', $count));
    $partial = function (string $prop): array {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $response = $this->get('/sites', ['X-Inertia-Partial-Component' => 'sites/index', 'X-Inertia-Partial-Data' => $prop])->assertOk();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        return [$response, $queries, array_filter($queries, fn (array $query): bool => str_contains($query['query'], 'FROM list_response_buckets'))];
    };

    [$rows, $queries, $sampleQueries] = $partial('sites');
    $rows->assertInertia(fn (Assert $page): Assert => $page->component('sites/index')
        ->has('sites', 50)->missing('sites_history')->missing('sites_pagination')->has('sites.0.checks', 1));
    expect(count($queries))->toBeLessThanOrEqual(24)->and($sampleQueries)->toBeEmpty();

    [$history, $queries, $sampleQueries] = $partial('sites_history');
    $history->assertInertia(fn (Assert $page): Assert => $page->component('sites/index')
        ->has('sites_history', 50)->missing('sites')->where('sites_history.0.uptime', null));
    expect(count($queries))->toBeLessThanOrEqual(12)->and($sampleQueries)->toHaveCount(1);
    foreach ($history->inertiaProps()['sites_history'] as $row) {
        $index = $sites->search(fn (Site $site): bool => $site->id === $row['site_id']);
        expect(array_values(array_filter($row['response']['values'], fn (?int $value): bool => $value !== null)))->toBe([$index + 1])
            ->and($row['response']['step_seconds'])->toBe(1080)->and($row['response']['marks'])->toBe([]);
    }
})->with([50, 300]);

it('sends a strip check its next run only while held after the uptime recovery', function (): void {
    $user = User::factory()->create();
    $user->assignRole('Owner');
    $site = Site::factory()->create();
    $uptime = Check::factory()->for($site)->create(['type' => CheckKey::Uptime, 'latest_run_result' => CheckResult::Succeeded]);
    $parent = Incident::factory()->for($uptime)->create(['resolved_at' => now()->subMinute()]);
    $held = Check::factory()->for($site)->create(['type' => CheckKey::Dns, 'latest_run_result' => CheckResult::Failed, 'next_run_at' => now()->addMinutes(4)]);
    Incident::factory()->for($held)->create(['evidence' => ['uptime_parent_incident_id' => $parent->id, 'uptime_recheck_after' => now()->addMinutes(4)->toIso8601String()]]);

    $checks = collect($this->actingAs($user)->get('/sites')->assertOk()->inertiaProps()['sites'][0]['checks'])->keyBy('id');

    expect($checks[$held->id]['held_after_recovery'])->toBeTrue()
        ->and($checks[$held->id]['next_run_at'])->toBe(now()->addMinutes(4)->toISOString())
        ->and($checks[$uptime->id]['next_run_at'])->toBeNull();
});

it('reads a full visit and a live reload within a fixed query budget', function (): void {
    $client = Client::factory()->create();
    $user = User::factory()->create();
    $user->assignRole('Owner');
    foreach (['Delta', 'Bravo', 'Charlie', 'Echo', 'Foxtrot', 'Golf', 'Hotel', 'India'] as $index => $name) {
        $check = Check::factory()->for(Site::factory()->for($client)->create(['friendly_name' => $name]))
            ->create(['type' => CheckKey::Uptime, 'latest_run_result' => $index < 3 ? CheckResult::Failed : CheckResult::Succeeded]);
        if ($index < 3) {
            Incident::factory()->for($check)->create();
        }
    }
    $version = $this->actingAs($user)->get('/sites')->inertiaPage()['version'];
    $read = function (array $headers) use ($version): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $props = $this->get('/sites', ['X-Inertia' => 'true', 'X-Inertia-Version' => $version, ...$headers])->assertOk()->json('props');
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return [$props, $queries];
    };

    [$visit, $visitQueries] = $read([]);
    [$reload, $reloadQueries] = $read(['X-Inertia-Partial-Component' => 'sites/index',
        'X-Inertia-Partial-Data' => 'sites,sites_history,sites_pagination,summary,clients,tags,tiles,advisory_packages,more_advisory_packages']);

    expect($visitQueries)->toBeLessThanOrEqual(42)->and($reloadQueries)->toBeLessThanOrEqual(28);
    foreach ([$visit, $reload] as $props) {
        expect($props['sites'])->toHaveCount(8)
            ->and($props['summary']['attention'])->toBe(3)->and($props['tiles']['down'])->toBe(3)
            // Only a site that needs attention presents its failing checks (its Why); a quiet row carries none.
            ->and($props['sites'][7]['checks'][0]['presentation'])->toBeNull();
    }
});

it('uses the same display name in SQL projections, incidents and notification events', function (string $url, ?string $friendlyName, string $expected): void {
    $user = User::factory()->create();
    $user->assignRole('Owner');
    $site = Site::factory()->create(['url' => $url, 'url_key' => hash('sha256', $url), 'friendly_name' => $friendlyName]);
    $check = Check::factory()->for($site)->create();
    $incident = Incident::factory()->for($check)->create();
    $event = Event::factory()->for($check)->for($incident)->create(['type' => 'incident.opened']);

    $response = $this->actingAs($user)->get('/sites/'.$site->id)->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
        ->where('site.name', $expected));
    $this->get('/incidents?filter[status]=all')->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
        ->where('incidents.0.incident.site_name', $expected));
    expect($site->displayName())->toBe($expected);
    $message = app(NotificationMessage::class)->build($event);
    expect($message->siteLabel)->toBe($expected);
    expect($message->titleParams['site'])->toBe($expected);
    expect($message->link)->toBe(route('incidents.show', ['incident' => $incident->id]));
})->with([
    'friendly name' => ['https://example.com/shop?private=1#part', 'Friendly', 'Friendly'],
    'path' => ['https://example.com/shop/?private=1#part', null, 'example.com/shop'],
    'port' => ['http://example.com:8080/shop/', '', 'example.com:8080/shop'],
    'IDN' => ['https://bücher.example/shop/?private=1', null, 'bücher.example/shop'],
    'root' => ['https://example.com/', null, 'example.com'],
    'uppercase host' => ['https://EXAMPLE.com/shop/', null, 'EXAMPLE.com/shop'],
    'userinfo' => ['https://user:password@example.com/shop/', null, 'example.com/shop'],
    'query email' => ['https://example.com?email=alice@other.test', null, 'example.com'],
    'fragment email' => ['https://example.com#alice@other.test', null, 'example.com'],
    'IPv6' => ['https://[2001:db8::1]/shop/', null, '[2001:db8::1]/shop'],
    'IPv6 port and credentials' => ['https://user:pass@[2001:db8::1]:8443/shop/?email=alice@other.test', null, '[2001:db8::1]:8443/shop'],
]);

it('sorts sites by client display name, then site name, in both directions', function (): void {
    $owner = User::factory()->owner()->create(['locale' => 'de']);
    $zebra = Client::factory()->create(['name' => 'Zebra GmbH']);
    $apfel = Client::factory()->create(['name' => 'Äpfel AG']);
    $internal = Client::query()->where('is_internal', true)->firstOrFail();
    Site::factory()->for($zebra)->create(['friendly_name' => 'Alpha']);
    Site::factory()->for($apfel)->create(['friendly_name' => 'Beta']);
    Site::factory()->for($apfel)->create(['friendly_name' => 'Alpha']);
    Site::factory()->for($internal)->create(['friendly_name' => 'Gamma']);
    $labels = [$zebra->id => 'Zebra GmbH', $apfel->id => 'Äpfel AG', $internal->id => 'Ohne Kunde'];
    $names = fn (string $sort): array => array_map(
        static fn (array $site): string => $site['name'].' / '.$labels[$site['client_id']],
        $this->get('/sites?sort='.$sort, ['X-Inertia-Partial-Component' => 'sites/index', 'X-Inertia-Partial-Data' => 'sites'])->assertOk()->inertiaProps()['sites'],
    );

    // "Ohne Kunde" is the internal client's German display name and sorts between Ä and Z (ICU collation).
    $this->actingAs($owner);
    expect($names('client'))->toBe(['Alpha / Äpfel AG', 'Beta / Äpfel AG', 'Gamma / Ohne Kunde', 'Alpha / Zebra GmbH'])
        ->and($names('-client'))->toBe(['Alpha / Zebra GmbH', 'Gamma / Ohne Kunde', 'Alpha / Äpfel AG', 'Beta / Äpfel AG']);
});

it('sorts every listed site by its 30-day uptime as the list shows it, sites without one last in both directions', function (): void {
    $owner = User::factory()->owner()->create();
    $uptimeSite = static function (string $name, array $site = [], bool $result = true): Check {
        $site = Site::factory()->create(['friendly_name' => $name, 'created_at' => now()->subDays(60), ...$site]);

        return Check::factory()->for($site)->create(['type' => CheckKey::Uptime, 'latest_run_result' => CheckResult::Succeeded,
            'created_at' => now()->subDays(60), 'first_result_at' => $result ? now()->subDays(20) : null]);
    };
    $down = static fn (Check $check, int $daysAgo, int $minutes) => Incident::factory()->for($check)->create(['site_id' => $check->site_id,
        'first_failure_at' => now()->subDays($daysAgo), 'opened_at' => now()->subDays($daysAgo), 'resolved_at' => now()->subDays($daysAgo)->addMinutes($minutes)]);
    // Beta is down longest; Alpha's longer outage half overlaps a pause, which is not monitored time; Gamma never fails.
    $alpha = $uptimeSite('Alpha');
    $down($alpha, 5, 120);
    DB::table('unmonitored_periods')->insert(['site_id' => $alpha->site_id, 'started_at' => now()->subDays(5)->addHour(), 'ended_at' => now()->subDays(5)->addHours(3)]);
    $beta = $uptimeSite('Beta');
    $down($beta, 3, 90);
    $down($beta, 2, 30);
    $uptimeSite('Gamma');
    // No value: an uptime check without a result, a paused site with a result, a site without an uptime check.
    $uptimeSite('Delta', result: false);
    $uptimeSite('Epsilon', ['paused_at' => now()->subDay()]);
    Check::factory()->for(Site::factory()->create(['friendly_name' => 'Zeta']))->create(['type' => CheckKey::Dns, 'latest_run_result' => CheckResult::Succeeded]);
    $this->actingAs($owner);
    $list = function (string $sort): array {
        $props = $this->get('/sites?sort='.$sort)->assertOk()->inertiaProps();
        $uptime = collect($props['sites_history'])->pluck('uptime', 'site_id');

        return array_map(static fn (array $site): array => [$site['name'], $uptime[$site['id']] === null ? null : round($uptime[$site['id']], 4)], $props['sites']);
    };

    $ascending = $list('uptime');
    expect(array_column($ascending, 0))->toBe(['Beta', 'Alpha', 'Gamma', 'Delta', 'Epsilon', 'Zeta'])
        ->and(array_column($list('-uptime'), 0))->toBe(['Gamma', 'Alpha', 'Beta', 'Delta', 'Epsilon', 'Zeta']);
    // The order follows the values the list shows (UptimeReader in PHP): Beta 2 h down of 20 days; Alpha 1 h of 20 days less
    // its 2 h pause; Gamma 100 %.
    expect(array_column(array_slice($ascending, 0, 3), 1))->toBe([round(100 * (1 - 7200 / 1728000), 4), round(100 * (1 - 3600 / 1720800), 4), 100.0])
        ->and($this->get('/sites?sort=uptime')->inertiaProps('sort'))->toBe('uptime');
});
