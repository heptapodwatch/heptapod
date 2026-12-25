<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Actions\CreateApiToken;
use Heptapod\Addons\Cron\CronDefinitions;
use Heptapod\Addons\Servers\Server;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\InstanceFeature;
use Heptapod\Enums\ClientScope;
use Heptapod\Models\Check;
use Heptapod\Models\Client;
use Heptapod\Models\Deploy;
use Heptapod\Models\Incident;
use Heptapod\Models\MaintenancePeriod;
use Heptapod\Models\Site;
use Heptapod\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\McpApp;
use Tests\TestCase;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-20T12:00:00Z'));
    config(['heptapod.features.deploys' => true]);
    InstanceFeature::Deploys->turn(true);
});

/** Everything a tool could change, to compare before and after a refused call. */
function mcpWritableState(): array
{
    $rows = [];
    foreach (['sites' => ['updated_at'], 'checks' => ['updated_at'], 'clients' => ['updated_at'], 'incidents' => ['updated_at'], 'maintenance_periods' => [], 'maintenance_site_exclusions' => [], 'check_snoozes' => [], 'check_run_attempts' => [],
        'cron_checks' => [], 'deploys' => [], 'servers' => [], 'tags' => [], 'taggables' => [], 'activity_log' => [], 'api_idempotency_records' => []] as $table => $ignored) {
        $rows[$table] = DB::table($table)->get()->map(static fn (stdClass $row): string => json_encode(Arr::except((array) $row, $ignored), JSON_THROW_ON_ERROR))->sort()->values()->all();
    }

    return $rows;
}

/** One site with everything the write tools take, and a call of each that would change it. */
function mcpWriteCalls(Site $site): array
{
    $check = Check::factory()->for($site)->create();
    $off = Check::factory()->for($site)->create(['type' => CheckKey::Dns, 'enabled' => false]);
    $cron = Check::factory()->for($site)->create(['type' => CheckKey::Cron]);
    $task = app(CronDefinitions::class)->create($cron->id, ['name' => 'Backup', 'type' => 'simple', 'frequency_in_minutes' => 60]);
    $incident = Incident::factory()->for($check)->create();
    $window = MaintenancePeriod::factory()->create(['site_id' => $site->id, 'starts_at' => now()->subHour(), 'ends_at' => now()->addHour()]);
    $deploy = Deploy::query()->create(['site_id' => $site->id, 'started_at' => now(), 'grace_until' => now()->addMinutes(5)]);
    $until = '2026-10-21T09:00:00+02:00';

    return [
        ['create_site', ['url' => 'https://new.example.test', 'client_id' => $site->client_id]],
        ['update_site', ['site_id' => $site->id, 'name' => 'Renamed']],
        ['enable_check', ['check_id' => $off->id]],
        ['run_check', ['check_id' => $check->id, 'idempotency_key' => 'write-call-run']],
        ['snooze', ['target' => 'check', 'id' => $check->id, 'until' => $until]],
        ['snooze', ['target' => 'scheduled_task', 'id' => $task->id, 'until' => $until]],
        ['snooze', ['target' => 'incident', 'id' => $incident->id, 'until' => $until]],
        ['unsnooze', ['target' => 'check', 'id' => $check->id]],
        ['start_maintenance', ['site_id' => $site->id, 'idempotency_key' => 'write-call-start']],
        ['start_maintenance', ['site_id' => $site->id, 'starts_at' => $until, 'idempotency_key' => 'write-call-plan']],
        ['update_maintenance', ['window_id' => $window->id, 'starts_at' => '2026-10-20T11:00:00Z', 'ends_at' => '2026-10-20T15:00:00Z']],
        ['end_maintenance', ['site_id' => $site->id]],
        ['set_incident_note', ['incident_id' => $incident->id, 'note' => 'Changed', 'replace' => true]],
        ['create_scheduled_task', ['site_id' => $site->id, 'name' => 'Import', 'type' => 'simple', 'frequency_in_minutes' => 5, 'idempotency_key' => 'write-call-task']],
        ['update_scheduled_task', ['task_id' => $task->id, 'name' => 'Renamed']],
        ['delete_scheduled_task', ['task_id' => $task->id]],
        ['pause_site', ['site_id' => $site->id]],
        ['resume_site', ['site_id' => $site->id]],
        ['disable_check', ['check_id' => $check->id]],
        ['create_client', ['name' => 'New client', 'idempotency_key' => 'write-call-client']],
        ['update_client', ['client_id' => $site->client_id, 'name' => 'Renamed']],
        ['archive_client', ['client_id' => $site->client_id, 'sites' => 'pause']],
        ['restore_client', ['client_id' => $site->client_id, 'sites' => 'resume']],
        ['create_tag', ['name' => 'new-tag', 'site_ids' => [$site->id]]],
        ['start_deploy', ['site_id' => $site->id, 'idempotency_key' => 'write-call-deploy']],
        ['finish_deploy', ['deploy_id' => $deploy->id, 'status' => 'succeeded']],
    ];
}

