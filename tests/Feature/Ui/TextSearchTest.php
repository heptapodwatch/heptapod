<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Contracts\CheckResult;
use Heptapod\Enums\ClientScope;
use Heptapod\Models\Check;
use Heptapod\Models\Client;
use Heptapod\Models\Event;
use Heptapod\Models\Incident;
use Heptapod\Models\Site;
use Heptapod\Models\User;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-30T12:00:00Z'));
});

/** A site with an open incident, so every search surface can list it. */
function searchableSite(Client $client, string $url, ?string $name = null, CheckResult $result = CheckResult::Failed): Site
{
    $site = Site::factory()->for($client)->create(['url' => $url, 'friendly_name' => $name]);
    $check = Check::factory()->for($site)->create(['latest_run_result' => $result]);
    Incident::factory()->for($check)->create();
    Event::factory()->for($check)->create(['occurred_at' => now()->subMinute(), 'from_result' => CheckResult::Succeeded, 'to_result' => CheckResult::Warning]);

    return $site;
}

/**
 * The site ids each surface lists for $search, in its order, and whether the list fell back to similar matches.
 *
 * @return array{list: list<int>, similar: bool, picker: list<int>, palette: list<int>, incidents: list<int>}
 */
function sitesFoundEverywhere(string $search): array
{
    $list = test()->get('/sites?'.http_build_query(['filter' => ['search' => $search]]),
        ['X-Inertia-Partial-Component' => 'sites/index', 'X-Inertia-Partial-Data' => 'sites,filters'])->assertOk()->inertiaProps();
    $palette = test()->getJson('/search?'.http_build_query(['q' => $search]))->assertOk();

    return [
        'list' => array_column($list['sites'], 'id'),
        'similar' => $list['filters']['search']['similar'],
        'picker' => array_column(test()->getJson('/pickers/sites?'.http_build_query(['q' => $search]))->assertOk()->json('options'), 'id'),
        'palette' => array_column($palette->json('sites'), 'id'),
        'incidents' => array_values(array_unique(array_column($palette->json('incidents'), 'site_id'))),
    ];
}

it('finds the same site the same way on every surface', function (string $search): void {
    $owner = User::factory()->owner()->create();
    $markt = searchableSite(Client::factory()->create(['name' => 'Müller GmbH']), 'https://www.dermarktladen.de/', 'Der Marktladen');
    searchableSite(Client::factory()->create(['name' => 'Schmidt KG']), 'https://baeckerei-schmidt.example', 'Bäckerei');
    $this->actingAs($owner);

    expect(sitesFoundEverywhere($search))->toBe(['list' => [$markt->id], 'similar' => false, 'picker' => [$markt->id], 'palette' => [$markt->id],
        'incidents' => [$markt->id]]);
})->with([
    'host without scheme' => 'dermarktladen.de',
    'full URL with www' => 'https://www.dermarktladen.de/',
    'case' => 'DERMARKTLADEN',
    'accent-free client' => 'muller',
    'words across name and client' => 'laden müller',
    'short word as substring' => 'de',
]);

