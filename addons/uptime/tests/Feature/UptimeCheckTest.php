<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Message;
use Heptapod\Addons\Uptime\UptimeEvidence;
use Heptapod\Addons\Uptime\UptimeMetrics;
use Heptapod\Addons\Uptime\UptimeSummary;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckOutcome;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\CheckRunPresentationInput;
use Heptapod\Contracts\CheckRunPresentationPartData;
use Heptapod\Contracts\RunResult;
use Heptapod\Models\Check;
use Heptapod\Models\CheckRun;
use Heptapod\Models\CheckRunAttempt;
use Heptapod\Models\Incident;
use Heptapod\Models\User;
use Heptapod\Queries\IncidentsReader;
use Heptapod\Testing\ClaimedRun;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\Recording\RecordableRun;
use Tests\Support\Recording\ResultRecorder;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-05T12:00:00Z'));
});

it('rejects invalid imported settings at their exact schema field', function (array $config, string $field): void {
    $schema = app(CheckRegistry::class)->get(CheckKey::Uptime)->definition()->configSchema;
    try {
        $schema->validateConfig($config);
        $this->fail('Invalid uptime settings accepted.');
    } catch (ValidationException $exception) {
        expect(array_keys($exception->errors()))->toBe([$field]);
    }
})->with([
    [['expected_response_headers' => [['name' => 'X-Test', 'condition' => 'unknown', 'value' => 'yes']]], 'values.expected_response_headers.0.condition'],
    [['response_body_assertions' => array_fill(0, 11, ['path' => 'id', 'operator' => 'exists', 'value' => null])], 'values.response_body_assertions'],
    [['response_body_assertions' => [['path' => 'id', 'operator' => 'unknown', 'value' => null]]], 'values.response_body_assertions.0.operator'],
    [['response_body_assertions' => [['path' => 'id', 'operator' => 'equals']]], 'values.response_body_assertions.0.value'],
    [['raw_payload' => 'invalid'], 'values.raw_payload'],
    [['http_client_headers' => [['name' => 'X-Test', 'value' => "bad\r\nInjected: yes"]]], 'values.http_client_headers.0.value'],
    [['valid_status_codes' => [200]], 'values.valid_status_codes.0'],
    [['timeout' => 0], 'values.timeout'],
    [['frequency_value' => 1], 'values'],
    [['ttl' => 3], 'values'],
]);

it('loads addon translations in both locales with matching keys', function (): void {
    $en = json_decode(file_get_contents(__DIR__.'/../../lang/en.json'), true, flags: JSON_THROW_ON_ERROR);
    $de = json_decode(file_get_contents(__DIR__.'/../../lang/de.json'), true, flags: JSON_THROW_ON_ERROR);
    expect(array_keys($en))->toBe(array_keys($de));
    foreach (['en' => $en, 'de' => $de] as $locale => $keys) {
        app()->setLocale($locale);
        foreach ($keys as $key => $value) {
            expect(__($key))->toBe($value);
        }
    }
});

