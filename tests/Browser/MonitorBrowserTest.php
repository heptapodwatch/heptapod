<?php

declare(strict_types=1);

use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Heptapod\Contracts\CheckResult;
use Heptapod\Models\Client;
use Heptapod\Models\Event;
use Heptapod\Models\Site;
use Heptapod\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;

require_once __DIR__.'/Support/NavigationTrace.php';

it('shows the missing alert-route warning only for monitored checks without coverage', function (string $scenario, bool $visible): void {
    Vite::useHotFile(storage_path('framework/testing.hot'));
    $this->artisan('heptapod:seed-demo', ['--scenario' => $scenario])->assertSuccessful();
    $this->actingAs(User::query()->where('email', DatabaseSeeder::DEMO_EMAIL)->sole());

    $page = visit('/');
    if ($visible) {
        $page->assertSee('No monitored check has an alert route.')
            ->assertSeeIn('[data-slot="sidebar-footer"]', 'No alert route');
    } else {
        $page->assertDontSee('No monitored check has an alert route.')
            ->assertDontSeeIn('[data-slot="sidebar-footer"]', 'No alert route');
    }
    if ($scenario === 'calm') {
        $page->assertSee('Nothing needs attention. Oldest result:');
    }
    if ($scenario === 'nothing-checked') {
        $page->assertSeeIn('[role="alert"]', 'Paused is not the same as fine.')
            ->assertDontSee('All sites, 90 days');
    }
    traceTodayNavigation($page, 'nav a[href="/activity"]', '/activity');
    $page->assertPathIs('/activity')->assertSee('State changes across checks');
    if ($visible) {
        $page->assertSeeIn('[data-slot="sidebar-footer"]', 'No alert route');
    } else {
        $page->assertDontSeeIn('[data-slot="sidebar-footer"]', 'No alert route');
    }
    $page->assertNoJavaScriptErrors();
})->with(['no-channel' => ['no-channel', true], 'calm' => ['calm', false], 'nothing-checked' => ['nothing-checked', false]]);

function registerNavigationRecoveryTarget(): void
{
    // Exercise real non-Inertia HTTP navigation without depending on Pest's static-asset transport.
    Route::get('/__browser/navigation-target', static fn (): Response => response('Navigation recovery destination', 200, ['Content-Type' => 'text/plain']));
}

it('hard-navigates to the intended URL after a page-chunk failure', function (?string $importError, bool $visitFinished = false): void {
    Vite::useHotFile(storage_path('framework/testing.hot'));
    registerNavigationRecoveryTarget();
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $this->actingAs($owner);

    $page = visit('/sites')->assertSee('No sites monitored yet');
    $path = '/__browser/navigation-target';
    $failureScript = $importError === null
        ? 'new Event("vite:preloadError", { cancelable: true }); window.dispatchEvent(failure);'
        : 'new CustomEvent("inertia:networkError", { cancelable: true, detail: { error: new TypeError('.json_encode($importError).') } }); document.dispatchEvent(failure);';
    expect($page->script('(() => {
        window.__hardNavigationMarker = true;
        const visit = { url: new URL('.json_encode($path).', location.origin), method: "get", prefetch: false, only: [], except: [] };
        document.dispatchEvent(new CustomEvent("inertia:before", { detail: { visit } }));
        if ('.json_encode($visitFinished).') document.dispatchEvent(new CustomEvent("inertia:finish", { detail: { visit } }));
        const failure = '.$failureScript.'
        return failure.defaultPrevented;
    })()'))->toBeTrue();
    waitForBrowserPath($page, $path);
    expect($page->script('window.__hardNavigationMarker'))->toBeNull()
        ->and($page->script('Number(sessionStorage.getItem("heptapod:navigation-retry:" + location.href))'))->toBeGreaterThan(0);
    $page->assertSee('Navigation recovery destination')->assertNoJavaScriptErrors();
})->with([
    'Vite preload' => [null],
    'Vite preload after Inertia finishes' => [null, true],
    'Chrome dynamic import after Inertia finishes' => ['Failed to fetch dynamically imported module: /build/assets/activity.js', true],
    'Chrome dynamic import' => ['Failed to fetch dynamically imported module: /build/assets/site.js'],
    'Safari dynamic import' => ['Importing a module script failed.'],
    'Firefox dynamic import' => ['error loading dynamically imported module'],
]);

it('does not hard-navigate a chunk failure outside this origin', function (string $target): void {
    Vite::useHotFile(storage_path('framework/testing.hot'));
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $this->actingAs($owner);

    $page = visit('/sites')->assertSee('No sites monitored yet');
    expect($page->script('(() => {
        const target = '.json_encode($target).';
        document.dispatchEvent(new CustomEvent("inertia:before", { detail: {
            visit: { url: new URL(target), method: "get", prefetch: false, only: [], except: [] },
        } }));
        const failure = new Event("vite:preloadError", { cancelable: true });
        window.dispatchEvent(failure);
        return failure.defaultPrevented;
    })()'))->toBeFalse();
    $page->assertPathIs('/sites')->assertNoJavaScriptErrors();
})->with([
    'different origin' => ['http://127.0.0.1:9/robots.txt'],
    'non-HTTP URL' => ['data:text/plain,blocked'],
]);

