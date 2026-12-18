<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Actions\EmitNotificationDigests;
use Heptapod\Actions\RotateCanaryMailSecret;
use Heptapod\Addons\MailDelivery\DatabaseMailCanaryInbox;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\CheckResult;
use Heptapod\Contracts\MailCanaryInbox;
use Heptapod\Enums\NotificationCategory;
use Heptapod\Enums\NotificationMode;
use Heptapod\Enums\SiteStatus;
use Heptapod\Incidents\SiteState;
use Heptapod\Models\Check;
use Heptapod\Models\Delivery;
use Heptapod\Models\Event;
use Heptapod\Models\NotificationDestination;
use Heptapod\Models\Site;
use Heptapod\Models\User;
use Heptapod\Settings\CanaryMailRelaySecret;
use Heptapod\Settings\InstanceSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Spatie\LaravelSettings\SettingsRepositories\SettingsRepository;

require_once __DIR__.'/../Support/NotificationChannels.php';

const CanarySecret = 'hpm_test-relay-secret';

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-29T10:00:00Z'));
    $settings = app(InstanceSettings::class);
    $settings->canary_mail_address = 'canary@example.com';
    $settings->save();
    app(CanaryMailRelaySecret::class)->replace(CanarySecret);
});

/** @param array<string, mixed> $config */
function mailDeliveryCheck(array $config = []): Check
{
    return Check::factory()->create(['type' => CheckKey::MailDelivery,
        'config' => app(CheckRegistry::class)->definition(CheckKey::MailDelivery)->configSchema->validateConfig($config)]);
}

function inboxToken(Check $check): string
{
    return app(DatabaseMailCanaryInbox::class)->inbox($check->id)->token;
}

/**
 * The relay's report as the example Cloudflare worker builds it.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function canaryReport(Check $check, array $overrides = []): array
{
    return ['recipient' => 'canary+'.inboxToken($check).'@example.com', 'received_at' => '2026-11-29T10:00:00.000Z',
        'from' => 'bounce@client.example', 'date' => '2026-11-29T10:59:18+01:00', 'message_id' => '<canary-20261129@client.example>',
        'spf' => 'pass', 'dkim' => 'pass', 'dmarc' => 'pass', ...$overrides];
}

/**
 * The domain keys the relay reports since its second version.
 *
 * @param  list<array{0: string|null, 1: string}>  $dkim  [signing domain, verdict] per signature.
 * @return array<string, mixed>
 */
function reportedDomains(?string $spf, array $dkim, ?string $from, ?string $policy): array
{
    return ['spf_domain' => $spf, 'from_domain' => $from, 'dmarc_policy' => $policy,
        'dkim_domains' => array_map(static fn (array $signature): array => ['domain' => $signature[0], 'verdict' => $signature[1]], $dkim)];
}

/** @param array<string, string> $headers */
function postCanary(string $body, array $headers = []): TestResponse
{
    $server = [];
    foreach (['Content-Type' => 'application/json', 'Accept' => 'application/json', 'Authorization' => 'Bearer '.CanarySecret, ...$headers] as $name => $value) {
        $server[($name === 'Content-Type' ? '' : 'HTTP_').strtoupper(str_replace('-', '_', $name))] = $value;
    }

    return test()->call('POST', route('mail.canary'), server: $server, content: $body);
}

/** @param array<string, mixed> $report */
function postReport(array $report): TestResponse
{
    return postCanary(json_encode($report, JSON_THROW_ON_ERROR));
}

function withoutCanaryAddress(): void
{
    $settings = app(InstanceSettings::class);
    $settings->canary_mail_address = null;
    $settings->save();
}

it('records a reported canary and keeps only its facts', function (): void {
    $check = mailDeliveryCheck();

    postReport(canaryReport($check))->assertNoContent()->assertHeader('Cache-Control', 'no-store, private');

    $inbox = app(DatabaseMailCanaryInbox::class)->inbox($check->id);
    // jsonb keeps no key order.
    expect($inbox->lastMailAt?->toIso8601String())->toBe('2026-11-29T10:00:00+00:00')
        ->and($inbox->lastMail?->toArray())->toEqual(['received_at' => '2026-11-29T10:00:00.000000+00:00', 'sent_at' => '2026-11-29T09:59:18+00:00',
            'from' => 'bounce@client.example', 'message_id' => '<canary-20261129@client.example>', 'delay_seconds' => 42,
            'spf' => 'pass', 'dkim' => 'pass', 'dmarc' => 'pass',
            // A relay of the first version reports no domains.
            'spf_domain' => null, 'dkim_domains' => null, 'from_domain' => null, 'dmarc_policy' => null]);
});

