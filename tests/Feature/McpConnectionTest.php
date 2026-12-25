<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Actions\ChangeMemberAccess;
use Heptapod\Enums\ClientScope;
use Heptapod\Mcp\OAuth\OAuthKeys;
use Heptapod\Models\Client;
use Heptapod\Models\OAuthConnection;
use Heptapod\Models\Site;
use Heptapod\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Testing\AssertableInertia as Assert;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\ResourceServer;
use Tests\Support\McpApp;

beforeEach(function (): void {
    // The OAuth library dates its tokens by the system clock, always after this instant: a test of an end moves to the stored one.
    $this->travelTo(CarbonImmutable::parse('2026-10-20T12:00:00Z'));
});

it('connects an app that starts from the endpoint address alone, read only unless the user chooses more', function (): void {
    $owner = User::factory()->owner()->create();
    $challenge = McpApp::send($this, '', 'ping')->assertUnauthorized()->headers->get('WWW-Authenticate');
    preg_match('/resource_metadata="([^"]+)"/', (string) $challenge, $metadata);
    $server = $this->getJson($metadata[1])->assertOk()->assertJsonPath('resource', url('/api/mcp'))->json('authorization_servers.0');
    $this->getJson($server.'/.well-known/oauth-authorization-server')->assertOk()
        ->assertJsonPath('authorization_endpoint', url('/oauth/authorize'))->assertJsonPath('token_endpoint', url('/oauth/token'))
        ->assertJsonPath('registration_endpoint', url('/oauth/register'))->assertJsonPath('code_challenge_methods_supported', ['S256']);
    $app = McpApp::register($this, "Evil\u{202E}\nname");

    $this->get($app->authorizeUrl())->assertRedirect('/login');
    $this->actingAs($owner)->get($app->authorizeUrl())->assertOk()->assertHeader('X-Frame-Options', 'DENY')->assertInertia(fn (Assert $page): Assert => $page
        ->component('auth/authorize-app')->where('app_name', 'Evil name')->where('redirect_uri', McpApp::Redirect)->where('account', $owner->email)->where('access', 'read')->where('manages', true)->etc());
    $answer = $app->allow($owner);
    expect($answer->headers->get('Location'))->toStartWith(McpApp::Redirect.'?')->toContain('state=the-state');
    $tokens = $app->exchange(McpApp::code($answer))->assertOk()->assertJsonPath('expires_in', 3600);
    $app->keep($tokens);

    expect(McpApp::tool($this, $app->accessToken, 'whoami'))->toMatchArray(['account' => ['name' => $owner->name, 'email' => $owner->email], 'access' => 'read_only', 'limited_to_client_id' => null]);
    // The app's token is for this endpoint only.
    $this->withToken($app->accessToken)->getJson('/api/me')->assertUnauthorized();
    $this->withoutToken()->actingAs($owner)->get('/settings/ai-apps')->assertInertia(fn (Assert $page): Assert => $page->has('connections', 1)
        ->where('connections.0.app', 'Evil name')->where('connections.0.clients', null)->where('connections.0.last_used_at', now()->toIso8601String())->etc());
});

it('loads the consent as a page when the sign-in follows it by XHR', function (): void {
    $app = McpApp::register($this);
    // Inertia itself answers an outdated asset version this way, so the visit carries the current one.
    $version = $this->get('/login')->inertiaPage()['version'];

    $location = $this->actingAs(User::factory()->owner()->create())->get($app->authorizeUrl(), ['X-Inertia' => 'true', 'X-Inertia-Version' => $version, 'X-Requested-With' => 'XMLHttpRequest'])
        ->assertConflict()->headers->get('X-Inertia-Location');
    expect($location)->toStartWith(url('/oauth/authorize').'?')->toContain('client_id='.$app->clientId)->toContain('state=the-state');
});

