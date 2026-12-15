<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Addons\ApplicationHealth\ApplicationHealthPersistence;
use Heptapod\Checks\History\AddonHistoryRetention;
use Heptapod\Contracts\CheckContext;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\RunReference;
use Heptapod\Models\Check;
use Heptapod\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../Pest.php';

/** Stages the DiskSpace component of applicationHealthPayload() for one attempt, as the engine stages it. */
function stageApplicationHealth(Check $check, CheckContext $context): void
{
    $id = app(ApplicationHealthPersistence::class)->components($check->id, ['DiskSpace'])[hash('sha256', 'DiskSpace')]['id'];
    app(CheckRegistry::class)->get(CheckKey::ApplicationHealth)->persistence()->stage($context, 'components', [['components' => [[
        'snapshot' => ['id' => $id, 'name' => 'DiskSpace', 'label' => 'Disk space', 'status' => 'ok', 'notificationMessage' => 'Disk usage at 70%',
            'shortSummary' => '70%', 'meta' => ['disk_space_used_percentage' => 70], 'latest_result' => 'succeeded', 'unresolved_result' => null],
        'change_identity' => hash('sha256', 'ok'),
    ]]]]);
}

it('isolates attempts and makes publication transactional and idempotent', function (): void {
    $check = applicationHealthCheck();
    $first = applicationHealthContext($check);
    $other = applicationHealthContext($check, $first->runId);
    stageApplicationHealth($check, $first);
    stageApplicationHealth($check, $other);
    $run = new RunReference($first->runId, CarbonImmutable::parse('2026-10-01T12:00:00.123456Z'));
    $store = app(CheckRegistry::class)->get(CheckKey::ApplicationHealth)->persistence();
    $store->finalize($run, (string) Str::uuid());
    expect(DB::table('application_health_components')->value('snapshot'))->toBeNull();
    expect(function () use ($store, $run, $first): void {
        DB::transaction(function () use ($store, $run, $first): void {
            $store->finalize($run, $first->claimToken);
            throw new RuntimeException('recorder rollback');
        });
    })->toThrow(RuntimeException::class, 'recorder rollback');
    expect(DB::table('application_health_components')->value('snapshot'))->toBeNull()
        ->and(DB::table('application_health_snapshots')->whereNotNull('run_ended_at')->count())->toBe(0);

    $store->finalize($run, $other->claimToken);
    $store->finalize($run, $other->claimToken);
    $store->discard($first->runId, $first->claimToken);
    $store->discard($first->runId, $first->claimToken);
    $store->discard($first->runId, $other->claimToken);

    expect(DB::table('application_health_snapshots')->sole()->claim_token)->toBe($other->claimToken)
        ->and(DB::table('application_health_snapshots')->value('run_ended_at'))->toContain('.123456')
        ->and(DB::table('application_health_components')->value('active'))->toBeTrue();
    expect(fn () => stageApplicationHealth($check, $other))->toThrow(LogicException::class, 'Cannot stage an accepted');
    expect(fn () => $store->finalize(new RunReference($run->id, $run->endedAt->addSecond()), $other->claimToken))->toThrow(LogicException::class, 'different run timestamp');
    $absent = new RunReference($run->id + 1, $run->endedAt);
    $store->finalize($absent, $first->claimToken);
    $store->discard($absent->id, $first->claimToken);
    expect(DB::table('application_health_snapshots')->count())->toBe(1);
});

it('rejects foreign components and unsupported or malformed staging datasets', function (): void {
    $check = applicationHealthCheck();
    $context = applicationHealthContext($check);
    stageApplicationHealth($check, $context);
    $rows = json_decode(DB::table('application_health_snapshots')->value('components'), true, flags: JSON_THROW_ON_ERROR);
    $other = applicationHealthContext(applicationHealthCheck());
    $store = app(CheckRegistry::class)->get(CheckKey::ApplicationHealth)->persistence();

    expect(fn () => $store->stage($other, 'components', [['components' => $rows]]))->toThrow(InvalidArgumentException::class, 'another check');
    expect(fn () => $store->stage($context, 'other', [[]]))->toThrow(InvalidArgumentException::class);
    expect(fn () => $store->stage($context, 'components', []))->toThrow(InvalidArgumentException::class);
    expect(DB::table('application_health_snapshots')->count())->toBe(1);
});

it('keeps the newest accepted empty health snapshot when pruning past raw retention', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-01T12:00:00Z'));
    $check = applicationHealthCheck();
    recordApplicationHealth($check, ['checkResults' => []]);
    $firstRunId = $check->refresh()->latest_run_id;

    $this->travelTo(CarbonImmutable::parse('2026-10-02T12:00:00Z'));
    recordApplicationHealth($check, ['checkResults' => []]);
    $secondRunId = $check->refresh()->latest_run_id;
    expect(DB::table('application_health_snapshots')->where('check_id', $check->id)->whereNotNull('run_ended_at')->count())->toBe(2);

    $this->travelTo(CarbonImmutable::parse('2026-12-01T12:00:00Z'));
    app(AddonHistoryRetention::class)->prune(CarbonImmutable::now()->subDays(31));

    expect(DB::table('application_health_snapshots')->where('check_id', $check->id)->pluck('run_id')->all())
        ->toBe([$secondRunId])
        ->and($firstRunId)->not->toBe($secondRunId);

    $owner = User::factory()->owner()->create();
    $this->actingAs($owner)->get('/sites/'.$check->site_id.'/checks/'.$check->id)->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('history.last_valid_run_id', $secondRunId)
            ->where('history.components', []));
});

it('keeps vanished component identities after raw retention', function (): void {
    $check = applicationHealthCheck();
    recordApplicationHealth($check, applicationHealthPayload());
    $componentId = DB::table('application_health_components')->value('id');
    $this->travel(1)->minutes();
    recordApplicationHealth($check, ['checkResults' => []]);
    expect(DB::table('application_health_components')->value('active'))->toBeFalse();
    app(AddonHistoryRetention::class)->prune(CarbonImmutable::now()->addDay());
    expect(DB::table('application_health_snapshots')->count())->toBe(1);
    $this->travel(1)->minutes();

    recordApplicationHealth($check, applicationHealthPayload('ok', 'Disk usage at 71%'));

    expect(DB::table('application_health_components')->sole()->id)->toBe($componentId)
        ->and(DB::table('application_health_components')->value('active'))->toBeTrue();
});