it('stores uptime payload, raw_payload and expected_final_redirect_url as secrets, masks them, preserves on edit and migrates legacy rows', function (): void {
    $owner = User::factory()->owner()->create();
    $member = User::factory()->create();
    $member->assignRole('Member');
    $writeToken = $owner->createToken('uptime-write', ['monitors:write', 'monitors:read'])->plainTextToken;
    $readToken = $owner->createToken('uptime-read', ['monitors:read'])->plainTextToken;

    $created = $this->withToken($writeToken)->postJson('/api/monitors', [
        'team_id' => 1,
        'type' => 'http',
        'url' => 'https://payload-secret.example.test',
        'uptime_check_settings' => [
            'http_verb' => 'POST',
            'payload' => [['name' => 'api_key', 'value' => 'form-secret-val']],
            'raw_payload' => '{"secret":"json-secret-val"}',
            'expected_final_redirect_url' => 'https://payload-secret.example.test/done?token=redirect-secret-val',
        ],
    ])->assertCreated();
    $created->assertDontSee('form-secret-val')
        ->assertDontSee('json-secret-val')
        ->assertDontSee('redirect-secret-val');

    $siteId = $created->json('id');
    $check = Check::query()->where('site_id', $siteId)->where('type', CheckKey::Uptime)->sole();
    $rawConfig = (string) DB::table('checks')->where('id', $check->id)->value('config');
    expect($rawConfig)->not->toContain('form-secret-val', 'json-secret-val', 'redirect-secret-val');
    expect($check->executionConfig())->toMatchArray([
        'payload' => [['name' => 'api_key', 'value' => 'form-secret-val']],
        'raw_payload' => '{"secret":"json-secret-val"}',
        'expected_final_redirect_url' => 'https://payload-secret.example.test/done?token=redirect-secret-val',
    ]);

    // Read-scoped token and Member UI see masked placeholders, never plaintext.
    $this->app['auth']->forgetGuards();
    $read = $this->withToken($readToken)->getJson('/api/monitors/'.$siteId)->assertOk();
    $read->assertDontSee('form-secret-val')->assertDontSee('json-secret-val')->assertDontSee('redirect-secret-val')
        ->assertJsonPath('uptime_check_settings.payload.0.value', '********')
        ->assertJsonPath('uptime_check_settings.raw_payload', '********')
        ->assertJsonPath('uptime_check_settings.expected_final_redirect_url', '********');

    $this->app['auth']->forgetGuards();
    $memberProps = $this->actingAs($member)->get('/sites/'.$siteId.'/checks/'.$check->id)
        ->assertOk()
        ->assertDontSee('form-secret-val')
        ->assertDontSee('json-secret-val')
        ->assertDontSee('redirect-secret-val')
        ->inertiaProps();
    expect($memberProps['check_settings']['settings']['payload'][0]['value'])->toBe('********')
        ->and($memberProps['check_settings']['settings']['raw_payload'])->toBe('********')
        ->and($memberProps['check_settings']['settings']['expected_final_redirect_url'])->toBe('********');

    // Keep-stored-value mask on edit (both '********' and omitted fields).
    $this->app['auth']->forgetGuards();
    $this->actingAs($owner)->patch('/sites/'.$siteId.'/checks/'.$check->id, [
        'timeout' => 15,
        'payload' => [['name' => 'api_key', 'value' => '********']],
        'raw_payload' => '********',
        'expected_final_redirect_url' => '********',
    ])->assertRedirect();
    expect($check->refresh()->executionConfig())->toMatchArray([
        'timeout' => 15,
        'payload' => [['name' => 'api_key', 'value' => 'form-secret-val']],
        'raw_payload' => '{"secret":"json-secret-val"}',
        'expected_final_redirect_url' => 'https://payload-secret.example.test/done?token=redirect-secret-val',
    ]);

    // Clearing nullable secrets leaves null (not '********') in masked projection.
    $this->actingAs($owner)->patch('/sites/'.$siteId.'/checks/'.$check->id, [
        'payload' => [],
        'raw_payload' => '',
        'expected_final_redirect_url' => '',
    ])->assertRedirect();
    $check->refresh();
    expect($check->executionConfig()['payload'])->toBe([])
        ->and($check->executionConfig()['raw_payload'] ?? null)->toBeNull()
        ->and($check->executionConfig()['expected_final_redirect_url'] ?? null)->toBeNull();
    $this->app['auth']->forgetGuards();
    $cleared = $this->withToken($readToken)->getJson('/api/monitors/'.$siteId)->assertOk();
    expect($cleared->json('uptime_check_settings.raw_payload'))->toBeNull()
        ->and($cleared->json('uptime_check_settings.expected_final_redirect_url'))->toBeNull();

    // Short non-credential request bodies still pass validation.
    expect(app(CheckRegistry::class)->get(CheckKey::Uptime)->definition()->configSchema->validateConfig(['http_verb' => 'POST', 'raw_payload' => '{}'])->secrets()['raw_payload'])->toBe('{}');

    // Migration moves legacy plaintext values into encrypted config_secrets idempotently and down() restores them without disturbing existing encrypted headers.
    $existingHeaders = Crypt::encryptString(json_encode(['http_client_headers' => [['value' => 'Bearer keep-header-secret']]], JSON_THROW_ON_ERROR));
    DB::table('checks')->where('id', $check->id)->update([
        'config' => json_encode([
            'http_verb' => 'POST',
            'http_client_headers' => [['name' => 'Authorization', 'value' => null]],
            'payload' => [
                ['name' => 'k1', 'value' => 'legacy-form-secret-1'],
                ['name' => 'k2', 'value' => 'legacy-form-secret-2'],
            ],
            'raw_payload' => '{"k":"legacy-raw-secret"}',
            'expected_final_redirect_url' => 'https://payload-secret.example.test/legacy?token=legacy-redir',
        ], JSON_THROW_ON_ERROR),
        'config_secrets' => $existingHeaders,
    ]);
    $migration = require database_path('migrations/2026_11_21_130000_move_uptime_request_secrets_to_config_secrets.php');
    $migration->up();
    $migration->up();

    $migratedRaw = (string) DB::table('checks')->where('id', $check->id)->value('config');
    expect($migratedRaw)->not->toContain('legacy-form-secret-1', 'legacy-form-secret-2', 'legacy-raw-secret', 'legacy-redir');
    expect($check->refresh()->executionConfig())->toMatchArray([
        'http_client_headers' => [['name' => 'Authorization', 'value' => 'Bearer keep-header-secret']],
        'payload' => [
            ['name' => 'k1', 'value' => 'legacy-form-secret-1'],
            ['name' => 'k2', 'value' => 'legacy-form-secret-2'],
        ],
        'raw_payload' => '{"k":"legacy-raw-secret"}',
        'expected_final_redirect_url' => 'https://payload-secret.example.test/legacy?token=legacy-redir',
    ]);

    $migration->down();
    $rolledBackConfig = json_decode((string) DB::table('checks')->where('id', $check->id)->value('config'), true, flags: JSON_THROW_ON_ERROR);
    $rolledBackSecrets = json_decode(Crypt::decryptString((string) DB::table('checks')->where('id', $check->id)->value('config_secrets')), true, flags: JSON_THROW_ON_ERROR);
    expect($rolledBackConfig)->toMatchArray([
        'payload' => [
            ['name' => 'k1', 'value' => 'legacy-form-secret-1'],
            ['name' => 'k2', 'value' => 'legacy-form-secret-2'],
        ],
        'raw_payload' => '{"k":"legacy-raw-secret"}',
        'expected_final_redirect_url' => 'https://payload-secret.example.test/legacy?token=legacy-redir',
    ])->and($rolledBackSecrets)->toBe(['http_client_headers' => [['value' => 'Bearer keep-header-secret']]]);
});

