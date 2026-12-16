<?php

declare(strict_types=1);

use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Heptapod\Models\Site;
use Heptapod\Models\User;
use Illuminate\Support\Facades\Vite;

it('navigates the shell and opens search from the keyboard', function (): void {
    Vite::useHotFile(storage_path('framework/testing.hot'));
    $this->seed(DemoSeeder::class);
    $this->actingAs(User::query()->where('email', DatabaseSeeder::DEMO_EMAIL)->sole());

    $page = visit('/status')->assertSee('Status')->assertSee('Sites');
    $page->keys('[aria-label="Search"]', 'Control+k')->assertPresent('[role=dialog]');
    $page->fill('[role=dialog] [role=combobox]', 'Demo Client 01')
        ->assertSeeIn('[role=dialog]', 'Demo Client 01')
        ->assertDontSee('shop.acme.example')
        ->keys('[role=dialog] [role=combobox]', 'Escape')
        ->assertNotPresent('[role=dialog]');
    // The palette returns focus to its trigger once its close animation ends.
    expect($page->script('new Promise(resolve => { const deadline = Date.now() + 8000; const check = () => { const label = document.activeElement?.getAttribute("aria-label") ?? null; if (label === "Search" || Date.now() >= deadline) resolve(label); else setTimeout(check, 50); }; check(); })'))->toBe('Search');
    $page->click('a[href="/clients"]')->assertPathIs('/clients');
    $site = Site::query()->where('friendly_name', 'Backup')->sole();
    $page->click('[aria-label="Search"]')
        ->fill('[role=dialog] [role=combobox]', 'Backup')
        ->assertSee('Backup')
        ->click('[role=dialog] [cmdk-group]:has([cmdk-group-heading]:has-text("Sites")) [cmdk-item]:has-text("Backup")')
        ->assertPathIs('/sites/'.$site->id)->assertNoJavaScriptErrors();
});

it('renders the local foundation gallery with the status and run states', function (): void {
    Vite::useHotFile(storage_path('framework/testing.hot'));
    $page = visit('/dev/components')
        ->assertSee('Foundations')
        ->assertSee('Actions')
        ->assertSee('Inputs')
        ->assertSee('Navigation and selection')
        ->assertSee('Feedback')
        ->assertSee('Overlays')
        ->assertSee('Layout patterns')
        ->assertSee('Monitoring primitives')
        ->assertSee('Check error')
        ->assertSee('Queued')->assertSee('Running')->assertSee('No sites yet');
    $page->click('[data-foundation-gallery] header button:text-is("Dark")');
    expect($page->script('document.documentElement.classList.contains("dark")'))->toBeTrue();
    $page->click('[data-foundation-gallery] header button:text-is("Light")');
    expect($page->script('document.documentElement.classList.contains("dark")'))->toBeFalse();
    $page->click('[data-foundation-gallery] header button:text-is("DE")')
        ->assertSee('Grundlagen')
        ->assertSee('Aktionen')
        ->assertSee('Eingaben')
        ->assertSee('Farben · Status')
        ->assertSee('Prüffehler')
        ->assertSee('In Warteschlange');
    $page->click('[data-foundation-gallery] header button:text-is("EN")')
        ->assertSee('Foundations')
        ->assertSee('Colour · status');
    $page->assertNoJavaScriptErrors();
});

it('opens the mobile sidebar sheet and navigates to a real page', function (): void {
    Vite::useHotFile(storage_path('framework/testing.hot'));
    $this->seed(DemoSeeder::class);
    $this->actingAs(User::query()->where('email', DatabaseSeeder::DEMO_EMAIL)->sole());

    $page = visit('/status')->resize(390, 844)
        ->click('header [data-sidebar="trigger"]')
        ->assertPresent('[data-mobile="true"][data-state="open"]');
    $page->click('[data-mobile="true"] a[href="/clients"]');
    expect($page->script('new Promise(resolve => { const deadline = Date.now() + 8000; const check = () => { const state = { path: location.pathname, heading: document.querySelector("main h1")?.textContent ?? null, sheetOpen: document.querySelector("[data-mobile=true][data-state=open]") !== null }; if ((state.path === "/clients" && state.heading?.includes("Clients") && !state.sheetOpen) || Date.now() >= deadline) resolve(state); else setTimeout(check, 50); }; check(); })'))->toMatchArray(['path' => '/clients', 'heading' => 'Clients', 'sheetOpen' => false]);
    $page->assertPathIs('/clients')
        ->assertNotPresent('[data-mobile="true"][data-state="open"]')
        ->assertNoJavaScriptErrors();
});
