<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Actions\CreateApiToken;
use Heptapod\Actions\RequestCheckRun;
use Heptapod\Addons\Cron\CronMetrics;
use Heptapod\Checks\Execution\RunOrigin;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckOutcome;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\CheckResult;
use Heptapod\Contracts\CronTaskStore;
use Heptapod\Contracts\RunResult;
use Heptapod\Enums\ClientScope;
use Heptapod\Models\Check;
use Heptapod\Models\Client;
use Heptapod\Models\Site;
use Heptapod\Models\User;
use Heptapod\Testing\ApiSpec;
use Heptapod\Testing\ClaimedRun;
use Illuminate\Support\Collection;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\Recording\RecordableRun;
use Tests\Support\Recording\ResultRecorder;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-05T12:00:00Z'));
    app()->singleton(ApiSpec::class);
    $this->owner = User::factory()->create();
    $this->owner->assignRole('Owner');
    $this->withToken($this->owner->createToken('cron', ['*'])->plainTextToken);
    $this->site = Site::factory()->create();
    $this->url = '/api/monitors/'.$this->site->id.'/cron-checks';
    $this->definition = ['name' => 'schedule', 'type' => 'cron', 'cron_expression' => '* * * * *', 'server_timezone' => 'Europe/Berlin', 'grace_time_in_minutes' => 5, 'description' => ''];
});

/** Records the cron evaluation of the claim the check holds, as the engine records it. */
function recordCronRun(Check $check, CheckOutcome $outcome): void
{
    $context = ClaimedRun::begin($check, now()->subSecond());
    expect(app(ResultRecorder::class)->record(new RecordableRun($check->id, $context->claimToken, $context->startedAt, now(), $outcome))->accepted)->toBeTrue();
}

it('replays a repeated create whatever the order of its fields', function (): void {
    $post = fn (array $body) => $this->postJson($this->url, $body, ['Idempotency-Key' => 'one-task']);
    $first = $post(['name' => 'Backup', 'type' => 'simple', 'frequency_in_minutes' => 60])->assertCreated()->assertHeaderMissing('Idempotency-Replayed')->json('id');

    $post(['type' => 'simple', 'frequency_in_minutes' => 60, 'cron_expression' => null, 'name' => 'Backup'])->assertCreated()->assertHeader('Idempotency-Replayed', 'true')->assertJsonPath('id', $first);
    // An invalid request is refused as such before its key is looked at.
    $post(['name' => 'Backup', 'type' => 'simple'])->assertUnprocessable()->assertJsonValidationErrors('frequency_in_minutes');
    $this->getJson($this->url)->assertOk()->assertJsonCount(1, 'data');
});

it('manages cron definitions through every spec operation and preserves UUID during sync', function (): void {
    $this->getJson($this->url)->assertOk()->assertExactJson(['data' => []]);
    $this->postJson($this->url.'/sync', ['cron_checks' => []])->assertOk()->assertExactJson([]);
    expect($this->site->checks()->count())->toBe(0);
    $task = $this->postJson($this->url, $this->definition)->assertCreated()->assertJsonPath('server_timezone', 'Europe/Berlin')->json();
    $check = $this->site->checks()->sole();
    expect($check->type)->toBe(CheckKey::Cron)->and($check->enabled)->toBeTrue();
    $this->getJson($this->url)->assertOk()->assertJsonPath('data.0.id', $task['id']);
    $this->putJson('/api/cron-checks/'.$task['id'], ['cron_expression' => '0 * * * *'])->assertOk()->assertJsonPath('uuid', $task['uuid']);
    $this->postJson('/api/cron-checks/'.$task['id'].'/snooze', ['minutes' => '10'])->assertOk()->assertJsonPath('active_snooze.snoozed_by', $this->owner->name);
    $this->postJson('/api/cron-checks/'.$task['id'].'/unsnooze')->assertOk()->assertJsonPath('active_snooze', null);
    $this->postJson($this->url.'/sync', ['cron_checks' => [$this->definition]])->assertOk()->assertJsonPath('0.uuid', $task['uuid'])->assertJsonPath('0.cron_expression', '* * * * *');
    $this->deleteJson('/api/cron-checks/'.$task['id'])->assertNoContent();
    $this->getJson($this->url)->assertOk()->assertExactJson(['data' => []]);
    expect(array_keys(app(ApiSpec::class)->validated))->toContain('listCronChecks', 'createCronCheck', 'updateCronCheck', 'deleteCronCheck', 'syncCronChecks', 'snoozeCronCheck', 'unsnoozeCronCheck');
});