it('requires re-entry when removing a payload row shifts or makes a masked row ambiguous', function (): void {
    $owner = User::factory()->owner()->create();
    $schema = app(CheckRegistry::class)->get(CheckKey::Uptime)->definition()->configSchema;
    $check = Check::factory()->create([
        'type' => CheckKey::Uptime,
        'config' => $schema->validateConfig([
            'http_verb' => 'POST',
            'payload' => [
                ['name' => 'first', 'value' => 'secret-first'],
                ['name' => 'second', 'value' => 'secret-second'],
            ],
        ]),
    ]);
    $url = '/sites/'.$check->site_id.'/checks/'.$check->id;

    // Removing the first distinct-name row shifts position and requires re-entry, matching header lists.
    $this->actingAs($owner)->patchJson($url, [
        'payload' => [['name' => 'second', 'value' => '********']],
    ])->assertUnprocessable()->assertJsonValidationErrors('payload.0.value');
    expect($check->refresh()->executionConfig()['payload'])->toBe([
        ['name' => 'first', 'value' => 'secret-first'],
        ['name' => 'second', 'value' => 'secret-second'],
    ]);

    // Clearing the first row in place through the API drops it while preserving the second row at its existing position.
    $writeToken = $owner->createToken('payload-write', ['monitors:write'])->plainTextToken;
    $this->app['auth']->forgetGuards();
    $this->withToken($writeToken)->putJson('/api/monitors/'.$check->site_id, [
        'uptime_check_settings' => [
            'payload' => [
                ['name' => 'first', 'value' => ''],
                ['name' => 'second', 'value' => '********'],
            ],
        ],
    ])->assertOk();
    expect($check->refresh()->executionConfig()['payload'])->toBe([
        ['name' => 'second', 'value' => 'secret-second'],
    ]);
    $this->app['auth']->forgetGuards();

    // Store two duplicate-name rows.
    $this->actingAs($owner)->patchJson($url, [
        'payload' => [
            ['name' => 'tag', 'value' => 'secret-one'],
            ['name' => 'tag', 'value' => 'secret-two'],
        ],
    ])->assertRedirect();
    expect($check->refresh()->executionConfig()['payload'])->toBe([
        ['name' => 'tag', 'value' => 'secret-one'],
        ['name' => 'tag', 'value' => 'secret-two'],
    ]);

    // Editing another field with both duplicate-name rows masked preserves order.
    $this->actingAs($owner)->patchJson($url, [
        'timeout' => 20,
        'payload' => [
            ['name' => 'tag', 'value' => '********'],
            ['name' => 'tag', 'value' => '********'],
        ],
    ])->assertRedirect();
    expect($check->refresh()->executionConfig()['payload'])->toBe([
        ['name' => 'tag', 'value' => 'secret-one'],
        ['name' => 'tag', 'value' => 'secret-two'],
    ]);

    // Sol's same-count case: removing the first of two duplicate-name rows and adding a new same-name row in one edit must refuse the mask.
    $mixedDuplicate = $this->actingAs($owner)->patchJson($url, [
        'payload' => [
            ['name' => 'tag', 'value' => '********'],
            ['name' => 'tag', 'value' => 'secret-new'],
        ],
    ])->assertUnprocessable()->assertJsonValidationErrors('payload.0.value');
    expect($mixedDuplicate->json('errors')['payload.0.value'][0] ?? '')
        ->toBe(__('validation.secret_reentry_rows_changed', locale: 'en'))
        ->not->toContain('payload.0.value');

    // Removing one of two duplicate-name rows while leaving the surviving row masked must fail loudly with a clear message, not swap secrets.
    $removedDuplicate = $this->actingAs($owner)->patchJson($url, [
        'payload' => [['name' => 'tag', 'value' => '********']],
    ])->assertUnprocessable()->assertJsonValidationErrors('payload.0.value');
    expect($removedDuplicate->json('errors')['payload.0.value'][0] ?? '')
        ->toBe(__('validation.secret_reentry_rows_changed', locale: 'en'))
        ->not->toContain('payload.0.value');

    $owner->update(['locale' => 'de']);
    $deRefusal = $this->actingAs($owner)->patchJson($url, [
        'payload' => [['name' => 'tag', 'value' => '********']],
    ])->assertUnprocessable()->assertJsonValidationErrors('payload.0.value');
    expect($deRefusal->json('errors')['payload.0.value'][0] ?? '')
        ->toBe(__('validation.secret_reentry_rows_changed', locale: 'de'))
        ->not->toContain('payload.0.value');
    $owner->update(['locale' => 'en']);

    expect($check->refresh()->executionConfig()['payload'])->toBe([
        ['name' => 'tag', 'value' => 'secret-one'],
        ['name' => 'tag', 'value' => 'secret-two'],
    ]);

    // Re-entering the surviving value succeeds.
    $this->actingAs($owner)->patchJson($url, [
        'payload' => [['name' => 'tag', 'value' => 'secret-two']],
    ])->assertRedirect();
    expect($check->refresh()->executionConfig()['payload'])->toBe([
        ['name' => 'tag', 'value' => 'secret-two'],
    ]);

    // Sol's rename case: start with distinct rows `tag` and `other`, delete `tag`, rename `other` -> `tag` keeping its mask, and add a typed `tag` -> refused.
    $this->actingAs($owner)->patchJson($url, [
        'payload' => [
            ['name' => 'tag', 'value' => 'secret-tag'],
            ['name' => 'other', 'value' => 'secret-other'],
        ],
    ])->assertRedirect();
    $renameDuplicate = $this->actingAs($owner)->patchJson($url, [
        'payload' => [
            ['name' => 'tag', 'value' => '********'],
            ['name' => 'tag', 'value' => 'secret-new'],
        ],
    ])->assertUnprocessable()->assertJsonValidationErrors('payload.0.value');
    expect($renameDuplicate->json('errors')['payload.0.value'][0] ?? '')
        ->toBe(__('validation.secret_reentry_rows_changed', locale: 'en'));
    expect($check->refresh()->executionConfig()['payload'])->toBe([
        ['name' => 'tag', 'value' => 'secret-tag'],
        ['name' => 'other', 'value' => 'secret-other'],
    ]);
});