it('ignores a report whose arrival is not newer than the stored one', function (): void {
    $check = mailDeliveryCheck(['expected_interval' => 'hourly', 'grace_minutes' => 15]);
    postReport(canaryReport($check, ['received_at' => '2026-11-29T10:00:00.000Z']))->assertNoContent();

    // Late (an earlier arrival) and duplicate (the same arrival) reports answer 204 and change nothing.
    postReport(canaryReport($check, ['received_at' => '2026-11-29T09:30:00.000Z', 'dkim' => 'fail']))->assertNoContent();
    postReport(canaryReport($check, ['received_at' => '2026-11-29T10:00:00.000Z', 'dkim' => 'fail']))->assertNoContent();

    $inbox = app(DatabaseMailCanaryInbox::class)->inbox($check->id);
    expect($inbox->lastMailAt?->toIso8601String())->toBe('2026-11-29T10:00:00+00:00')
        ->and($inbox->lastMail?->dkim)->toBe('pass');
});

it('is unavailable while the relay is not set up', function (): void {
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $check = mailDeliveryCheck(['expected_interval' => 'hourly', 'grace_minutes' => 15]);
    postReport(canaryReport($check))->assertNoContent();
    $check->update(['latest_run_result' => CheckResult::Failed]);
    // The site state reads the relay in SQL (MailDeliveryCheck::availableSql), and agrees with availability().
    $siteState = static fn (): SiteStatus => app(SiteState::class)->derive(Site::query()->findOrFail($check->site_id));
    expect(app(CheckRegistry::class)->availability(CheckKey::MailDelivery)->reason)->toBeNull()
        ->and($siteState())->toBe(SiteStatus::Failed);

    // Clearing the address turns the canary off: the check is unavailable and the dispatcher no longer picks it.
    $this->actingAs($owner)->patch(route('settings.instance.update'), ['name' => 'Heptapod', 'canary_mail_address' => null])->assertRedirect();
    expect(app(CheckRegistry::class)->availability(CheckKey::MailDelivery)->reason)->toBe('mail_delivery.relay_not_configured')
        ->and(Check::query()->active()->whereKey($check->id)->exists())->toBeFalse()
        ->and($siteState())->toBe(SiteStatus::Unavailable);
    $settings = app(InstanceSettings::class);
    $settings->canary_mail_address = 'canary@example.com';
    $settings->save();
    // No secret yet, as on an instance that never generated one.
    app(SettingsRepository::class)->updatePropertiesPayload('canary_mail_relay', ['secret' => null]);
    app()->forgetInstance(CanaryMailRelaySecret::class);
    expect(app(CheckRegistry::class)->availability(CheckKey::MailDelivery)->reason)->toBe('mail_delivery.relay_not_configured')
        ->and($siteState())->toBe(SiteStatus::Unavailable);

    // With a secret again the check is available.
    app(CanaryMailRelaySecret::class)->replace(CanarySecret);
    expect(app(CheckRegistry::class)->availability(CheckKey::MailDelivery)->reason)->toBeNull()
        ->and($siteState())->toBe(SiteStatus::Failed);
});

it('records the domains a newer relay reports', function (): void {
    $check = mailDeliveryCheck();
    $domains = reportedDomains('bounce.provider.example', [['provider.example', 'pass'], ['client.example', 'fail'], [null, 'pass']], 'client.example', 'reject');

    postReport(canaryReport($check, $domains))->assertNoContent();

    expect(app(DatabaseMailCanaryInbox::class)->inbox($check->id)->lastMail?->toArray())->toMatchArray($domains);
});

it('keeps unreported and non-fail verdicts as reported', function (array $verdicts): void {
    $check = mailDeliveryCheck();

    postReport(canaryReport($check, [...$verdicts, 'date' => null, 'from' => null, 'message_id' => null]))->assertNoContent();

    // Without a Date header there is no delay to name.
    expect(app(DatabaseMailCanaryInbox::class)->inbox($check->id)->lastMail?->toArray())->toMatchArray([...$verdicts, 'delay_seconds' => null, 'sent_at' => null]);
})->with([
    'not reported' => [['spf' => null, 'dkim' => null, 'dmarc' => null]],
    'softfail, none and temperror' => [['spf' => 'softfail', 'dkim' => 'none', 'dmarc' => 'temperror']],
]);