/** @param array<string, mixed> $choice */
function mcpWriter(TestCase $test, User $user, array $choice = []): McpApp
{
    return McpApp::register($test, 'Assistant')->connect($user, ['access' => 'write', ...$choice]);
}

it('never offers or runs a write for a connection that may only read, however the call is made', function (): void {
    $owner = User::factory()->owner()->create();
    $calls = mcpWriteCalls(Site::factory()->create());
    $writer = mcpWriter($this, $owner);
    $reader = McpApp::register($this)->connect($owner);
    $writes = array_values(array_diff(McpApp::tools($this, $writer->accessToken), McpApp::tools($this, $reader->accessToken)));
    expect($writes)->toEqualCanonicalizing(['get_check_settings', ...array_unique(array_column($calls, 0))])
        ->and(McpApp::tool($this, $reader->accessToken, 'whoami')['access'])->toBe('read_only')
        ->and(McpApp::tool($this, $writer->accessToken, 'whoami')['access'])->toBe('read_and_write');
    $before = mcpWritableState();

    foreach ($calls as [$tool, $arguments]) {
        McpApp::send($this, $reader->accessToken, 'tools/call', ['name' => $tool, 'arguments' => $arguments])->assertBadRequest()->assertJsonPath('error.message', "Tool [{$tool}] not found.");
    }
    McpApp::tool($this, $reader->accessToken, 'get_site', ['site_id' => Site::query()->min('id'), 'name' => 'Renamed'], refused: true);
    // Neither login opens the REST API.
    foreach ([$reader, $writer] as $app) {
        $this->withToken($app->accessToken)->putJson('/api/monitors/'.Site::query()->min('id'), ['friendly_name' => 'Renamed'])->assertUnauthorized();
    }
    expect(mcpWritableState())->toBe($before);
});

it('keeps a connection made before write access existed read only through every renewal, until its user connects it again', function (): void {
    $owner = User::factory()->owner()->create();
    $app = McpApp::register($this)->connect($owner);
    // What v0.47.0 stored: the read abilities, named one by one.
    $owner->tokens()->sole()->forceFill(['abilities' => CreateApiToken::readAbilities(app(CreateApiToken::class)->allowedAbilities($owner))])->save();
    $app->keep($app->renew()->assertOk());

    expect(McpApp::tools($this, $app->accessToken))->toContain('list_sites')->not->toContain('create_site', 'snooze')
        ->and($owner->tokens()->sole()->abilities)->each->toEndWith(':read');

    $app->connect($owner, ['access' => 'write']);
    expect(McpApp::tools($this, $app->accessToken))->toContain('create_site', 'snooze')->and($owner->tokens()->count())->toBe(1);
    $app->connect($owner);
    expect(McpApp::tools($this, $app->accessToken))->not->toContain('create_site');
});

it('changes what each tool names, and says what changed', function (): void {
    $calls = mcpWriteCalls(Site::factory()->create());
    $token = mcpWriter($this, User::factory()->owner()->create())->accessToken;
    foreach ($calls as [$tool, $arguments]) {
        $before = mcpWritableState();
        $answer = McpApp::tool($this, $token, $tool, $arguments);
        expect($answer)->not->toBe([], $tool);
        expect(mcpWritableState())->not->toBe($before, $tool);
    }
});

