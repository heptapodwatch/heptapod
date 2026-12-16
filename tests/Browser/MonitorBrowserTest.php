<?php

declare(strict_types=1);

use Heptapod\Models\User;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;

require_once __DIR__.'/Support/NavigationTrace.php';

function registerNavigationRecoveryTarget(): void
{
    // Exercise real non-Inertia HTTP navigation without depending on Pest's static-asset transport.
    Route::get('/__browser/navigation-target', static fn (): Response => response('Navigation recovery destination', 200, ['Content-Type' => 'text/plain']));
}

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

it('does not hard-navigate a chunk failure outside this origin', function (): void {
    Vite::useHotFile(storage_path('framework/testing.hot'));
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $this->actingAs($owner);

    $page = visit('/sites')->assertSee('No sites monitored yet');
    expect($page->script('(() => {
        document.dispatchEvent(new CustomEvent("inertia:before", { detail: {
            visit: { url: new URL("http://127.0.0.1:9/robots.txt"), method: "get", prefetch: false, only: [], except: [] },
        } }));
        const failure = new Event("vite:preloadError", { cancelable: true });
        window.dispatchEvent(failure);
        return failure.defaultPrevented;
    })()'))->toBeFalse();
    $page->assertPathIs('/sites')->assertNoJavaScriptErrors();
});