it('refuses a report it cannot accept or attribute without recording a mail', function (string $case, int $status): void {
    $check = mailDeliveryCheck();
    $report = canaryReport($check);

    $response = match ($case) {
        'unknown token' => postReport(canaryReport($check, ['recipient' => 'canary+'.str_repeat('a', 32).'@example.com'])),
        // Another check's token in a different form never matches: tokens are 32 lowercase hex characters.
        'uuid-shaped token' => postReport(canaryReport($check, ['recipient' => 'canary+'.Str::uuid()->toString().'@example.com'])),
        'other address' => postReport(canaryReport($check, ['recipient' => 'other+'.inboxToken($check).'@example.com'])),
        // Only the relay's envelope recipient names the task, never a sender-written field.
        'token only in from' => postReport(canaryReport($check, ['recipient' => 'ops@example.com', 'from' => 'canary+'.inboxToken($check).'@example.com'])),
        'bad secret' => postCanary(json_encode($report, JSON_THROW_ON_ERROR), ['Authorization' => 'Bearer hpm_wrong']),
        'oversized' => postCanary(json_encode([...$report, 'message_id' => str_repeat('x', 9 * 1024)], JSON_THROW_ON_ERROR)),
        'not json' => postCanary(json_encode($report, JSON_THROW_ON_ERROR), ['Content-Type' => 'message/rfc822']),
        'unknown key' => postReport([...$report, 'subject' => 'Heptapod mail canary']),
        'missing key' => postReport(array_diff_key($report, ['dmarc' => true])),
        'unknown verdict' => postReport(canaryReport($check, ['dkim' => 'PASS (signature ok)'])),
        'relative date' => postReport(canaryReport($check, ['received_at' => 'tomorrow'])),
        'future arrival' => postReport(canaryReport($check, ['received_at' => '2026-11-29T10:06:00.000Z'])),
        // Laravel skips non-implicit rules for blank strings; the contract has null, never "".
        'blank verdict' => postReport(canaryReport($check, ['dkim' => ''])),
        'blank date' => postReport(canaryReport($check, ['date' => ' '])),
        'blank received_at' => postReport(canaryReport($check, ['received_at' => ''])),
        'blank recipient' => postReport(canaryReport($check, ['recipient' => ''])),
        'malformed json' => postCanary('{"recipient":'),
        'address as domain' => postReport(canaryReport($check, reportedDomains('bounce@provider.example', [], null, null))),
        'single-label domain' => postReport(canaryReport($check, reportedDomains(null, [], 'localhost', null))),
        'uppercase domain' => postReport(canaryReport($check, reportedDomains(null, [['Client.Example', 'pass']], null, null))),
        'overlong domain' => postReport(canaryReport($check, reportedDomains(str_repeat('a.', 127).'example', [], null, null))),
        'too many signatures' => postReport(canaryReport($check, reportedDomains(null, array_fill(0, 11, ['client.example', 'pass']), null, null))),
        'signature with an address' => postReport(canaryReport($check, ['dkim_domains' => [['domain' => 'client.example', 'verdict' => 'pass', 'from' => 'a@client.example']],
            ...array_diff_key(reportedDomains(null, [], null, null), ['dkim_domains' => true])])),
        'unknown policy' => postReport(canaryReport($check, reportedDomains(null, [], 'client.example', 'monitor'))),
        'some domain keys' => postReport(canaryReport($check, ['from_domain' => 'client.example'])),
        // Associative decoding would turn a JSON object into a PHP list.
        'signatures as an object' => postCanary(str_replace('"dkim_domains":[]', '"dkim_domains":{}', json_encode(canaryReport($check, reportedDomains(null, [], null, null)), JSON_THROW_ON_ERROR))),
        'signatures as a numbered object' => postCanary(str_replace('"dkim_domains":[{', '"dkim_domains":{"0":{', str_replace('"pass"}]', '"pass"}}',
            json_encode(canaryReport($check, reportedDomains(null, [['client.example', 'pass']], null, null)), JSON_THROW_ON_ERROR)))),
    };

    $response->assertStatus($status);
    expect(DB::table('mail_delivery_inboxes')->whereNotNull('last_mail_at')->count())->toBe(0);
})->with([
    ['unknown token', 404], ['uuid-shaped token', 404], ['other address', 404], ['token only in from', 404],
    ['bad secret', 401], ['oversized', 413], ['not json', 415], ['unknown key', 422], ['missing key', 422],
    ['unknown verdict', 422], ['relative date', 422], ['future arrival', 422], ['malformed json', 422],
    ['blank verdict', 422], ['blank date', 422], ['blank received_at', 422], ['blank recipient', 422],
    ['address as domain', 422], ['single-label domain', 422], ['uppercase domain', 422], ['overlong domain', 422],
    ['too many signatures', 422], ['signature with an address', 422], ['unknown policy', 422], ['some domain keys', 422],
    ['signatures as an object', 422], ['signatures as a numbered object', 422],
]);

