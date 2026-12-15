<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Addons\Channels\RenderedAlert;
use Heptapod\Checks\CheckRunPresentations;
use Heptapod\Contracts\AlertPreviewRenderer;
use Heptapod\Contracts\CheckHeadline;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckResult;
use Heptapod\Contracts\CheckRunPresentationData;
use Heptapod\Contracts\CheckRunPresentationPartData;
use Heptapod\Contracts\RunResult;
use Heptapod\Events\Notifications\NotificationMessage;
use Heptapod\Models\CheckRunAttempt;
use Heptapod\Models\Event;
use Heptapod\Models\Incident;
use Heptapod\Models\NotificationDestination;
use Heptapod\Models\User;
use Heptapod\Support\Api\TrustedSummary;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

require_once __DIR__.'/../Pest.php';

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-22T12:00:00Z'));
});

it('records an audit over its budget as a Check error without an incident, while a page that fails to load still opens one', function (): void {
    $check = lighthouseCheck();
    $overrun = lighthouseFailure('audit_budget_exceeded', ['seconds' => 150, 'stage' => 'gathering']);
    foreach ([1, 2] as $day) {
        $this->travel(1)->day();
        expect(runLighthouse($check, $overrun)->result)->toBe(RunResult::Errored);
    }

    expect($check->refresh()->latest_run_result)->toBe(CheckResult::Errored)
        ->and($check->summary)->toBe('lighthouse.cause.audit_budget_exceeded')
        ->and(Incident::query()->where('check_id', $check->id)->exists())->toBeFalse()
        ->and(Event::query()->where('check_id', $check->id)->where('type', 'like', 'incident.%')->exists())->toBeFalse();

    $this->travel(1)->day();
    runLighthouse($check, lighthouseFailure('page_load_failed', ['stage' => 'navigation']));
    $incident = Incident::query()->where('check_id', $check->id)->sole();
    expect($incident->resolved_at)->toBeNull()
        ->and(Event::query()->where('incident_id', $incident->id)->where('type', 'incident.opened')->sole()->suppressed)->toBeFalse();

    // A later overrun says nothing about the page: the real failure's incident stays open.
    $this->travel(1)->day();
    runLighthouse($check, $overrun);
    expect($incident->refresh()->resolved_at)->toBeNull();
});

it('quietly ends an incident an audit over its budget opened before overruns stopped opening incidents', function (): void {
    $check = lighthouseCheck();
    runLighthouse($check, lighthouseFailure('page_hung', ['stage' => 'navigation']));
    // The opening snapshot as the recorder stored it when an overrun still opened an incident (reef incident 422).
    $incident = Incident::query()->where('check_id', $check->id)->sole();
    $incident->update(['evidence' => [...$incident->evidence, 'summary' => 'lighthouse.cause.audit_budget_exceeded', 'summary_params' => ['seconds' => 150]]]);
    $this->travel(1)->day();

    runLighthouse($check, lighthouseFailure('audit_budget_exceeded', ['seconds' => 150, 'stage' => 'gathering']));

    $resolved = Event::query()->where('incident_id', $incident->id)->where('type', 'incident.resolved')->sole();
    expect($incident->refresh()->resolved_at)->not->toBeNull()
        ->and($resolved->only(['suppressed', 'suppression_reason']))->toBe(['suppressed' => true, 'suppression_reason' => 'monitor_side'])
        ->and($check->refresh()->latest_run_result)->toBe(CheckResult::Errored);
});

it('updates an errored incident to the latest named cause without a cause-changed event', function (): void {
    $check = lighthouseCheck();
    runLighthouse($check, lighthouseFailure('audit_incomplete'));
    $incident = Incident::query()->where('check_id', $check->id)->whereNull('resolved_at')->sole();

    $run = runLighthouse($check, lighthouseFailure('page_hung', ['stage' => 'navigation']));

    expect($run->summary)->toBe('lighthouse.cause.page_hung');
    expect(Incident::query()->where('check_id', $check->id)->whereNull('resolved_at')->sole()->id)->toBe($incident->id);
    expect(DB::table('events')->where('check_id', $check->id)->where('type', 'incident.cause_changed')->count())->toBe(0);
});

