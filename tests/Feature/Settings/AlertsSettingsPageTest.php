<?php

declare(strict_types=1);

use Heptapod\Contracts\Notifications\ChannelRegistry;
use Heptapod\Models\NotificationDestination;
use Heptapod\Models\User;
use Inertia\Testing\AssertableInertia;

function alertsPageTeamChannel(): NotificationDestination
{
    return NotificationDestination::factory()->create(['label' => 'Ops mailbox',
        'config' => app(ChannelRegistry::class)->get('mail')->configSchema()->validateConfig(['email' => 'ops@agency.example'])]);
}

it('shows Owners and Admins the team channels beside their own and the team alert sensitivity', function (string $role): void {
    $team = alertsPageTeamChannel();
    $user = User::factory()->create()->assignRole($role);

    $this->actingAs($user)->get('/settings/alerts')->assertOk()->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
        ->component('settings/alerts')
        ->where('team.recipient_kind', 'team')
        ->where('team.channels.0.id', $team->id)
        ->where('own.recipient_kind', 'user')
        ->where('own.recipient_id', $user->id)
        ->where('sensitivity.saved.preset', 'relaxed'));
})->with(['Owner', 'Admin']);

it('never sends a Member the team channels, only their own and the team alert sensitivity', function (): void {
    alertsPageTeamChannel();
    $member = User::factory()->member()->create();

    $response = $this->actingAs($member)->get('/settings/alerts')->assertOk()->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
        ->where('team', null)
        ->where('own.recipient_id', $member->id)
        ->where('sensitivity.saved.preset', 'relaxed'));
    expect($response->getContent())->not->toContain('Ops mailbox')->not->toContain('ops@agency.example');
});

it('moves the old notification pages permanently to their section of Settings › Alerts and keeps their query', function (string $old, string $new): void {
    $this->get($old)->assertStatus(301)->assertHeader('Location', url($new));
})->with([
    ['/settings/notifications?channel=7', '/settings/alerts?channel=7#you'],
    ['/settings/notifications/team?channel=7', '/settings/alerts?channel=7#team'],
    ['/settings/notifications/team', '/settings/alerts#team'],
]);

it('leads a signed-out visitor of an old mail link to the channel on Settings › Alerts after login', function (): void {
    $owner = User::factory()->owner()->create();
    $moved = $this->get('/settings/notifications/team?channel=7')->assertStatus(301)->headers->get('Location');

    $this->get((string) strtok((string) $moved, '#'))->assertRedirect('/login');
    $this->post('/login', ['email' => $owner->email, 'password' => 'password'])->assertRedirect(url('/settings/alerts?channel=7'));
});