/**
 * Records one uptime run as the engine records it; the HTTP status in the evidence names a failure.
 *
 * @param  array<string, mixed>  $evidence  UptimeEvidence fields
 * @param  array<string, mixed>  $config
 */
function recordUptimeRun(RunResult $result, array $evidence, array $config = []): CheckRun
{
    $check = Check::factory()->create(['type' => CheckKey::Uptime,
        'config' => app(CheckRegistry::class)->get(CheckKey::Uptime)->definition()->configSchema->validateConfig($config)]);
    $claim = ClaimedRun::start($check, now()->subSecond());
    $summary = $result === RunResult::Succeeded ? new CheckRunPresentationPartData('uptime.succeeded') : UptimeSummary::present('causes.http', ['status' => $evidence['status_code']]);
    $curl = array_fill_keys(['namelookup_time', 'connect_time', 'appconnect_time', 'starttransfer_time', 'pretransfer_time', 'redirect_time', 'total_time', 'header_size', 'size_download', 'speed_download'], null);
    app(ResultRecorder::class)->record(new RecordableRun($check->id, $claim->claimToken, $claim->startedAt, now(), new CheckOutcome($result, $summary->key, $summary->params,
        new UptimeMetrics(null, null, null, null, null, 0.2, $curl, $claim->startedAt->toIso8601String()), new UptimeEvidence(...$evidence))));

    return CheckRun::query()->where('check_id', $check->id)->sole();
}