it('answers a request with a wrong address, an unknown app or no PKCE itself, never by a redirect', function (array $changes): void {
    $this->actingAs(User::factory()->owner()->create())->get(McpApp::register($this)->authorizeUrl($changes))
        ->assertGone()->assertInertia(fn (Assert $page): Assert => $page->component('errors/show')->where('title', __('oauth.invalid_request.title')));
})->with([
    'wrong address' => [['redirect_uri' => 'https://elsewhere.example/callback']],
    'unknown app' => [['client_id' => '01a2acc2-e400-7000-8000-000000000000']],
    'no PKCE' => [['code_challenge' => null, 'code_challenge_method' => null]],
    'a PKCE challenge without a method' => [['code_challenge_method' => null]],
    'a plain PKCE challenge' => [['code_challenge_method' => 'plain']],
]);

it('registers only apps that take their answer over HTTPS or on the user\'s own machine, a few per minute', function (): void {
    $register = fn (string $address) => $this->postJson('/oauth/register', ['client_name' => 'App', 'redirect_uris' => [$address]]);

    $register('http://elsewhere.example/callback')->assertBadRequest()->assertJsonPath('error', 'invalid_redirect_uri');
    foreach (['javascript:alert(1)', "cursor://app.example/\u{202E}cb", "cursor://app.example/c\nb", 'https://claude.example/callback#part', 'https://claude.example/call back', 'https://cläude.example/callback'] as $address) {
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.'.strlen($address)]);
        $register($address)->assertBadRequest()->assertJsonPath('error', 'invalid_redirect_uri');
    }
    $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.1']);
    foreach (['https://claude.example/callback', 'http://localhost:3334/callback', 'http://127.0.0.1:9/callback', 'cursor://anysphere.cursor-mcp/oauth/callback'] as $address) {
        $register($address)->assertCreated();
    }
    foreach (range(5, 10) as $attempt) {
        $register('https://claude.example/callback')->assertCreated();
    }
    $register('https://claude.example/callback')->assertTooManyRequests();
});

it('bounds what strangers can register: small rows, IPv6 by network and a limit for the whole instance', function (): void {
    $register = fn (string $ip, array $addresses = ['https://claude.example/callback']) => $this->withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson('/oauth/register', ['client_name' => 'App', 'redirect_uris' => $addresses]);
    $long = 'https://claude.example/'.str_repeat('a', 477);

    $register('10.0.0.1', array_fill(0, 5, $long))->assertCreated();
    $register('10.0.0.1', array_fill(0, 6, 'https://claude.example/callback'))->assertBadRequest()->assertJsonPath('error', 'invalid_redirect_uri');
    $register('10.0.0.1', [$long.'a'])->assertBadRequest()->assertJsonPath('error', 'invalid_redirect_uri');

    foreach (range(1, 10) as $host) {
        $register('2001:db8:1:2::'.$host)->assertCreated();
    }
    $register('2001:db8:1:2:ffff::1')->assertTooManyRequests();
    $register('2001:db8:1:3::1')->assertCreated();

    // Other addresses have used up the instance's hour.
    foreach (range(1, 1000) as $hit) {
        RateLimiter::hit(md5('oauth-registerinstance'), 3600);
    }
    $register('10.0.0.2')->assertTooManyRequests();
    $this->travel(61)->minutes();
    $register('10.0.0.2')->assertCreated();
});

it('limits how often one address reads the metadata', function (): void {
    foreach (range(1, 120) as $read) {
        $this->getJson($read % 2 === 0 ? '/.well-known/oauth-authorization-server' : '/.well-known/oauth-protected-resource/api/mcp')->assertOk();
    }
    $this->getJson('/.well-known/oauth-protected-resource')->assertTooManyRequests();
});

