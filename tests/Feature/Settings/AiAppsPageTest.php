<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Enums\ClientScope;
use Heptapod\Models\Client;
use Heptapod\Models\OAuthConnection;
use Heptapod\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\McpApp;

beforeEach(function (): void {
    // The OAuth library dates its tokens by the system clock, always after this instant.
    $this->travelTo(CarbonImmutable::parse('2026-10-20T12:00:00Z'));
});

it('lists a person\'s own connections, and everyone\'s for an Owner who asks, last used first and without plain tokens', function (): void {
    $owner = User::factory()->owner()->create(['name' => 'Olivia Owner']);
    $admin = User::factory()->admin()->create(['name' => 'Adam Admin', 'client_scope' => ClientScope::All]);
    $member = User::factory()->member()->create(['name' => 'Mia Member', 'client_scope' => ClientScope::Restricted]);
    [$bakery, $archive, $other] = [Client::factory()->create(['name' => 'Bakery']), Client::factory()->create(['name' => 'Archive', 'archived_at' => now()]), Client::factory()->create(['name' => 'Other'])];
    $member->clients()->attach([$bakery->id, $archive->id]);
    $admin->createToken('Plain CI token', ['*']);
    McpApp::register($this, 'Claude')->connect($owner);
    $used = McpApp::register($this, 'Cursor')->connect($member);
    McpApp::register($this, 'ChatGPT')->connect($admin, ['reach' => 'client', 'client_id' => $other->id]);
    $this->travelTo(CarbonImmutable::parse('2026-10-20T12:30:00Z'));
    expect($used->status())->toBe(200);
    $this->withoutToken();

    $apps = fn (User $user, string $query = ''): array => array_column($this->actingAs($user)->get('/settings/ai-apps'.$query)->assertOk()->inertiaProps('connections'), 'app');
    expect($apps($owner))->toBe(['Claude'])->and($apps($admin))->toBe(['ChatGPT'])->and($apps($member))->toBe(['Cursor'])
        // Only an Owner sees more than their own.
        ->and($apps($admin, '?show=everyone'))->toBe(['ChatGPT'])->and($apps($member, '?show=everyone'))->toBe(['Cursor']);
    // The app that was just used comes first; those never used follow, the newest first.
    $this->actingAs($owner)->get('/settings/ai-apps?show=everyone')->assertOk()->assertDontSee('Plain CI token')->assertInertia(fn (Assert $page): Assert => $page
        ->where('everyone', true)->where('connections_pagination.total', 3)->has('connections', 3)
        ->where('connections.0.person', 'Mia Member')->where('connections.0.email', $member->email)->where('connections.0.app', 'Cursor')
        ->where('connections.0.connected_at', '2026-10-20T12:00:00+00:00')->where('connections.0.last_used_at', '2026-10-20T12:30:00+00:00')
        ->where('connections.0.abilities', $member->tokens()->sole()->abilities)
        ->where('connections.0.clients', fn ($clients): bool => $clients->pluck('archived', 'name')->all() === ['Archive' => true, 'Bakery' => false])
        ->where('connections.1.person', 'Adam Admin')->where('connections.1.app', 'ChatGPT')->where('connections.1.last_used_at', null)
        ->where('connections.1.clients', fn ($clients): bool => $clients->pluck('name')->all() === ['Other'])
        ->where('connections.2.person', 'Olivia Owner')->where('connections.2.app', 'Claude')->where('connections.2.clients', null));
});

it('shows no clients for an account that may see none', function (array $change): void {
    $member = User::factory()->member()->create(['client_scope' => ClientScope::All]);
    McpApp::register($this, 'Claude')->connect($member);
    McpApp::register($this, 'ChatGPT')->connect($member, ['reach' => 'client', 'client_id' => Client::factory()->create()->id]);
    isset($change['disabled_at']) ? $member->forceFill($change)->save() : $member->syncRoles([]);

    $this->actingAs(User::factory()->owner()->create())->get('/settings/ai-apps?show=everyone')->assertInertia(fn (Assert $page): Assert => $page
        ->has('connections', 2)->where('connections.0.clients', [])->where('connections.1.clients', []));
})->with(['without a role' => [[]], 'disabled' => [['disabled_at' => '2026-10-20 12:00:00+00']]]);

