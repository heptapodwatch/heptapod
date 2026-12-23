<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use cebe\openapi\Reader;
use Heptapod\Actions\CreateApiToken;
use Heptapod\Actions\RecordDeployAlerts;
use Heptapod\Actions\StartDeploy;
use Heptapod\Addons\Uptime\UptimeMetrics;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckOutcome;
use Heptapod\Contracts\InstanceFeature;
use Heptapod\Contracts\Notifications\DeliveryHandOff;
use Heptapod\Contracts\Notifications\DeliveryState;
use Heptapod\Contracts\RunResult;
use Heptapod\Enums\AlertReminders;
use Heptapod\Enums\NotificationCategory;
use Heptapod\Incidents\SiteState;
use Heptapod\Models\Check;
use Heptapod\Models\Delivery;
use Heptapod\Models\Incident;
use Heptapod\Models\Site;
use Heptapod\Models\User;
use Heptapod\Testing\ClaimedRun;
use Heptapod\Testing\RecordingDeliveryHandOff;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Spectator\Validation\ResponseValidator;
use Tests\Support\Recording\RecordableRun;
use Tests\Support\Recording\ResultRecorder;

require_once __DIR__.'/../Support/NotificationChannels.php';

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-14T10:00:00Z'));
    $this->withoutVite();
    deploysSwitch(true);
    Http::preventStrayRequests();
    Http::fake(['https://receiver.test/alerts' => Http::response([], 200)]);
    notificationRoute(notificationWebhook(), [NotificationCategory::Outage, NotificationCategory::Failure,
        NotificationCategory::CheckError, NotificationCategory::Recovery]);
});

function deploysSwitch(bool $on): void
{
    config(['heptapod.features.deploys' => true]);
    InstanceFeature::Deploys->turn($on);
}

/**
 * ApiTestCase validates against the pinned Oh Dear spec, which has no deploys; call the kernel and validate the response
 * against the published contract instead (not while deploys are off: then the path does not exist).
 *
 * @param  array<string, mixed>  $body
 */