it('answers an instance without a canary address exactly like an unknown check', function (): void {
    $check = mailDeliveryCheck();
    $unknown = postReport(canaryReport($check, ['recipient' => 'canary+'.str_repeat('a', 32).'@example.com']))->assertNotFound();
    withoutCanaryAddress();

    $off = postReport(canaryReport($check))->assertNotFound();

    // Both the router's own 404, naming no model (the body adds a trace only in debug mode).
    expect($off->json('message'))->toBe('The route mail/canary could not be found.')->and($unknown->json('message'))->toBe($off->json('message'));
});

it('rate-limits the relay per secret after authentication', function (): void {
    $check = mailDeliveryCheck();
    for ($i = 0; $i < 600; $i++) {
        RateLimiter::hit('cron-mail:'.hash('sha256', CanarySecret), 60);
    }

    // A wrong secret uses none of the budget; the exhausted one is refused; a replaced secret starts fresh.
    postCanary(json_encode(canaryReport($check), JSON_THROW_ON_ERROR), ['Authorization' => 'Bearer hpm_wrong'])->assertUnauthorized();
    postReport(canaryReport($check))->assertTooManyRequests();
    $secret = app(RotateCanaryMailSecret::class)();
    postCanary(json_encode(canaryReport($check), JSON_THROW_ON_ERROR), ['Authorization' => 'Bearer '.$secret])->assertNoContent();
});

it('keeps a rotated secret when a General settings save overlaps the rotation', function (): void {
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $check = mailDeliveryCheck();
    // A second request's copy of the instance settings, loaded before the rotation.
    $general = app()->build(InstanceSettings::class);
    $loadedName = $general->name;

    $secret = $this->actingAs($owner)->postJson(route('settings.canary-mail.secret'))->assertCreated()->json('secret');
    $general->name = $loadedName.' renamed';
    $general->save();

    postReport(canaryReport($check))->assertUnauthorized();
    postCanary(json_encode(canaryReport($check), JSON_THROW_ON_ERROR), ['Authorization' => 'Bearer '.$secret])->assertNoContent();
});

it('shows the check page with the default interval when the stored one is an option only a newer release offers', function (): void {
    $owner = User::factory()->owner()->create();
    $check = mailDeliveryCheck();
    DB::table('checks')->where('id', $check->id)->update(['config' => json_encode(['expected_interval' => 'newer_interval'])]);

    $history = $this->actingAs($owner)->get('/sites/'.$check->site_id.'/checks/'.$check->id)->assertOk()->inertiaProps()['history'];

    expect($history['expected_interval'] ?? $history['interval'])->toBe(app(CheckRegistry::class)->definition(CheckKey::MailDelivery)->configSchema->defaults()['expected_interval']);
});

it('shows the address only to those who may change the check and rotates it', function (): void {
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $member = User::factory()->create();
    $member->assignRole('Member');
    $check = mailDeliveryCheck();
    $before = canaryReport($check);
    $show = '/sites/'.$check->site_id.'/checks/'.$check->id;
    $rotate = $show.'/mail-address/rotate';

    expect($this->actingAs($member)->get($show)->assertOk()->inertiaProps()['history']['address'])->toBe('********');
    $this->post($rotate)->assertForbidden();
    expect($this->actingAs($owner)->get($show)->inertiaProps()['history']['address'])->toBe($before['recipient']);
    $this->post($rotate)->assertRedirect($show);

    postReport($before)->assertNotFound();
    expect(inboxToken($check))->toMatch('/^[0-9a-f]{32}$/')->not->toBe(substr($before['recipient'], 7, 32))
        ->and(DB::table('activity_log')->where('event', 'mail_delivery.address_rotated')->where('causer_id', $owner->id)->count())->toBe(1);
    postReport(canaryReport($check))->assertNoContent();

    // Without the addon's inbox the route answers like an unknown path, not with a server error.
    app()->offsetUnset(MailCanaryInbox::class);
    $this->post($rotate)->assertNotFound();
});

