<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Addons\CertificateHealth\CertificateMetrics;
use Heptapod\Addons\CertificateHealth\CertificateSnapshot;
use Heptapod\Addons\Channels\RenderedAlert;
use Heptapod\Checks\History\AddonHistoryRetention;
use Heptapod\Contracts\CheckContext;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckOutcome;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\CheckResult;
use Heptapod\Contracts\RunReference;
use Heptapod\Contracts\RunResult;
use Heptapod\Events\Notifications\NotificationMessage;
use Heptapod\Models\Check;
use Heptapod\Models\CheckRun;
use Heptapod\Models\Event;
use Heptapod\Models\Incident;
use Heptapod\Models\Site;
use Heptapod\Models\User;
use Heptapod\Testing\ClaimedRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\Recording\RecordableRun;
use Tests\Support\Recording\ResultRecorder;
use Tests\Support\Recording\Staging\CertificateHealthStaging;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class);

/** @param array<string, mixed> $config */
function certificateContext(string $url = 'https://fixtures.test', array $config = [], ?CarbonImmutable $at = null): CheckContext
{
    $site = Site::factory()->create(['url' => $url]);
    $schema = app(CheckRegistry::class)->get(CheckKey::CertificateHealth)->definition()->configSchema;
    $check = Check::factory()->create(['site_id' => $site->id, 'type' => CheckKey::CertificateHealth, 'config' => $schema->validateConfig($config)]);
    $now = $at ?? CarbonImmutable::now();

    return new CheckContext($site->id, $check->id, (int) DB::scalar("SELECT nextval('check_runs_id_seq')"), (string) Str::uuid(), $url, $now, $now->addSeconds(30), $config, []);
}

function nextCertificateAttempt(CheckContext $context): CheckContext
{
    $now = CarbonImmutable::now();

    return new CheckContext($context->siteId, $context->checkId, (int) DB::scalar("SELECT nextval('check_runs_id_seq')"), (string) Str::uuid(), $context->url, $now, $now->addSeconds(30), $context->config, []);
}

/** The display snapshot the engine stages for a verified certificate of fixtures.test. */
function certificateSnapshot(string $validUntil = '2046-01-01T00:00:00+00:00'): CertificateSnapshot
{
    return new CertificateSnapshot([
        'fingerprint' => str_repeat('a', 64), 'issuer' => 'Heptapod Fixture CA', 'issuer_organization' => 'Heptapod Fixtures',
        'domain' => 'fixtures.test', 'additional_domains' => ['fixtures.test'], 'valid_from' => '2026-01-01T00:00:00+00:00',
        'valid_until' => $validUntil, 'signature_algorithm' => 'RSA-SHA256', 'is_valid' => true,
    ], [['type' => 'native_verification', 'passed' => true, 'label' => 'certificate_health.check.native_verification']], ['Heptapod Fixture CA']);
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-05T12:00:00Z'));
});

it('publishes only the specified attempt and rolls back all certificate writes with the recorder transaction', function (): void {
    $context = certificateContext();
    $other = new CheckContext($context->siteId, $context->checkId, $context->runId, (string) Str::uuid(), $context->url, $context->startedAt, $context->deadline, [], []);
    $persistence = app(CheckRegistry::class)->get(CheckKey::CertificateHealth)->persistence();
    app(CertificateHealthStaging::class)->stage($context, 'snapshot', [certificateSnapshot()->toArray()]);
    app(CertificateHealthStaging::class)->stage($other, 'snapshot', [certificateSnapshot()->toArray()]);
    $run = new RunReference($context->runId, CarbonImmutable::parse('2026-10-01T12:00:00.123456Z'));
    try {
        DB::transaction(function () use ($run, $context): void {
            app(CertificateHealthStaging::class)->finalize($run, $context->claimToken);
            throw new RuntimeException('recorder rollback');
        });
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('recorder rollback');
    }
    expect(DB::table('detected_certificates')->count())->toBe(0)->and(DB::table('certificate_health_snapshots')->whereNotNull('run_ended_at')->count())->toBe(0);
    app(CertificateHealthStaging::class)->finalize($run, $other->claimToken);
    app(CertificateHealthStaging::class)->finalize($run, $other->claimToken);
    $persistence->discard($context->runId, $context->claimToken);
    $persistence->discard($context->runId, $other->claimToken);
    expect(DB::table('certificate_health_snapshots')->count())->toBe(1)
        ->and(DB::table('certificate_health_snapshots')->value('claim_token'))->toBe($other->claimToken)
        ->and(DB::table('certificate_health_snapshots')->value('run_ended_at'))->toContain('.123456')
        ->and(DB::table('detected_certificates')->count())->toBe(1);
    expect(fn () => app(CertificateHealthStaging::class)->stage($other, 'snapshot', [certificateSnapshot()->toArray()]))->toThrow(LogicException::class, 'Cannot stage an accepted');
    expect(fn () => app(CertificateHealthStaging::class)->stage($context, 'other', [[]]))->toThrow(InvalidArgumentException::class);
    expect(fn () => app(CertificateHealthStaging::class)->stage($context, 'snapshot', []))->toThrow(InvalidArgumentException::class);
});