function deploysApi(string $method, string $uri, string $token, array $body = [], bool $validate = true): TestResponse
{
    app('auth')->forgetGuards();
    $response = app(HttpKernel::class)->handle(Request::create($uri, $method, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token,
        'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $body === [] ? null : json_encode($body, JSON_THROW_ON_ERROR)));
    if ($validate) {
        $path = preg_replace('~^/api/deploys/[0-9]+/~', '/api/deploys/{deploy}/', (string) parse_url($uri, PHP_URL_PATH));
        ResponseValidator::validate($response, Reader::readFromJsonFile(base_path('docs/openapi.json'))->paths[substr($path, strlen('/api'))]->{strtolower($method)}, '3.1.2');
    }

    return TestResponse::fromBaseResponse($response);
}

/** @param list<string> $abilities */
function deploysToken(?User $user = null, array $abilities = ['deploys:read', 'deploys:write'], ?int $clientId = null): string
{
    return app(CreateApiToken::class)($user ?? User::factory()->owner()->create(), 'ci', $abilities, $clientId);
}

/** An uptime check whose site alerts on the first failed minute and recovers on the first good one: only a deploy delays it. */
function deploysUptime(string $url = 'https://shop.example.test', array $site = []): Check
{
    $site = Site::factory()->create(['url' => $url, 'alert_after_minutes' => 1, 'alert_recovery_checks' => 1,
        'alert_confirms_other_checks' => false, 'alert_reminders' => AlertReminders::Standard, ...$site]);

    return Check::factory()->for($site)->create(['type' => CheckKey::Uptime, 'failure_threshold' => 1]);
}

/** One uptime run ending now, then a dispatcher pass. */
function deploysRun(Check $check, RunResult $result): void
{
    $curl = array_fill_keys(['namelookup_time', 'connect_time', 'appconnect_time', 'starttransfer_time', 'pretransfer_time', 'redirect_time', 'total_time', 'header_size', 'size_download', 'speed_download'], null);
    $outcome = new CheckOutcome($result, $result === RunResult::Failed ? 'uptime.status' : 'uptime.succeeded', [],
        new UptimeMetrics($result === RunResult::Failed ? 503 : 200, null, null, null, null, 0.1, $curl, now()->toIso8601String()));
    $context = ClaimedRun::start($check, CarbonImmutable::now('UTC')->subSecond());
    app(ResultRecorder::class)->record(new RecordableRun($check->id, $context->claimToken, $context->startedAt, CarbonImmutable::now('UTC'), $outcome));
    dispatchNotifications();
}

/** @return list<array<string, mixed>> the alert webhook bodies sent so far */
function deploysAlerts(): array
{
    return Http::recorded()->map(static fn (array $pair): array => $pair[0] instanceof HttpRequest ? json_decode($pair[0]->body(), true, flags: JSON_THROW_ON_ERROR) : [])->values()->all();
}

it('takes the grace from the call, else the p90 of the site\'s measured deploys, else the site\'s Deploy grace', function (): void {
    deploysUptime(site: ['deploy_grace_minutes' => 12]);
    $token = deploysToken();
    $start = static fn (array $body = []): array => deploysApi('POST', '/api/deploys', $token, ['site' => 'shop.example.test', 'ref' => 'a1b2c3', ...$body])->assertCreated()->json();

    // Nothing measured yet, then only one deploy measured: the site's Deploy grace.
    $first = $start();
    expect($first['grace_minutes'])->toBe(12)->and($first['grace_until'])->toBe('2026-12-14T10:12:00+00:00');
    $this->travel(3)->minutes();
    deploysApi('POST', "/api/deploys/{$first['id']}/finish", $token)->assertOk();
    $second = $start();
    expect($second['grace_minutes'])->toBe(12);
    $this->travel(7)->minutes();
    deploysApi('POST', "/api/deploys/{$second['id']}/finish", $token)->assertOk();

    // Two measured deploys of 3 and 7 minutes: their 90th percentile is the longer one.
    expect($start()['grace_minutes'])->toBe(7)
        ->and($start(['grace_minutes' => 9])['grace_minutes'])->toBe(9);
});

it('caps the measured grace at the longest one a call may set', function (): void {
    $site = deploysUptime()->site;
    // Two deploys finished half a day late, as an abandoned deploy script leaves them.
    foreach ([2, 1] as $daysAgo) {
        DB::table('deploys')->insert(['site_id' => $site->id, 'started_at' => now()->subDays($daysAgo), 'finished_at' => now()->subDays($daysAgo)->addHours(12),
            'grace_until' => now()->subDays($daysAgo)->addHours(4)]);
    }

    expect(deploysApi('POST', '/api/deploys', deploysToken(), ['site' => $site->id])->assertCreated()->json('grace_minutes'))->toBe(StartDeploy::MaxGraceMinutes);
});

it('ends the grace a minute after the finish, never later than its maximum, and takes a repeated finish as a no-op', function (): void {
    deploysUptime();
    $token = deploysToken();
    $deploy = deploysApi('POST', '/api/deploys', $token, ['site' => 'shop.example.test', 'grace_minutes' => 10])->assertCreated()->json();
    $this->travel(2)->minutes();

    $finished = deploysApi('POST', "/api/deploys/{$deploy['id']}/finish", $token)->assertOk()->json();
    expect($finished)->toMatchArray(['finished_at' => '2026-12-14T10:02:00+00:00', 'grace_until' => '2026-12-14T10:03:00+00:00']);
    $this->travel(1)->minutes();
    expect(deploysApi('POST', "/api/deploys/{$deploy['id']}/finish", $token)->assertOk()->json())->toBe($finished);

    // A script without the ID finishes the newest deploy of the site; a late finish keeps the maximum.
    $short = deploysApi('POST', '/api/deploys', $token, ['site' => 'shop.example.test', 'grace_minutes' => 1])->assertCreated()->json();
    $this->travel(5)->minutes();
    expect(deploysApi('POST', '/api/deploys/latest/finish?site=shop.example.test', $token)->assertOk()->json())
        ->toMatchArray(['id' => $short['id'], 'finished_at' => '2026-12-14T10:08:00+00:00', 'grace_until' => '2026-12-14T10:04:00+00:00'])
        ->and(deploysApi('GET', '/api/deploys?site=shop.example.test', $token)->assertOk()->json('data.*.id'))->toBe([$short['id'], $deploy['id']]);

    // A clock that stepped back after the start: the finish and the grace never end before the start.
    $skewed = deploysApi('POST', '/api/deploys', $token, ['site' => 'shop.example.test', 'grace_minutes' => 10])->assertCreated()->json();
    $this->travel(-3)->minutes();
    expect(deploysApi('POST', "/api/deploys/{$skewed['id']}/finish", $token)->assertOk()->json())
        ->toMatchArray(['finished_at' => $skewed['started_at'], 'grace_until' => '2026-12-14T10:09:00+00:00', 'grace_minutes' => 1]);
});

it('holds a deploying site\'s alert until the grace ends, then sends it with the real start of the problem', function (): void {
    $check = deploysUptime();
    deploysApi('POST', '/api/deploys', deploysToken(), ['site' => $check->site_id, 'grace_minutes' => 5])->assertCreated();
    foreach (range(1, 4) as $minute) {
        $this->travelTo(CarbonImmutable::parse('2026-12-14T10:00:00Z')->addMinutes($minute));
        deploysRun($check, RunResult::Failed);
    }
    Http::assertNothingSent();
    // Held at the send, looked at again each minute; the delivery keeps its own facts.
    expect(Delivery::query()->sole()->only(['state', 'last_reason']))->toEqual(['state' => DeliveryState::Pending, 'last_reason' => 'deferred_by_deploy'])
        ->and(Delivery::query()->sole()->next_attempt_at->toIso8601String())->toBe('2026-12-14T10:05:00+00:00');
    $firstFailure = Incident::query()->sole()->first_failure_at;
    expect($firstFailure->lessThanOrEqualTo(CarbonImmutable::parse('2026-12-14T10:01:00Z')))->toBeTrue();

    // No finish came: the grace's maximum ends the hold.
    $this->travelTo(CarbonImmutable::parse('2026-12-14T10:05:00Z'));
    deploysRun($check, RunResult::Failed);

    $alerts = deploysAlerts();
    expect($alerts)->toHaveCount(1)
        ->and($alerts[0]['cause'])->toBe('failed')
        ->and(CarbonImmutable::parse($alerts[0]['since'])->equalTo($firstFailure))->toBeTrue();
});

it('sends nothing for a problem that is gone when the grace ends', function (): void {
    $check = deploysUptime();
    deploysApi('POST', '/api/deploys', deploysToken(), ['site' => 'shop.example.test', 'grace_minutes' => 5])->assertCreated();
    $this->travel(1)->minutes();
    deploysRun($check, RunResult::Failed);
    $this->travel(1)->minutes();
    deploysRun($check, RunResult::Succeeded);

    $this->travelTo(CarbonImmutable::parse('2026-12-14T10:06:00Z'));
    dispatchNotifications();

    Http::assertNothingSent();
    expect(Incident::query()->sole()->resolved_at)->not->toBeNull();
});

it('sends a held alert once the finish has ended the grace early', function (): void {
    $check = deploysUptime();
    $token = deploysToken();
    $deploy = deploysApi('POST', '/api/deploys', $token, ['site' => 'shop.example.test', 'grace_minutes' => 30])->assertCreated()->json();
    $this->travel(1)->minutes();
    deploysRun($check, RunResult::Failed);
    $this->travel(1)->minutes();
    deploysApi('POST', "/api/deploys/{$deploy['id']}/finish", $token)->assertOk();
    deploysRun($check, RunResult::Failed);
    Http::assertNothingSent();

    $this->travel(1)->minutes();
    deploysRun($check, RunResult::Failed);

    Http::assertSentCount(1);
});

it('sends nothing when an early finish ends the grace before the alert delay and the problem is gone before that delay', function (): void {
    // Alerts after 5 failed minutes: the opener is due 4 minutes after the first failure.
    $check = deploysUptime(site: ['alert_after_minutes' => 5]);
    $token = deploysToken();
    $deploy = deploysApi('POST', '/api/deploys', $token, ['site' => 'shop.example.test', 'grace_minutes' => 15])->assertCreated()->json();
    $this->travel(1)->minutes();
    deploysRun($check, RunResult::Failed);
    $this->travel(1)->minutes();
    deploysRun($check, RunResult::Failed);
    deploysApi('POST', "/api/deploys/{$deploy['id']}/finish", $token)->assertOk();
    $this->travel(1)->minutes();
    deploysRun($check, RunResult::Succeeded);

    foreach (range(4, 8) as $minute) {
        $this->travelTo(CarbonImmutable::parse('2026-12-14T10:00:00Z')->addMinutes($minute));
        deploysRun($check, RunResult::Succeeded);
    }

    Http::assertNothingSent();
    expect(Incident::query()->sole()->resolved_at)->not->toBeNull();
});

it('releases an alert held by overlapping deploys within a minute once both have finished', function (): void {
    $check = deploysUptime();
    $token = deploysToken();
    $first = deploysApi('POST', '/api/deploys', $token, ['site' => 'shop.example.test', 'grace_minutes' => 15])->assertCreated()->json();
    $at = static fn (int $minute): CarbonImmutable => CarbonImmutable::parse('2026-12-14T10:00:00Z')->addMinutes($minute);
    foreach (range(2, 7) as $minute) {
        $this->travelTo($at($minute));
        if ($minute === 5) {
            $second = deploysApi('POST', '/api/deploys', $token, ['site' => 'shop.example.test', 'grace_minutes' => 20])->assertCreated()->json();
        }
        if ($minute === 6) {
            deploysApi('POST', "/api/deploys/{$first['id']}/finish", $token)->assertOk();
        }
        if ($minute === 7) {
            deploysApi('POST', "/api/deploys/{$second['id']}/finish", $token)->assertOk();
        }
        deploysRun($check, RunResult::Failed);
    }
    Http::assertNothingSent();

    // The second finish at 10:07 ends the last grace at 10:08: the next look sends it.
    $this->travelTo($at(8));
    deploysRun($check, RunResult::Failed);

    Http::assertSentCount(1);
    expect(Delivery::query()->sole()->last_reason)->not->toBe('deferred_by_deploy');
});

it('never holds a recovery', function (): void {
    $check = deploysUptime();
    $this->travel(1)->minutes();
    deploysRun($check, RunResult::Failed);
    Http::assertSentCount(1);
    deploysApi('POST', '/api/deploys', deploysToken(), ['site' => 'shop.example.test', 'grace_minutes' => 30])->assertCreated();

    $this->travel(1)->minutes();
    deploysRun($check, RunResult::Succeeded);

    expect(collect(deploysAlerts())->pluck('severity')->all())->toBe(['down', 'recovered']);
});

it('never holds the alerts of another site', function (): void {
    deploysUptime();
    $other = deploysUptime('https://blog.example.test');
    deploysApi('POST', '/api/deploys', deploysToken(), ['site' => 'shop.example.test', 'grace_minutes' => 30])->assertCreated();
    $this->travel(1)->minutes();

    deploysRun($other, RunResult::Failed);

    expect(deploysAlerts())->toHaveCount(1)->and(deploysAlerts()[0]['site_id'])->toBe($other->site_id);
});

it('resolves the site within the token\'s reach and lets only Owners and Admins report deploys', function (): void {
    $shop = deploysUptime()->site;
    $hidden = deploysUptime('https://hidden.example.test')->site;
    deploysUptime('https://twin.example.test/a');
    deploysUptime('https://twin.example.test/b');
    $owner = User::factory()->owner()->create();
    $limited = deploysToken($owner, clientId: $shop->client_id);
    $full = deploysToken($owner);
    $foreign = deploysApi('POST', '/api/deploys', $full, ['site' => $hidden->id])->assertCreated()->json('id');

    deploysApi('POST', '/api/deploys', $limited, ['site' => $shop->id])->assertCreated();
    deploysApi('POST', '/api/deploys', $limited, ['site' => 'HIDDEN.example.test'])->assertUnprocessable()->assertJsonValidationErrors(['site' => 'No site you can see']);
    deploysApi('POST', '/api/deploys', $limited, ['site' => $hidden->id])->assertUnprocessable();
    deploysApi('POST', "/api/deploys/{$foreign}/finish", $limited)->assertNotFound();
    deploysApi('GET', '/api/deploys?site='.$hidden->id, $limited)->assertUnprocessable();
    deploysApi('POST', '/api/deploys', $full, ['site' => 'twin.example.test'])->assertUnprocessable()->assertJsonValidationErrors(['site' => 'Several sites']);
    deploysApi('POST', '/api/deploys', deploysToken($owner, ['deploys:read']), ['site' => $shop->id])->assertForbidden();
    expect(DB::table('deploys')->count())->toBe(2)
        ->and(fn (): string => deploysToken(User::factory()->member()->create(), ['deploys:write']))->toThrow(ValidationException::class);
});

it('saves the site\'s Deploy grace in Site settings while deploys are on', function (): void {
    $site = deploysUptime()->site;

    $this->actingAs(User::factory()->owner()->create())->get("/sites/{$site->id}/settings")->assertOk()
        ->assertInertia(fn ($page) => $page->where('deploy_grace_minutes', 5));
    $this->patch("/sites/{$site->id}", ['deploy_grace_minutes' => 8])->assertRedirect()->assertSessionHasNoErrors();

    expect($site->refresh()->deploy_grace_minutes)->toBe(8);
});

it('marks deploys on the response-time chart and in the incident timeline', function (): void {
    $check = deploysUptime();
    deploysApi('POST', '/api/deploys', deploysToken(), ['site' => 'shop.example.test', 'ref' => 'a1b2c3', 'message' => 'Release 2.4', 'grace_minutes' => 1])->assertCreated();
    $this->travel(2)->minutes();
    deploysRun($check, RunResult::Failed);
    $incident = Incident::query()->sole();
    $this->travel(30)->seconds();

    $props = $this->actingAs(User::factory()->owner()->create())->get("/sites/{$check->site_id}/checks/{$check->id}?incident={$incident->id}")->assertOk()->inertiaProps();

    $marker = ['site_id' => $check->site_id, 'site_name' => $check->site->displayName(), 'started_at' => '2026-12-14T10:00:00+00:00', 'finished_at' => null,
        'ref' => 'a1b2c3', 'message' => 'Release 2.4'];
    expect($props['response_time']['deploys'])->toHaveCount(1)->and($props['response_time']['deploys'][0])->toMatchArray($marker)
        ->and(collect($props['incident_block']['timeline'])->pluck('deploy')->filter()->values()->all())->toHaveCount(1)
        ->and($props['incident_block']['timeline'][0]['deploy'])->toMatchArray($marker);
});

it('answers 404 and holds, shows and offers nothing while deploys are off', function (): void {
    $check = deploysUptime();
    $owner = User::factory()->owner()->create();
    $token = deploysToken($owner);
    deploysApi('POST', '/api/deploys', $token, ['site' => 'shop.example.test', 'grace_minutes' => 30])->assertCreated();
    deploysSwitch(false);

    deploysApi('POST', '/api/deploys', $token, ['site' => 'shop.example.test'], validate: false)->assertNotFound();
    deploysApi('GET', '/api/deploys?site=shop.example.test', $token, validate: false)->assertNotFound();
    deploysApi('POST', '/api/deploys/latest/finish?site=shop.example.test', $token, validate: false)->assertNotFound();
    $document = (string) app(HttpKernel::class)->handle(Request::create('/api/openapi.json'))->getContent();
    $served = json_decode($document, true, flags: JSON_THROW_ON_ERROR);
    // Not even in the token notes or the Owners-and-Admins sentence.
    expect($served['paths'])->not->toHaveKey('/deploys')->and(array_column($served['tags'], 'name'))->not->toContain('Deploys')
        ->and($document)->not->toContain('deploys:');

    // A deploy recorded while on holds nothing now.
    $this->travel(1)->minutes();
    deploysRun($check, RunResult::Failed);
    Http::assertSentCount(1);
    $this->travel(30)->seconds();

    $this->actingAs($owner)->get("/sites/{$check->site_id}/settings")->assertOk()->assertInertia(fn ($page) => $page->where('deploy_grace_minutes', null));
    $this->patch("/sites/{$check->site_id}", ['deploy_grace_minutes' => 8])->assertSessionHasErrors('deploy_grace_minutes');
    expect($this->get("/sites/{$check->site_id}/checks/{$check->id}")->assertOk()->inertiaProps('response_time.deploys'))->toBe([])
        ->and($this->getJson('/settings/api-tokens/data')->assertOk()->json('abilities'))->not->toContain('deploys:write');
});

it('records how a deploy ended: the finish\'s status, or not finished once a deploy that expects a finish passed its grace without one', function (): void {
    deploysUptime();
    $token = deploysToken();
    $start = static fn (array $body): array => deploysApi('POST', '/api/deploys', $token, ['site' => 'shop.example.test', 'grace_minutes' => 5, ...$body])->assertCreated()->json();
    $failed = $start(['expects_finish' => true]);
    expect($failed)->toMatchArray(['expects_finish' => true, 'status' => null, 'end_source' => null]);
    $this->travel(1)->minutes();

    deploysApi('POST', "/api/deploys/{$failed['id']}/finish", $token, ['status' => 'failed'])->assertOk()->assertJson(['status' => 'failed', 'end_source' => 'finish']);
    // The first finish counts; a repeat with another status changes nothing, an unknown one is refused.
    deploysApi('POST', "/api/deploys/{$failed['id']}/finish", $token, ['status' => 'succeeded'])->assertOk()->assertJson(['status' => 'failed']);
    deploysApi('POST', '/api/deploys/latest/finish?site=shop.example.test', $token, ['status' => 'broken'])->assertUnprocessable()->assertJsonValidationErrors('status');
    $unfinished = $start(['expects_finish' => true]);
    $startOnly = $start([]);
    $statuses = static fn (): array => collect(deploysApi('GET', '/api/deploys?site=shop.example.test', $token)->assertOk()->json('data'))->pluck('status', 'id')->all();

    $this->travel(4)->minutes();
    expect($statuses())->toBe([$startOnly['id'] => null, $unfinished['id'] => null, $failed['id'] => 'failed']);
    $this->travel(2)->minutes();
    expect($statuses())->toBe([$startOnly['id'] => null, $unfinished['id'] => 'not_finished', $failed['id'] => 'failed']);
});

it('ends a start-only deploy at the first passing uptime run after a failed one, and leaves the end unknown when the site never failed', function (): void {
    $check = deploysUptime();
    $token = deploysToken();
    $deploy = deploysApi('POST', '/api/deploys', $token, ['site' => 'shop.example.test', 'grace_minutes' => 10])->assertCreated()->json();
    $at = static fn (int $minute): CarbonImmutable => CarbonImmutable::parse('2026-12-14T10:00:00Z')->addMinutes($minute);
    foreach ([1 => RunResult::Succeeded, 2 => RunResult::Failed, 3 => RunResult::Failed, 4 => RunResult::Succeeded, 5 => RunResult::Succeeded] as $minute => $result) {
        $this->travelTo($at($minute));
        deploysRun($check, $result);
    }
    $read = static fn (int $id): array => collect(deploysApi('GET', '/api/deploys?site=shop.example.test', $token)->assertOk()->json('data'))->firstWhere('id', $id);

    // Ended by the run at 10:04: the hold ends a minute later, as after a finish; a start-only deploy has no status.
    expect($read($deploy['id']))->toMatchArray(['finished_at' => '2026-12-14T10:04:00+00:00', 'end_source' => 'heuristic', 'status' => null,
        'grace_until' => '2026-12-14T10:05:00+00:00']);
    // A finish replaces the end the checks found, but never extends the hold that end shortened.
    $this->travelTo($at(6));
    deploysApi('POST', "/api/deploys/{$deploy['id']}/finish", $token)->assertOk()->assertJson(['finished_at' => '2026-12-14T10:06:00+00:00',
        'end_source' => 'finish', 'status' => 'succeeded', 'grace_until' => '2026-12-14T10:05:00+00:00']);

    $quiet = deploysApi('POST', '/api/deploys', $token, ['site' => 'shop.example.test', 'grace_minutes' => 5])->assertCreated()->json();
    foreach ([7, 9, 20] as $minute) {
        $this->travelTo($at($minute));
        deploysRun($check, RunResult::Succeeded);
    }
    expect($read($quiet['id']))->toMatchArray(['finished_at' => null, 'end_source' => null, 'status' => null]);
});

it('names the deploy an incident started during or shortly after, in the incident and in its alerts', function (): void {
    $check = deploysUptime();
    $other = deploysUptime('https://blog.example.test');
    deploysApi('POST', '/api/deploys', deploysToken(), ['site' => 'shop.example.test', 'ref' => 'a1b2c3', 'grace_minutes' => 1])->assertCreated();
    $this->travel(3)->minutes();
    deploysRun($check, RunResult::Failed);
    deploysRun($other, RunResult::Failed);

    $alerts = collect(deploysAlerts())->keyBy('site_id');
    expect($alerts[$check->site_id]['summary'])->toContain('Started 3 min after deploy a1b2c3 began.')
        ->and($alerts[$other->site_id]['summary'])->not->toContain('deploy');
    $owner = User::factory()->owner()->create();
    $this->travel(30)->seconds();
    $block = fn (Check $check): mixed => $this->actingAs($owner)->get("/sites/{$check->site_id}/checks/{$check->id}")->assertOk()->inertiaProps('incident_block.deploy_attribution');
    expect($block($check))->toMatchArray(['ref' => 'a1b2c3', 'minutes' => 3])
        ->and($block($other))->toBeNull();

    // Its recovery names no deploy. More than 15 minutes after the deploy ended, a new incident is not attributed.
    $this->travel(1)->minutes();
    deploysRun($check, RunResult::Succeeded);
    $recovery = collect(deploysAlerts())->last();
    expect($recovery['severity'])->toBe('recovered')->and($recovery['summary'])->not->toContain('deploy');
    $this->travel(16)->minutes();
    deploysRun($check, RunResult::Failed);
    $this->travel(30)->seconds();
    expect($block($check))->toBeNull();
});

it('shows the last deploy and the 30-day cadence only for sites that report deploys, and nothing while deploys are off', function (): void {
    $shop = deploysUptime()->site;
    $blog = deploysUptime('https://blog.example.test')->site;
    DB::table('deploys')->insert(['site_id' => $shop->id, 'started_at' => now()->subDays(40), 'grace_until' => now()->subDays(40)->addMinutes(5)]);
    $token = deploysToken();
    $deploy = deploysApi('POST', '/api/deploys', $token, ['site' => 'shop.example.test', 'ref' => 'a1b2c3', 'expects_finish' => true])->assertCreated()->json();
    $this->travel(2)->minutes();
    deploysApi('POST', "/api/deploys/{$deploy['id']}/finish", $token, ['status' => 'failed'])->assertOk();
    $owner = User::factory()->owner()->create();
    $this->actingAs($owner);

    expect($this->get("/sites/{$shop->id}")->assertOk()->inertiaProps('last_deploy'))->toMatchArray(['ref' => 'a1b2c3', 'status' => 'failed', 'end_source' => 'finish'])
        ->and($this->get("/sites/{$blog->id}")->assertOk()->inertiaProps('last_deploy'))->toBeNull()
        ->and($this->get('/sites')->assertOk()->inertiaProps('site_deploys'))->toBe([['site_id' => $shop->id, 'count' => 1]]);
    // The drift gate (scripts/check-openapi.php) holds these fields to the MonitorResource schema.
    $monitor = static fn (array $abilities): array => deploysApi('GET', "/api/monitors/{$shop->id}", deploysToken($owner, ['monitors:read', ...$abilities]), validate: false)->assertOk()->json();
    expect($monitor(['deploys:read']))->toMatchArray(['deploys_30d' => 1])->and($monitor(['deploys:read'])['last_deploy'])->toMatchArray(['id' => $deploy['id'], 'status' => 'failed'])
        ->and($monitor([]))->not->toHaveKeys(['last_deploy', 'deploys_30d'])
        ->and(deploysApi('GET', "/api/monitors/{$blog->id}", deploysToken($owner, ['monitors:read', 'deploys:read']), validate: false)->assertOk()->json())
        ->toMatchArray(['last_deploy' => null, 'deploys_30d' => 0]);

    deploysSwitch(false);
    $this->actingAs($owner);
    expect($this->get("/sites/{$shop->id}")->assertOk()->inertiaProps('last_deploy'))->toBeNull()
        ->and($this->get('/sites')->assertOk()->inertiaProps('site_deploys'))->toBe([])
        ->and(deploysApi('GET', "/api/monitors/{$shop->id}", deploysToken($owner, ['monitors:read']), validate: false)->assertOk()->json())->not->toHaveKeys(['last_deploy', 'deploys_30d']);
});

/** Routes every channel's Deploys cell, as an Owner who keeps the default does. */
function deploysAlertsRouted(): void
{
    DB::table('notification_preferences')->where('category', NotificationCategory::Deploys->value)->update(['mode' => 'immediate']);
}

/** The site's state on the Sites list (its status filter), and the deploy its Needs attention leads with. */
function deploysSiteAttention(User $viewer, Site $site): array
{
    test()->actingAs($viewer);
    $failed = collect(test()->get('/sites?filter[state]=failed')->assertOk()->inertiaProps('sites'))->pluck('id')->all();
    $warning = collect(test()->get('/sites?filter[state]=warning')->assertOk()->inertiaProps('sites'))->pluck('id')->all();

    return ['state' => app(SiteState::class)->derive($site)->value, 'failed_filter' => in_array($site->id, $failed, true),
        'warning_filter' => in_array($site->id, $warning, true), 'deploy' => test()->get("/sites/{$site->id}")->assertOk()->inertiaProps('site.deploy_attention.status')];
}

it('makes a failed deploy a Failed site until a later deploy succeeds, alerting both in the Deploys category even while another deploy holds the site', function (): void {
    $check = deploysUptime();
    $site = $check->site;
    $owner = User::factory()->owner()->create();
    $token = deploysToken($owner);
    deploysAlertsRouted();
    deploysRun($check, RunResult::Succeeded);
    expect(deploysSiteAttention($owner, $site))->toMatchArray(['state' => 'ok', 'deploy' => null]);

    // A deploy in progress holds the site's alerts, but never the alert of another deploy's failure.
    deploysApi('POST', '/api/deploys', $token, ['site' => $site->id, 'grace_minutes' => 30])->assertCreated();
    $failed = deploysApi('POST', '/api/deploys', $token, ['site' => $site->id, 'ref' => 'a1b2c3', 'expects_finish' => true])->assertCreated()->json();
    $this->travel(1)->minutes();
    deploysApi('POST', "/api/deploys/{$failed['id']}/finish", $token, ['status' => 'failed'])->assertOk();
    dispatchNotifications();

    expect(deploysSiteAttention($owner, $site))->toMatchArray(['state' => 'failed', 'failed_filter' => true, 'deploy' => 'failed'])
        ->and(collect(deploysAlerts())->map(fn (array $alert): array => [$alert['severity'], $alert['title']])->all())
        ->toBe([['down', $site->displayName().': deploy a1b2c3 failed']]);

    // Only a deploy that succeeds afterwards clears it, with one recovery.
    $next = deploysApi('POST', '/api/deploys', $token, ['site' => $site->id, 'ref' => 'd4e5f6', 'expects_finish' => true])->assertCreated()->json();
    expect(deploysSiteAttention($owner, $site)['state'])->toBe('failed');
    deploysApi('POST', "/api/deploys/{$next['id']}/finish", $token)->assertOk();
    dispatchNotifications();
    app(RecordDeployAlerts::class)->sweep();
    dispatchNotifications();

    expect(deploysSiteAttention($owner, $site))->toMatchArray(['state' => 'ok', 'failed_filter' => false, 'deploy' => null])
        ->and(collect(deploysAlerts())->pluck('title')->all())->toBe([$site->displayName().': deploy a1b2c3 failed', $site->displayName().': deploy succeeded again'])
        ->and(collect(deploysAlerts())->pluck('summary')->last())->toContain('Deploy d4e5f6 ended without a failure');
    // The Deploys row of the routing grid exists only while deploys are on.
    $grid = fn (): array => collect($this->actingAs($owner)->get('/settings/alerts')->assertOk()->inertiaProps('own.grid'))->pluck('category')->all();
    expect($grid())->toContain('deploys');
    deploysSwitch(false);
    expect($grid())->not->toContain('deploys');
});

it('shows a deploy that never finished as a Warning without an alert, and lets a start-only deploy clear a failure once its grace passes', function (): void {
    $check = deploysUptime();
    $site = $check->site;
    $owner = User::factory()->owner()->create();
    $token = deploysToken($owner);
    deploysAlertsRouted();
    deploysRun($check, RunResult::Succeeded);
    $failed = deploysApi('POST', '/api/deploys', $token, ['site' => $site->id, 'expects_finish' => true])->assertCreated()->json();
    deploysApi('POST', "/api/deploys/{$failed['id']}/finish", $token, ['status' => 'failed'])->assertOk();
    deploysApi('POST', '/api/deploys', $token, ['site' => $site->id, 'expects_finish' => true, 'grace_minutes' => 1])->assertCreated();
    $this->travel(2)->minutes();
    app(RecordDeployAlerts::class)->sweep();
    dispatchNotifications();

    expect(deploysSiteAttention($owner, $site))->toMatchArray(['state' => 'warning', 'warning_filter' => true, 'deploy' => 'not_finished'])
        ->and(collect(deploysAlerts())->pluck('title')->all())->toBe([$site->displayName().': a deploy failed']);

    deploysApi('POST', '/api/deploys', $token, ['site' => $site->id, 'grace_minutes' => 2])->assertCreated();
    $this->travel(1)->minutes();
    expect(app(RecordDeployAlerts::class)->sweep())->toBe(0);
    $this->travel(1)->minutes();
    expect(app(RecordDeployAlerts::class)->sweep())->toBe(1);
    dispatchNotifications();

    expect(deploysSiteAttention($owner, $site))->toMatchArray(['state' => 'ok', 'deploy' => null])
        ->and(collect(deploysAlerts())->pluck('severity')->all())->toBe(['down', 'recovered']);
});

it('never makes a failed deploy a site problem while deploys are off', function (): void {
    $check = deploysUptime();
    $owner = User::factory()->owner()->create();
    deploysRun($check, RunResult::Succeeded);
    DB::table('deploys')->insert(['site_id' => $check->site_id, 'started_at' => now()->subMinutes(5), 'finished_at' => now()->subMinutes(4),
        'grace_until' => now()->subMinutes(3), 'status' => 'failed', 'end_source' => 'finish', 'expects_finish' => true]);
    deploysSwitch(false);

    expect(deploysSiteAttention($owner, $check->site))->toMatchArray(['state' => 'ok', 'failed_filter' => false, 'deploy' => null])
        ->and(app(RecordDeployAlerts::class)->sweep())->toBe(0);
});

it('wakes the decide run for a failed deploy and for its recovery, and hands both deliveries off', function (): void {
    $check = deploysUptime();
    $token = deploysToken();
    deploysAlertsRouted();
    $handOff = new RecordingDeliveryHandOff;
    app()->instance(DeliveryHandOff::class, $handOff);

    $failed = deploysApi('POST', '/api/deploys', $token, ['site' => $check->site_id, 'expects_finish' => true])->assertCreated()->json();
    deploysApi('POST', "/api/deploys/{$failed['id']}/finish", $token, ['status' => 'failed'])->assertOk();
    expect($handOff->wakes)->toBe(1);
    dispatchNotifications();
    $next = deploysApi('POST', '/api/deploys', $token, ['site' => $check->site_id, 'expects_finish' => true])->assertCreated()->json();
    deploysApi('POST', "/api/deploys/{$next['id']}/finish", $token)->assertOk();
    expect($handOff->wakes)->toBe(2);
    dispatchNotifications();

    $types = Delivery::query()->whereIn('id', $handOff->handedOff)->with('event')->orderBy('id')->get()->map(fn (Delivery $delivery): string => $delivery->event->type)->unique()->values()->all();
    expect($types)->toBe(['deploy.failed', 'deploy.recovered']);
});

it('sorts every listed site by its deploys of the last 30 days, sites without one last, and falls back while the column is gone', function (): void {
    $shop = deploysUptime()->site;
    $blog = deploysUptime('https://blog.example.test')->site;
    $news = deploysUptime('https://news.example.test')->site;
    $deploy = static fn (Site $site, int $daysAgo) => DB::table('deploys')->insert(['site_id' => $site->id, 'started_at' => now()->subDays($daysAgo),
        'grace_until' => now()->subDays($daysAgo)->addMinutes(5), 'finished_at' => now()->subDays($daysAgo)->addMinute(), 'status' => 'succeeded', 'end_source' => 'finish']);
    foreach ([1, 2, 3, 40, 41] as $daysAgo) {
        $deploy($shop, $daysAgo);
    }
    $deploy($blog, 4);
    // Older than 30 days only: no value, like a site that never deployed.
    $deploy($news, 35);
    $owner = User::factory()->owner()->create();
    $this->actingAs($owner);
    $names = [$shop->id => 'shop', $blog->id => 'blog', $news->id => 'news'];
    $read = function (string $query) use ($names): array {
        $props = $this->get('/sites?'.$query)->assertOk()->inertiaProps();

        return [$props['sort'], array_map(static fn (array $site): string => $names[$site['id']], $props['sites'])];
    };
    // `deploys` lists the most deploys first, as its header first sorts; `-deploys` the fewest.
    expect($read('sort=deploys'))->toBe(['deploys', ['shop', 'blog', 'news']])
        ->and($read('sort=-deploys'))->toBe(['-deploys', ['blog', 'shop', 'news']]);

    // Without the column the order is the default one: no listed site deployed lately, or deploys are off.
    $default = $read('sort=status')[1];
    expect($read('sort=deploys&filter[search]=news'))->toBe(['status', ['news']]);
    deploysSwitch(false);
    $this->actingAs($owner);
    expect($read('sort=-deploys'))->toBe(['status', $default]);
});