it('lets everyone end their own connection, and nobody but an Owner someone else\'s', function (string $role): void {
    $user = User::factory()->create(['client_scope' => ClientScope::All]);
    $user->assignRole($role);
    $other = McpApp::register($this, 'Claude')->connect(User::factory()->owner()->create());
    $connection = OAuthConnection::query()->sole();
    $own = McpApp::register($this, 'ChatGPT')->connect($user);

    $this->withoutToken()->actingAs($user)->deleteJson(route('settings.ai-apps.end', $connection->id))->assertNotFound();
    $this->deleteJson(route('settings.ai-apps.end', OAuthConnection::query()->latest('id')->firstOrFail()->id))->assertNoContent();
    expect($other->status())->toBe(200)->and($own->status())->toBe(401)
        // One's own needs no record, as with one's own API tokens.
        ->and(Activity::query()->where('event', 'ai_connection.ended')->count())->toBe(0);
})->with(['Admin', 'Member']);

it('keeps connections out of the API tokens, which can neither show nor revoke one', function (): void {
    $owner = User::factory()->owner()->create();
    $plain = $owner->createToken('Script', ['identity:read'])->accessToken;
    $app = McpApp::register($this, 'Claude')->connect($owner);
    $connection = $owner->tokens()->where('name', 'Claude')->sole();

    $this->withoutToken()->actingAs($owner)->getJson(route('settings.api-tokens.data'))->assertOk()->assertJsonCount(1, 'tokens')->assertJsonPath('tokens.0.id', $plain->id);
    $this->deleteJson(route('settings.api-tokens.destroy', $connection->id))->assertNotFound();
    expect($app->status())->toBe(200);
});

it('ends another person\'s connection at once and records who ended whose', function (): void {
    $owner = User::factory()->owner()->create();
    $member = User::factory()->member()->create(['client_scope' => ClientScope::All]);
    $app = McpApp::register($this, 'Claude')->connect($member);
    $kept = McpApp::register($this, 'ChatGPT')->connect($member);
    $connection = OAuthConnection::query()->oldest('id')->firstOrFail();
    expect($app->status())->toBe(200);

    $this->withoutToken()->actingAs($owner)->deleteJson(route('settings.ai-apps.end', $connection->id))->assertNoContent();

    expect($app->status())->toBe(401)->and($kept->status())->toBe(200);
    $app->renew()->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
    $audit = Activity::query()->where('event', 'ai_connection.ended')->sole();
    expect($audit->causer?->is($owner))->toBeTrue()->and($audit->subject?->is($member))->toBeTrue()
        ->and($audit->properties?->all())->toEqual(['app' => 'Claude', 'client_id' => null, 'connection_id' => $connection->id]);

    // A second Owner's stale list: nothing left to end, and nothing recorded.
    $this->withoutToken()->actingAs($owner)->deleteJson(route('settings.ai-apps.end', $connection->id))->assertNotFound();
    expect(Activity::query()->where('event', 'ai_connection.ended')->count())->toBe(1);
});

it('never ends a plain API token of another person', function (): void {
    $token = User::factory()->admin()->create()->createToken('CI', ['identity:read'])->accessToken;

    $this->actingAs(User::factory()->owner()->create())->deleteJson(route('settings.ai-apps.end', $token->id))->assertNotFound();
    expect($token->fresh())->not->toBeNull();
});

it('still lists and ends connections while AI connections are switched off', function (): void {
    $owner = User::factory()->owner()->create();
    McpApp::register($this, 'Claude')->connect($owner);
    $this->actingAs($owner)->patch('/settings/ai-apps?show=everyone', ['ai_connections' => false])->assertRedirect('/settings/ai-apps?show=everyone');

    $this->get('/settings/ai-apps')->assertOk()->assertInertia(fn (Assert $page): Assert => $page->where('enabled', false)->where('mcp_url', null)->has('connections', 1));
    $this->deleteJson(route('settings.ai-apps.end', OAuthConnection::query()->sole()->id))->assertNoContent();
    $this->get('/settings/ai-apps')->assertInertia(fn (Assert $page): Assert => $page->has('connections', 0));
});

it('pages the list and reads it with the same number of queries whatever its length', function (): void {
    $owner = User::factory()->owner()->create();
    $connect = function (int $count): void {
        foreach (range(1, $count) as $index) {
            $member = User::factory()->member()->create(['client_scope' => ClientScope::Restricted]);
            $member->clients()->attach(Client::factory()->create());
            McpApp::register($this, 'App '.$index)->connect($member);
        }
    };
    $queries = function () use ($owner): int {
        $this->actingAs($owner)->get('/settings/ai-apps?show=everyone')->assertOk();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get('/settings/ai-apps?show=everyone')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $connect(1);
    $one = $queries();
    $this->travel(2)->minutes();
    $connect(10);

    expect($queries())->toBe($one);
    $this->get('/settings/ai-apps?show=everyone&page=2&per_page=10')->assertInertia(fn (Assert $page): Assert => $page
        ->has('connections', 1)->where('connections_pagination.total', 11)->where('connections_pagination.last_page', 2));
});