it('lets a restricted Member only snooze and write notes, and only for the clients assigned to them', function (): void {
    $member = User::factory()->member()->create(['client_scope' => ClientScope::Restricted]);
    [$own, $hidden] = [Site::factory()->create(), Site::factory()->create()];
    $member->clients()->attach($own->client_id);
    [$ownCalls, $hiddenCalls] = [mcpWriteCalls($own), mcpWriteCalls($hidden)];
    $token = mcpWriter($this, $member)->accessToken;
    $offered = array_values(array_intersect(McpApp::tools($this, $token), array_column($ownCalls, 0)));
    expect($offered)->toBe(['snooze', 'unsnooze', 'set_incident_note']);

    foreach ($hiddenCalls as [$tool, $arguments]) {
        $before = mcpWritableState();
        in_array($tool, $offered, true) ? McpApp::tool($this, $token, $tool, $arguments, refused: true)
            : McpApp::send($this, $token, 'tools/call', ['name' => $tool, 'arguments' => $arguments])->assertBadRequest();
        expect(mcpWritableState())->toBe($before, $tool);
    }
    foreach ($ownCalls as [$tool, $arguments]) {
        if (in_array($tool, $offered, true)) {
            McpApp::tool($this, $token, $tool, $arguments);
        }
    }
});

it('offers a Member no tool their role cannot use, even with an older token that holds more', function (array $abilities, array $offered): void {
    $member = User::factory()->member()->create(['client_scope' => ClientScope::All]);
    $site = Site::factory()->create();
    // Issued before tags:write became an Owner and Admin ability.
    $token = $member->createToken('Older', $abilities)->plainTextToken;

    expect(array_values(array_filter(McpApp::tools($this, $token), static fn (string $tool): bool => preg_match('/^(list|get)_|^whoami$/', $tool) !== 1)))->toBe($offered);
    $this->withToken($token)->getJson('/api/tags')->assertOk();
    // The ability never did more than this for a Member.
    app('auth')->forgetGuards();
    $this->withToken($token)->postJson('/api/tags', ['team_id' => 1, 'name' => 'new', 'monitors' => [$site->id]])->assertForbidden();
    $this->withoutToken()->actingAs($member)->getJson(route('settings.api-tokens.data'))->assertOk()->assertJsonPath('tokens.0.abilities', $abilities)
        ->assertJsonPath('abilities', static fn (array $grantable): bool => ! in_array('tags:write', $grantable, true));
    $this->postJson(route('settings.api-tokens.store'), ['name' => 'New', 'abilities' => ['tags:write']])->assertUnprocessable();
})->with([
    'tags:write' => [['tags:read', 'tags:write', 'incidents:note'], ['set_incident_note']],
    'every ability' => [['*'], ['snooze', 'unsnooze', 'set_incident_note']],
]);

it('keeps every write of a connection limited to one client inside that client', function (): void {
    [$own, $other] = [Site::factory()->create(), Site::factory()->create()];
    $calls = mcpWriteCalls($other);
    $token = mcpWriter($this, User::factory()->owner()->create(), ['reach' => 'client', 'client_id' => $own->client_id])->accessToken;
    $before = mcpWritableState();

    // Only an unlimited account may add clients.
    expect(McpApp::tools($this, $token))->toContain('update_client', 'create_tag')->not->toContain('create_client');
    $calls = array_filter($calls, static fn (array $call): bool => $call[0] !== 'create_client');
    foreach ([...$calls, ['create_site', ['url' => 'https://nobody.example.test']], ['update_site', ['site_id' => $own->id, 'client_id' => $other->client_id]],
        ['create_tag', ['name' => 'both', 'site_ids' => [$own->id, $other->id]]], ['create_tag', ['name' => 'loose']]] as $number => [$tool, $arguments]) {
        $answer = McpApp::tool($this, $token, $tool, $arguments, refused: true);
        expect($answer['status'])->toBeIn([403, 404, 422], $number.' '.$tool)->and(mcpWritableState())->toBe($before, $number.' '.$tool);
    }
    // Servers belong to no client.
    expect(McpApp::tool($this, $token, 'snooze', ['target' => 'server', 'id' => 1, 'until' => '2026-10-21T09:00:00Z'], refused: true)['text'])->toContain('target')
        ->and(McpApp::tool($this, $token, 'update_site', ['site_id' => $own->id, 'name' => 'Mine'])['label'])->toBe('Mine');
});

