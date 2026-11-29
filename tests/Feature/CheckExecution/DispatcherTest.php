<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Actions\CancelCheckRun;
use Heptapod\Checks\Execution\ClaimService;
use Heptapod\Checks\Execution\ExecutionBudget;
use Heptapod\Checks\Execution\RunOrigin;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\InstanceFeature;
use Heptapod\Jobs\RunCheck;
use Heptapod\Models\Check;
use Heptapod\Models\Site;
use Heptapod\Settings\CanaryMailRelaySecret;
use Heptapod\Settings\InstanceSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Spatie\LaravelSettings\SettingsRepositories\SettingsRepository;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-28T12:00:00Z'));
    Queue::fake();
});

it('coalesces downtime to the first strictly future per-check slot', function (string $at, int $lateBy, string $nextSlot): void {
    $this->travelTo(CarbonImmutable::parse($at));
    $check = Check::factory()->create(['id' => 600, 'interval_seconds' => 60, 'next_run_at' => now()->subSeconds($lateBy)]);

    expect(app(ClaimService::class)->dispatchDue())->toBe(1);
    expect($check->refresh()->next_run_at->toIso8601String())->toBe($nextSlot);
    $claimed = $check->refresh();
    expect($claimed->claim_token)->not->toBeNull()
        ->and($claimed->lease_expires_at->diffInSeconds($claimed->dispatched_at, true))->toBe((float) ExecutionBudget::QueuedStaleTimeout)
        ->and(app(ClaimService::class)->dispatchDue())->toBe(0);
})->with([
    'due now' => ['2026-10-28T12:00:00Z', 0, '2026-10-28T12:00:35+00:00'],
    'one second late' => ['2026-10-28T12:00:00Z', 1, '2026-10-28T12:00:35+00:00'],
    'three days late' => ['2026-10-28T12:00:00Z', 259211, '2026-10-28T12:00:35+00:00'],
    'exactly on its slot' => ['2026-10-28T12:00:35Z', 0, '2026-10-28T12:01:35+00:00'],
]);

it('bounds batches and rejects inactive sites and live leases', function (): void {
    $enabled = Check::factory()->count(3)->create(['next_run_at' => now()->subMinute()]);
    $disabled = Check::factory()->create(['enabled' => false]);
    $paused = Check::factory()->for(Site::factory()->state(['paused_at' => now()]))->create();
    $deleting = Check::factory()->for(Site::factory()->state(['paused_at' => now(), 'marked_for_deletion_at' => now()]))->create();
    $live = Check::factory()->create(['claim_token' => (string) Str::uuid(), 'lease_expires_at' => now()->addMinutes(5)]);

    expect(app(ClaimService::class)->dispatchDue(2))->toBe(2)
        ->and(app(ClaimService::class)->dispatchDue(2))->toBe(1);
    foreach ($enabled as $check) {
        expect($check->refresh()->claim_token)->not->toBeNull();
    }
    foreach ([$disabled, $paused, $deleting] as $check) {
        expect($check->refresh()->claim_token)->toBeNull();
    }
    expect($live->refresh()->dispatched_at)->toBeNull();
});

it('reclaims an expired lost job without waiting for or moving its future cadence', function (): void {
    $oldToken = (string) Str::uuid();
    $check = Check::factory()->create([
        'type' => CheckKey::Performance, 'next_run_at' => now()->addDay(), 'claim_token' => $oldToken,
        'lease_expires_at' => now()->subSecond(), 'run_started_at' => now()->subMinutes(5), 'active_run_id' => 42,
    ]);
    $due = $check->next_run_at;

    expect(app(ClaimService::class)->dispatchDue())->toBe(1);
    expect($check->refresh()->claim_token)->not->toBe($oldToken)
        ->and($check->next_run_at->equalTo($due))->toBeTrue()
        ->and($check->run_started_at)->toBeNull()
        ->and($check->active_run_id)->toBeNull();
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
    $check->update(['enabled' => true, 'next_run_at' => now()->subSecond()]);
    expect($claims->dispatchDue())->toBe(1)
        ->and($check->refresh()->manual_run)->toBeFalse();
});

it('writes a heartbeat through the single-tick command and rolls back uncommitted claims', function (): void {
    $check = Check::factory()->create(['next_run_at' => now()->subMinute()]);
    DB::beginTransaction();
    app(ClaimService::class)->dispatchDue();
    DB::rollBack();
    expect($check->refresh()->claim_token)->toBeNull();
    Queue::assertNotPushed(RunCheck::class);

    $this->artisan('heptapod:dispatch', ['--once' => true])->assertSuccessful();
    expect(DB::table('dispatcher_heartbeats')->where('id', gethostname().':'.getmypid())->exists())->toBeTrue()
        ->and($check->refresh()->claim_token)->not->toBeNull();
});