it('retains a 500-character diagnostic and projects stage and diagnostic as secondary facts', function (): void {
    $check = lighthouseCheck();

    $run = runLighthouse($check, lighthouseFailure('audit_budget_exceeded', ['seconds' => 120, 'stage' => 'gathering', 'message' => str_repeat('ü', 499).'😀']));
    $presentation = app(CheckRunPresentations::class)->forRun($check, $run);
    $summary = TrustedSummary::project($run->summary, $run->summary_params);

    expect($run->summary_params['message'])->toBe(str_repeat('ü', 499).'😀');
    expect($presentation->parts[0]->key)->toBe('lighthouse.cause.audit_budget_exceeded');
    expect($presentation->details[0]->key)->toBe('lighthouse.stopped_during');
    expect($presentation->details[0]->labels)->toBe(['stage_label' => 'lighthouse.stage.gathering']);
    expect($presentation->details[1]->untrustedFields())->toBe(['message' => 'error_message']);
    expect($presentation->details)->toHaveCount(2);
    expect((array) $summary['params'])->toBe(['seconds' => 120]);
    expect((array) $summary['untrusted_params'])->toBe(['stage' => 'gathering', 'message' => str_repeat('ü', 499).'😀']);
});

it('exposes the recorded stage and diagnostic in both run-history and check-page presentations', function (): void {
    $user = User::factory()->owner()->create(['locale' => 'en']);
    $check = lighthouseCheck();
    runLighthouse($check, lighthouseFailure('page_hung', ['stage' => 'navigation', 'message' => 'Recorded diagnostic']));

    $this->actingAs($user)->get('/system/runs?check='.$check->id)->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
        ->where('runs.0.presentation.parts.0.key', 'lighthouse.cause.page_hung')
        ->where('runs.0.presentation.details.0.labels.stage_label', 'lighthouse.stage.navigation')
        ->where('runs.0.presentation.details.1.params.message', 'Recorded diagnostic'));
    $this->get('/sites/'.$check->site_id.'/checks/'.$check->id)->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
        ->where('check.presentation.parts.0.key', 'lighthouse.cause.page_hung')
        ->where('check.presentation.details.0.labels.stage_label', 'lighthouse.stage.navigation')
        ->where('check.presentation.details.1.params.message', 'Recorded diagnostic'));
});

it('renders the bounded unrecognised event only as an untrusted secondary fact', function (): void {
    $event = str_repeat('A', 64);
    $check = lighthouseCheck();
    $run = runLighthouse($check, lighthouseFailure('page_hung', ['stage' => 'auditing', 'last_unrecognised_event' => $event]));
    $presentation = app(CheckRunPresentations::class)->forRun($check, $run);
    expect($run->summary_params['last_unrecognised_event'])->toBe($event);
    expect($presentation->parts[0]->params)->not->toHaveKey('last_unrecognised_event');
    expect($presentation->details[1]->key)->toBe('lighthouse.last_unrecognised_event');
    expect($presentation->details[1]->untrustedFields())->toBe(['last_unrecognised_event' => 'last_unrecognised_event']);
    expect((array) TrustedSummary::project($run->summary, $run->summary_params)['untrusted_params'])->toBe(['stage' => 'auditing', 'last_unrecognised_event' => $event]);
});

