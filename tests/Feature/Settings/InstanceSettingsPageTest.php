<?php

declare(strict_types=1);

use Heptapod\Models\User;
use Heptapod\Settings\InstanceSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    config(['heptapod.health.browser_urls' => [], 'broadcasting.default' => 'log']);
});

it('renders the owner instance page with the existing safe configuration projection', function (): void {
    config(['mail.mailers.smtp.host' => 'smtp.example.test', 'mail.mailers.smtp.username' => 'private-user',
        'mail.mailers.smtp.password' => 'private-password', 'instance.heartbeat_url' => 'https://example.test/private-heartbeat']);
    $owner = User::factory()->create();
    $owner->assignRole('Owner');

    $response = $this->actingAs($owner)->get('/system/settings')->assertInertia(fn (Assert $page): Assert => $page
        ->component('system/settings')->where('auth.canManageInstance', true)
        ->where('instancePage.name', app(InstanceSettings::class)->name)
        ->where('instancePage.smtp.host', 'smtp.example.test')->where('instancePage.smtp.username_configured', true)
        ->where('instancePage.smtp.password_configured', true)->where('instancePage.heartbeat_configured', true)
        ->where('instancePage.health_url', url('/up'))->where('instancePage.defaults.editable', false)
        ->where('instancePage.defaults.source', 'check definitions')->where('instancePage.retention_editable', false)
        ->where('instancePage.retention.keep_all_backups_for_days', 7));
    expect($response->getContent())->not->toContain('private-user', 'private-password', 'private-heartbeat');
});

it('keeps instance page and navigation owner-only', function (string $role): void {
    $user = User::factory()->create();
    $user->assignRole($role);
    $original = app(InstanceSettings::class)->name;

    $this->actingAs($user)->get('/system/settings')->assertForbidden();
    $this->patch('/system/settings', ['name' => 'Forbidden', 'timezone' => 'Europe/Berlin'])->assertForbidden();
    $this->get('/settings/profile')->assertInertia(fn (Assert $page): Assert => $page->where('auth.canManageInstance', false));
    expect(app(InstanceSettings::class)->name)->toBe($original)->and(app(InstanceSettings::class)->timezone)->toBe('UTC');
})->with(['Admin', 'Member']);

it('redirects unauthenticated instance page and name writes to login', function (): void {
    $this->get('/system/settings')->assertRedirect('/login');
    $this->patch('/system/settings', ['name' => 'Forbidden'])->assertRedirect('/login');
});

it('saves only the instance name and zone and redirects the browser form to its page', function (): void {
    $owner = User::factory()->create();
    $owner->assignRole('Owner');

    $this->actingAs($owner)->patch('/system/settings', ['name' => '  Agency Monitor  ', 'timezone' => 'Pacific/Honolulu',
        'heartbeat_url' => 'http://127.0.0.1/private', 'smtp' => ['host' => 'changed']])->assertRedirect('/system/settings');
    expect(app(InstanceSettings::class)->name)->toBe('Agency Monitor');
    expect(app(InstanceSettings::class)->timezone)->toBe('Pacific/Honolulu');
    expect(config('mail.mailers.smtp.host'))->not->toBe('changed');
    $this->get('/system/settings')->assertInertia(fn (Assert $page): Assert => $page->where('instancePage.timezone', 'Pacific/Honolulu'));
});

it('rejects an unknown instance zone without changing the saved one', function (mixed $timezone): void {
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $original = app(InstanceSettings::class)->timezone;

    $this->actingAs($owner)->from('/system/settings')->patch('/system/settings', ['name' => 'Agency', 'timezone' => $timezone])
        ->assertRedirect('/system/settings')->assertSessionHasErrors('timezone');
    expect(app(InstanceSettings::class)->timezone)->toBe($original);
})->with(['empty' => '', 'unknown' => 'Mars/Olympus_Mons', 'not a string' => [['Europe/Berlin']]]);

it('rejects invalid instance names without changing persisted identity', function (mixed $name): void {
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $original = app(InstanceSettings::class)->name;

    $this->actingAs($owner)->from('/system/settings')->patch('/system/settings', ['name' => $name])
        ->assertRedirect('/system/settings')->assertSessionHasErrors('name');
    expect(app(InstanceSettings::class)->name)->toBe($original);
})->with(['empty' => '', 'whitespace' => '   ', 'too long' => str_repeat('a', 121), 'not a string' => [['name']]]);

it('renders general and email settings from the cached external ping without running the system health probe', function (): void {
    config(['heptapod.health.browser_urls' => ['lighthouse' => 'http://lighthouse-probe.invalid/health']]);
    Http::fake();
    Http::preventStrayRequests();
    $pingAt = '2026-10-20T12:00:00+00:00';
    $cacheKey = config()->string('heptapod.health.external_ping_cache_key');
    Cache::store('redis')->forever($cacheKey, $pingAt);
    $owner = User::factory()->owner()->create();

    try {
        $this->actingAs($owner)->get('/system/settings')->assertOk()
            ->assertInertia(fn (Assert $page): Assert => $page->where('instancePage.last_external_ping', $pingAt));
        $this->getJson(route('system.settings.data'))->assertOk()
            ->assertJsonPath('last_external_ping', $pingAt);
        $this->get('/system/settings/email')->assertOk()
            ->assertInertia(fn (Assert $page): Assert => $page->where('instancePage.last_external_ping', $pingAt));
        Http::assertNothingSent();
    } finally {
        Cache::store('redis')->forget($cacheKey);
    }
});
