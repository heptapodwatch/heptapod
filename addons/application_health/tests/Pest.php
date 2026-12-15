<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Database\Seeders\Support\ReviewOutcomes;
use Heptapod\Addons\ApplicationHealth\ApplicationHealthEvidence;
use Heptapod\Addons\ApplicationHealth\ApplicationHealthMetrics;
use Heptapod\Checks\Recording\RecordableRun;
use Heptapod\Checks\Recording\ResultRecorder;
use Heptapod\Contracts\CheckContext;
use Heptapod\Contracts\CheckError;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckOutcome;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\RunResult;
use Heptapod\Models\Check;
use Heptapod\Models\Site;
use Heptapod\Testing\ClaimedRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in(__DIR__.'/Feature');

/** @param array<string, mixed> $config */
function applicationHealthCheck(array $config = [], ?Site $site = null): Check
{
    $schema = app(CheckRegistry::class)->get(CheckKey::ApplicationHealth)->definition()->configSchema;

    return Check::factory()->for($site ?? Site::factory())->create(['type' => CheckKey::ApplicationHealth, 'config' => $schema->validateConfig([
        'result_url' => 'http://fixtures.test/application-health/ok', 'secret' => 'fixture-secret', ...$config,
    ])]);
}

/**
 * Records one application health run as the engine records it: the components of the endpoint's report, or a Check
 * error when the endpoint was unreachable.
 *
 * @param  array{checkResults: list<array{name: string, label: string, status: string, shortSummary: string, notificationMessage?: string, meta?: array<int|string, mixed>}>}|null  $payload
 */
function recordApplicationHealth(Check $check, ?array $payload): void
{
    $context = ClaimedRun::start($check->refresh(), CarbonImmutable::now()->subSecond());
    $outcome = $payload === null
        ? new CheckOutcome(RunResult::Errored, 'application_health.unreachable', [], new ApplicationHealthMetrics(0, 0, 0, null, null),
            new ApplicationHealthEvidence('unreachable', null, null, [], 'connect'), error: new CheckError(RuntimeException::class, 'Outbound HTTP failed: connect.'))
        : ReviewOutcomes::applicationHealth($context, $payload['checkResults']);
    if (! app(ResultRecorder::class)->record(new RecordableRun($check->id, $context->claimToken, $context->startedAt, CarbonImmutable::now(), $outcome))->accepted) {
        throw new LogicException('Application health run was rejected.');
    }
}

/** @return array{finishedAt: int, checkResults: list<array<string, mixed>>} */
function applicationHealthPayload(string $status = 'ok', string $message = 'Disk usage at 70%'): array
{
    return ['finishedAt' => time(), 'checkResults' => [[
        'name' => 'DiskSpace', 'label' => 'Disk space', 'status' => $status,
        'notificationMessage' => $message, 'shortSummary' => '70%', 'meta' => ['disk_space_used_percentage' => 70],
    ]]];
}

function applicationHealthContext(Check $check, ?int $runId = null, ?string $token = null): CheckContext
{
    $at = CarbonImmutable::now();

    return new CheckContext($check->site_id, $check->id, $runId ?? (int) DB::scalar("SELECT nextval('check_runs_id_seq')"),
        $token ?? (string) Str::uuid(), $check->site->url, $at, $at->addSeconds(30), $check->executionConfig(), []);
}
