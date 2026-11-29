<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Actions\EmitNotificationDigests;
use Heptapod\Actions\RotateCanaryMailSecret;
use Heptapod\Addons\MailDelivery\DatabaseMailCanaryInbox;
use Heptapod\Contracts\CheckContext;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckOutcome;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\CheckResult;
use Heptapod\Contracts\InstanceFeature;
use Heptapod\Contracts\MailCanaryInbox;
use Heptapod\Contracts\NoResultReason;
use Heptapod\Contracts\RunResult;
use Heptapod\Enums\NotificationCategory;
use Heptapod\Enums\NotificationMode;
use Heptapod\Models\Check;
use Heptapod\Models\Delivery;
use Heptapod\Models\Event;
use Heptapod\Models\NotificationDestination;
use Heptapod\Models\User;
use Heptapod\Settings\CanaryMailRelaySecret;
use Heptapod\Settings\InstanceSettings;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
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
    config(['heptapod.features.mail_delivery' => true]);
    InstanceFeature::MailDelivery->turn(true);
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
 * @param  array<string, string>  $dkim  Signing domain => verdict.
 * @return array<string, mixed>
 */
function reportedDomains(?string $spf, array $dkim, ?string $from, ?string $policy): array
{
    return ['spf_domain' => $spf, 'from_domain' => $from, 'dmarc_policy' => $policy,
        'dkim_domains' => array_map(static fn (string $domain, string $verdict): array => ['domain' => $domain, 'verdict' => $verdict], array_keys($dkim), $dkim)];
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

/** Evaluates every 5 minutes, as the check runs, for $minutes; returns the last evaluation. */
function mailDeliveryRunsFor(Check $check, int $minutes): CheckOutcome|NoResultReason
{
    for ($elapsed = 5; $elapsed < $minutes; $elapsed += 5) {
        test()->travel(5)->minutes();
        mailDeliveryRun($check);
    }
    test()->travel($minutes - $elapsed + 5)->minutes();

    return mailDeliveryRun($check);
}

/** The OpenAPI document as this instance serves it, read past the test client's contract validation (it is the contract). */
function servedOpenApi(): string
{
    return (string) app(HttpKernel::class)->handle(Request::create('/api/openapi.json'))->getContent();
}

function mailDeliveryRun(Check $check): CheckOutcome|NoResultReason
{
    $check->refresh();

    return app(CheckRegistry::class)->get(CheckKey::MailDelivery)->execute(new CheckContext($check->site_id, $check->id, 101, (string) Str::uuid(),
        'https://example.com', CarbonImmutable::now(), CarbonImmutable::now()->addSeconds(30), $check->config, [], null));
}

it('records a reported canary and keeps only its facts', function (): void {
    $check = mailDeliveryCheck();

    postReport(canaryReport($check))->assertNoContent()->assertHeader('Cache-Control', 'no-store, private');

    $inbox = app(DatabaseMailCanaryInbox::class)->inbox($check->id);
    // jsonb keeps no key order.
    expect($inbox->lastMailAt?->toIso8601String())->toBe('2026-11-29T10:00:00+00:00')
        ->and($inbox->lastMail)->toEqual(['received_at' => '2026-11-29T10:00:00.000000+00:00', 'sent_at' => '2026-11-29T09:59:18+00:00',
            'from' => 'bounce@client.example', 'message_id' => '<canary-20261129@client.example>', 'delay_seconds' => 42,
            'spf' => 'pass', 'dkim' => 'pass', 'dmarc' => 'pass',
            // A relay of the first version reports no domains.
            'spf_domain' => null, 'dkim_domains' => null, 'from_domain' => null, 'dmarc_policy' => null]);
    $outcome = mailDeliveryRun($check);
    expect($outcome)->toBeInstanceOf(CheckOutcome::class)
        ->and($outcome->result)->toBe(RunResult::Succeeded)
        ->and($outcome->summary)->toBe('mail_delivery.received_after')
        ->and($outcome->summaryParams)->toBe(['date' => '2026-11-29T10:00:00+00:00', 'delay_seconds' => 42]);
});

it('fails when no mail arrives within the expected interval and grace', function (): void {
    $check = mailDeliveryCheck(['expected_interval' => 'hourly', 'grace_minutes' => 15]);

    expect(mailDeliveryRun($check))->toBe(NoResultReason::MailDeliveryAwaitingFirstMail)
        ->and(mailDeliveryRunsFor($check, 70))->toBe(NoResultReason::MailDeliveryAwaitingFirstMail);
    $outcome = mailDeliveryRunsFor($check, 5);
    expect($outcome->result)->toBe(RunResult::Failed)
        ->and($outcome->summary)->toBe('mail_delivery.no_mail_since')
        ->and($outcome->summaryParams)->toBe(['date' => '2026-11-29T10:00:00+00:00']);

    // Posted at 11:15 for a mail that arrived at 11:10: the deadline runs from the arrival (12:25), not from the post (12:30).
    postReport(canaryReport($check, ['received_at' => '2026-11-29T11:10:00.000Z']))->assertNoContent();
    expect(mailDeliveryRun($check)->result)->toBe(RunResult::Succeeded)
        ->and(mailDeliveryRunsFor($check, 65)->result)->toBe(RunResult::Succeeded);
    $outcome = mailDeliveryRunsFor($check, 5);
    expect($outcome->result)->toBe(RunResult::Failed)->and($outcome->summaryParams)->toBe(['date' => '2026-11-29T11:10:00+00:00']);
});

it('ignores a report whose arrival is not newer than the stored one', function (): void {
    $check = mailDeliveryCheck(['expected_interval' => 'hourly', 'grace_minutes' => 15]);
    postReport(canaryReport($check, ['received_at' => '2026-11-29T10:00:00.000Z']))->assertNoContent();

    // Late (an earlier arrival) and duplicate (the same arrival) reports answer 204 and change nothing.
    postReport(canaryReport($check, ['received_at' => '2026-11-29T09:30:00.000Z', 'dkim' => 'fail']))->assertNoContent();
    postReport(canaryReport($check, ['received_at' => '2026-11-29T10:00:00.000Z', 'dkim' => 'fail']))->assertNoContent();

    $inbox = app(DatabaseMailCanaryInbox::class)->inbox($check->id);
    expect($inbox->lastMailAt?->toIso8601String())->toBe('2026-11-29T10:00:00+00:00')
        ->and($inbox->lastMail['dkim'] ?? null)->toBe('pass')
        ->and(mailDeliveryRun($check)->result)->toBe(RunResult::Succeeded);
});

it('stays failed when a late report brings an arrival already past its window', function (): void {
    $check = mailDeliveryCheck(['expected_interval' => 'hourly', 'grace_minutes' => 15]);
    mailDeliveryRun($check);
    expect(mailDeliveryRunsFor($check, 80)->result)->toBe(RunResult::Failed);

    postReport(canaryReport($check, ['received_at' => '2026-11-29T09:00:00.000Z']))->assertNoContent();

    // Missing since the watch started (10:00): the late 09:00 arrival is older and moves neither the deadline nor the headline.
    expect(mailDeliveryRun($check))->result->toBe(RunResult::Failed)->summaryParams->toBe(['date' => '2026-11-29T10:00:00+00:00']);
});

it('is unavailable while the relay is not set up and never counts that time as missing mail', function (): void {
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $check = mailDeliveryCheck(['expected_interval' => 'hourly', 'grace_minutes' => 15]);
    postReport(canaryReport($check))->assertNoContent();
    expect(mailDeliveryRun($check)->result)->toBe(RunResult::Succeeded)
        ->and(app(CheckRegistry::class)->availability(CheckKey::MailDelivery)->reason)->toBeNull();

    // Clearing the address turns the canary off: the check is unavailable and the dispatcher no longer picks it.
    $this->actingAs($owner)->patch(route('settings.instance.update'), ['name' => 'Heptapod', 'canary_mail_address' => null])->assertRedirect();
    expect(app(CheckRegistry::class)->availability(CheckKey::MailDelivery)->reason)->toBe('mail_delivery.relay_not_configured')
        ->and(Check::query()->active()->whereKey($check->id)->exists())->toBeFalse();
    $settings = app(InstanceSettings::class);
    $settings->canary_mail_address = 'canary@example.com';
    $settings->save();
    // No secret yet, as on an instance that never generated one.
    app(SettingsRepository::class)->updatePropertiesPayload('canary_mail_relay', ['secret' => null]);
    app()->forgetInstance(CanaryMailRelaySecret::class);
    expect(app(CheckRegistry::class)->availability(CheckKey::MailDelivery)->reason)->toBe('mail_delivery.relay_not_configured');

    // A day without evaluations, then the relay is set up again: the check waits a full window instead of failing.
    $this->travel(1)->day();
    app(CanaryMailRelaySecret::class)->replace(CanarySecret);
    expect(mailDeliveryRun($check))->toBe(NoResultReason::MailDeliveryAwaitingFirstMail)
        ->and(mailDeliveryRunsFor($check, 75))->result->toBe(RunResult::Failed);
});

it('warns and names the check when the receiving side reports a DKIM fail', function (): void {
    $check = mailDeliveryCheck();

    postReport(canaryReport($check, ['dkim' => 'fail', 'dmarc' => 'fail', 'date' => '2026-11-29T09:59:50.000Z']))->assertNoContent();

    $outcome = mailDeliveryRun($check);
    expect($outcome->result)->toBe(RunResult::Warning)
        ->and($outcome->summary)->toBe('mail_delivery.authentication_failed')
        ->and($outcome->summaryParams)->toBe(['checks' => 'DKIM, DMARC']);
});

it('records the domains a newer relay reports', function (): void {
    $check = mailDeliveryCheck();
    $domains = reportedDomains('bounce.provider.example', ['provider.example' => 'pass', 'client.example' => 'fail'], 'client.example', 'reject');

    postReport(canaryReport($check, $domains))->assertNoContent();

    expect(app(DatabaseMailCanaryInbox::class)->inbox($check->id)->lastMail)->toMatchArray($domains);
});

it('explains why the last mail failed authentication without changing its result', function (array $report, string $summary, array $explanation): void {
    $member = User::factory()->create();
    $member->assignRole('Member');
    $check = mailDeliveryCheck();

    postReport(canaryReport($check, $report))->assertNoContent();

    expect(mailDeliveryRun($check))->result->toBe(RunResult::Warning)->summary->toBe($summary)
        ->and($this->actingAs($member)->get('/sites/'.$check->site_id.'/checks/'.$check->id)->assertOk()->inertiaProps()['history']['explanation'])
        ->toBe(array_map(static fn (array $sentence): array => ['key' => 'mail_delivery.explain.'.$sentence[0], 'params' => $sentence[1] ?? []], $explanation));
})->with([
    // The canary of a shop sending through a mail provider: SPF and DKIM pass, but for the provider's domains.
    'neither aligned' => [['spf' => 'pass', 'dkim' => 'pass', 'dmarc' => 'fail',
        ...reportedDomains('shared-p200-i2.d.sp2-provider.example', ['1234567.k1.providersend.example' => 'pass'], 'marktladen.example', 'none')],
        'mail_delivery.dmarc_not_aligned', [
            ['not_aligned', ['spf_domain' => 'shared-p200-i2.d.sp2-provider.example', 'dkim_domain' => '1234567.k1.providersend.example', 'from_domain' => 'marktladen.example']],
            ['action_domain_authentication', ['from_domain' => 'marktladen.example']],
            ['policy_none'],
        ]],
    'no DKIM' => [['spf' => 'pass', 'dkim' => null, 'dmarc' => 'fail', ...reportedDomains('bounce.provider.example', [], 'client.example', 'quarantine')],
        'mail_delivery.dmarc_not_aligned', [
            ['not_aligned_spf', ['spf_domain' => 'bounce.provider.example', 'from_domain' => 'client.example']],
            ['action_domain_authentication', ['from_domain' => 'client.example']],
            ['policy_quarantine'],
        ]],
    // co.uk is a public suffix: shop.co.uk and other.co.uk are different organizations.
    'policy reject' => [['spf' => 'fail', 'dkim' => 'pass', 'dmarc' => 'fail', ...reportedDomains('other.co.uk', ['mail.shop.co.uk' => 'pass'], 'news.other.co.uk', 'reject')],
        'mail_delivery.dmarc_not_aligned', [
            ['not_aligned_dkim', ['dkim_domain' => 'mail.shop.co.uk', 'from_domain' => 'news.other.co.uk']],
            ['action_domain_authentication', ['from_domain' => 'news.other.co.uk']],
            ['policy_reject'],
        ]],
    'nothing passes' => [['spf' => 'softfail', 'dkim' => 'fail', 'dmarc' => 'fail', ...reportedDomains('client.example', ['client.example' => 'fail'], 'client.example', null)],
        'mail_delivery.dmarc_unauthenticated', [
            ['unauthenticated', ['from_domain' => 'client.example']],
            ['action_domain_authentication', ['from_domain' => 'client.example']],
        ]],
    // Relaxed alignment: DKIM for a subdomain of the From domain lets DMARC pass.
    'SPF fail, DKIM aligned on a subdomain' => [['spf' => 'fail', 'dkim' => 'pass', 'dmarc' => 'pass',
        ...reportedDomains('bounce.provider.example', ['mail.client.example' => 'pass'], 'client.example', 'reject')],
        'mail_delivery.spf_failed', [
            ['spf_failed', ['spf_domain' => 'bounce.provider.example']],
            ['action_spf_record', ['spf_domain' => 'bounce.provider.example']],
            ['dmarc_passes_dkim', ['dkim_domain' => 'mail.client.example', 'from_domain' => 'client.example']],
        ]],
    'DKIM fail, SPF aligned' => [['spf' => 'pass', 'dkim' => 'fail', 'dmarc' => 'pass',
        ...reportedDomains('bounce.client.example', ['client.example' => 'fail'], 'client.example', 'none')],
        'mail_delivery.dkim_failed', [
            ['dkim_failed', ['dkim_domain' => 'client.example']],
            ['action_dkim_check', ['dkim_domain' => 'client.example']],
            ['dmarc_passes_spf', ['spf_domain' => 'bounce.client.example', 'from_domain' => 'client.example']],
        ]],
    'a relay without domains' => [['dkim' => 'fail', 'dmarc' => 'fail'], 'mail_delivery.authentication_failed', [['relay_without_domains']]],
]);

it('treats unreported and non-fail verdicts as no failure', function (array $verdicts): void {
    $check = mailDeliveryCheck();

    postReport(canaryReport($check, [...$verdicts, 'date' => null, 'from' => null, 'message_id' => null]))->assertNoContent();

    // Without a Date header there is no delay to name.
    expect(mailDeliveryRun($check))->result->toBe(RunResult::Succeeded)->summary->toBe('mail_delivery.received')
        ->and(app(DatabaseMailCanaryInbox::class)->inbox($check->id)->lastMail)->toMatchArray([...$verdicts, 'delay_seconds' => null, 'sent_at' => null]);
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
        'uppercase domain' => postReport(canaryReport($check, reportedDomains(null, ['Client.Example' => 'pass'], null, null))),
        'overlong domain' => postReport(canaryReport($check, reportedDomains(str_repeat('a.', 127).'example', [], null, null))),
        'too many signatures' => postReport(canaryReport($check, reportedDomains(null,
            array_fill_keys(array_map(static fn (int $index): string => 's'.$index.'.client.example', range(1, 11)), 'pass'), null, null))),
        'signature with an address' => postReport(canaryReport($check, ['dkim_domains' => [['domain' => 'client.example', 'verdict' => 'pass', 'from' => 'a@client.example']],
            ...array_diff_key(reportedDomains(null, [], null, null), ['dkim_domains' => true])])),
        'unknown policy' => postReport(canaryReport($check, reportedDomains(null, [], 'client.example', 'monitor'))),
        'some domain keys' => postReport(canaryReport($check, ['from_domain' => 'client.example'])),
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
]);

it('answers an instance without a canary address exactly like an unknown check', function (): void {
    $check = mailDeliveryCheck();
    $unknown = postReport(canaryReport($check, ['recipient' => 'canary+'.str_repeat('a', 32).'@example.com']))->assertNotFound();
    $settings = app(InstanceSettings::class);
    $settings->canary_mail_address = null;
    $settings->save();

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

it('hides the experimental check entirely while it is switched off', function (bool $environment): void {
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $check = mailDeliveryCheck();
    $report = canaryReport($check);
    $unknown = postReport(canaryReport($check, ['recipient' => 'canary+'.str_repeat('a', 32).'@example.com']))->json();
    // The environment's hard off, or the Owner's switch below an allowing environment.
    $environment ? config(['heptapod.features.mail_delivery' => false]) : InstanceFeature::MailDelivery->turn(false);
    $this->actingAs($owner);

    expect(app(CheckRegistry::class)->availability(CheckKey::MailDelivery))->hidden->toBeTrue()
        ->and(app(CheckRegistry::class)->offeredKeys())->not->toContain(CheckKey::MailDelivery)
        ->and(Check::query()->active()->whereKey($check->id)->exists())->toBeFalse();
    // The same answer as an unknown address, the router's own 404.
    expect(postReport($report)->assertNotFound()->json('message'))->toBe($unknown['message'])->toBe('The route mail/canary could not be found.');
    $this->post('/sites/'.$check->site_id.'/checks/'.$check->id.'/mail-address/rotate')->assertNotFound();
    $this->get('/sites/create')->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
        ->where('checks', fn ($checks): bool => collect($checks)->doesntContain('key', 'mail_delivery')));
    $this->get(route('settings.instance.edit'))->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
        ->where('instancePage.canary_mail_endpoint', null));
    $token = $owner->createToken('api', ['*'])->plainTextToken;
    // Listing the check that is already on changes nothing; turning the type on is refused.
    $this->withToken($token)->putJson('/api/monitors/'.$check->site_id, ['checks' => ['uptime', 'mail_delivery']])->assertOk();
    expect($check->refresh()->enabled)->toBeTrue();
    $check->update(['enabled' => false]);
    $this->withToken($token)->putJson('/api/monitors/'.$check->site_id, ['checks' => ['uptime', 'mail_delivery']])->assertJsonValidationErrors('checks.1');
    $this->withToken($token)->putJson('/api/monitors/'.$check->site_id, ['mail_delivery_check_settings' => ['grace_minutes' => 30]])
        ->assertJsonValidationErrors('mail_delivery_check_settings');
    expect(servedOpenApi())->not->toContain('mail_delivery');
})->with(['environment off' => [true], 'owner switch off' => [false]]);

it('lets the Owner switch mail delivery only where the environment allows it', function (): void {
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    InstanceFeature::MailDelivery->turn(false);
    $this->actingAs($owner)->patch(route('settings.instance.update'), ['name' => 'Heptapod', 'features' => ['mail_delivery' => true]])->assertRedirect();
    expect(app(CheckRegistry::class)->offeredKeys())->toContain(CheckKey::MailDelivery)
        ->and(servedOpenApi())->toContain('mail_delivery_check_settings');

    config(['heptapod.features.mail_delivery' => false]);
    $this->patchJson(route('settings.instance.update'), ['name' => 'Heptapod', 'features' => ['mail_delivery' => true]])
        ->assertUnprocessable()->assertJsonPath('code', 'mail_delivery_disabled_by_server');
    expect(app(CheckRegistry::class)->offeredKeys())->not->toContain(CheckKey::MailDelivery);
});

it('saves Site Settings while the check type cannot run, keeping its stored check as it was', function (string $state): void {
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $check = mailDeliveryCheck();
    Check::factory()->create(['site_id' => $check->site_id, 'type' => CheckKey::Uptime]);
    $state === 'feature off' ? config(['heptapod.features.mail_delivery' => false]) : app()->offsetUnset(MailCanaryInbox::class);
    $this->actingAs($owner);
    $path = '/sites/'.$check->site_id;

    // A form that still lists the check (a tab loaded before the switch-off), and one that leaves it out, as Site Settings does.
    $this->patch($path, ['friendly_name' => 'Renamed', 'checks' => ['uptime', 'mail_delivery']])->assertSessionHasNoErrors();
    expect($check->refresh()->enabled)->toBeTrue();
    $this->patch($path, ['friendly_name' => 'Renamed again', 'checks' => ['uptime']])->assertSessionHasNoErrors();
    expect($check->refresh()->enabled)->toBeTrue()
        ->and($check->site?->refresh()->friendly_name)->toBe('Renamed again');

    // Turning the type on stays refused while it cannot run.
    $check->update(['enabled' => false]);
    $this->patch($path, ['friendly_name' => 'Renamed again', 'checks' => ['uptime', 'mail_delivery']])->assertSessionHasErrors('checks.1');
    expect($check->refresh()->enabled)->toBeFalse();
})->with(['feature off', 'addon unbound']);

it('orders two canaries of the same second by their full arrival time', function (): void {
    $check = mailDeliveryCheck();

    postReport(canaryReport($check, ['received_at' => '2026-11-29T10:00:00.100Z', 'dkim' => 'fail']))->assertNoContent();
    postReport(canaryReport($check, ['received_at' => '2026-11-29T10:00:00.200Z']))->assertNoContent();
    // Older by 50 ms: ignored.
    postReport(canaryReport($check, ['received_at' => '2026-11-29T10:00:00.150Z', 'dkim' => 'fail']))->assertNoContent();

    $inbox = app(DatabaseMailCanaryInbox::class)->inbox($check->id);
    expect($inbox->lastMail['dkim'] ?? null)->toBe('pass')
        ->and($inbox->lastMailAt?->format('H:i:s.u'))->toBe('10:00:00.200000')
        ->and(mailDeliveryRun($check)->result)->toBe(RunResult::Succeeded);
});

it('starts watching anew when the relay comes back, so its downtime never counts as missing mail', function (): void {
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $check = mailDeliveryCheck(['expected_interval' => 'hourly', 'grace_minutes' => 15]);
    postReport(canaryReport($check))->assertNoContent();
    expect(mailDeliveryRunsFor($check, 70)->result)->toBe(RunResult::Succeeded);

    // Five minutes before the mail is due the relay address is cleared, and restored ten minutes later.
    $this->actingAs($owner)->patch(route('settings.instance.update'), ['name' => 'Heptapod', 'canary_mail_address' => null])->assertRedirect();
    $this->travel(10)->minutes();
    $this->patch(route('settings.instance.update'), ['name' => 'Heptapod', 'canary_mail_address' => 'canary@example.com'])->assertRedirect();

    expect(mailDeliveryRun($check))->toBe(NoResultReason::MailDeliveryAwaitingFirstMail)
        ->and(app(DatabaseMailCanaryInbox::class)->inbox($check->id)->watchingSince?->toIso8601String())->toBe('2026-11-29T11:20:00+00:00');
    // Switching the feature off and on again restarts watching too.
    $this->travel(30)->minutes();
    $this->patch(route('settings.instance.update'), ['name' => 'Heptapod', 'features' => ['mail_delivery' => false]])->assertRedirect();
    $this->patch(route('settings.instance.update'), ['name' => 'Heptapod', 'features' => ['mail_delivery' => true]])->assertRedirect();
    expect(app(DatabaseMailCanaryInbox::class)->inbox($check->id)->watchingSince?->toIso8601String())->toBe('2026-11-29T11:50:00+00:00');
});

it('leaves warnings of a check type that cannot run out of the digest', function (string $state): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-29T07:00:00Z'));
    $channel = notificationRoute(NotificationDestination::factory()->create(), [NotificationCategory::Warning], NotificationMode::Digest);
    $check = mailDeliveryCheck();
    $check->update(['latest_run_result' => CheckResult::Warning]);
    $event = Event::factory()->for($check)->create(['site_id' => $check->site_id, 'from_result' => CheckResult::Succeeded, 'to_result' => CheckResult::Warning]);
    $source = Delivery::query()->create(['event_id' => $event->id, 'destination_id' => $channel->id, 'digest' => true,
        'next_attempt_at' => now(), 'suppression_evaluated_at' => now()]);
    if ($state === 'feature off') {
        config(['heptapod.features.mail_delivery' => false]);
    } elseif ($state === 'addon unbound') {
        app()->offsetUnset(MailCanaryInbox::class);
    }
    $this->travelTo(CarbonImmutable::parse('2026-11-29T08:00:00Z'));

    app(EmitNotificationDigests::class)();

    $digests = Event::query()->where('type', 'notification.digest')->count();
    expect($digests)->toBe($state === 'on' ? 1 : 0)
        ->and($source->refresh()->suppression_reason)->toBe($state === 'on' ? null : 'monitoring_stopped');
})->with(['on', 'feature off', 'addon unbound']);

