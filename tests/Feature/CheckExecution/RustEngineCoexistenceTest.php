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

it('leaves listed types of a pool without processes to the engine while it is away, and opens a System issue for them', function (): void {
    config()->set('heptapod.rust_engine_check_types', [CheckKey::Uptime->value, CheckKey::Sitemap->value, CheckKey::BrokenLinks->value, CheckKey::MixedContent->value]);
    config()->set('workers.pools.checks-heavy.processes', 0);
    $uptime = Check::factory()->create(['type' => CheckKey::Uptime, 'next_run_at' => now()->subMinute()]);
    $sitemap = Check::factory()->create(['type' => CheckKey::Sitemap, 'next_run_at' => now()->subMinute()]);
    $manual = Check::factory()->create(['type' => CheckKey::Sitemap, 'next_run_at' => now()->addHour()]);
    // The engine stopped eleven minutes ago.
    $stoppedAt = now()->subMinutes(11)->toImmutable();
    foreach (['uptime', 'sitemap', 'broken_links', 'mixed_content'] as $type) {
        DispatcherHeartbeat::query()->create(['id' => "rust-engine:{$type}:test-host:1", 'last_seen_at' => $stoppedAt]);
    }

    // PHP takes uptime back as before; the sitemap check stays due for the engine instead of a queue no worker reads.
    expect(app(ClaimService::class)->dispatchDue())->toBe(1)
        ->and($uptime->refresh()->claim_token)->not->toBeNull()
        ->and($sitemap->refresh()->claim_token)->toBeNull();
    Queue::assertPushed(RunCheck::class, 1);
    Queue::assertPushed(RunCheck::class, fn (RunCheck $job): bool => $job->checkId === $uptime->id);
    // A manual run waits for the engine too.
    $attempt = app(ClaimService::class)->runNow($manual->id, RunOrigin::System);
    expect($attempt?->phase)->toBe(RunPhase::Queued);
    Queue::assertPushed(RunCheck::class, 1);

    app(EvaluateSystemIssues::class)(now()->toImmutable());
    $this->travel(EvaluateSystemIssues::EngineStartGraceSeconds)->seconds();
    app(EvaluateSystemIssues::class)(now()->toImmutable());
    $issue = SystemIssue::query()->where('kind', SystemIssueKind::ChecksWaitingForEngine)->whereNull('resolved_at')->sole();
    expect($issue->details)->toBe(['check_types' => 'broken_links, mixed_content, sitemap, uptime', 'engine_seen_at' => $stoppedAt->toIso8601String(),
        'waiting_check_types' => 'broken_links, mixed_content, sitemap'])
        // The pool starts no program, so System health does not report it as a pool without workers.
        ->and(app(ReadSystemHealth::class)()->workerPools)->not->toHaveKey('checks-heavy');

    // The engine is back: the sitemap check is its again, and the issue resolves.
    DispatcherHeartbeat::query()->where('id', 'like', 'rust-engine:%')->update(['last_seen_at' => now()->subSeconds(5)]);
    $this->travel(5)->minutes();
    app(EvaluateSystemIssues::class)(now()->toImmutable());
    expect($issue->refresh()->resolved_at)->not->toBeNull();
});

it('opens a System issue when the engine stops running types PHP takes over, but not while a restarted engine writes its first heartbeat', function (): void {
    config()->set('heptapod.rust_engine_check_types', [CheckKey::Uptime->value, CheckKey::Dns->value]);
    foreach (['uptime', 'dns'] as $type) {
        DispatcherHeartbeat::query()->create(['id' => "rust-engine:{$type}:test-host:1", 'last_seen_at' => now()->subMinutes(11)]);
    }
    $open = static fn () => SystemIssue::query()->where('kind', SystemIssueKind::ChecksWaitingForEngine)->whereNull('resolved_at');

    // After a host reboot the dispatcher evaluates on its first tick; the engine's first heartbeat follows seconds later.
    app(EvaluateSystemIssues::class)(now()->toImmutable());
    $restartedAt = now()->addSeconds(3)->toImmutable();
    foreach (['uptime', 'dns'] as $type) {
        DispatcherHeartbeat::query()->create(['id' => "rust-engine:{$type}:test-host:2", 'last_seen_at' => $restartedAt]);
    }
    $this->travel(5)->minutes();
    app(EvaluateSystemIssues::class)(now()->toImmutable());
    expect($open()->exists())->toBeFalse();

    // The engine stops for good. PHP runs both types meanwhile; the issue opens once the silence outlasts the grace.
    $this->travel(10)->minutes();
    app(EvaluateSystemIssues::class)(now()->toImmutable());
    expect($open()->exists())->toBeFalse();
    $this->travel(EvaluateSystemIssues::EngineStartGraceSeconds)->seconds();
    app(EvaluateSystemIssues::class)(now()->toImmutable());
    expect($open()->sole()->details)->toBe(['check_types' => 'dns, uptime', 'engine_seen_at' => $restartedAt->toIso8601String(), 'waiting_check_types' => null]);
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
