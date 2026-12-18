<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckResult;
use Heptapod\Enums\ClientScope;
use Heptapod\Models\Check;
use Heptapod\Models\Client;
use Heptapod\Models\Incident;
use Heptapod\Models\Site;
use Heptapod\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\QueryPlanWork;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-29T12:00:00Z'));
});

it('limits every search group and scopes all matches without leaking secrets', function (int $count): void {
    $user = User::factory()->create(['client_scope' => ClientScope::Restricted]);
    $user->assignRole('Member');
    $secret = 'search-real-secret';
    $visibleIncidentId = null;
    $addClients = static function (int $clientCount) use ($user, $secret, &$visibleIncidentId): void {
        $clients = Client::factory()->count($clientCount)->create(['name' => 'Matching client']);
        $user->clients()->attach($clients);
        foreach ($clients as $client) {
            $site = Site::factory()->for($client)->create(['friendly_name' => 'Matching site', 'url' => 'https://site-'.strtr((string) $client->id, '0123456789', 'abcdefghij').'.test', 'crawler_headers' => [['name' => 'Authorization', 'value' => $secret]]]);
            $check = Check::factory()->for($site)->create();
            $incident = Incident::factory()->for($check)->create(['evidence' => ['secret' => $secret]]);
            $visibleIncidentId ??= $incident->id;
        }
    };
    $addClients(2);
    $hiddenClient = Client::factory()->create(['name' => 'Matching hidden client']);
    $hidden = Site::factory()->for($hiddenClient)->create(['friendly_name' => 'Matching hidden', 'url' => 'https://hidden.test']);
    $hiddenCheck = Check::factory()->for($hidden)->create();
    $hiddenIncident = Incident::factory()->for($hiddenCheck)->create();
    $this->withoutExceptionHandling();
    $this->actingAs($user);
    DB::enableQueryLog();
    DB::flushQueryLog();
    $this->getJson('/search?q=Matching')->assertOk()->assertJsonCount(2, 'sites')->assertJsonCount(2, 'clients')->assertJsonCount(2, 'incidents');
    $fewQueries = count(DB::getQueryLog());
    DB::disableQueryLog();
    $addClients($count - 2);
    // The plan work below is measured against statistics of this data. Otherwise the planner reads whatever earlier tests in
    // this database left: ANALYZE's row count survives a rolled-back transaction, and autovacuum can record 0 rows on pages
    // of dead tuples, which turns the incident join into a nested loop over every site (92,101 instead of 1,500 at 300).
    DB::statement('ANALYZE clients, client_user, sites, checks, incidents');
    DB::enableQueryLog();
    DB::flushQueryLog();

    $response = $this->getJson('/search?q=Matching')->assertOk()->assertJsonCount(10, 'sites')->assertJsonCount(10, 'clients')->assertJsonCount(10, 'incidents');
    $queries = DB::getQueryLog();
    DB::disableQueryLog();
    expect($response->getContent())->not->toContain($secret);
    expect($response->getContent())->not->toContain('Matching hidden');
    expect(count($queries))->toBeLessThanOrEqual($fewQueries, 'search grew from '.$fewQueries.' to '.count($queries).' queries as each group grew from 2 to 10 results');
    // Upper budget: auth plus one bounded read per group, batched client avatars (36aca5a1a), current incident presentations
    // (e04c03b5d) and the instance settings that tell whether mail delivery checks can run.
    expect($fewQueries)->toBeLessThanOrEqual(18, 'search used '.$fewQueries.' queries, over its budget of 18');
    if ($count === 300) {
        $siteQuery = collect($queries)->first(fn (array $query): bool => str_contains($query['query'], 'from "sites"') && str_contains($query['query'], 'CASE state'));
        expect($siteQuery)->not->toBeNull();
        expect(QueryPlanWork::forQuery($siteQuery['query'], $siteQuery['bindings']))->toBeLessThan(12 * $count);
        $incidentQuery = collect($queries)->first(fn (array $query): bool => str_contains($query['query'], 'from "incidents"') && str_contains($query['query'], '"incidents"."opened_at" desc'));
        expect($incidentQuery)->not->toBeNull();
        expect(QueryPlanWork::forQuery($incidentQuery['query'], $incidentQuery['bindings']))->toBeLessThan(12 * $count);
    }
    $this->getJson('/search?q=Matching%20hidden')->assertJsonCount(0, 'sites')->assertJsonCount(0, 'clients')->assertJsonCount(0, 'incidents');
    $this->getJson('/search?q=inc-'.$visibleIncidentId)->assertJsonPath('incidents.0.id', $visibleIncidentId)->assertJsonCount(1, 'incidents');
    $this->getJson('/search?q=INC-'.$hiddenIncident->id)->assertJsonCount(0, 'incidents');
    foreach (['INC-', 'inc-12x', 'INC-007', (string) $visibleIncidentId, 'INC-'.$visibleIncidentId.'0000000000000000000000'] as $notExact) {
        $this->getJson('/search?q='.$notExact)->assertJsonCount(0, 'incidents');
    }
})->with([30, 300]);