it('retries a failed top-level GET at the intended same-origin URL including its query', function (): void {
    Vite::useHotFile(storage_path('framework/testing.hot'));
    registerNavigationRecoveryTarget();
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $this->actingAs($owner);

    $page = visit('/sites')->assertSee('No sites monitored yet');
    expect($page->script('(() => {
        const target = new URL("/__browser/navigation-target?source=retry", location.origin);
        const visit = { url: target, method: "get", prefetch: false, async: false, only: [], except: [], reset: [] };
        document.dispatchEvent(new CustomEvent("inertia:before", { detail: { visit } }));
        document.dispatchEvent(new CustomEvent("inertia:finish", { detail: { visit } }));
        const failure = new CustomEvent("inertia:networkError", { cancelable: true, detail: {
            error: Object.assign(new Error("Network error"), { url: target.href }),
        } });
        document.dispatchEvent(failure);
        return failure.defaultPrevented;
    })()'))->toBeTrue();
    waitForBrowserPath($page, '/__browser/navigation-target');
    expect($page->script('location.search'))->toBe('?source=retry');
    $page->assertSee('Navigation recovery destination')->assertNoJavaScriptErrors();
});

it('does not retry a failed non-navigation or cross-origin request', function (array $override, string $target): void {
    Vite::useHotFile(storage_path('framework/testing.hot'));
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $this->actingAs($owner);

    $page = visit('/sites')->assertSee('No sites monitored yet');
    expect($page->script('(() => {
        const before = JSON.stringify(sessionStorage);
        const target = '.json_encode($target).';
        const visit = { url: new URL(target, location.origin), method: "get", prefetch: false, async: false, only: [], except: [], reset: [], ...'.json_encode($override).' };
        document.dispatchEvent(new CustomEvent("inertia:before", { detail: { visit } }));
        const failure = new CustomEvent("inertia:networkError", { cancelable: true, detail: {
            error: Object.assign(new Error("Network error"), { url: visit.url.href }),
        } });
        document.dispatchEvent(failure);
        return JSON.stringify(sessionStorage) !== before;
    })()'))->toBeFalse();
    $page->assertPathIs('/sites')->assertNoJavaScriptErrors();
})->with([
    'partial only' => [['only' => ['tiles']], '/robots.txt'],
    'partial except' => [['except' => ['tiles']], '/robots.txt'],
    'partial reset' => [['reset' => ['tiles']], '/robots.txt'],
    'background reload' => [['async' => true], '/robots.txt'],
    'prefetch' => [['prefetch' => true], '/robots.txt'],
    'write' => [['method' => 'post'], '/robots.txt'],
    'cross origin' => [[], 'http://127.0.0.1:9/robots.txt'],
]);

it('does not retry the same URL twice within sixty seconds', function (): void {
    Vite::useHotFile(storage_path('framework/testing.hot'));
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $this->actingAs($owner);

    $page = visit('/sites')->assertSee('No sites monitored yet');
    expect($page->script('(() => {
        const target = new URL("/robots.txt", location.origin);
        sessionStorage.setItem("heptapod:navigation-retry:" + target.href, String(Date.now()));
        const before = JSON.stringify(sessionStorage);
        document.dispatchEvent(new CustomEvent("inertia:before", { detail: {
            visit: { url: target, method: "get", prefetch: false, only: [], except: [] },
        } }));
        const failure = new CustomEvent("inertia:networkError", { cancelable: true, detail: { error: new Error("Network error") } });
        document.dispatchEvent(failure);
        return JSON.stringify(sessionStorage) !== before;
    })()'))->toBeFalse();
    $page->assertPathIs('/sites')->assertNoJavaScriptErrors();
});

it('replaces an interrupted chunk recovery target with the next visit', function (): void {
    Vite::useHotFile(storage_path('framework/testing.hot'));
    registerNavigationRecoveryTarget();
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $this->actingAs($owner);

    $page = visit('/sites')->assertSee('No sites monitored yet');
    expect($page->script('(() => {
        const visit = path => ({ url: new URL(path, location.origin), method: "get", prefetch: false, only: [], except: [] });
        const oldVisit = visit("/up");
        document.dispatchEvent(new CustomEvent("inertia:before", { detail: { visit: oldVisit } }));
        document.dispatchEvent(new CustomEvent("inertia:before", { detail: { visit: visit("/__browser/navigation-target") } }));
        document.dispatchEvent(new CustomEvent("inertia:finish", { detail: { visit: oldVisit } }));
        const failure = new Event("vite:preloadError", { cancelable: true });
        window.dispatchEvent(failure);
        return failure.defaultPrevented;
    })()'))->toBeTrue();
    waitForBrowserPath($page, '/__browser/navigation-target');
    $page->assertSee('Navigation recovery destination')->assertNoJavaScriptErrors();
});

