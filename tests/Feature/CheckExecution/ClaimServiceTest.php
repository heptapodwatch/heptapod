<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Checks\Execution\ClaimService;
use Heptapod\Checks\Execution\ExecutionBudget;
use Heptapod\Checks\Execution\RunOrigin;
use Heptapod\Contracts\RunPhase;
use Heptapod\Jobs\RunCheck;
use Heptapod\Models\Check;
use Heptapod\Models\CheckRunAttempt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-28T12:00:00Z'));
    Queue::fake();
});

it('uses the same lease for manual requests and preserves future scheduled cadence', function (): void {
    $check = Check::factory()->create(['next_run_at' => now()->addHour()]);
    $due = $check->next_run_at;
    $claims = app(ClaimService::class);

    expect($claims->runNow($check->id, RunOrigin::System))->not->toBeNull()
        ->and($claims->runNow($check->id, RunOrigin::System))->toBeNull()
        ->and($check->refresh()->manual_run)->toBeTrue()
        ->and($check->next_run_at->equalTo($due))->toBeTrue();
    $check->site->update(['paused_at' => now()]);
    $check->update(['lease_expires_at' => now()->subSecond()]);
    expect($claims->runNow($check->id, RunOrigin::System))->toBeNull();
    $check->site->update(['paused_at' => null]);
    $check->update(['enabled' => false]);
    expect($claims->runNow($check->id, RunOrigin::System))->toBeNull()
        ->and($claims->runNow(PHP_INT_MAX, RunOrigin::System))->toBeNull();
    $claims->revoke($check);
    expect($check->refresh()->manual_run)->toBeFalse();
});

it('hands a run request to the engine with a queued lease and a wake notification, and queues no PHP check job', function (): void {
    $check = Check::factory()->create(['next_run_at' => now()->addHour()]);
    $notified = [];
    DB::listen(static function ($query) use (&$notified): void {
        if (str_contains($query->sql, 'heptapod_engine_wake')) {
            $notified[] = $query->bindings;
        }
    });

    $attempt = app(ClaimService::class)->runNow($check->id, RunOrigin::System);

    expect($attempt)->toBeInstanceOf(CheckRunAttempt::class)
        ->and($attempt->phase)->toBe(RunPhase::Queued)
        ->and($check->refresh()->claim_token)->toBe($attempt->claim_token)
        ->and($notified)->toBe([[(string) $check->id]])
        // If the engine is away, its own dispatcher replaces the claim once this lease expires.
        ->and($check->dispatched_at->diffInSeconds($check->lease_expires_at))->toEqual(ExecutionBudget::queuedLease(60, 'checks-fast'));
    Queue::assertNotPushed(RunCheck::class);
});