it('acts once when a call is repeated with its key, and says that it did not act again', function (string $tool, string $table, array $extra = []): void {
    $calls = array_column(mcpWriteCalls(Site::factory()->create()), null, 0);
    $token = mcpWriter($this, User::factory()->owner()->create())->accessToken;
    $arguments = [...Arr::except($calls[$tool][1], 'starts_at'), ...$extra, 'idempotency_key' => 'one-wish-of-the-user'];

    $first = McpApp::tool($this, $token, $tool, $arguments);
    $count = DB::table($table)->count();
    // A run that has ended would no longer absorb the repeated request by itself.
    DB::table('checks')->update(['claim_token' => null, 'lease_expires_at' => null]);
    DB::table('check_run_attempts')->update(['phase' => 'done', 'finished_at' => now()]);
    $this->travel(30)->seconds();
    $again = McpApp::tool($this, $token, $tool, $arguments);

    expect($again)->toBe([...$first, 'replayed' => true])->and(DB::table($table)->count())->toBe($count);
    $other = isset($arguments['name']) ? ['name' => 'Another'] : (isset($arguments['check_id']) ? ['check_id' => Check::query()->where('type', CheckKey::Dns)->sole()->id] : [...($tool === 'start_maintenance' ? ['minutes' => 5] : ['ref' => 'v2'])]);
    expect(McpApp::tool($this, $token, $tool, [...$arguments, ...$other], refused: true)['error'])->toBe('idempotency_conflict')
        ->and(McpApp::tool($this, $token, $tool, Arr::except($arguments, 'idempotency_key'), refused: true)['text'])->toContain('idempotency_key');
    McpApp::tool($this, $token, $tool, [...$arguments, 'idempotency_key' => 'the-next-wish']);
    expect(DB::table($table)->count())->toBe($count + 1);
})->with([
    ['run_check', 'check_run_attempts'],
    ['start_maintenance', 'maintenance_periods'],
    'a planned window' => ['start_maintenance', 'maintenance_periods', ['starts_at' => '2026-10-21T09:00:00+02:00']],
    ['start_deploy', 'deploys'],
    ['create_client', 'clients'],
    ['create_scheduled_task', 'cron_checks'],
]);

it('returns the note an incident has instead of overwriting it, unless the call says to replace it', function (): void {
    $author = User::factory()->owner()->create(['name' => 'Ada']);
    $token = mcpWriter($this, User::factory()->owner()->create(['name' => 'Bob']))->accessToken;
    $incident = Incident::factory()->create();
    $note = fn (array $arguments, bool $refused = false): array => McpApp::tool($this, $token, 'set_incident_note', ['incident_id' => $incident->id, ...$arguments], $refused);

    expect($note(['note' => 'First']))->toMatchArray(['incident_id' => $incident->id, 'note' => 'First', 'note_author' => 'Bob']);
    $incident->update(['notes' => 'Written by Ada', 'note_author_user_id' => $author->id]);

    expect($note(['note' => 'Second'], refused: true))->toMatchArray(['status' => 409, 'error' => 'note_exists'])->toHaveKey('details.note', 'Written by Ada')->toHaveKey('details.note_author', 'Ada')
        ->and($incident->refresh()->notes)->toBe('Written by Ada');
    expect($note(['note' => 'Second', 'replace' => true])['note'])->toBe('Second')->and($incident->refresh()->notes)->toBe('Second');

    // A token that may write notes but not read incidents learns only that there is one.
    $blind = $author->createToken('Notes', ['incidents:note'])->plainTextToken;
    expect(json_encode(McpApp::tool($this, $blind, 'set_incident_note', ['incident_id' => $incident->id, 'note' => 'Third'], refused: true)))->toContain('note_exists')->not->toContain('Second');
});