it('records a load timeout as a warning with scores and resolves a check-error incident', function (): void {
    $check = lighthouseCheck();
    runLighthouse($check, lighthouseFailure('page_hung'));
    $incident = Incident::query()->where('check_id', $check->id)->whereNull('resolved_at')->sole();

    $run = runLighthouse($check, 100, loadTimedOut: true);

    expect($run->result)->toBe(RunResult::Warning);
    expect($run->summary)->toBe('lighthouse.load_timed_out');
    expect($run->metrics)->toMatchArray(['performance_score' => 100, 'accessibility_score' => 96, 'best_practices_score' => 100, 'seo_score' => 80]);
    expect($run->evidence['load_timed_out'])->toBeTrue();
    expect(DB::table('lighthouse_reports')->where('run_id', $run->id)->count())->toBe(1);
    expect($incident->refresh()->resolved_at)->not->toBeNull();
    expect(Incident::query()->where('check_id', $check->id)->whereNull('resolved_at')->count())->toBe(0);
    expect(app(CheckRunPresentations::class)->forRun($check, $run)->parts[0]->key)->toBe('lighthouse.presentation.load_timed_out');
});

it('names the score finding first and the load timeout second in headline, history and mail', function (bool $withBaseline, array $thresholds, array $keys, string $headline, string $historyLabel): void {
    $check = lighthouseCheck(['notification_settings' => $thresholds]);
    if ($withBaseline) {
        // The accepted run (performance 100) becomes the drop baseline for the next run.
        expect(runLighthouse($check)->result)->toBe(RunResult::Succeeded);
    }

    $run = runLighthouse($check, 34, loadTimedOut: true);

    expect($run->summary)->toBe('lighthouse.warning');
    $presentation = app(CheckRunPresentations::class)->forRun($check, $run);
    expect(array_map(static fn (CheckRunPresentationPartData $part): string => $part->key, $presentation->parts))->toBe($keys);
    expect(CheckHeadline::format($presentation, 'en', CheckKey::Lighthouse))->toBe('Lighthouse: '.$headline)->not->toContain('and 1 more');
    $history = $presentation->history_label ?? throw new LogicException('Mixed runs need a history label.');
    expect(CheckHeadline::format(new CheckRunPresentationData([$history]), 'en'))
        ->toBe($historyLabel);
    $event = Event::query()->where('type', 'check.result_changed')->where('payload->run_id', $run->id)->sole();
    $destination = NotificationDestination::factory()->create(['locale' => 'en']);
    $message = app(NotificationMessage::class)->build($event, $destination);
    expect($message->mailContext)->not->toBeNull();
    $mail = app(AlertPreviewRenderer::class)->render($message, 'en', 'UTC', 'Heptapod', 'https://heptapod.example');
    expect(html_entity_decode($mail['html'], ENT_QUOTES | ENT_HTML5))->toContain($headline)->not->toContain('and 1 more');
    expect(new RenderedAlert($message, 'en', 'UTC', 'Heptapod', 'https://heptapod.example')->headline())->toBe('Lighthouse: '.$headline);
})->with([
    'one score' => [false, ['performance' => 50],
        ['lighthouse.presentation.below', 'lighthouse.presentation.load_timed_out_continuation'],
        'Performance 34 (below 50), page loaded too slowly so scores may be incomplete.',
        'Performance below threshold, page loaded too slowly so scores may be incomplete.'],
    'two scores name all three parts' => [false, ['performance' => 50, 'seo' => 100],
        ['lighthouse.presentation.below', 'lighthouse.presentation.load_timed_out_continuation', 'lighthouse.presentation.below'],
        'Performance 34 (below 50), page loaded too slowly so scores may be incomplete, SEO 80 (below 100).',
        'Performance below threshold, page loaded too slowly so scores may be incomplete.'],
    'three scores fold behind the timeout' => [false, ['performance' => 50, 'accessibility' => 100, 'seo' => 100],
        ['lighthouse.presentation.below', 'lighthouse.presentation.load_timed_out_continuation', 'lighthouse.presentation.below', 'lighthouse.presentation.below'],
        'Performance 34 (below 50), page loaded too slowly so scores may be incomplete, and 2 more.',
        'Performance below threshold, page loaded too slowly so scores may be incomplete.'],
    'drop without threshold' => [true, [],
        ['lighthouse.presentation.dropped', 'lighthouse.presentation.load_timed_out_continuation'],
        'Performance 34 (down 66 from 100), page loaded too slowly so scores may be incomplete.',
        'Performance dropped, page loaded too slowly so scores may be incomplete.'],
    'drop below threshold' => [true, ['performance' => 50],
        ['lighthouse.presentation.below_and_dropped', 'lighthouse.presentation.load_timed_out_continuation'],
        'Performance 34 (below 50, down 66 from 100), page loaded too slowly so scores may be incomplete.',
        'Performance below threshold, page loaded too slowly so scores may be incomplete.'],
]);