it('makes its keys when a user first opens a consent page, not for anything a stranger sends', function (): void {
    $keys = static fn (): int => DB::table('oauth_keys')->count();
    $app = McpApp::register($this);
    $exchange = ['grant_type' => 'authorization_code', 'client_id' => $app->clientId, 'redirect_uri' => McpApp::Redirect, 'code' => 'made-up', 'code_verifier' => McpApp::Verifier];

    McpApp::send($this, 'aaa.bbb.ccc', 'ping')->assertUnauthorized();
    $this->post('/oauth/token')->assertBadRequest()->assertJsonPath('error', 'unsupported_grant_type');
    $this->post('/oauth/token', [...$exchange, 'client_id' => '01a2acc2-e400-7000-8000-000000000000'])->assertUnauthorized()->assertJsonPath('error', 'invalid_client');
    $this->post('/oauth/token', $exchange)->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
    $app->renew('made-up')->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
    expect($keys())->toBe(0);

    $app->connect(User::factory()->owner()->create());
    expect($keys())->toBe(1)->and($app->status())->toBe(200);
});

it('takes a code once and only with its verifier', function (): void {
    $app = McpApp::register($this);
    $code = McpApp::code($app->allow(User::factory()->owner()->create()));

    $app->exchange($code, str_repeat('x', 50))->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
    $app->exchange($code)->assertOk();
    $app->exchange($code)->assertBadRequest();
});

it('gives two processes that renew one login at the same time their own tokens, and refuses the used token a minute later', function (): void {
    $app = McpApp::register($this)->connect(User::factory()->owner()->create());
    [$access, $refresh] = [$app->accessToken, $app->refreshToken];

    $first = $app->renew($refresh)->assertOk()->json('access_token');
    $second = $app->renew($refresh)->assertOk()->json('access_token');
    expect($app->status($first))->toBe(200)->and($app->status($second))->toBe(200)->and($app->status($access))->toBe(401);

    $this->travel(61)->seconds();
    $app->renew($refresh)->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
    expect($app->status($first))->toBe(200);
});

it('ends an access token after its hour and the login 60 days after its last renewal', function (): void {
    $app = McpApp::register($this)->connect(User::factory()->owner()->create());
    $end = static fn (string $table): CarbonImmutable => CarbonImmutable::parse((string) DB::table($table)->max('expires_at'));

    $this->travelTo($end('oauth_access_tokens')->subSecond());
    expect($app->status())->toBe(200);
    $this->travelTo($end('oauth_access_tokens'));
    expect($app->status())->toBe(401);
    $app->keep($app->renew()->assertOk());

    $lifetime = CarbonImmutable::now()->diffInDays($end('oauth_refresh_tokens'));
    expect(round($lifetime))->toBe(60.0);
    $this->travelTo($end('oauth_refresh_tokens'));
    $app->renew()->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
});

it('sends a denial back to the app without connecting it or reporting an error', function (): void {
    Exceptions::fake();
    $app = McpApp::register($this);
    $owner = User::factory()->owner()->create();

    $location = $this->delete('/oauth/authorize', ['auth_token' => $app->ask($owner)])->assertRedirect()->headers->get('Location');

    expect($location)->toStartWith(McpApp::Redirect.'?')->toContain('error=access_denied')->toContain('state=the-state')
        ->and($owner->tokens()->count())->toBe(0);
    Exceptions::assertNothingReported();
});

it('takes an answer only to the consent the user was last asked for', function (): void {
    $app = McpApp::register($this);
    $owner = User::factory()->owner()->create();
    $older = $app->ask($owner);
    $newer = $app->ask($owner);
    $answer = static fn (string $token): array => ['auth_token' => $token, 'access' => 'read', 'reach' => 'all'];

    $this->post('/oauth/authorize', $answer($older))->assertGone();
    $this->post('/oauth/authorize', $answer($newer))->assertRedirect();
    $this->post('/oauth/authorize', $answer($newer))->assertGone();
    expect($owner->tokens()->count())->toBe(1);
});