it('finds No client by its translated label within the visible scope', function (string $locale, string $label): void {
    $internal = Client::query()->where('is_internal', true)->firstOrFail();
    Site::factory()->for($internal)->create(['url' => 'https://internal.test']);
    $owner = User::factory()->owner()->create(['locale' => $locale]);
    $this->actingAs($owner)->getJson('/search?'.http_build_query(['q' => $label]))
        ->assertOk()->assertJsonCount(1, 'clients')->assertJsonPath('clients.0.id', $internal->id);

    $member = User::factory()->member()->create(['locale' => $locale, 'client_scope' => ClientScope::Restricted]);
    $this->actingAs($member)->getJson('/search?'.http_build_query(['q' => $label]))->assertOk()->assertJsonCount(0, 'clients');
})->with(['en' => ['en', 'No client'], 'de' => ['de', 'Ohne Kunde']]);

it('validates search input and returns no results for an empty query', function (): void {
    $this->get('/search')->assertRedirect('/login');
    $user = User::factory()->create();
    $user->assignRole('Owner');
    $this->actingAs($user)->getJson('/search?q=')->assertOk()->assertExactJson(['sites' => [], 'clients' => [], 'incidents' => [], 'servers' => []]);
    $this->getJson('/search?q[]=%25')->assertUnprocessable()->assertJsonValidationErrors('q');
});

it('ranks matching sites by severity before applying the group limit', function (): void {
    $user = User::factory()->create();
    $user->assignRole('Owner');
    $client = Client::factory()->create(['name' => 'Ranking']);
    foreach (range(1, 10) as $index) {
        $site = Site::factory()->for($client)->create(['friendly_name' => 'A Match '.$index, 'url' => 'https://a-'.strtr((string) $index, '0123456789', 'abcdefghij').'.test']);
        Check::factory()->for($site)->create(['latest_run_result' => CheckResult::Succeeded]);
    }
    $expected = [];
    foreach ([['Z Match', CheckKey::Uptime, CheckResult::Failed], ['Y Match', CheckKey::Performance, CheckResult::Failed], ['X Match', CheckKey::Uptime, CheckResult::Errored], ['W Match', CheckKey::Uptime, CheckResult::Warning], ['V Match', CheckKey::Uptime, CheckResult::Pending]] as [$name, $key, $result]) {
        $site = Site::factory()->for($client)->create(['friendly_name' => $name, 'url' => 'https://'.strtolower($name[0]).'.test']);
        $check = Check::factory()->for($site)->create(['type' => $key, 'latest_run_result' => $result]);
        if ($name === 'Z Match') {
            Incident::factory()->for($check)->create();
        }
        $expected[] = $site->id;
    }

    $response = $this->actingAs($user)->getJson('/search?q=Match')->assertOk()->assertJsonCount(10, 'sites');
    expect(array_slice(array_column($response->json('sites'), 'id'), 0, 5))->toBe($expected);
});