it('pauses a site until a time or until someone resumes it, and shows that in the site list', function (): void {
    $token = mcpWriter($this, User::factory()->owner()->create())->accessToken;
    $site = Site::factory()->create();
    $incident = Incident::factory()->for(Check::factory()->for($site))->create();

    expect(McpApp::tool($this, $token, 'pause_site', ['site_id' => $site->id, 'resume_at' => '2026-10-21T08:00:00+02:00']))
        ->toMatchArray(['id' => $site->id, 'paused_at' => '2026-10-20 12:00:00', 'resume_at' => '2026-10-21 06:00:00'])
        ->and($incident->refresh()->resolved_at)->not->toBeNull()
        ->and(McpApp::tool($this, $token, 'list_sites')['data'][0]['paused'])->toBeTrue()
        ->and(McpApp::tool($this, $token, 'pause_site', ['site_id' => $site->id, 'resume_at' => '2026-10-19T08:00:00Z'], refused: true)['status'])->toBe(422)
        ->and(McpApp::tool($this, $token, 'resume_site', ['site_id' => $site->id]))->toMatchArray(['paused_at' => null, 'resume_at' => null])
        ->and($site->refresh()->paused_at)->toBeNull();
});

it('snoozes each kind of target until the time given', function (): void {
    $site = Site::factory()->create();
    $calls = mcpWriteCalls($site);
    $server = Server::named('web-1');
    $server->issueToken();
    $token = mcpWriter($this, User::factory()->owner()->create())->accessToken;
    $snoozes = [...array_map(static fn (array $call): array => $call[1], array_values(array_filter($calls, static fn (array $call): bool => $call[0] === 'snooze'))), ['target' => 'server', 'id' => $server->id, 'until' => '2026-10-21T09:00:00+02:00']];
    expect(array_column($snoozes, 'target'))->toBe(['check', 'scheduled_task', 'incident', 'server']);

    foreach ($snoozes as $snooze) {
        $answer = McpApp::tool($this, $token, 'snooze', $snooze);
        expect(CarbonImmutable::parse($answer['snoozed_until'], 'UTC')->equalTo('2026-10-21T07:00:00Z'))->toBeTrue($snooze['target'])
            ->and(McpApp::tool($this, $token, 'unsnooze', Arr::only($snooze, ['target', 'id'])))->toBe([...Arr::only($snooze, ['target', 'id']), 'snoozed_until' => null])
            ->and(McpApp::tool($this, $token, 'snooze', [...$snooze, 'until' => '2026-10-20T11:59:00Z'], refused: true))->not->toBe([]);
    }
    expect(DB::table('check_snoozes')->whereNull('unsnoozed_at')->count())->toBe(0)->and($server->refresh()->snoozed_until)->toBeNull();
});

it('never takes a secret, and keeps the stored one when an assistant sends back what it saw', function (): void {
    $token = mcpWriter($this, User::factory()->owner()->create())->accessToken;
    $site = Site::factory()->create(['url' => 'https://shop.example.test']);
    $schema = app(CheckRegistry::class)->get(CheckKey::ApplicationHealth)->definition()->configSchema;
    $check = Check::factory()->for($site)->create(['type' => CheckKey::ApplicationHealth, 'config' => $schema->validateConfig(['result_url' => 'https://shop.example.test/health', 'secret' => 'stored-secret-value',
        'headers' => [['name' => 'X-Key', 'value' => 'stored-header-value']]])]);
    $stored = $check->refresh()->config_secrets;
    $update = fn (array $settings, bool $refused = false): array => McpApp::tool($this, $token, 'update_site', ['site_id' => $site->id, 'settings' => ['application_health' => $settings]], $refused);

    $seen = McpApp::tool($this, $token, 'get_site', ['site_id' => $site->id, 'include_settings' => true])['checks'][0]['settings'];
    $answer = $update([...$seen, 'result_url' => 'https://shop.example.test/health.json']);
    expect($answer['settings']['application_health']['result_url'])->toBe('https://shop.example.test/health.json')->and($answer['not_changed'])->toEqualCanonicalizing(['application_health.secret', 'application_health.headers'])
        ->and(json_encode($answer))->not->toContain('stored-')->and($check->refresh()->config_secrets)->toBe($stored);
    // Neither null nor an empty list removes one.
    $update(['secret' => null, 'headers' => []]);
    expect($check->refresh()->config_secrets)->toBe($stored);

    foreach ([['secret' => 'new-secret-value'], ['secret' => ''], ['headers' => [['name' => 'X-Key', 'value' => 'new-header-value']]], ['headers' => [['name' => 'X-Key', 'value' => '********'], ['name' => 'X-New', 'value' => 'new-header-value']]]] as $new) {
        expect($update($new, refused: true)['text'])->toContain('holds a secret');
    }
    foreach ([['crawler_headers' => [['name' => 'X-Key', 'value' => 'new-header-value']]], ['settings' => ['uptime' => ['http_client_headers' => [['name' => 'X-Key', 'value' => 'new-header-value']]]]]] as $new) {
        McpApp::tool($this, $token, 'create_site', ['url' => 'https://second.example.test', ...$new], refused: true);
    }
    expect($check->refresh()->config_secrets)->toBe($stored)->and(Site::query()->count())->toBe(1);
    // Another host would get the stored secrets, so the API wants them entered again: by a person.
    expect(McpApp::tool($this, $token, 'update_site', ['site_id' => $site->id, 'url' => 'https://elsewhere.example.test'], refused: true)['status'])->toBe(422);

    $described = McpApp::tool($this, $token, 'get_check_settings', ['check_type' => 'application_health']);
    expect(array_keys($described['settings']))->toContain('result_url', 'frequency_value')->not->toContain('secret', 'headers')->and($described['only_in_heptapod'])->toBe(['secret', 'headers']);
});