it('validates the entire sync before deleting and supports partial updates and type changes', function (): void {
    $task = $this->postJson($this->url, $this->definition)->assertCreated()->json();
    $this->postJson($this->url.'/sync', ['cron_checks' => [array_replace($this->definition, ['name' => 'bad', 'cron_expression' => 'broken'])]])->assertUnprocessable();
    $this->postJson($this->url.'/sync', ['cron_checks' => [$this->definition, $this->definition]])->assertUnprocessable();
    $this->putJson('/api/cron-checks/'.$task['id'], ['type' => 'simple', 'frequency_in_minutes' => 15])->assertOk()->assertJsonPath('cron_expression', null)->assertJsonPath('frequency_in_minutes', 15);
    $this->putJson('/api/cron-checks/'.$task['id'], ['frequency_in_minutes' => 0])->assertUnprocessable();
    $this->postJson($task['ping_url'])->assertNoContent();
    $this->getJson($this->url)->assertOk()->assertJsonPath('data.0.latest_result', 'pingFinished');
    $this->postJson($this->url.'/sync', ['cron_checks' => []])->assertOk()->assertExactJson([]);
    expect($this->site->checks()->sole()->enabled)->toBeTrue();
    $this->postJson($task['ping_url'])->assertNotFound();
});

it('enforces independent abilities while Admin sees all task IDs', function (): void {
    $task = $this->postJson($this->url, $this->definition)->assertCreated()->json();
    $read = $this->owner->createToken('read', ['checks:read'])->plainTextToken;
    $this->withToken($read)->getJson($this->url)->assertOk();
    $this->postJson($this->url, $this->definition)->assertForbidden();
    $this->postJson('/api/cron-checks/'.$task['id'].'/snooze', ['minutes' => 5])->assertForbidden();
    $this->withToken($this->owner->createToken('snooze', ['checks:snooze'])->plainTextToken);
    $this->postJson('/api/cron-checks/'.$task['id'].'/snooze', ['minutes' => 5])->assertOk();
    $this->deleteJson('/api/cron-checks/'.$task['id'])->assertForbidden();
    $client = Client::factory()->create();
    $restricted = User::factory()->create(['client_scope' => ClientScope::Restricted]);
    $restricted->assignRole('Admin');
    $restricted->clients()->attach($client);
    $adminToken = $restricted->createToken('restricted', ['*'])->plainTextToken;
    $this->withToken($adminToken);
    $this->getJson($this->url)->assertOk();
    $this->postJson($this->url.'/sync', ['cron_checks' => [$this->definition]])->assertOk();
    $this->putJson('/api/cron-checks/'.$task['id'], ['name' => 'visible'])->assertOk();
    $this->postJson('/api/cron-checks/'.$task['id'].'/snooze', ['minutes' => 5])->assertOk();
    $member = User::factory()->create();
    $member->assignRole('Member');
    $this->withToken($member->createToken('member', ['checks:read'])->plainTextToken);
    $masked = $this->getJson($this->url)->assertOk()->assertJsonPath('data.0.uuid', '********')->assertDontSee($task['uuid'])->json('data.0.ping_url');
    expect($masked)->toContain('00000000-0000-0000-0000-000000000000');
    $this->postJson($masked)->assertNotFound();
    $this->withToken($adminToken)->deleteJson('/api/cron-checks/'.$task['id'])->assertNoContent();
    $this->withToken($member->createToken('member-write', ['*'])->plainTextToken);
    $this->postJson($this->url, $this->definition)->assertForbidden();
    $this->postJson($this->url.'/sync', ['cron_checks' => [$this->definition]])->assertForbidden();
});

it('masks cron uuid and ping_url unless the actor is an Owner or Admin with checks:write', function (): void {
    $task = $this->postJson($this->url, $this->definition)->assertCreated()->json();
    $nullUuid = '00000000-0000-0000-0000-000000000000';

    foreach ([
        'checks:read' => ['checks:read'],
        'agent-read' => CreateApiToken::AgentReadPreset,
    ] as $label => $abilities) {
        $response = $this->withToken($this->owner->createToken($label, $abilities)->plainTextToken)
            ->getJson($this->url)->assertOk();
        $response->assertJsonPath('data.0.uuid', '********')
            ->assertDontSee($task['uuid']);
        expect($response->json('data.0.ping_url'))->toContain($nullUuid);
    }

    $snoozeToken = $this->owner->createToken('snooze-only', ['checks:snooze'])->plainTextToken;
    $snoozed = $this->withToken($snoozeToken)
        ->postJson('/api/cron-checks/'.$task['id'].'/snooze', ['minutes' => 10])->assertOk();
    $snoozed->assertJsonPath('uuid', '********')->assertDontSee($task['uuid']);
    expect($snoozed->json('ping_url'))->toContain($nullUuid);

    $unsnoozed = $this->withToken($snoozeToken)
        ->postJson('/api/cron-checks/'.$task['id'].'/unsnooze')->assertOk();
    $unsnoozed->assertJsonPath('uuid', '********')->assertDontSee($task['uuid']);
    expect($unsnoozed->json('ping_url'))->toContain($nullUuid);

    $readWrite = $this->owner->createToken('read-write', ['checks:read', 'checks:write'])->plainTextToken;
    $this->withToken($readWrite)->getJson($this->url)->assertOk()
        ->assertJsonPath('data.0.uuid', $task['uuid'])
        ->assertJsonPath('data.0.ping_url', $task['ping_url']);
    $this->withToken($readWrite)->postJson('/api/cron-checks/'.$task['id'].'/snooze', ['minutes' => 10])->assertOk()
        ->assertJsonPath('uuid', $task['uuid'])
        ->assertJsonPath('ping_url', $task['ping_url']);

    $memberWrite = User::factory()->create();
    $memberWrite->assignRole('Member');
    $this->withToken($memberWrite->createToken('member-all', ['*'])->plainTextToken)
        ->getJson($this->url)->assertOk()
        ->assertJsonPath('data.0.uuid', '********')
        ->assertDontSee($task['uuid']);
});