it('awaits the next mail one interval plus grace after the relay came back, not after the last mail', function (): void {
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $check = mailDeliveryCheck(['expected_interval' => 'hourly', 'grace_minutes' => 15]);
    postReport(canaryReport($check))->assertNoContent();
    expect(mailDeliveryRunsFor($check, 55)->result)->toBe(RunResult::Succeeded);

    // The relay is out from 10:55 to 11:10; the 11:00 canary is lost.
    $this->actingAs($owner)->patch(route('settings.instance.update'), ['name' => 'Heptapod', 'canary_mail_address' => null])->assertRedirect();
    $this->travel(15)->minutes();
    $this->patch(route('settings.instance.update'), ['name' => 'Heptapod', 'canary_mail_address' => 'canary@example.com'])->assertRedirect();
    $detail = app(CheckRegistry::class)->get(CheckKey::MailDelivery);
    expect($detail->history($check->id)->expected_by)->toBe('2026-11-29T12:25:00+00:00');

    $results = [];
    for ($evaluation = 1; $evaluation <= 15; $evaluation++) {
        $this->travel(5)->minutes();
        $outcome = mailDeliveryRun($check);
        $results[now()->format('H:i')] = $outcome instanceof CheckOutcome ? $outcome->result->value : $outcome->value;
    }

    // Due at 11:10 + 1 h + 15 min: nothing fails before 12:25.
    expect(array_keys(array_filter($results, fn (string $result): bool => $result === RunResult::Failed->value)))->toBe(['12:25'])
        ->and($outcome)->toBeInstanceOf(CheckOutcome::class)
        ->and($outcome instanceof CheckOutcome ? $outcome->summaryParams : null)->toBe(['date' => '2026-11-29T11:10:00+00:00'])
        ->and($detail->history($check->id)->expected_by)->toBe('2026-11-29T12:25:00+00:00');
});
