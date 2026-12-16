<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Enums\RecipientKind;
use Heptapod\Models\NotificationDestination;
use Heptapod\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Vite;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-28T12:00:00Z'));
    Vite::useHotFile(storage_path('framework/testing.hot'));
    config(['broadcasting.default' => 'null']);
});

it('adds a team channel, sets a category to the digest from its sheet and pauses it', function (): void {
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $this->actingAs($owner);

    $page = visit('/settings/alerts')->resize(1440, 1000)->assertSee('No channels yet')
        ->click('Add channel')->click('[data-sheet-form] [id$="-type"]')->click('[role="option"]:has(:text-is("Webhook"))')->fill('Name', 'Status page')
        ->fill('url', 'https://status.example.test/hooks/heptapod')->fill('secret', 'browser-signing-secret-0123456789')
        ->click('[data-sheet-form] button[type="submit"]')->assertSee('Channel added.')
        // A new channel opens its sheet so its categories can be set at once.
        ->assertSee('What it gets');
    $channel = NotificationDestination::query()->where('recipient_kind', RecipientKind::Team)->sole();
    $page->click('[data-category="warning"] [role="radio"][value="digest"]')
        ->assertSee('warnings in the 08:00 digest')->click('[data-sheet-form] button[type="submit"]')->assertSee('Channel saved.')
        ->assertSee('Custom')->assertNoJavaScriptErrors();
    expect(DB::table('notification_preferences')->where('destination_id', $channel->id)->where('category', 'warning')->value('mode'))->toBe('digest');

    $page->click('Status page')->click('[aria-label="More actions"]')->click('[role="menuitem"]:has-text("Pause")')->assertSee('Paused: nothing is sent until you resume it.')->assertNoJavaScriptErrors();
    expect($channel->refresh()->enabled)->toBeFalse();
});