it('adds a check that the site does not have yet, and refuses an address that is monitored already', function (): void {
    $token = mcpWriter($this, User::factory()->owner()->create())->accessToken;
    $client = Client::factory()->create();
    $site = McpApp::tool($this, $token, 'create_site', ['url' => 'https://shop.example.test', 'client_id' => $client->id, 'checks' => ['uptime', 'lighthouse'], 'settings' => ['uptime' => ['frequency_value' => 5, 'frequency_unit' => 'minute']]]);
    expect($site)->toMatchArray(['client_ref' => 'client:'.$client->id, 'paused_at' => null])->and(array_column($site['checks'], 'enabled', 'type'))->toEqualCanonicalizing(['uptime' => true, 'lighthouse' => true])->toHaveKeys(['uptime', 'lighthouse'])
        ->and(Check::query()->where('type', CheckKey::Uptime)->sole()->interval_seconds)->toBe(300);

    $changed = McpApp::tool($this, $token, 'update_site', ['site_id' => $site['id'], 'settings' => ['performance' => new stdClass]]);
    $performance = array_column($changed['checks'], null, 'type')['performance'];
    expect($performance['enabled'])->toBeFalse()->and(McpApp::tool($this, $token, 'enable_check', ['check_id' => $performance['id']]))->toBe(['id' => $performance['id'], 'type' => 'performance', 'enabled' => true]);

    $again = McpApp::tool($this, $token, 'create_site', ['url' => 'https://shop.example.test'], refused: true);
    expect($again['status'])->toBe(422)->and($again['errors'])->toHaveKey('url')
        ->and(McpApp::tool($this, $token, 'update_site', ['site_id' => $site['id'], 'settings' => ['lighthouse' => ['cpu_slowdown_modifier' => 2.5]]])['settings']['lighthouse']['cpu_slowdown_modifier'])->toBe(2.5);
});

it('ends every running maintenance of the site and names it, but leaves planned and shared windows to the others', function (): void {
    $token = mcpWriter($this, User::factory()->owner()->create())->accessToken;
    $site = Site::factory()->create();
    $neighbour = Site::factory()->create(['client_id' => $site->client_id]);
    McpApp::tool($this, $token, 'start_maintenance', ['site_id' => $site->id, 'minutes' => 30, 'name' => 'Update', 'idempotency_key' => 'running-window']);
    $planned = McpApp::tool($this, $token, 'start_maintenance', ['site_id' => $site->id, 'minutes' => 90, 'starts_at' => '2026-10-21T00:30:00+02:00', 'idempotency_key' => 'planned-window']);
    expect($planned)->toMatchArray(['starts_at' => '2026-10-20 22:30:00', 'ends_at' => '2026-10-21 00:00:00']);
    $shared = MaintenancePeriod::factory()->create(['site_id' => null, 'target_type' => 'client', 'target_id' => $site->client_id, 'name' => 'All sites', 'starts_at' => now()->subHour(), 'ends_at' => now()->addHours(5)]);
    $times = ['starts_at' => '2026-10-20T22:00:00Z', 'ends_at' => '2026-10-20T23:00:00Z'];
    expect(McpApp::tool($this, $token, 'update_maintenance', ['window_id' => $shared->id, ...$times], refused: true)['status'])->toBe(422)
        ->and(McpApp::tool($this, $token, 'update_maintenance', ['window_id' => $planned['id'], ...$times]))->toMatchArray(['starts_at' => '2026-10-20 22:00:00', 'ends_at' => '2026-10-20 23:00:00']);

    $this->travel(1)->minutes();
    $ended = McpApp::tool($this, $token, 'end_maintenance', ['site_id' => $site->id])['ended'];
    expect(array_column($ended, 'shared', 'name'))->toEqualCanonicalizing(['Update' => false, 'All sites' => true])
        ->and(McpApp::tool($this, $token, 'end_maintenance', ['site_id' => $site->id])['ended'])->toBe([])
        ->and(MaintenancePeriod::activeForSite($site->id, CarbonImmutable::now())->count())->toBe(0)
        ->and(MaintenancePeriod::activeForSite($neighbour->id, CarbonImmutable::now())->count())->toBe(1)
        ->and(MaintenancePeriod::query()->findOrFail($planned['id'])->ends_at->toIso8601String())->toBe('2026-10-20T23:00:00+00:00');
});