it('discards a successful visit before a later unrelated chunk error', function (): void {
    Vite::useHotFile(storage_path('framework/testing.hot'));
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $this->actingAs($owner);

    $page = visit('/sites')->assertSee('No sites monitored yet');
    expect($page->script('(() => {
        const visit = { url: new URL("/robots.txt", location.origin), method: "get", prefetch: false, only: [], except: [] };
        document.dispatchEvent(new CustomEvent("inertia:before", { detail: { visit } }));
        document.dispatchEvent(new CustomEvent("inertia:navigate", { detail: { page: { url: "/robots.txt", props: { locale: "en" } } } }));
        const failure = new Event("vite:preloadError", { cancelable: true });
        window.dispatchEvent(failure);
        return failure.defaultPrevented;
    })()'))->toBeFalse();
    $page->assertPathIs('/sites')->assertNoJavaScriptErrors();
});

it('does not retry an old destination after a redirect and later partial network error', function (): void {
    Vite::useHotFile(storage_path('framework/testing.hot'));
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $this->actingAs($owner);

    $page = visit('/sites')->assertSee('No sites monitored yet');
    expect($page->script('(() => {
        const before = JSON.stringify(sessionStorage);
        const visit = { id: "redirected", url: new URL("/robots.txt", location.origin), method: "get", prefetch: false, async: false, only: [], except: [] };
        document.dispatchEvent(new CustomEvent("inertia:before", { detail: { visit } }));
        document.dispatchEvent(new CustomEvent("inertia:navigate", { detail: { page: { url: "/clients", props: { locale: "en" } }, visitId: visit.id } }));
        document.dispatchEvent(new CustomEvent("inertia:success", { detail: { page: { url: "/clients", props: { locale: "en" } }, visitId: visit.id } }));
        const failure = new CustomEvent("inertia:networkError", { cancelable: true, detail: { error: new Error("partial reload failed") } });
        document.dispatchEvent(failure);
        return JSON.stringify(sessionStorage) !== before;
    })()'))->toBeFalse();
    $page->assertPathIs('/sites')->assertNoJavaScriptErrors();
});

it('does not retry an old destination after HTTP rejection and later write failure', function (): void {
    Vite::useHotFile(storage_path('framework/testing.hot'));
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $this->actingAs($owner);

    $page = visit('/sites')->assertSee('No sites monitored yet');
    expect($page->script('(() => {
        const before = JSON.stringify(sessionStorage);
        document.dispatchEvent(new CustomEvent("inertia:before", { detail: {
            visit: { id: "rejected", url: new URL("/robots.txt", location.origin), method: "get", prefetch: false, async: false, only: [], except: [] },
        } }));
        document.dispatchEvent(new CustomEvent("inertia:httpException", { cancelable: true, detail: { response: { status: 422, headers: {} } } }));
        const failure = new CustomEvent("inertia:networkError", { cancelable: true, detail: { error: new Error("POST failed") } });
        document.dispatchEvent(failure);
        return JSON.stringify(sessionStorage) !== before;
    })()'))->toBeFalse();
    $page->assertPathIs('/sites')->assertNoJavaScriptErrors();
});

it('does not retry a cancelled destination after an unrelated preload failure', function (): void {
    Vite::useHotFile(storage_path('framework/testing.hot'));
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $this->actingAs($owner);

    $page = visit('/sites')->assertSee('No sites monitored yet');
    expect($page->script('(() => {
        const visit = { id: "cancelled", url: new URL("/robots.txt", location.origin), method: "get", prefetch: false, async: false, only: [], except: [], cancelled: true, interrupted: false };
        document.dispatchEvent(new CustomEvent("inertia:before", { detail: { visit } }));
        document.dispatchEvent(new CustomEvent("inertia:finish", { detail: { visit } }));
        const failure = new Event("vite:preloadError", { cancelable: true });
        window.dispatchEvent(failure);
        return failure.defaultPrevented;
    })()'))->toBeFalse();
    $page->assertPathIs('/sites')->assertNoJavaScriptErrors();
});

