<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Checks\Execution\ClaimService;
use Heptapod\Checks\Execution\RunOrigin;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\RunPhase;
use Heptapod\Enums\HealthStatus;
use Heptapod\Jobs\RunCheck;
use Heptapod\Models\Check;
use Heptapod\Models\CheckRunAttempt;
use Heptapod\Models\DispatcherHeartbeat;
use Heptapod\Models\SystemIssue;
use Heptapod\Models\User;
use Heptapod\Queries\ShellHealthReader;
use Heptapod\SystemHealth\EvaluateSystemIssues;
use Heptapod\SystemHealth\ReadSystemHealth;
use Heptapod\SystemHealth\SystemIssueKind;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-28T12:00:00Z'));
    // A private Redis and cache namespace: a scheduler tick or evaluator record left by another test must not decide health here.
    $prefix = 'rust-engine-coexistence-test:'.Str::uuid().':';
    config(['database.redis.options.prefix' => $prefix, 'cache.prefix' => $prefix]);
    Redis::purge('default');
    Redis::purge('cache');
    Cache::purge('redis');
    Queue::fake();
});

it('relinquishes configured check types to the rust engine only per-type while a fresh rust heartbeat advertises that type', function (): void {
    config()->set('heptapod.rust_engine_check_types', [CheckKey::Uptime->value, CheckKey::Dns->value]);

    $uptime = Check::factory()->create(['type' => CheckKey::Uptime, 'next_run_at' => now()->subMinute()]);
    $dns = Check::factory()->create(['type' => CheckKey::Dns, 'next_run_at' => now()->subMinute()]);

    // Fresh Rust engine heartbeat advertises ONLY uptime -> PHP skips uptime and STILL dispatches dns (never stranded).
    DispatcherHeartbeat::query()->create([
        'id' => 'rust-engine:uptime:test-host',
        'last_seen_at' => now()->subSeconds(10),
    ]);

    expect(app(ClaimService::class)->dispatchDue())->toBe(1)
        ->and($uptime->refresh()->claim_token)->toBeNull()
        ->and($dns->refresh()->claim_token)->not->toBeNull();
    Queue::assertPushed(RunCheck::class, fn (RunCheck $job): bool => $job->checkId === $dns->id);
    Queue::assertNotPushed(RunCheck::class, fn (RunCheck $job): bool => $job->checkId === $uptime->id);

    // Stale Rust heartbeat (>60s old) -> PHP reclaims uptime ownership so checks are never stranded.
    DispatcherHeartbeat::query()->where('id', 'rust-engine:uptime:test-host')->update([
        'last_seen_at' => now()->subSeconds(61),
    ]);

    expect(app(ClaimService::class)->dispatchDue())->toBe(1)
        ->and($uptime->refresh()->claim_token)->not->toBeNull();
    Queue::assertPushed(RunCheck::class, fn (RunCheck $job): bool => $job->checkId === $uptime->id);
});

it('wakes the rust engine via pg_notify for manual runs when alive and falls back to RunCheck when absent', function (): void {
    config()->set('heptapod.rust_engine_check_types', [CheckKey::Uptime->value]);

    $uptimeAlive = Check::factory()->create(['type' => CheckKey::Uptime, 'next_run_at' => now()->addHour()]);
    DispatcherHeartbeat::query()->create([
        'id' => 'rust-engine:uptime:test-host',
        'last_seen_at' => now()->subSeconds(5),
    ]);

    $notified = [];
    DB::listen(static function ($query) use (&$notified): void {
        if (str_contains($query->sql, 'heptapod_engine_wake')) {
            $notified[] = $query->bindings;
        }
    });

    $attempt = app(ClaimService::class)->runNow($uptimeAlive->id, RunOrigin::System);

    expect($attempt)->toBeInstanceOf(CheckRunAttempt::class)
        ->and($attempt->phase)->toBe(RunPhase::Queued)
        ->and($uptimeAlive->refresh()->claim_token)->toBe($attempt->claim_token)
        ->and($notified)->toBe([[(string) $uptimeAlive->id]])
        // Held only as long as a heartbeat counts: if the engine died just before, PHP takes the run over after 60 s,
        // instead of the check waiting out the 600 s queued lease.
        ->and($uptimeAlive->dispatched_at->diffInSeconds($uptimeAlive->lease_expires_at))->toEqual(60);
    Queue::assertNotPushed(RunCheck::class);

    // Without any live Rust heartbeat for uptime, manual runs fall back to the PHP queue.
    DispatcherHeartbeat::query()->where('id', 'rust-engine:uptime:test-host')->delete();
    $uptimeFallback = Check::factory()->create(['type' => CheckKey::Uptime, 'next_run_at' => now()->addHour()]);

    $fallbackAttempt = app(ClaimService::class)->runNow($uptimeFallback->id, RunOrigin::System);

    expect($fallbackAttempt)->toBeInstanceOf(CheckRunAttempt::class)
        ->and($uptimeFallback->refresh()->claim_token)->toBe($fallbackAttempt->claim_token);
    Queue::assertPushed(RunCheck::class, fn (RunCheck $job): bool => $job->checkId === $uptimeFallback->id);
});

it('excludes rust engine heartbeats from php dispatcher health checks', function (): void {
    // Only a fresh Rust heartbeat exists; the PHP dispatcher is down/stale.
    DispatcherHeartbeat::query()->create([
        'id' => 'rust-engine:uptime:test-host',
        'last_seen_at' => now(),
    ]);
    DispatcherHeartbeat::query()->create([
        'id' => 'php-dispatcher:1',
        'last_seen_at' => now()->subMinutes(10),
    ]);

    app(EvaluateSystemIssues::class)(now()->toImmutable());
    $health = app(ReadSystemHealth::class)();
    $owner = User::factory()->owner()->create();
    $shell = app(ShellHealthReader::class)->read($owner);

    expect(SystemIssue::query()->where('kind', SystemIssueKind::SchedulerStale)->whereNull('resolved_at')->exists())->toBeTrue()
        ->and($health->dispatcher->status)->toBe(HealthStatus::Down)
        ->and($shell->status)->toBe(HealthStatus::Down)
        ->and($shell->dispatcher_at)->toBe(now()->subMinutes(10)->toIso8601String());
});