it('moves the sites of a client it archives to the client the user named', function (): void {
    $token = mcpWriter($this, User::factory()->owner()->create())->accessToken;
    $site = Site::factory()->create();
    $target = Client::factory()->create();

    expect(McpApp::tool($this, $token, 'archive_client', ['client_id' => $site->client_id, 'sites' => 'move', 'move_to_client_id' => $target->id])['archived'])->toBeTrue()
        ->and($site->refresh()->client_id)->toBe($target->id)->and($site->paused_at)->toBeNull();
});

it('changes only the fields a call names, and never blanks a name', function (): void {
    $token = mcpWriter($this, User::factory()->owner()->create())->accessToken;
    $client = Client::factory()->create(['name' => 'Bakery', 'short_name' => 'BAK', 'locale' => 'de', 'timezone' => 'Europe/Berlin']);
    $site = Site::factory()->for($client)->create(['friendly_name' => 'Shop', 'description' => 'A shop', 'notes' => 'Call first', 'group_name' => 'Shops']);
    Check::factory()->for($site)->create();
    $this->withToken(User::factory()->owner()->create()->createToken('Setup', ['*'])->plainTextToken)->putJson('/api/monitors/'.$site->id, ['tags' => ['live'], 'repositories' => [['url' => 'https://github.com/acme/shop', 'label' => 'Shop']],
        'uptime_check_settings' => ['timeout' => 7]])->assertOk();
    $this->withoutToken();
    $saw = fn (): array => Arr::except($this->withToken(User::query()->latest('id')->firstOrFail()->createToken('Read', ['*'])->plainTextToken)->getJson('/api/monitors/'.$site->id)->assertOk()->json(), ['label', 'updated_at']);
    $before = $saw();
    $this->withoutToken();

    expect(McpApp::tool($this, $token, 'update_site', ['site_id' => $site->id, 'name' => 'Renamed'])['label'])->toBe('Renamed')
        ->and(McpApp::tool($this, $token, 'update_client', ['client_id' => $client->id, 'name' => 'Bakery Ltd']))->toMatchArray(['name' => 'Bakery Ltd', 'short_name' => 'BAK', 'locale' => 'de', 'timezone' => 'Europe/Berlin']);
    foreach (['', '  '] as $blank) {
        McpApp::tool($this, $token, 'update_site', ['site_id' => $site->id, 'name' => $blank], refused: true);
        McpApp::tool($this, $token, 'create_site', ['url' => 'https://blank.example.test', 'name' => $blank], refused: true);
    }
    $client->refresh()->update(['name' => 'Bakery']);
    expect($saw())->toBe($before)->and($site->refresh()->friendly_name)->toBe('Renamed');
});