it('maps only the exact legacy 502 text at display time in UI and API', function (string $message, string $key): void {
    $user = User::factory()->owner()->create(['locale' => 'en']);
    $check = lighthouseCheck();
    $run = runLighthouse($check, lighthouseFailure('page_hung'));
    $run->update(['summary' => 'causes.error', 'summary_params' => ['message' => $message], 'error' => json_encode(['class' => UnexpectedValueException::class, 'message' => $message], JSON_THROW_ON_ERROR)]);

    $this->actingAs($user)->get('/system/runs?check='.$check->id)->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
        ->where('runs.0.presentation.parts.0.key', $key));
    $token = $user->createToken('Lighthouse legacy display', ['checks:read', 'incidents:read'])->plainTextToken;
    $attempt = CheckRunAttempt::query()->where('check_id', $check->id)->sole();
    $this->withToken($token)->getJson('/api/runs/attempt:'.$attempt->id)
        ->assertJsonPath('result.headline_parts.reasons.0.key', $key);
    $incident = Incident::query()->where('check_id', $check->id)->sole();
    $this->withToken($token)->getJson('/api/incidents/'.$incident->id)
        ->assertJsonPath('data.current_evidence.summary.template', $key);
    expect($run->refresh()->summary)->toBe('causes.error');
    expect($run->summary_params)->toBe(['message' => $message]);
})->with([
    ['Lighthouse service returned HTTP 502.', 'causes.engine.lighthouse_incomplete'],
    ['Lighthouse service returned HTTP 503.', 'causes.error'],
    ['Lighthouse service returned HTTP 502. Extra', 'causes.error'],
]);

it('stores reached stage seconds and presents them only as ordered run details', function (): void {
    $check = lighthouseCheck();

    $run = runLighthouse($check, lighthouseFailure('audit_budget_exceeded', ['seconds' => 150, 'stage' => 'gathering',
        'stage_seconds_browser_launch' => 3, 'stage_seconds_navigation' => 47, 'stage_seconds_gathering' => 100]));
    $presentation = app(CheckRunPresentations::class)->forRun($check, $run);

    expect($run->summary_params)->toHaveCount(5)->toMatchArray(['seconds' => 150, 'stage' => 'gathering',
        'stage_seconds_browser_launch' => 3, 'stage_seconds_navigation' => 47, 'stage_seconds_gathering' => 100]);
    expect($presentation->parts[0]->params)->toBe(['seconds' => 150]);
    expect(array_map(static fn (CheckRunPresentationPartData $part): string => $part->key, $presentation->details))->toBe([
        'lighthouse.stopped_during', 'lighthouse.stage_seconds', 'lighthouse.stage_seconds', 'lighthouse.stage_seconds',
    ]);
    expect($presentation->details[1]->labels)->toBe(['stage_label' => 'lighthouse.stage.browser_launch']);
    expect($presentation->details[1]->params)->toBe(['seconds' => 3]);
    expect($presentation->details[2]->labels)->toBe(['stage_label' => 'lighthouse.stage.navigation']);
    expect($presentation->details[2]->params)->toBe(['seconds' => 47]);
    expect($presentation->details[3]->labels)->toBe(['stage_label' => 'lighthouse.stage.gathering']);
    expect($presentation->details[3]->params)->toBe(['seconds' => 100]);
});
