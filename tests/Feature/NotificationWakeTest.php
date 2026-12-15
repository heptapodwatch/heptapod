<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Checks\Recording\RecordableRun;
use Heptapod\Checks\Recording\ResultRecorder;
use Heptapod\Contracts\CheckError;
use Heptapod\Contracts\CheckOutcome;
use Heptapod\Contracts\Notifications\DeliveryHandOff;
use Heptapod\Contracts\RunResult;
use Heptapod\Events\Notifications\EngineDeliveryHandOff;
use Heptapod\Models\Check;
use Heptapod\Models\Event;
use Heptapod\Testing\ClaimedRun;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

require_once __DIR__.'/../Support/NotificationChannels.php';

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-28T12:00:00Z'));
});

/** The production wake on a real Redis cache store, isolated from other tests and running engines by its own prefix. */
function notificationWakeStore(): void
{
    config([
        'database.redis.notification_wake' => [...config('database.redis.cache'), 'prefix' => 'notification-wake-'.Str::uuid().':'],
        'cache.stores.redis' => ['driver' => 'redis', 'connection' => 'notification_wake', 'lock_connection' => 'notification_wake'],
    ]);
    app()->forgetInstance('cache');
    app()->forgetInstance('cache.store');
    app()->instance(DeliveryHandOff::class, app(EngineDeliveryHandOff::class));
}

it('wakes the engine\'s decide run once a recorded event commits, never for one rolled back', function (): void {
    notificationWakeStore();
    $check = Check::factory()->create(['failure_threshold' => 1]);
    $context = ClaimedRun::start($check, CarbonImmutable::now('UTC')->subSecond());
    $clientId = $check->site->client_id;
    $run = new RecordableRun($check->id, $context->claimToken, $context->startedAt, CarbonImmutable::now('UTC'),
        new CheckOutcome(RunResult::Errored, 'checks.engine.errored', [], null, error: new CheckError(LogicException::class, 'Engine error')));
    DB::commit();
    // RefreshDatabase runs afterCommit before its wrapping transaction commits.
    // Use the production manager here to exercise real commit and rollback boundaries.
    DB::connection()->setTransactionManager(new DatabaseTransactionsManager);
    $store = Cache::store('redis');
    try {
        DB::beginTransaction();
        app(ResultRecorder::class)->record($run);
        DB::rollBack();
        expect(Event::query()->count())->toBe(0)
            ->and($store->has(EngineDeliveryHandOff::WakeKey))->toBeFalse();
        DB::beginTransaction();
        app(ResultRecorder::class)->record($run);
        expect($store->has(EngineDeliveryHandOff::WakeKey))->toBeFalse();
        DB::commit();
        // What the engine reads and clears (engine/crates/engine/src/notify.rs): the key under the cache prefix.
        expect($store->get(EngineDeliveryHandOff::WakeKey))->toBe('2026-10-28T12:00:00+00:00')
            ->and(Redis::connection('notification_wake')->exists(config('cache.prefix').EngineDeliveryHandOff::WakeKey))->toBe(1);
    } finally {
        $store->forget(EngineDeliveryHandOff::WakeKey);
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        DB::table('sites')->where('id', $check->site_id)->delete();
        DB::table('clients')->where('id', $clientId)->where('is_internal', false)->delete();
        DB::connection()->setTransactionManager(app('db.transactions'));
        DB::beginTransaction();
    }
});