it('redacts uptime diagnostic URLs without rewriting protocol keys, issue codes or numeric facts', function (): void {
    $run = recordUptimeRun(RunResult::Failed, ['status_code' => 503, 'issues' => ['status'], 'timeout_seconds' => 1234,
        'effective_url' => 'http://fixtures.test/fail?echo=secret-echo-99'], [
            'http_verb' => 'POST',
            'timeout' => 1234,
            'payload' => [
                ['name' => 'a', 'value' => 'issues'],
                ['name' => 'b', 'value' => 'status'],
                ['name' => 'c', 'value' => 'timeout'],
                ['name' => 'd', 'value' => '1234'],
                ['name' => 'e', 'value' => 'secret-echo-99'],
            ],
        ]);

    expect($run->evidence['status_code'])->toBe(503)
        ->and($run->evidence['issues'])->toBe(['status'])
        ->and($run->evidence['timeout_seconds'])->toBe(1234)
        ->and($run->evidence['effective_url'])->toBe('http://fixtures.test/fail?[redacted]');

    $history = app(CheckRegistry::class)->get(CheckKey::Uptime)->history($run->check_id);
    expect($history->recent_failures[0]['reasons'])->toBe(['uptime.status']);

    $check = Check::query()->findOrFail($run->check_id);
    $incident = Incident::factory()->for($check)->create(['evidence' => $run->evidence]);
    $incidentEvidence = app(IncidentsReader::class)->evidence($incident);
    expect($incidentEvidence->facts['issues'])->toBe(['status'])
        ->and($incidentEvidence->facts['timeout_seconds'])->toBe(1234)
        ->and($incidentEvidence->facts['effective_url'])->toBe('http://fixtures.test/fail?[redacted]');
});

it('names the failed first request of a run that passed on its retry', function (): void {
    $run = recordUptimeRun(RunResult::Succeeded, ['status_code' => 200, 'issues' => [],
        'first_attempt' => ['status_code' => null, 'issues' => ['connection'], 'failure_kind' => 'connect']]);

    $owner = User::factory()->owner()->create();
    $attempt = CheckRunAttempt::query()->where('check_run_id', $run->id)->sole();
    $this->withToken($owner->createToken('read', ['checks:read'])->plainTextToken)->getJson('/api/runs/attempt:'.$attempt->id)
        ->assertJsonPath('result.result', 'succeeded')
        ->assertJsonPath('result.headline_parts.details.0.key', 'uptime.passed_on_retry')
        ->assertJsonPath('result.headline_parts.details.1.key', 'causes.outbound.connect');
});

