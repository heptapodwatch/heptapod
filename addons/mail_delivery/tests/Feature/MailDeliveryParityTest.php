<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Contracts\CheckContext;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckOutcome;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\InstanceFeature;
use Heptapod\Models\Check;
use Heptapod\Settings\CanaryMailRelaySecret;
use Heptapod\Settings\InstanceSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\LaravelSettings\SettingsRepositories\SettingsRepository;

require_once __DIR__.'/../Pest.php';

/**
 * The cases engine/crates/checks/tests/mail_delivery_parity.rs runs against the Rust port.
 *
 * @return array<string, array{array<string, mixed>}>
 */
function mailDeliveryParityCases(string $group): array
{
    $fixture = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/parity.json'), true, flags: JSON_THROW_ON_ERROR);
    $cases = [];
    foreach ($fixture[$group] as $case) {
        $cases[$case['name']] = [$case];
    }

    return $cases;
}

it('evaluates the shared parity cases', function (array $case): void {
    $check = Check::factory()->create(['type' => CheckKey::MailDelivery]);
    if ($case['inbox'] !== null) {
        DB::table('mail_delivery_inboxes')->insert(['check_id' => $check->id, ...$case['inbox'],
            'last_mail' => $case['inbox']['last_mail'] === null ? null : json_encode($case['inbox']['last_mail'], JSON_THROW_ON_ERROR)]);
    }
    $type = app(CheckRegistry::class)->get(CheckKey::MailDelivery);
    $schema = $type->definition()->configSchema;
    // CheckExecutor's order: start() keeps the known config values, handle() validates them before execute().
    $config = $schema->knownValues($case['config']);
    $startedAt = CarbonImmutable::parse($case['started_at']);
    try {
        $schema->validateConfig($config);
        $outcome = $type->execute(new CheckContext($check->site_id, $check->id, 101, (string) Str::uuid(), 'https://example.com',
            $startedAt, $startedAt->addSeconds(10), $config, [], null));
        $actual = $outcome instanceof CheckOutcome
            ? ['result' => $outcome->result->value, 'summary' => $outcome->summary, 'summary_params' => $outcome->summaryParams, 'metrics' => $outcome->metrics?->toArray()]
            : ['no_result' => $outcome->value];
    } catch (ValidationException) {
        $actual = ['config_invalid' => true];
    }
    $watchingSince = DB::table('mail_delivery_inboxes')->where('check_id', $check->id)->value('watching_since');

    expect($actual)->toBe($case['expected'])
        ->and(is_string($watchingSince) ? CarbonImmutable::parse($watchingSince)->format('Y-m-d\TH:i:s.uP') : null)->toBe($case['watching_since']);
})->with(mailDeliveryParityCases('evaluations'));

it('reports the shared availability cases', function (array $case): void {
    config(['heptapod.features.mail_delivery' => $case['environment']]);
    InstanceFeature::MailDelivery->turn($case['owner_toggle'] ?? false);
    if ($case['owner_toggle'] === null) {
        DB::table('settings')->where('group', 'features')->where('name', 'mail_delivery')->delete();
    }
    $settings = app(InstanceSettings::class);
    $settings->canary_mail_address = $case['canary_mail_address'];
    $settings->save();
    if ($case['relay_secret']) {
        app(CanaryMailRelaySecret::class)->replace('hpm_parity-relay-secret');
    } else {
        app(SettingsRepository::class)->updatePropertiesPayload('canary_mail_relay', ['secret' => null]);
        app()->forgetInstance(CanaryMailRelaySecret::class);
    }

    expect(app(CheckRegistry::class)->availability(CheckKey::MailDelivery)->reason === null)->toBe($case['available']);
})->with(mailDeliveryParityCases('availability'));
