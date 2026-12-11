<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Contracts\CheckResult;
use Heptapod\Enums\ClientScope;
use Heptapod\Models\Check;
use Heptapod\Models\Client;
use Heptapod\Models\Incident;
use Heptapod\Models\Site;
use Heptapod\Models\SystemIssue;
use Heptapod\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-03T12:00:00Z'));
});

/** One site per result, named after it; Failed also gets its open incident, so it counts as Down. */
function statusSites(Client $client): void
{
    foreach ([['Zulu', CheckResult::Succeeded, false], ['Warning', CheckResult::Warning, false], ['Error', CheckResult::Errored, false],
        ['Down', CheckResult::Failed, true], ['Alpha', CheckResult::Succeeded, false]] as [$name, $result, $incident]) {
        $site = Site::factory()->for($client)->create(['friendly_name' => $name, 'url' => 'https://'.strtolower($name).'.test']);
        $check = Check::factory()->for($site)->create(['latest_run_result' => $result]);
        if ($incident) {
            Incident::factory()->for($check)->create();
        }
    }
}

it('requires authentication and an instance role for Status', function (): void {
    $this->get('/status')->assertRedirect('/login');
    $this->actingAs(User::factory()->create())->get('/status')->assertForbidden();
});

it('lists only the sites that need attention, worst first, and sums up every site in the tiles', function (): void {
    $owner = User::factory()->owner()->create();
    statusSites(Client::factory()->create(['name' => 'Acme']));

    $this->actingAs($owner)->get('/status')->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->component('status')
        ->where('sort', 'status')->where('attention_total', 3)->where('sites_pagination.total', 3)
        ->has('sites', 3)->has('sites_history', 3)
        ->where('sites.0.name', 'Down')->where('sites.1.name', 'Error')->where('sites.2.name', 'Warning')
        // The Sites box sums up every site, healthy ones included.
        ->where('tiles.sites', 5)->where('tiles.down', 1)->where('tiles.check_errors', 1)->where('tiles.warning', 1)->where('tiles.ok', 2));

    // The viewer may sort the list; it still holds only what needs attention.
    $this->get('/status?sort=name')->assertInertia(fn (Assert $page): Assert => $page
        ->where('sort', 'name')->has('sites', 3)
        ->where('sites.0.name', 'Down')->where('sites.1.name', 'Error')->where('sites.2.name', 'Warning'));
    $this->get('/status?sort=-name')->assertInertia(fn (Assert $page): Assert => $page->where('sites.0.name', 'Warning'));
    $this->get('/status?sort=unexpected')->assertStatus(400);
});

it('lists every open system issue for those who may open System health, and none for a Member', function (): void {
    foreach (['mail_log_only', 'backup_stale', 'scheduler_stale', 'notifications_stalled'] as $kind) {
        SystemIssue::query()->create(['kind' => $kind, 'scope' => '', 'details' => [], 'opened_at' => now()]);
    }
    SystemIssue::query()->create(['kind' => 'backup_failed', 'scope' => '', 'details' => [], 'opened_at' => now()->subDay(), 'resolved_at' => now()]);

    // Four open issues: more than the three causes the shell's notice shows.
    $this->actingAs(User::factory()->owner()->create())->get('/status')->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->has('system', 4)
        ->where('system', fn ($issues): bool => collect($issues)->pluck('kind')->sort()->values()->all() === ['backup_stale', 'mail_log_only', 'notifications_stalled', 'scheduler_stale']));

    $member = User::factory()->create();
    $member->assignRole('Member');
    $this->actingAs($member)->get('/status')->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->where('system', null)->where('servers', null));
});

it('shows a Member with restricted clients only the sites of those clients', function (): void {
    $mine = Client::factory()->create(['name' => 'Mine']);
    $other = Client::factory()->create(['name' => 'Other']);
    foreach ([[$mine, 'Mine down'], [$other, 'Other down']] as [$client, $name]) {
        $check = Check::factory()->for(Site::factory()->for($client)->create(['friendly_name' => $name]))->create(['latest_run_result' => CheckResult::Failed]);
        Incident::factory()->for($check)->create();
    }
    $member = User::factory()->create(['client_scope' => ClientScope::Restricted]);
    $member->assignRole('Member');
    $member->clients()->attach($mine);

    $this->actingAs($member)->get('/status')->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->has('sites', 1)->where('sites.0.name', 'Mine down')->where('attention_total', 1)->where('tiles.sites', 1));
});
