<?php

declare(strict_types=1);

use Database\Seeders\Support\ReviewOutcomes;
use Heptapod\Checks\Recording\RecordableRun;
use Heptapod\Checks\Recording\ResultRecorder;
use Heptapod\Contracts\CheckContext;
use Heptapod\Contracts\CheckError;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckOutcome;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\RunResult;
use Heptapod\Models\Check;
use Heptapod\Models\CheckRun;
use Heptapod\Models\Site;
use Heptapod\Testing\ClaimedRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in(__DIR__.'/Feature');

/** @param array<string, mixed> $config */
function lighthouseCheck(array $config = []): Check
{
    $site = Site::factory()->create(['url' => 'https://example.com/']);
    $definition = app(CheckRegistry::class)->get(CheckKey::Lighthouse)->definition();

    return Check::factory()->create(['site_id' => $site->id, 'type' => CheckKey::Lighthouse,
        'interval_seconds' => $definition->defaultInterval, 'config' => $definition->configSchema->validateConfig($config)]);
}

/** Records one Lighthouse run as the engine records it: a scored audit (staged report) or a Check error. */
function runLighthouse(Check $check, CheckOutcome|int $outcome = 100, bool $loadTimedOut = false): CheckRun
{
    $context = ClaimedRun::start($check->refresh(), now()->toImmutable()->subSecond());
    app(ResultRecorder::class)->record(new RecordableRun($check->id, $context->claimToken, $context->startedAt, now()->toImmutable(),
        is_int($outcome) ? ReviewOutcomes::lighthouse($context, $outcome, $loadTimedOut) : $outcome));
    test()->travel(1)->minutes();

    return CheckRun::query()->where('check_id', $check->id)->orderByDesc('id')->firstOrFail();
}

/**
 * The Check error the engine records for an audit that ended early with $code; an audit over its budget is monitor-side.
 *
 * @param  array<string, int|string>  $params
 */
function lighthouseFailure(string $code, array $params = []): CheckOutcome
{
    return new CheckOutcome(RunResult::Errored, $code === 'audit_incomplete' ? 'causes.engine.lighthouse_incomplete' : 'lighthouse.cause.'.$code, $params, null,
        error: new CheckError('Heptapod\\Addons\\Lighthouse\\LighthouseAuditFailed', 'Lighthouse audit ended: '.$code.'.'),
        monitorOutage: $code === 'audit_budget_exceeded');
}

/** A Lighthouse run the browser did not complete. */
function lighthouseTimeout(): CheckOutcome
{
    return new CheckOutcome(RunResult::Errored, 'checks.engine.errored', [], null, error: new CheckError(RuntimeException::class, 'Browser did not complete.'));
}

/** Stages one scored report for $context, as the engine does before the recorder accepts the run. */
function stageLighthouseReport(CheckContext $context): void
{
    ReviewOutcomes::lighthouse($context, 100);
}