it('ranks typos after better matches in the palette and the picker, and lists them as similar only when nothing matched', function (): void {
    $owner = User::factory()->owner()->create();
    $client = Client::factory()->create(['name' => 'Acme']);
    // Created in reverse order, each worse in state than the next, so only the match can produce the expected order.
    $similar = searchableSite($client, 'https://marktlade.example', null, CheckResult::Failed);
    $substring = searchableSite($client, 'https://dermarktladen.example', null, CheckResult::Failed);
    $prefix = searchableSite($client, 'https://one.example', 'Marktladen Shop', CheckResult::Warning);
    $exact = searchableSite($client, 'https://two.example', 'Marktladen', CheckResult::Succeeded);
    $this->actingAs($owner);

    $found = sitesFoundEverywhere('marktladen');
    expect($found['palette'])->toBe([$exact->id, $prefix->id, $substring->id, $similar->id])
        ->and($found['picker'])->toBe([$exact->id, $prefix->id, $substring->id, $similar->id])
        // The list filters strictly and keeps its own order (status first).
        ->and($found['list'])->toEqualCanonicalizing([$exact->id, $prefix->id, $substring->id])->and($found['similar'])->toBeFalse();

    $typo = sitesFoundEverywhere('marktladn');
    expect($typo['list'])->toEqualCanonicalizing([$exact->id, $prefix->id, $substring->id, $similar->id])->and($typo['similar'])->toBeTrue()
        ->and($typo['palette'])->toEqualCanonicalizing($typo['list']);

    $nothing = sitesFoundEverywhere('zahnarzt');
    expect($nothing)->toMatchArray(['list' => [], 'similar' => false, 'picker' => [], 'palette' => []]);
});

it('lists clients similar to a search only when none matched', function (): void {
    $owner = User::factory()->owner()->create();
    $mueller = Client::factory()->create(['name' => 'Müller Gartenbau']);
    Site::factory()->for($mueller)->create();
    $this->actingAs($owner);

    foreach (['muller' => false, 'gartenbua' => true] as $search => $similar) {
        $props = $this->get('/clients?'.http_build_query(['filter' => ['search' => $search]]))->assertOk()->inertiaProps();
        expect(array_column(array_column($props['clients'], 'client'), 'id'))->toBe([$mueller->id])
            ->and($props['filters']['search']['similar'])->toBe($similar);
    }
    expect($this->getJson('/pickers/clients?q=gartenbua')->assertOk()->json('options.*.id'))->toBe([$mueller->id]);
});

it('never finds what the user cannot see, similar matches included', function (): void {
    $member = User::factory()->member()->create(['client_scope' => ClientScope::Restricted]);
    $mine = Client::factory()->create(['name' => 'Marktladen Nord']);
    $member->clients()->attach($mine);
    $visible = searchableSite($mine, 'https://dermarktladen.de');
    $hiddenClient = Client::factory()->create(['name' => 'Marktladen Süd']);
    $hidden = searchableSite($hiddenClient, 'https://dermarktladen-sued.de');
    $this->actingAs($member);

    foreach (['dermarktladen', 'dermarkltaden', 'marktladen süd'] as $search) {
        $found = sitesFoundEverywhere($search);
        expect(array_merge($found['list'], $found['picker'], $found['palette'], $found['incidents']))->not->toContain($hidden->id);
        $palette = $this->getJson('/search?'.http_build_query(['q' => $search]))->assertOk();
        expect($palette->json('clients.*.id'))->not->toContain($hiddenClient->id)->and($palette->json('servers'))->toBe([]);
        $clients = $this->get('/clients?'.http_build_query(['filter' => ['search' => $search]]))->assertOk()->inertiaProps();
        expect(array_column(array_column($clients['clients'], 'client'), 'id'))->not->toContain($hiddenClient->id);
    }
    expect(sitesFoundEverywhere('dermarkltaden')['palette'])->toBe([$visible->id]);
});

/*
 * The similarity threshold (TextSearch::SimilarityThreshold) against agency-like addresses: a dropped, swapped or doubled
 * letter still finds its site, an unrelated word finds none. Measured word similarities are in the lane evidence.
 */