it('ends the login with its API token, whatever deletes that token', function (Closure $delete): void {
    $member = User::factory()->member()->create(['client_scope' => ClientScope::All]);
    $app = McpApp::register($this)->connect($member);
    expect($app->status())->toBe(200);
    $second = McpApp::register($this);
    $unusedCode = McpApp::code($second->allow($member));
    expect(DB::table('oauth_auth_codes')->where('revoked', false)->where('client_id', $second->clientId)->count())->toBe(1);

    $delete->call($this, $member, User::factory()->owner()->create());

    expect($app->status())->toBe(401)->and(OAuthConnection::query()->count())->toBe(0);
    $app->renew()->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
    $second->exchange($unusedCode)->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
})->with([
    'ended in the settings' => [function (User $member): void {
        $this->actingAs($member);
        foreach (OAuthConnection::query()->pluck('id') as $connection) {
            $this->deleteJson(route('settings.ai-apps.end', $connection))->assertNoContent();
        }
    }],
    'member removed' => [function (User $member, User $owner): void {
        $this->actingAs($owner)->deleteJson(route('settings.members.remove', $member))->assertNoContent();
    }],
    'access changed' => [function (User $member, User $owner): void {
        $this->actingAs($owner)->patchJson(route('settings.members.update', $member), ['role' => 'Admin', 'client_scope' => 'all', 'client_ids' => []])->assertSuccessful();
    }],
    'password reset' => [function (User $member): void {
        auth('web')->logout();
        $this->post('/reset-password', ['token' => Password::createToken($member), 'email' => $member->email, 'password' => 'A-new-Passw0rd!', 'password_confirmation' => 'A-new-Passw0rd!'])->assertSessionHasNoErrors();
    }],
    'profile deleted' => [function (User $member): void {
        $this->actingAs($member)->delete('/settings/profile', ['password' => 'password'])->assertSessionHasNoErrors();
    }],
]);

it('asks again on every connect, so an app comes back after a revoke and can change its reach', function (): void {
    $owner = User::factory()->owner()->create();
    $app = McpApp::register($this)->connect($owner);
    $this->actingAs($owner)->deleteJson(route('settings.ai-apps.end', OAuthConnection::query()->sole()->id))->assertNoContent();

    $app->connect($owner);
    expect($app->status())->toBe(200);
    [$oldAccess, $oldRefresh] = [$app->accessToken, $app->refreshToken];
    $site = Site::factory()->create();

    $app->connect($owner, ['reach' => 'client', 'client_id' => $site->client_id]);
    expect(McpApp::tool($this, $app->accessToken, 'whoami')['limited_to_client_id'])->toBe($site->client_id)
        ->and($app->status($oldAccess))->toBe(401)
        ->and($owner->tokens()->count())->toBe(1);
    $app->renew($oldRefresh)->assertBadRequest();
});

it('gives an app at most what its user may do, whatever the request asks for', function (): void {
    $member = User::factory()->member()->create(['client_scope' => ClientScope::Restricted]);
    $assigned = Client::factory()->create();
    $hidden = Client::factory()->create();
    $member->clients()->attach($assigned);
    [$own] = [Site::factory()->for($assigned)->create(), Site::factory()->for($hidden)->create()];
    $app = McpApp::register($this)->connect($member, ['access' => 'write']);

    expect($member->tokens()->sole()->abilities)->toContain('incidents:read', 'incidents:note', 'checks:snooze')
        ->not->toContain('monitors:write', 'checks:write', 'checks:run', 'maintenance:write', 'clients:write', 'tags:write', 'servers:read', 'servers:snooze', '*')
        ->and(array_column(McpApp::tool($this, $app->accessToken, 'list_sites')['data'], 'id'))->toBe([$own->id]);

    $this->actingAs($member);
    // Without a choice nothing is granted.
    $this->from($app->authorizeUrl())->post('/oauth/authorize', ['auth_token' => $app->ask($member), 'reach' => 'all'])->assertSessionHasErrors('access');

    // A client the user cannot see is refused at the field, and the same consent can still be answered.
    $this->actingAs($member)->from($app->authorizeUrl())->post('/oauth/authorize', ['auth_token' => $app->ask($member), 'access' => 'write', 'reach' => 'client', 'client_id' => $hidden->id])
        ->assertRedirect($app->authorizeUrl())->assertSessionHasErrors('client_id');
    // The page opens again with the refused choice, never with a wider one.
    $this->get($app->authorizeUrl())->assertInertia(fn (Assert $page): Assert => $page->where('reach', 'client')->where('access', 'write')->where('manages', false)->etc());
    expect($app->status())->toBe(200);
});