it('names a first failure of a Down run only when it differs from the retry', function (array $firstAttempt, array $details): void {
    $run = recordUptimeRun(RunResult::Failed, ['status_code' => 503, 'issues' => ['status'], 'first_attempt' => $firstAttempt]);

    $presentation = app(CheckRegistry::class)->get(CheckKey::Uptime)->presentRun(new CheckRunPresentationInput($run->result, $run->evidence, $run->metrics, $run->summary, $run->summary_params));
    expect(array_map(static fn (CheckRunPresentationPartData $part): string => $part->key, $presentation->details))->toBe($details);
})->with([
    'timeout, then HTTP 503' => [['status_code' => null, 'issues' => ['connection'], 'failure_kind' => 'timeout'], ['uptime.failed_before_retry', 'causes.outbound.timeout']],
    'HTTP 503 twice' => [['status_code' => 503, 'issues' => ['status'], 'failure_kind' => null], []],
    'HTTP 200 failing a body rule, then HTTP 503' => [['status_code' => 200, 'issues' => ['body_assertion'], 'failure_kind' => null], ['uptime.failed_before_retry', 'causes.http', 'causes.body_assertion']],
]);

it('names an empty, broken or much smaller page with its sizes in both languages', function (RunResult $result, string $summary, array $params, string $en, string $de): void {
    $check = Check::factory()->create(['type' => CheckKey::Uptime]);
    CheckRun::factory()->for($check)->create(['result' => $result, 'summary' => $summary, 'summary_params' => $params,
        'metrics' => ['body_size_in_bytes' => 9420], 'evidence' => ['status_code' => 200, 'issues' => []]]);
    $run = CheckRun::query()->where('check_id', $check->id)->sole();
    $presentation = app(CheckRegistry::class)->get(CheckKey::Uptime)->presentRun(new CheckRunPresentationInput($run->result, $run->evidence, $run->metrics, $run->summary, $run->summary_params));

    $text = static fn (CheckRunPresentationPartData $part, string $locale): mixed => __($part->key, $part->localizedParams($locale), $locale);
    expect($text($presentation->parts[0], 'en'))->toBe($en)->and($text($presentation->parts[0], 'de'))->toBe($de)
        ->and($text($presentation->details[0], 'en'))->toBe('Page size 9.2 KB')->and($text($presentation->details[0], 'de'))->toBe('Seitengröße 9,2 KB');
})->with([
    'empty' => [RunResult::Failed, 'uptime.page_empty', ['usual_size_in_bytes' => 94208], 'The page is empty. It is usually about 92 KB.', 'Die Seite ist leer. Üblich sind etwa 92 KB.'],
    'smaller' => [RunResult::Warning, 'uptime.page_smaller', ['size_in_bytes' => 9420, 'usual_size_in_bytes' => 1_600_000],
        'The page is much smaller than usual: 9.2 KB instead of about 1.5 MB.', 'Die Seite ist viel kleiner als üblich: 9,2 KB statt etwa 1,5 MB.'],
    'database error' => [RunResult::Failed, 'uptime.error_page.database', [], 'The page is only a database connection error.', 'Die Seite zeigt nur einen Datenbankfehler.'],
]);

it('turns the detection of empty and broken pages off through the API', function (): void {
    $token = User::factory()->owner()->create()->createToken('uptime', ['monitors:write', 'monitors:read'])->plainTextToken;
    $id = $this->withToken($token)->postJson('/api/monitors', ['team_id' => 1, 'type' => 'http', 'url' => 'https://pages.example.test'])
        ->assertCreated()->json('id');
    $this->withToken($token)->putJson('/api/monitors/'.$id, ['uptime_check_settings' => ['detect_broken_pages' => false]])
        ->assertOk()->assertJsonPath('uptime_check_settings.detect_broken_pages', false);
    expect(Check::query()->where('site_id', $id)->where('type', CheckKey::Uptime)->sole()->executionConfig()['detect_broken_pages'])->toBeFalse();
});
