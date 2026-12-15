<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Enums\HealthStatus;
use Heptapod\Models\DispatcherHeartbeat;
use Heptapod\Models\SystemIssue;
use Heptapod\Models\User;
use Heptapod\Queries\ShellHealthReader;
use Heptapod\SystemHealth\EvaluateSystemIssues;
use Heptapod\SystemHealth\ReadSystemHealth;
use Heptapod\SystemHealth\SystemIssueKind;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-28T12:00:00Z'));
    // A private Redis and cache namespace: a scheduler tick or evaluator record left by another test must not decide health here.
    $prefix = 'rust-engine-health-test:'.Str::uuid().':';
    config(['database.redis.options.prefix' => $prefix, 'cache.prefix' => $prefix]);
    Redis::purge('default');
    Redis::purge('cache');
    Cache::purge('redis');
});

it('opens a System issue when the engine stops, but not while a restarted engine writes its first heartbeat, and resolves it when the engine is back', function (): void {
    foreach (['uptime', 'dns'] as $type) {
        DispatcherHeartbeat::query()->create(['id' => "rust-engine:{$type}:test-host:1", 'last_seen_at' => now()->subMinutes(11)]);
    }
    $open = static fn () => SystemIssue::query()->where('kind', SystemIssueKind::ChecksWaitingForEngine)->whereNull('resolved_at');

    // After a host reboot the scheduler evaluates first; the engine's first heartbeat follows seconds later.
    app(EvaluateSystemIssues::class)(now()->toImmutable());
    $restartedAt = now()->addSeconds(3)->toImmutable();
    DispatcherHeartbeat::query()->create(['id' => 'rust-engine:uptime:test-host:2', 'last_seen_at' => $restartedAt]);
    $this->travel(5)->minutes();
    app(EvaluateSystemIssues::class)(now()->toImmutable());
    expect($open()->exists())->toBeFalse();

    // The engine stops for good: due checks wait, and the issue opens once the silence outlasts the grace.
    $this->travel(10)->minutes();
    app(EvaluateSystemIssues::class)(now()->toImmutable());
    expect($open()->exists())->toBeFalse();
    $this->travel(EvaluateSystemIssues::EngineStartGraceSeconds)->seconds();
    app(EvaluateSystemIssues::class)(now()->toImmutable());
    expect($open()->sole()->details)->toBe(['engine_seen_at' => $restartedAt->toIso8601String()]);

    DispatcherHeartbeat::query()->create(['id' => 'rust-engine:uptime:test-host:3', 'last_seen_at' => now()]);
    app(EvaluateSystemIssues::class)(now()->toImmutable());
    expect($open()->exists())->toBeFalse();
});

it('reads the dispatcher health from the engine heartbeat', function (): void {
    $owner = User::factory()->owner()->create();
    DispatcherHeartbeat::query()->create(['id' => 'rust-engine:uptime:test-host:1', 'last_seen_at' => now()->subMinutes(10)]);

    expect(app(ReadSystemHealth::class)()->dispatcher->status)->toBe(HealthStatus::Down)
        ->and(app(ShellHealthReader::class)->read($owner)->status)->toBe(HealthStatus::Down);

    DispatcherHeartbeat::query()->create(['id' => 'rust-engine:uptime:test-host:2', 'last_seen_at' => now()]);

    expect(app(ReadSystemHealth::class)()->dispatcher->status)->toBe(HealthStatus::Ok);
});