it('grants only what the consent page showed, and shows it again when the user may do more by now', function (string $access): void {
    $member = User::factory()->member()->create(['client_scope' => ClientScope::All]);
    $app = McpApp::register($this);
    $answer = ['auth_token' => $app->ask($member), 'access' => $access, 'reach' => 'all'];
    app(ChangeMemberAccess::class)(User::factory()->owner()->create(), $member, ['role' => 'Admin', 'client_ids' => []]);
    $member = User::query()->findOrFail($member->id);

    $this->actingAs($member)->from($app->authorizeUrl())->post('/oauth/authorize', $answer)->assertRedirect($app->authorizeUrl())->assertSessionHasErrors('access');
    expect($member->tokens()->count())->toBe(0);
    // The page starts again from the narrow choice, now with what the new role covers.
    $page = $this->get($app->authorizeUrl())->assertInertia(fn (Assert $page): Assert => $page->where('manages', true)->where('access', 'read')->etc());
    $this->post('/oauth/authorize', ['auth_token' => $page->inertiaProps('auth_token'), 'access' => $access, 'reach' => 'all'])->assertSessionHasNoErrors();
    expect(in_array('monitors:write', $member->tokens()->sole()->abilities, true))->toBe($access === 'write');
})->with(['write', 'read']);

it('grants less than the consent page showed when the user may do less by now', function (): void {
    $admin = User::factory()->admin()->create();
    $app = McpApp::register($this);
    $answer = ['auth_token' => $app->ask($admin), 'access' => 'write', 'reach' => 'all'];
    app(ChangeMemberAccess::class)(User::factory()->owner()->create(), $admin, ['role' => 'Member', 'client_ids' => [Client::factory()->create()->id]]);

    $this->actingAs(User::query()->findOrFail($admin->id))->post('/oauth/authorize', $answer)->assertSessionHasNoErrors();
    expect($admin->tokens()->sole()->abilities)->toContain('checks:snooze')->not->toContain('monitors:write');
});

it('limits an app to the one client the user chose', function (): void {
    $owner = User::factory()->owner()->create();
    [$site, $other] = [Site::factory()->create(), Site::factory()->create()];
    $app = McpApp::register($this)->connect($owner, ['reach' => 'client', 'client_id' => $site->client_id]);

    expect(array_column(McpApp::tool($this, $app->accessToken, 'list_sites')['data'], 'id'))->toBe([$site->id])
        ->and(McpApp::tool($this, $app->accessToken, 'get_site', ['site_id' => $other->id], refused: true)['status'])->toBeIn([403, 404])
        ->and(McpApp::tool($this, $app->accessToken, 'whoami')['limited_to_client_id'])->toBe($site->client_id);
});

it('ends the login of an app whose user or API token is no longer valid, instead of renewing it for nothing', function (Closure $end): void {
    $owner = User::factory()->owner()->create();
    $app = McpApp::register($this)->connect($owner);
    $waiting = McpApp::register($this);
    $code = McpApp::code($waiting->allow($owner));
    expect($app->status())->toBe(200);

    $end->call($this, $owner);

    expect($app->status())->toBe(401);
    $app->renew()->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
    $waiting->exchange($code)->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
})->with([
    'account disabled' => [fn (User $owner) => $owner->forceFill(['disabled_at' => now()])->save()],
    'older than the operator allows' => [function (): void {
        config(['sanctum.expiration' => 5]);
        $this->travel(6)->minutes();
    }],
    'API token expired' => [fn (User $owner) => $owner->tokens()->getQuery()->update(['expires_at' => now()->subSecond()])],
]);