it('discards an old destination when a new non-async write starts', function (): void {
    Vite::useHotFile(storage_path('framework/testing.hot'));
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $this->actingAs($owner);

    $page = visit('/sites')->assertSee('No sites monitored yet');
    expect($page->script('(() => {
        const visit = path => ({ url: new URL(path, location.origin), method: "get", prefetch: false, async: false, only: [], except: [] });
        document.dispatchEvent(new CustomEvent("inertia:before", { detail: { visit: visit("/robots.txt") } }));
        document.dispatchEvent(new CustomEvent("inertia:before", { detail: { visit: { ...visit("/sites"), method: "post" } } }));
        const failure = new Event("vite:preloadError", { cancelable: true });
        window.dispatchEvent(failure);
        return failure.defaultPrevented;
    })()'))->toBeFalse();
    $page->assertPathIs('/sites')->assertNoJavaScriptErrors();
});

it('expires an unfinished destination before an unrelated preload failure', function (): void {
    Vite::useHotFile(storage_path('framework/testing.hot'));
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $this->actingAs($owner);

    $page = visit('/sites')->assertSee('No sites monitored yet');
    expect($page->script('(() => {
        const now = Date.now;
        try {
            document.dispatchEvent(new CustomEvent("inertia:before", { detail: {
                visit: { url: new URL("/robots.txt", location.origin), method: "get", prefetch: false, async: false, only: [], except: [] },
            } }));
            Date.now = () => now() + 31_000;
            const failure = new Event("vite:preloadError", { cancelable: true });
            window.dispatchEvent(failure);
            return failure.defaultPrevented;
        } finally {
            Date.now = now;
        }
    })()'))->toBeFalse();
    $page->assertPathIs('/sites')->assertNoJavaScriptErrors();
});

it('offers only sidebar navigation links that resolve to available pages', function (): void {
    Vite::useHotFile(storage_path('framework/testing.hot'));
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $this->actingAs($owner);

    $page = visit('/dashboard');
    $paths = $page->script('Array.from(document.querySelectorAll("[data-slot=sidebar-content] nav a, [data-slot=sidebar-footer] nav a"), link => new URL(link.href).pathname)');
    expect($paths)->not->toBeEmpty();
    foreach (array_unique($paths) as $path) {
        $this->get($path)->assertOk();
    }
    $page->assertPresent('nav a[href="/system/runs"]')->click('nav a[href="/activity"]')
        ->assertPathIs('/activity')->assertNoJavaScriptErrors();
});

it('keeps the topbar command palette without a sidebar search button', function (): void {
    Vite::useHotFile(storage_path('framework/testing.hot'));
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $this->actingAs($owner);

    visit('/')->assertMissing('[aria-label="Search from sidebar"]')->click('[aria-label="Open command palette"]')
        ->assertPresent('[role=dialog]')->assertNoJavaScriptErrors();
});

it('labels a missing daily history instead of showing a ninety-day uptime figure', function (): void {
    Vite::useHotFile(storage_path('framework/testing.hot'));
    $this->artisan('heptapod:seed-demo', ['--scenario' => 'calm'])->assertSuccessful();
    $this->actingAs(User::query()->where('email', DatabaseSeeder::DEMO_EMAIL)->sole());

    $page = visit('/');
    expect($page->script('new Promise(resolve => { const deadline = Date.now() + 8000; const check = () => { if (document.body.textContent?.includes("No daily history yet.")) resolve(true); else if (Date.now() >= deadline) resolve(false); else setTimeout(check, 50); }; check(); })'))->toBeTrue();
    $page->assertDontSee('100.00%')->assertNoJavaScriptErrors();
});

it('clears stale presentation selection without hiding authorized clients or marking Today as left', function (): void {
    Vite::useHotFile(storage_path('framework/testing.hot'));
    $this->seed(DemoSeeder::class);
    $user = User::query()->where('email', DatabaseSeeder::DEMO_EMAIL)->sole();
    $this->actingAs($user);

    $lastSeen = $user->last_seen_at;
    $selected = Client::query()->where('slug', 'demo-client-01')->sole();
    $otherSite = Site::query()->where('friendly_name', 'Site 05')->sole();
    Event::factory()->for($otherSite->checks()->firstOrFail())->create(['occurred_at' => now(),
        'from_result' => CheckResult::Succeeded, 'to_result' => CheckResult::Warning]);
    Route::get('/__browser/stale-scope', static function () use ($selected): Redirector|RedirectResponse {
        request()->session()->put('selected_client_id', $selected->id);

        return redirect('/');
    })->middleware('web');
    $page = visit('/__browser/stale-scope')->assertMissing('[aria-label="Client scope"]')
        ->assertSeeIn('[aria-label="Needs attention"]', 'Backup 2')
        ->assertSeeIn('[aria-label="Needs attention"]', 'Site 05');
    expect($user->refresh()->last_seen_at)->toEqual($lastSeen);
    traceTodayNavigation($page, 'nav a[href="/activity"]', '/activity');
    $page->assertPathIs('/activity')->assertSee('Site 05')->assertNoJavaScriptErrors();
});