it('bounds overdue gap re-spread per tick, prioritizes uptime checks and continues across ticks', function (): void {
    $staleAt = now()->subMinutes(10);
    DB::table('dispatcher_heartbeats')->insert([
        'id' => 'prior:1',
        'last_seen_at' => $staleAt->format('Y-m-d H:i:s.uP'),
    ]);
    $overdueAt = now()->subMinutes(8);
    $nonUptime = Check::factory()->count(25)->create([
        'type' => CheckKey::Dns,
        'interval_seconds' => 3600,
        'next_run_at' => $overdueAt,
    ]);
    $uptime = Check::factory()->count(2)->create([
        'type' => CheckKey::Uptime,
        'interval_seconds' => 60,
        'next_run_at' => $overdueAt,
    ]);
    // A queued manual run cancelled before the outage leaves an ordinary check, which then waits for recovery like the others.
    $this->travelTo($overdueAt->copy()->subMinute());
    $cancelled = Check::factory()->create(['type' => CheckKey::BrokenLinks, 'interval_seconds' => 3600, 'next_run_at' => $overdueAt]);
    app(ClaimService::class)->runNow($cancelled->id, RunOrigin::System);
    app(CancelCheckRun::class)($cancelled);
    $this->travelTo(CarbonImmutable::parse('2026-10-28T12:00:00Z'));
    expect($cancelled->refresh()->claim_token)->toBeNull()->and($cancelled->next_run_at->equalTo($overdueAt))->toBeTrue();

    $stillOverdue = static fn (): int => Check::query()
        ->whereIn('id', $nonUptime->pluck('id'))
        ->where('next_run_at', '<=', $overdueAt)
        ->count();

    // Tick 1: bounded re-spread (at most --batch=10), uptime checks claimed immediately, heartbeat published.
    $this->artisan('heptapod:dispatch', ['--once' => true, '--batch' => 10])->assertSuccessful();
    expect(DB::table('dispatcher_heartbeats')->where('id', gethostname().':'.getmypid())->exists())->toBeTrue()
        ->and(Check::query()->whereIn('id', $uptime->pluck('id'))->whereNotNull('claim_token')->count())->toBe(2)
        ->and(Check::query()->whereIn('id', $nonUptime->pluck('id'))->whereNotNull('claim_token')->count())->toBe(0)
        ->and($cancelled->refresh()->claim_token)->toBeNull()
        ->and($stillOverdue())->toBe(15);

    // Tick 2: continues gap recovery even though the heartbeat is now fresh.
    $this->artisan('heptapod:dispatch', ['--once' => true, '--batch' => 10])->assertSuccessful();
    expect($stillOverdue())->toBe(5)
        ->and(Check::query()->whereIn('id', $nonUptime->pluck('id'))->whereNotNull('claim_token')->count())->toBe(0);

    // Tick 3: finishes the remaining 5 overdue checks and re-spreads the cancelled one.
    $this->artisan('heptapod:dispatch', ['--once' => true, '--batch' => 10])->assertSuccessful();
    expect($stillOverdue())->toBe(0)
        ->and($cancelled->refresh()->next_run_at->greaterThan($overdueAt))->toBeTrue();
});

it('sees an Owner feature switch made by another process on its next tick', function (): void {
    config(['heptapod.features.mail_delivery' => true]);
    InstanceFeature::MailDelivery->turn(false);
    $settings = app(InstanceSettings::class);
    $settings->canary_mail_address = 'canary@example.com';
    $settings->save();
    app(CanaryMailRelaySecret::class)->replace('hpm_test-relay-secret');
    $check = Check::factory()->create(['type' => CheckKey::MailDelivery, 'next_run_at' => now()->subMinute(),
        'config' => app(CheckRegistry::class)->definition(CheckKey::MailDelivery)->configSchema->validateConfig([])]);

    $this->artisan('heptapod:dispatch', ['--once' => true])->assertSuccessful();
    expect($check->refresh()->claim_token)->toBeNull();

    // The web process saves the switch; nothing tells this long-running process.
    app(SettingsRepository::class)->updatePropertiesPayload('features', ['mail_delivery' => true]);

    $this->artisan('heptapod:dispatch', ['--once' => true])->assertSuccessful();
    expect($check->refresh()->claim_token)->not->toBeNull();
});