it('tolerates small typos but not unrelated words', function (string $search, ?string $host): void {
    $owner = User::factory()->owner()->create();
    $client = Client::factory()->create(['name' => 'Agency']);
    $ids = [];
    foreach (['osterberghaus', 'kestrelmobility', 'fenwicktrust', 'calloway-hotels', 'brightwatergin', 'nakamura-kiln', 'ardentlegal', 'halvorsensailing'] as $name) {
        $ids[$name] = Site::factory()->for($client)->create(['url' => "https://{$name}.example", 'friendly_name' => null])->id;
    }
    $this->actingAs($owner);

    expect($this->getJson('/search?'.http_build_query(['q' => $search]))->assertOk()->json('sites.*.id'))->toBe($host === null ? [] : [$ids[$host]]);
})->with([
    'dropped letter' => ['osterbergaus', 'osterberghaus'],
    'swapped letters' => ['kestrlemobility', 'kestrelmobility'],
    'swapped letters, short host' => ['fenwickturst', 'fenwicktrust'],
    'doubled letter' => ['callowway', 'calloway-hotels'],
    'host without TLD' => ['halvorsensailing', 'halvorsensailing'],
    'dropped letter at the end' => ['brightwatergn', 'brightwatergin'],
    'unrelated, shares a syllable' => ['garden', null],
    'unrelated' => ['pizza', null],
    'unrelated, same length' => ['harbour', null],
]);

it('ranks a whole-field match first and searches a site address without its query or fragment', function (): void {
    $owner = User::factory()->owner()->create();
    $client = Client::factory()->create(['name' => 'Acme']);
    $acrossFields = searchableSite($client, 'https://der.example', 'Marktladen');
    $whole = searchableSite($client, 'https://whole.example', 'Der Marktladen');
    searchableSite($client, 'https://shop.example/catalog?ref=newsletter#top', 'Shop');
    $this->actingAs($owner);

    $found = sitesFoundEverywhere('der marktladen');
    expect($found['palette'])->toBe([$whole->id, $acrossFields->id])->and($found['picker'])->toBe([$whole->id, $acrossFields->id]);
    expect(sitesFoundEverywhere('newsletter'))->toMatchArray(['list' => [], 'picker' => [], 'palette' => []])
        ->and(sitesFoundEverywhere('shop.example/catalog')['palette'])->toHaveCount(1);
});

it('treats runs of whitespace alike in fields and searches', function (): void {
    $owner = User::factory()->owner()->create();
    $client = Client::factory()->create(['name' => 'Acme']);
    $acrossFields = searchableSite($client, 'https://blue.example', 'Sky');
    $spaced = searchableSite($client, 'https://spaced.example', 'Blue  Sky');
    $this->actingAs($owner);

    foreach (['Blue Sky', 'Blue  Sky', " blue\tsky "] as $search) {
        $found = sitesFoundEverywhere($search);
        expect($found['palette'])->toBe([$spaced->id, $acrossFields->id], $search)->and($found['picker'])->toBe([$spaced->id, $acrossFields->id], $search);
    }
});

it('keeps %, _ and \\ literal in similar matches and drops words that are only a scheme or www', function (): void {
    $owner = User::factory()->owner()->create();
    $client = Client::factory()->create(['name' => 'Acme']);
    $fenwick = searchableSite($client, 'https://fenwicktrust.example', 'Fenwick');
    $other = searchableSite($client, 'https://other.example', 'Other');
    $this->actingAs($owner);

    foreach (['fenwicktrust.example%', 'fenwick_trust', 'fenwicktrust\\example'] as $search) {
        expect(sitesFoundEverywhere($search))->toMatchArray(['list' => [], 'similar' => false, 'picker' => [], 'palette' => []]);
    }
    // ẅww. folds to www. once its accent is gone: only the normalization the fields get may decide what is empty.
    foreach (['www.', 'https://', 'https:// www.', 'ẅww.', 'HTTPS://WWW.'] as $search) {
        $this->getJson('/search?'.http_build_query(['q' => $search]))->assertOk()->assertExactJson(['sites' => [], 'clients' => [], 'incidents' => [], 'servers' => []]);
        expect(sitesFoundEverywhere($search))->toMatchArray(['similar' => false])
            ->and(sitesFoundEverywhere($search)['list'])->toEqualCanonicalizing([$fenwick->id, $other->id]);
    }
    expect(sitesFoundEverywhere('https:// fenwick')['palette'])->toBe([$fenwick->id]);
});