it('never shows the ping address of a scheduled task it adds or changes', function (): void {
    $token = mcpWriter($this, User::factory()->owner()->create())->accessToken;
    $site = Site::factory()->create();
    $added = McpApp::tool($this, $token, 'create_scheduled_task', ['site_id' => $site->id, 'name' => 'Nightly', 'type' => 'cron', 'cron_expression' => '0 3 * * *', 'server_timezone' => 'Europe/Berlin', 'idempotency_key' => 'nightly-task']);
    $changed = McpApp::tool($this, $token, 'update_scheduled_task', ['task_id' => $added['id'], 'type' => 'simple', 'frequency_in_minutes' => 60]);

    expect($added)->toMatchArray(['name' => 'Nightly', 'cron_expression' => '0 3 * * *'])->and($changed)->toMatchArray(['type' => 'simple', 'frequency_in_minutes' => 60, 'cron_expression' => null])
        ->and(json_encode([$added, $changed]))->not->toContain((string) DB::table('cron_checks')->value('uuid'))->not->toContain('ping_url')
        ->and(McpApp::tool($this, $token, 'delete_scheduled_task', ['task_id' => $added['id']]))->toBe(['task_id' => $added['id'], 'deleted' => true])
        ->and(McpApp::tool($this, $token, 'delete_scheduled_task', ['task_id' => $added['id']], refused: true)['status'])->toBe(404);
});

it('records a change like the API does, with the token of the app or script that made it', function (): void {
    $owner = User::factory()->owner()->create();
    $site = Site::factory()->create();
    $check = Check::factory()->for($site)->create();
    $app = mcpWriter($this, $owner);
    $connection = $owner->tokens()->sole();
    $script = $owner->createToken('Script', ['*']);
    $last = static fn (): array => Activity::query()->latest('id')->firstOrFail()->only(['event', 'subject_type', 'subject_id', 'causer_id', 'properties', 'attribute_changes']);

    McpApp::tool($this, $app->accessToken, 'update_site', ['site_id' => $site->id, 'name' => 'By the app']);
    $byApp = $last();
    $this->withToken($script->plainTextToken)->putJson('/api/monitors/'.$site->id, ['friendly_name' => 'By the script'])->assertOk();
    $byScript = $last();

    expect($byApp['causer_id'])->toBe($owner->id)->and($byApp['properties']->all())->toBe(['token' => ['id' => $connection->id, 'name' => 'Assistant']])
        ->and($byScript['properties']->all())->toBe(['token' => ['id' => $script->accessToken->id, 'name' => 'Script']])
        ->and(Arr::except($byApp, ['properties', 'attribute_changes']))->toBe(Arr::except($byScript, ['properties', 'attribute_changes']));

    McpApp::tool($this, $app->accessToken, 'run_check', ['check_id' => $check->id, 'idempotency_key' => 'audited-run']);
    McpApp::tool($this, $app->accessToken, 'start_deploy', ['site_id' => $site->id, 'idempotency_key' => 'audited-deploy']);
    expect(DB::table('check_run_attempts')->sole()->actor_token_id)->toBe($connection->id)->and(Deploy::query()->sole()->created_by_token_id)->toBe($connection->id);
    // A person in the web app has no token.
    $this->withoutToken()->actingAs($owner)->post(route('sites.pause', $site))->assertRedirect();
    expect($last()['properties']->all())->toBe([]);
});

it('tells clients which tools overwrite, end or silence something and which make requests to a website', function (): void {
    $token = mcpWriter($this, User::factory()->owner()->create())->accessToken;
    $response = McpApp::send($this, $token, 'tools/list')->assertOk();
    $with = static fn (TestResponse $response, string $hint): array => array_column(array_filter($response->json('result.tools'), static fn (array $tool): bool => $tool['annotations'][$hint] ?? false), 'name');
    $changes = array_filter($response->json('result.tools'), static fn (array $tool): bool => ! $tool['annotations']['readOnlyHint']);

    expect($with($response, 'destructiveHint'))->toBe(['update_site', 'pause_site', 'disable_check', 'snooze', 'start_maintenance', 'update_maintenance', 'end_maintenance', 'set_incident_note', 'update_scheduled_task', 'delete_scheduled_task', 'update_client', 'archive_client', 'start_deploy'])
        ->and($with($response, 'openWorldHint'))->toBe(['create_site', 'update_site', 'resume_site', 'enable_check', 'run_check', 'restore_client'])
        ->and(array_unique(array_map(static fn (array $tool): array => array_keys($tool['annotations']), $changes), SORT_REGULAR))->toHaveCount(1);
});
