<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Models\User;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-05T12:00:00Z'));
});

it('sends the landing URLs to Status', function (string $path): void {
    $owner = User::factory()->owner()->create();

    $this->actingAs($owner)->get($path)->assertStatus(302)->assertRedirect('/status');
})->with(['/', '/dashboard']);

it('keeps authentication and monitoring-role checks after the landing redirect', function (string $path): void {
    $this->get($path)->assertRedirect('/login');
    $this->actingAs(User::factory()->create())->get($path)->assertForbidden();
})->with(['/status', '/sites']);