it('lets the Owner set the address with the instance settings and get a secret only in the response', function (): void {
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $check = mailDeliveryCheck();

    $this->actingAs($owner)->patchJson(route('settings.instance.update'), ['name' => 'Heptapod', 'canary_mail_address' => 'canary+x@example.com'])
        ->assertJsonValidationErrors('canary_mail_address');
    $this->patch(route('settings.instance.update'), ['name' => 'Heptapod', 'canary_mail_address' => 'Pings@Example.com'])->assertRedirect(route('settings.instance.edit'));
    $secret = $this->postJson(route('settings.canary-mail.secret'))->assertCreated()->assertHeader('Cache-Control', 'no-store, private')->json('secret');

    expect($secret)->toBeString()->toStartWith('hpm_')
        ->and(json_encode(session()->all(), JSON_THROW_ON_ERROR))->not->toContain($secret)
        ->and(DB::table('settings')->where('group', 'canary_mail_relay')->where('name', 'secret')->value('payload'))->not->toContain($secret);
    $this->get(route('settings.instance.edit'))->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->where('instancePage.canary_mail_address', 'pings@example.com')
        ->where('instancePage.canary_mail_secret_set', true)->missing('instancePage.canary_mail_secret'));
    // A PATCH that does not name the address keeps it.
    $this->patch(route('settings.instance.update'), ['name' => 'Heptapod'])->assertRedirect();
    expect(app(InstanceSettings::class)->refresh()->canary_mail_address)->toBe('pings@example.com');
    postReport(canaryReport($check, ['recipient' => 'pings+'.inboxToken($check).'@example.com']))->assertUnauthorized();
    postCanary(json_encode(canaryReport($check, ['recipient' => 'pings+'.inboxToken($check).'@example.com']), JSON_THROW_ON_ERROR), ['Authorization' => 'Bearer '.$secret])
        ->assertNoContent();
});

it('keeps the 5-minute evaluation: a mail delivery check refuses another run interval', function (): void {
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $check = mailDeliveryCheck();
    $path = route('sites.checks.update', ['site' => $check->site_id, 'check' => $check->id]);

    $this->actingAs($owner)->patchJson($path, ['frequency_value' => 15, 'frequency_unit' => 'minute'])->assertJsonValidationErrors('frequency_value');
    $this->patch($path, ['frequency_value' => 5, 'frequency_unit' => 'minute', 'grace_minutes' => 30])->assertSessionHasNoErrors();
    expect($check->refresh()->interval_seconds)->toBe(300)->and($check->config['grace_minutes'])->toBe(30);
});

it('answers the relay and the address rotation like unknown routes without the addon', function (): void {
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $check = mailDeliveryCheck();
    $report = canaryReport($check);
    $unknown = postReport(canaryReport($check, ['recipient' => 'canary+'.str_repeat('a', 32).'@example.com']))->json();
    app()->offsetUnset(MailCanaryInbox::class);
    $this->actingAs($owner);

    // The same answer as an unknown address, the router's own 404.
    expect(postReport($report)->assertNotFound()->json('message'))->toBe($unknown['message'])->toBe('The route mail/canary could not be found.');
    $this->post('/sites/'.$check->site_id.'/checks/'.$check->id.'/mail-address/rotate')->assertNotFound();
    $this->get(route('settings.instance.edit'))->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
        ->where('instancePage.canary_mail_endpoint', null));
});

it('saves Site Settings while the relay is not set up, keeping its stored check as it was', function (): void {
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $check = mailDeliveryCheck();
    Check::factory()->create(['site_id' => $check->site_id, 'type' => CheckKey::Uptime]);
    withoutCanaryAddress();
    $this->actingAs($owner);
    $path = '/sites/'.$check->site_id;

    // A form that lists the check, as Site Settings does for an enabled one.
    $this->patch($path, ['friendly_name' => 'Renamed', 'checks' => ['uptime', 'mail_delivery']])->assertSessionHasNoErrors();
    expect($check->refresh()->enabled)->toBeTrue()
        ->and($check->site?->refresh()->friendly_name)->toBe('Renamed');

    // Turning the type on stays refused while it cannot run.
    $check->update(['enabled' => false]);
    $this->patch($path, ['friendly_name' => 'Renamed again', 'checks' => ['uptime', 'mail_delivery']])->assertSessionHasErrors('checks.1');
    expect($check->refresh()->enabled)->toBeFalse();
});