it('prunes raw snapshots and dead attempts but keeps detected certificate history', function (): void {
    $context = certificateContext();
    $persistence = app(CheckRegistry::class)->get(CheckKey::CertificateHealth)->persistence();
    app(CertificateHealthStaging::class)->stage($context, 'snapshot', [certificateSnapshot()->toArray()]);
    app(CertificateHealthStaging::class)->finalize(new RunReference($context->runId, $context->startedAt), $context->claimToken);
    $this->travel(1)->hours();
    $baseline = nextCertificateAttempt($context);
    app(CertificateHealthStaging::class)->stage($baseline, 'snapshot', [certificateSnapshot()->toArray()]);
    app(CertificateHealthStaging::class)->finalize(new RunReference($baseline->runId, $baseline->startedAt), $baseline->claimToken);
    $this->travel(61)->days();
    $abandoned = certificateContext('https://fixtures.test/abandoned');
    app(CertificateHealthStaging::class)->stage($abandoned, 'snapshot', [certificateSnapshot()->toArray()]);
    DB::table('certificate_health_snapshots')->where('run_id', $abandoned->runId)->update(['created_at' => now()->subHours(2)]);
    $fresh = certificateContext('https://fixtures.test/fresh');
    app(CertificateHealthStaging::class)->stage($fresh, 'snapshot', [certificateSnapshot()->toArray()]);
    $persistence->discard($abandoned->runId, $abandoned->claimToken);
    app(AddonHistoryRetention::class)->prune(CarbonImmutable::now()->subDays(31));
    expect(DB::table('certificate_health_snapshots')->orderBy('run_id')->pluck('run_id')->all())->toBe([$baseline->runId, $fresh->runId])->and(DB::table('detected_certificates')->count())->toBe(1);
});

it('rejects invalid threshold settings at the config boundary', function (mixed $value): void {
    try {
        app(CheckRegistry::class)->get(CheckKey::CertificateHealth)->definition()->configSchema->validateConfig(['expires_soon_threshold_in_days' => $value]);
        $this->fail('Invalid threshold accepted.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('values.expires_soon_threshold_in_days');
    }
})->with([-1, '14', 1.5]);

it('records certificate expiry facts before redacting query values from display evidence', function (): void {
    $at = CarbonImmutable::parse('2026-10-03T00:00:00Z');
    $this->travelTo($at);
    $check = Check::factory()->for(Site::factory()->state(['url' => 'https://fixtures.test?year=2046']))->create(['type' => CheckKey::CertificateHealth,
        'config' => app(CheckRegistry::class)->get(CheckKey::CertificateHealth)->definition()->configSchema->validateConfig(['expires_soon_threshold_in_days' => 10000])]);
    $context = ClaimedRun::start($check, $at->subSecond());
    $check->update(['latest_run_result' => CheckResult::Failed]);
    $incident = Incident::factory()->for($check)->create(['first_failure_at' => $at->subMinute(), 'opened_at' => $at->subMinute()]);
    $snapshot = certificateSnapshot();
    app(CertificateHealthStaging::class)->stage($context, 'snapshot', [$snapshot->toArray()]);
    app(ResultRecorder::class)->record(new RecordableRun($check->id, $context->claimToken, $context->startedAt, $at, new CheckOutcome(RunResult::Warning,
        'causes.certificate_expiry', ['days' => 7030, 'presentation' => 'direct'], new CertificateMetrics('Heptapod Fixture CA', str_repeat('a', 64), true), $snapshot)));

    $run = CheckRun::forRun(new RunReference($context->runId, $at))->firstOrFail();
    expect($run->summary)->toBe('causes.certificate_expiry')->and($run->summary_params)->toBe(['days' => 7030, 'presentation' => 'direct']);
    expect($run->evidence['certificate_details']['valid_until'])->toBe('[redacted]-01-01T00:00:00+00:00');
    expect($incident->refresh()->resolved_at->equalTo($at))->toBeTrue();
    $event = Event::query()->where('incident_id', $incident->id)->where('type', 'incident.resolved')->sole();
    $message = app(NotificationMessage::class)->build($event);
    expect(new RenderedAlert($message, 'en', 'UTC', 'Heptapod', 'https://heptapod.example')->details())
        ->toContain('Certificate expires in 7030 days')->not->toContain('2046');
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $props = $this->actingAs($owner)->get('/sites/'.$check->site_id.'/checks/'.$check->id)->assertOk()->inertiaProps();
    expect($props['check']['summary'])->toBe('causes.certificate_expiry')->and($props['check']['summary_params'])->toBe(['days' => 7030, 'presentation' => 'direct']);
    expect(json_encode($props['detail'], JSON_THROW_ON_ERROR))->not->toContain('2046');
});