it('returns not found for an uninstalled cron addon without resolving the unbound store', function (): void {
    app()->instance(CheckRegistry::class, new CheckRegistry(app()));
    app()->offsetUnset(CronTaskStore::class);
    $this->getJson($this->url)->assertNotFound();
    $this->postJson($this->url, $this->definition)->assertNotFound();
    $this->postJson($this->url.'/sync', ['cron_checks' => []])->assertNotFound();
    $this->postJson('/api/cron-checks/1/snooze', ['minutes' => 5])->assertNotFound();
});

it('resolves a failed parent with the no-tasks run after empty sync, keeping the active claim', function (string $locale, string $message): void {
    $this->owner->update(['locale' => $locale]);
    $task = $this->postJson($this->url, $this->definition)->assertCreated()->json();
    $this->postJson($task['ping_url'].'/failed')->assertNoContent();
    $check = $this->site->checks()->sole();
    app(RequestCheckRun::class)($check, RunOrigin::System);
    recordCronRun($check, new CheckOutcome(RunResult::Failed, 'cron.tasks_failed', ['succeeded' => 0, 'warning' => 0, 'failed' => 1, 'pending' => 0, 'total' => 1,
        'names' => 'Backup', 'remaining' => 0], new CronMetrics(0, 0, 1, 0)));
    $incident = $check->incidents()->sole();
    expect($incident->resolved_at)->toBeNull();
    $this->travel(1)->minutes();
    app(RequestCheckRun::class)($check, RunOrigin::System);
    $claim = $check->refresh()->claim_token;
    $this->postJson($this->url.'/sync', ['cron_checks' => []])->assertOk();
    expect($check->refresh()->claim_token)->toBe($claim);
    recordCronRun($check, new CheckOutcome(RunResult::Succeeded, 'cron.no_tasks', ['resolution_key' => 'cron.resolved_no_tasks'], new CronMetrics(0, 0, 0, 0)));
    expect($check->refresh()->summary)->toBe('cron.no_tasks')->and($check->latest_run_result)->toBe(CheckResult::Succeeded);
    expect($incident->refresh()->resolved_at)->not->toBeNull();
    $this->actingAs($this->owner)->getIncidentPage($incident)->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->where('incident_block.timeline', fn (Collection $entries): bool => $entries->contains(fn (array $entry): bool => ($entry['event']['type'] ?? null) === 'incident.resolved'
            && $entry['event']['message'] === $message && $entry['event']['duration_seconds'] === null)));
})->with([
    ['en', 'Resolved — no scheduled tasks'],
    ['de', 'Behoben — keine geplanten Aufgaben'],
]);

it('requests an evaluation when the last task of a fresh parent is deleted', function (): void {
    $task = $this->postJson($this->url, $this->definition)->assertCreated()->json();
    $this->deleteJson('/api/cron-checks/'.$task['id'])->assertNoContent();
    $check = $this->site->checks()->sole();
    expect($check->claim_token)->not->toBeNull()->and($check->incidents()->count())->toBe(0);
});

it('keeps distinct numeric string task identities across repeated sync', function (): void {
    $definitions = [array_replace($this->definition, ['name' => '1']), array_replace($this->definition, ['name' => '01'])];
    $first = $this->postJson($this->url.'/sync', ['cron_checks' => $definitions])->assertOk()->json();
    $second = $this->postJson($this->url.'/sync', ['cron_checks' => $definitions])->assertOk()->json();
    expect(array_column($second, 'id'))->toBe(array_column($first, 'id'));
    expect(array_column($second, 'uuid'))->toBe(array_column($first, 'uuid'));
    $this->getJson($this->url)->assertOk()->assertJsonCount(2, 'data');
});
