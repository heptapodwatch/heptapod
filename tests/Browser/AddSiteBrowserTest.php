<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Models\Client;
use Heptapod\Models\Site;
use Heptapod\Models\User;
use Illuminate\Support\Facades\Vite;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-26T12:00:00Z'));
});

/** Enters the address, waits for the probe to reveal Client and chooses the client: every section is then shown. */
function addSiteSections(string $url, Client $client): mixed
{
    return visit('/sites/create')->fill('#site-url', $url)
        ->click('#site-client')->click('role=option[name="'.$client->name.'"s]');
}

it('creates an HTTP site from recommended selections without HTTPS-only checks', function (): void {
    Vite::useHotFile(storage_path('framework/testing.hot'));
    $user = User::factory()->create();
    $user->assignRole('Owner');
    $client = Client::factory()->create();
    $this->actingAs($user);

    $page = addSiteSections('http://plain.example', $client)
        ->click('button[type="submit"]')->assertPathIsNot('/sites/create');
    $site = Site::query()->where('url', 'http://plain.example')->firstOrFail();
    $page->assertPathIs('/sites/'.$site->id)->assertNoJavaScriptErrors();
    $enabled = $site->checks()->where('enabled', true)->get();
    expect($enabled)->not->toBeEmpty();
    foreach ($enabled as $check) {
        expect(app(CheckRegistry::class)->get($check->type)->definition()->requiresHttps)->toBeFalse();
    }
});