it('takes a plain API token as well', function (): void {
    $token = User::factory()->owner()->create()->createToken('CI', ['identity:read'])->plainTextToken;

    expect(McpApp::tools($this, $token))->toBe(['whoami']);
    McpApp::send($this, 'not-a-token', 'ping')->assertUnauthorized();
    McpApp::send($this, 'not.a.token', 'ping')->assertUnauthorized();
});

it('is on for a new and an upgraded instance until an Owner forbids it, which nobody else can', function (): void {
    $migration = require database_path('settings/2026_12_25_130000_add_ai_connections_to_instance.php');
    $address = fn (User $user): ?string => $this->actingAs($user)->get('/settings/ai-apps')->assertOk()->inertiaProps('mcp_url');
    [$owner, $member] = [User::factory()->owner()->create(), User::factory()->member()->create()];
    expect($address($member))->toBe(url('/api/mcp'));

    // Before its migration has run, or on a restored older database, the setting has no row yet.
    DB::table('settings')->where('group', 'instance')->where('name', 'ai_connections')->delete();
    app()->forgetScopedInstances();
    $this->actingAs($owner)->get('/settings/instance')->assertOk();
    $this->patchJson('/settings/instance', ['name' => 'Renamed'])->assertOk();
    app()->forgetScopedInstances();
    expect($address($member))->toBe(url('/api/mcp'));
    $migration->up();
    app()->forgetScopedInstances();
    expect($address($member))->toBe(url('/api/mcp'));

    $this->actingAs($member)->patchJson('/settings/ai-apps', ['ai_connections' => false])->assertForbidden();
    expect($address($member))->toBe(url('/api/mcp'));
    // Saving the other settings keeps the choice.
    $this->actingAs($owner)->patch('/settings/ai-apps', ['ai_connections' => false])->assertRedirect('/settings/ai-apps');
    $this->patchJson('/settings/instance', ['name' => 'Renamed again'])->assertOk();
    $migration->up();
    app()->forgetScopedInstances();
    expect($address($member))->toBeNull();
});

it('hides every path while it is switched off, and brings the connections back when it is switched on', function (): void {
    $owner = User::factory()->owner()->create();
    $app = McpApp::register($this)->connect($owner);
    $this->actingAs($owner)->patch('/settings/ai-apps', ['ai_connections' => false])->assertRedirect('/settings/ai-apps');
    config(['app.debug' => false]);

    foreach (['/api/mcp', '/oauth/authorize', '/oauth/token', '/oauth/register', '/.well-known/oauth-protected-resource', '/.well-known/oauth-protected-resource/api/mcp', '/.well-known/oauth-authorization-server'] as $path) {
        $unknown = str_starts_with($path, '/api/') ? '/api/internal/no-such-path' : '/no-such-path';
        // What could tell the two apart: the status, the login challenge, the session's traces and the message.
        $answer = function (?User $user, string $method, string $address): array {
            $user instanceof User ? $this->actingAs($user) : auth('web')->logout();
            $response = $this->call($method, $address, server: ['HTTP_ACCEPT' => 'application/json']);

            return [$response->getStatusCode(), array_keys($response->headers->all()), str_replace(ltrim($address, '/'), '', $response->getContent())];
        };
        foreach ([null, $owner] as $user) {
            foreach (['GET', 'POST', 'DELETE', 'OPTIONS', 'PROPFIND', 'TRACE'] as $method) {
                expect($answer($user, $method, $path))->toBe($answer($user, $method, $unknown), $method.' '.$path)->{0}->toBeIn([404, 405]);
            }
        }
    }
    expect($app->status())->toBe(404);

    $this->actingAs($owner)->patch('/settings/ai-apps', ['ai_connections' => true])->assertRedirect('/settings/ai-apps');
    expect($app->status())->toBe(200);
});

