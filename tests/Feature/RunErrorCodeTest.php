<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Database\Seeders\Support\ReviewOutcomes;
use Heptapod\Contracts\CheckContext;
use Heptapod\Contracts\CheckError;
use Heptapod\Contracts\CheckOutcome;
use Heptapod\Contracts\CheckResult;
use Heptapod\Contracts\RunResult;
use Heptapod\Enums\IncidentCause;
use Heptapod\Models\Check;
use Heptapod\Models\CheckRun;
use Heptapod\Models\Event;
use Heptapod\Models\User;
use Heptapod\Settings\InstanceSettings;
use Heptapod\Testing\ClaimedRun;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\Recording\RecordableRun;
use Tests\Support\Recording\ResultRecorder;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-05T12:00:00Z'));
});

// Rows before the engine's error codes stored a PHP class name as `error.class`; both forms must read the same.

it('shows a result that failed its validation as an invalid result, from its code and from a legacy class', function (string $error): void {
    $owner = User::factory()->owner()->create();
    $check = Check::factory()->create(['latest_run_result' => CheckResult::Errored, 'summary' => 'checks.engine.errored']);
    $run = CheckRun::factory()->for($check)->create(['result' => RunResult::Errored, 'summary' => 'checks.engine.errored', 'error' => $error]);
    $check->update(['latest_run_id' => $run->id, 'latest_run_ended_at' => $run->ended_at]);

    $this->actingAs($owner)->get('/sites/'.$check->site_id.'/checks/'.$check->id)
        ->assertInertia(fn (Assert $page): Assert => $page->where('runs.0.summary', 'causes.engine.result_invalid')->where('runs.0.summary_params', []));
})->with([
    'code' => '{"code":"validation_failed","message":"{\"metrics.total\":[\"The metrics.total field is required.\"]}"}',
    'legacy class' => '{"class":"Illuminate\\\\Validation\\\\ValidationException","message":"{\"metrics.total\":[\"The metrics.total field is required.\"]}"}',
]);

it('changes a Down incident opened before the reclassification to a Check error without alerting again', function (): void {
    $check = Check::factory()->create(['failure_threshold' => 1]);
    $record = function (Closure $outcome) use ($check): void {
        $context = ClaimedRun::start($check->refresh(), CarbonImmutable::now('UTC'));
        app(ResultRecorder::class)->record(new RecordableRun($check->id, $context->claimToken, $context->startedAt, CarbonImmutable::now('UTC'), $outcome($context)));
        $this->travel(1)->minutes();
    };
    $record(fn (CheckContext $context): CheckOutcome => ReviewOutcomes::uptime($context, 0.2, 503));
    $settings = app(InstanceSettings::class);
    $settings->check_error_reclassified_at = CarbonImmutable::now('UTC')->toIso8601ZuluString('microsecond');
    $settings->save();

    $record(fn (): CheckOutcome => new CheckOutcome(RunResult::Errored, 'causes.engine.dns_query_failed', [], null,
        error: new CheckError('reclassified_check_error', 'DNS query failed.')));

    $changed = Event::query()->where('check_id', $check->id)->where('type', 'incident.cause_changed')->sole();
    expect($check->incidents()->sole()->cause)->toBe(IncidentCause::Errored)
        ->and($changed->suppressed)->toBeTrue()->and($changed->suppression_reason)->toBe('policy_reclassified');
});