it('drops the stored mail delivery switch, keeping the check and its inbox, and restores it off on the way back', function (): void {
    $stored = static fn (): array => DB::table('settings')->where(['group' => 'features', 'name' => 'mail_delivery'])->pluck('payload')->all();
    $check = mailDeliveryCheck();
    postReport(canaryReport($check))->assertNoContent();
    $inbox = DB::table('mail_delivery_inboxes')->where('check_id', $check->id)->first();
    // Switched off, as an upgraded instance may have stored it.
    DB::table('settings')->insert(['group' => 'features', 'name' => 'mail_delivery', 'payload' => 'false', 'locked' => false]);
    $migration = require dirname(__DIR__, 2).'/addons/mail_delivery/database/migrations/2026_12_18_100000_drop_mail_delivery_switch.php';

    $migration->up();
    $migration->up();
    expect($stored())->toBe([])
        ->and(DB::table('mail_delivery_inboxes')->where('check_id', $check->id)->first())->toEqual($inbox)
        ->and(Check::query()->active()->whereKey($check->id)->exists())->toBeTrue();

    $migration->down();
    $migration->down();
    expect($stored())->toBe(['false']);
});

it('orders two canaries of the same second by their full arrival time', function (): void {
    $check = mailDeliveryCheck();

    postReport(canaryReport($check, ['received_at' => '2026-11-29T10:00:00.100Z', 'dkim' => 'fail']))->assertNoContent();
    postReport(canaryReport($check, ['received_at' => '2026-11-29T10:00:00.200Z']))->assertNoContent();
    // Older by 50 ms: ignored.
    postReport(canaryReport($check, ['received_at' => '2026-11-29T10:00:00.150Z', 'dkim' => 'fail']))->assertNoContent();

    $inbox = app(DatabaseMailCanaryInbox::class)->inbox($check->id);
    expect($inbox->lastMail?->dkim)->toBe('pass')
        ->and($inbox->lastMailAt?->format('H:i:s.u'))->toBe('10:00:00.200000');
});

it('starts watching anew when the relay comes back, so its downtime never counts as missing mail', function (): void {
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $check = mailDeliveryCheck(['expected_interval' => 'hourly', 'grace_minutes' => 15]);
    postReport(canaryReport($check))->assertNoContent();
    $this->travel(70)->minutes();

    // Five minutes before the mail is due the relay address is cleared, and restored ten minutes later.
    $this->actingAs($owner)->patch(route('settings.instance.update'), ['name' => 'Heptapod', 'canary_mail_address' => null])->assertRedirect();
    $this->travel(10)->minutes();
    $this->patch(route('settings.instance.update'), ['name' => 'Heptapod', 'canary_mail_address' => 'canary@example.com'])->assertRedirect();

    expect(app(DatabaseMailCanaryInbox::class)->inbox($check->id)->watchingSince?->toIso8601String())->toBe('2026-11-29T11:20:00+00:00');
    // The check page awaits the next mail one interval plus grace after the relay came back, not after the last mail.
    expect(app(CheckRegistry::class)->get(CheckKey::MailDelivery)->history($check->id)->expected_by)->toBe('2026-11-29T12:35:00+00:00');
});

it('leaves warnings of a check type that cannot run out of the digest', function (string $state): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-29T07:00:00Z'));
    $channel = notificationRoute(NotificationDestination::factory()->create(), [NotificationCategory::Warning], NotificationMode::Digest);
    $check = mailDeliveryCheck();
    $check->update(['latest_run_result' => CheckResult::Warning]);
    $event = Event::factory()->for($check)->create(['site_id' => $check->site_id, 'from_result' => CheckResult::Succeeded, 'to_result' => CheckResult::Warning]);
    $source = Delivery::query()->create(['event_id' => $event->id, 'destination_id' => $channel->id, 'digest' => true,
        'next_attempt_at' => now(), 'suppression_evaluated_at' => now()]);
    if ($state === 'relay not configured') {
        withoutCanaryAddress();
    }
    $this->travelTo(CarbonImmutable::parse('2026-11-29T08:00:00Z'));

    app(EmitNotificationDigests::class)();

    $digests = Event::query()->where('type', 'notification.digest')->count();
    expect($digests)->toBe($state === 'on' ? 1 : 0)
        ->and($source->refresh()->suppression_reason)->toBe($state === 'on' ? null : 'monitoring_stopped');
})->with(['on', 'relay not configured']);
