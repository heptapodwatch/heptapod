<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Checks\Execution\ClaimService;
use Heptapod\Checks\Execution\RunOrigin;
use Heptapod\Contracts\CheckContext;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\Http\OutboundHttp;
use Heptapod\Models\Check;
use Heptapod\Models\User;
use Heptapod\Testing\ApiSpec;
use Heptapod\Testing\FakeOutboundHttp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Recording\Staging\DnsStaging;

beforeEach(function (): void {
    app()->singleton(ApiSpec::class);
    Queue::fake();
    app()->instance(OutboundHttp::class, new FakeOutboundHttp);
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $this->withToken($owner->createToken('configuration', ['*'])->plainTextToken);
});

it('preserves ownership for no-op configuration updates and display-only edits', function (): void {
    $schema = app(CheckRegistry::class)->get(CheckKey::Uptime)->definition()->configSchema;
    $check = Check::factory()->create(['config' => $schema->validateConfig(['http_client_headers' => [['name' => 'Authorization', 'value' => 'unchanged-secret']]])]);
    $check->site->update(['crawler_headers' => [['name' => 'X-Crawler', 'value' => 'unchanged-crawler']]]);
    expect(app(ClaimService::class)->runNow($check->id, RunOrigin::System))->not->toBeNull();
    $token = $check->refresh()->claim_token;
    $this->putJson('/api/monitors/'.$check->site_id, ['url' => $check->site->url, 'friendly_name' => 'Display only',
        'crawler_headers' => [['name' => 'X-Crawler', 'value' => '********']],
        'uptime_check_settings' => ['http_client_headers' => [['name' => 'Authorization', 'value' => '********']]],
    ])->assertOk();
    expect($check->refresh()->claim_token)->toBe($token);
});

it('discards staged addon data belonging to a revoked claim', function (): void {
    $check = Check::factory()->create(['type' => CheckKey::Dns]);
    expect(app(ClaimService::class)->runNow($check->id, RunOrigin::System))->not->toBeNull();
    $check->refresh();
    $at = CarbonImmutable::now();
    $runId = (int) DB::scalar("SELECT nextval('check_runs_id_seq')");
    $check->update(['active_run_id' => $runId, 'run_started_at' => $at]);
    $context = new CheckContext($check->site_id, $check->id, $runId, $check->claim_token, $check->site->url, $at, $at->addMinute(), $check->executionConfig(), []);
    app(DnsStaging::class)->stage($context, 'snapshot', [[
        'dns_records' => [], 'raw_dns_records' => [], 'normalized_records' => [], 'issues' => [],
        'authoritative_nameservers' => [], 'baseline_generation' => 0, 'expected' => [],
    ]]);
    expect(DB::table('dns_observations')->where('run_id', $runId)->exists())->toBeTrue();
    $this->putJson('/api/monitors/'.$check->site_id, ['url' => 'https://updated.example'])->assertOk();
    expect(DB::table('dns_observations')->where('run_id', $runId)->exists())->toBeFalse();
});