it('keeps apps connected through a new container and a rotated APP_KEY', function (): void {
    $app = McpApp::register($this)->connect(User::factory()->owner()->create());
    $newProcess = static function (): void {
        foreach ([OAuthKeys::class, AuthorizationServer::class, ResourceServer::class, 'encrypter'] as $service) {
            app()->forgetInstance($service);
        }
        Crypt::clearResolvedInstances();
    };

    app()->useStoragePath(sys_get_temp_dir().'/heptapod-fresh-storage');
    $newProcess();
    expect($app->status())->toBe(200);
    $app->keep($app->renew()->assertOk());

    config(['app.previous_keys' => [config('app.key')], 'app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
    $newProcess();
    expect($app->status())->toBe(200);
    $app->renew()->assertOk();
    expect(DB::table('oauth_keys')->count())->toBe(1)->and((string) DB::table('oauth_keys')->value('private_key'))->not->toContain('PRIVATE KEY');
});

it('prunes apps that never got a connection after a day, and disconnected ones only after two months', function (): void {
    $owner = User::factory()->owner()->create();
    McpApp::register($this, 'Abandoned');
    McpApp::register($this, 'Connected')->connect($owner);
    $revoked = McpApp::register($this, 'Revoked')->connect($owner);
    $owner->tokens()->getQuery()->where('name', 'Revoked')->delete();
    $kept = function (): array {
        $this->artisan('heptapod:prune-oauth')->assertSuccessful();

        return DB::table('oauth_clients')->orderBy('name')->pluck('name')->all();
    };

    $this->travel(23)->hours();
    expect($kept())->toBe(['Abandoned', 'Connected', 'Revoked']);
    // The app still knows its registration, so the user can connect it again.
    $this->travel(2)->hours();
    expect($kept())->toBe(['Connected', 'Revoked']);
    $revoked->allow($owner)->assertRedirect();
    $owner->tokens()->getQuery()->where('name', 'Revoked')->delete();
    $this->travel(61)->days();
    expect($kept())->toBe(['Connected']);
});

it('ends a connection once nothing can renew its login, but keeps the app known so its user can connect it again', function (): void {
    $owner = User::factory()->owner()->create();
    $owner->createToken('Script', ['identity:read']);
    $idle = McpApp::register($this, 'Idle')->connect($owner);
    $end = CarbonImmutable::parse((string) DB::table('oauth_refresh_tokens')->max('expires_at'));
    $connected = function (): array {
        $this->artisan('heptapod:prune-oauth')->assertSuccessful();

        return DB::table('personal_access_tokens')->orderBy('id')->pluck('name')->all();
    };

    $this->travelTo($end->subSecond());
    expect($connected())->toBe(['Script', 'Idle']);
    $this->travelTo($end);
    expect($connected())->toBe(['Script'])->and(OAuthConnection::query()->count())->toBe(0);
    $idle->renew()->assertBadRequest()->assertJsonPath('error', 'invalid_grant');

    // The app keeps the ID it registered with; it must still be known weeks later.
    $this->travel(59)->days();
    expect($connected())->toBe(['Script'])->and(DB::table('oauth_clients')->where('id', $idle->clientId)->exists())->toBeTrue();
});

it('leaves a connection alone while its user has allowed it and the app has not fetched its tokens yet', function (): void {
    $app = McpApp::register($this);
    $code = McpApp::code($app->allow(User::factory()->owner()->create()));

    $this->artisan('heptapod:prune-oauth')->assertSuccessful();
    $app->exchange($code)->assertOk();
});

it('prunes dead codes and tokens but nothing a login still needs', function (): void {
    $app = McpApp::register($this)->connect(User::factory()->owner()->create());

    $this->travelTo(CarbonImmutable::parse((string) DB::table('oauth_access_tokens')->max('expires_at')));
    $this->artisan('heptapod:prune-oauth')->assertSuccessful();
    expect(DB::table('oauth_auth_codes')->count())->toBe(0)->and(DB::table('oauth_access_tokens')->count())->toBe(1);
    $app->keep($app->renew()->assertOk());

    $this->travel(61)->seconds();
    $this->artisan('heptapod:prune-oauth')->assertSuccessful();
    expect(DB::table('oauth_refresh_tokens')->count())->toBe(1);
    $app->renew()->assertOk();
});
