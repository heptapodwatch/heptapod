<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Checks\Recording\RecordableRun;
use Heptapod\Checks\Recording\ResultRecorder;
use Heptapod\Contracts\CheckError;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckOutcome;
use Heptapod\Contracts\Notifications\ChannelRegistry;
use Heptapod\Contracts\Notifications\DeliveryState;
use Heptapod\Contracts\RunResult;
use Heptapod\Jobs\DispatchNotifications;
use Heptapod\Jobs\SendNotification;
use Heptapod\Models\Check;
use Heptapod\Models\Delivery;
use Heptapod\Models\Event;
use Heptapod\Models\NotificationDestination;
use Heptapod\Testing\ClaimedRun;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as FrameworkEvent;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

require_once __DIR__.'/../Support/NotificationChannels.php';

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-28T12:00:00Z'));
});

/** Isolate real Redis queues and unique locks from other tests and running workers. */
function notificationWakeQueue(): void
{
    config([
        'database.redis.notification_wake' => [...config('database.redis.default'), 'prefix' => 'notification-wake-'.Str::uuid().':'],
        'queue.default' => 'redis', 'queue.connections.redis.connection' => 'notification_wake',
        'cache.default' => 'notification_wake',
        'cache.stores.notification_wake' => ['driver' => 'redis', 'connection' => 'notification_wake', 'lock_connection' => 'notification_wake'],
    ]);
}

it('delivers committed incidents with a queued wake-up, also when they arrive during an active scan', function (bool $lateArrival): void {
    notificationWakeQueue();
    Http::preventStrayRequests();
    Http::fake(['https://receiver.test/wake' => Http::response([], 200)]);
    $destination = NotificationDestination::factory()->create(['channel' => 'webhook',
        'config' => app(ChannelRegistry::class)->get('webhook')->configSchema()->validateConfig(['url' => 'https://receiver.test/wake', 'secret' => 'wake-secret'])]);
    notificationRule($destination, 'check.failing');
    $check = Check::factory()->create(['failure_threshold' => 1]);
    $check->site->update(['alert_after_minutes' => 1, 'alert_recovery_checks' => 1, 'alert_confirms_other_checks' => false, 'alert_reminders' => 'standard']);
    $context = ClaimedRun::start($check, CarbonImmutable::now('UTC')->subSecond());
    $clientId = $check->site->client_id;
    $run = new RecordableRun($check->id, $context->claimToken, $context->startedAt, CarbonImmutable::now('UTC'),
        new CheckOutcome(RunResult::Errored, 'checks.engine.errored', [], null, error: new CheckError(LogicException::class, 'Engine error')));
    DB::commit();
    // RefreshDatabase runs afterCommit before its wrapping transaction commits.
    // Use the production manager here to exercise real commit and rollback boundaries.
    DB::connection()->setTransactionManager(new DatabaseTransactionsManager);
    try {
        DB::beginTransaction();
        app(ResultRecorder::class)->record($run);
        DB::rollBack();
        expect(Event::query()->count())->toBe(0);
        expect(Queue::connection('redis')->size('notifications'))->toBe(0);
        DB::beginTransaction();
        app(ResultRecorder::class)->record($run);
        expect(Queue::connection('redis')->size('notifications'))->toBe(0);
        Http::assertNothingSent();
        DB::commit();
        expect(Queue::connection('redis')->size('notifications'))->toBe(1);
        $lateEventId = null;
        if ($lateArrival) {
            // Delivery enqueue happens after the scan's event snapshot, while the scan runs.
            FrameworkEvent::listen(JobQueued::class, function (JobQueued $queued) use ($check, $run, &$lateEventId): void {
                if (! $queued->job instanceof SendNotification || $lateEventId !== null) {
                    return;
                }
                $lateCheck = Check::factory()->create(['site_id' => $check->site_id, 'type' => CheckKey::Performance, 'failure_threshold' => 1]);
                $lateContext = ClaimedRun::start($lateCheck, $run->startedAt);
                app(ResultRecorder::class)->record(new RecordableRun($lateCheck->id, $lateContext->claimToken, $run->startedAt, $run->endedAt, $run->outcome));
                $lateEventId = Event::query()->where('check_id', $lateCheck->id)->where('type', 'incident.opened')->sole()->id;
            });
        }
        $this->artisan('queue:work', ['connection' => 'redis', '--queue' => 'notifications', '--once' => true])->assertSuccessful();
        // The late event's wake-up is queued behind the send: the running scan no longer holds the unique lock.
        expect(Queue::connection('redis')->size('notifications'))->toBe($lateArrival ? 2 : 1);
        $this->artisan('queue:work', ['connection' => 'redis', '--queue' => 'notifications', '--once' => true])->assertSuccessful();
        expect(Delivery::query()->where('event_id', '<>', $lateEventId ?? 0)->sole()->state)->toBe(DeliveryState::Sent);
        Http::assertSentCount(1);
        if ($lateArrival) {
            expect($lateEventId)->not->toBeNull();
            expect(Event::query()->findOrFail($lateEventId)->notification_routed_at)->toBeNull();
            $this->artisan('queue:work', ['connection' => 'redis', '--queue' => 'notifications', '--once' => true])->assertSuccessful();
            $this->artisan('queue:work', ['connection' => 'redis', '--queue' => 'notifications', '--once' => true])->assertSuccessful();
            expect(Delivery::query()->where('event_id', $lateEventId)->sole()->state)->toBe(DeliveryState::Sent);
            Http::assertSentCount(2);
        }
    } finally {
        Queue::connection('redis')->clear('notifications');
        Cache::forget('laravel_unique_job:'.DispatchNotifications::class.':');
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        DB::table('sites')->where('id', $check->site_id)->delete();
        DB::table('clients')->where('id', $clientId)->where('is_internal', false)->delete();
        DB::table('deliveries')->where('destination_id', $destination->id)->delete();
        DB::table('notification_preferences')->where('destination_id', $destination->id)->delete();
        DB::table('notification_destinations')->where('id', $destination->id)->delete();
        DB::connection()->setTransactionManager(app('db.transactions'));
        DB::beginTransaction();
    }
})->with(['no scheduler tick' => false, 'arrival during active scan' => true]);

it('coalesces notification scans until the queued scan completes then accepts another wake-up', function (): void {
    notificationWakeQueue();
    try {
        DispatchNotifications::dispatch();
        DispatchNotifications::dispatch();
        expect(Queue::connection('redis')->size('notifications'))->toBe(1);
        $this->artisan('queue:work', ['connection' => 'redis', '--queue' => 'notifications', '--once' => true])->assertSuccessful();
        DispatchNotifications::dispatch();
        expect(Queue::connection('redis')->size('notifications'))->toBe(1);
    } finally {
        Queue::connection('redis')->clear('notifications');
        Cache::forget('laravel_unique_job:'.DispatchNotifications::class.':');
    }
});

it('runs the rust engine notification wake-up once on a real worker and releases its unique lock', function (): void {
    notificationWakeQueue();
    // The engine hand-writes this job; its own test pins the same fixture (engine/crates/db/src/live.rs).
    $fixture = json_decode((string) file_get_contents(base_path('tests/Fixtures/rust-engine-dispatch-notifications-job.json')), true, flags: JSON_THROW_ON_ERROR);
    $processed = [];
    FrameworkEvent::listen(JobProcessed::class, function (JobProcessed $event) use (&$processed): void {
        $processed[] = $event->job->resolveName();
    });
    try {
        // What the engine writes: the unique lock on the cache store's lock connection, then the raw payload.
        Redis::connection('notification_wake')->set(config('cache.prefix').$fixture['unique_lock_key'], 'rust-engine', 'EX', 120, 'NX');
        Queue::connection('redis')->pushRaw(json_encode($fixture['payload'], JSON_THROW_ON_ERROR), 'notifications');
        // The engine's lock is Laravel's: a PHP wake-up coalesces into the queued one.
        DispatchNotifications::dispatch();
        expect(Queue::connection('redis')->size('notifications'))->toBe(1);

        $this->artisan('queue:work', ['connection' => 'redis', '--queue' => 'notifications', '--once' => true])->assertSuccessful();

        expect($processed)->toBe([DispatchNotifications::class])
            ->and(Queue::connection('redis')->size('notifications'))->toBe(0);
        DispatchNotifications::dispatch();
        expect(Queue::connection('redis')->size('notifications'))->toBe(1);
    } finally {
        Queue::connection('redis')->clear('notifications');
        Cache::forget('laravel_unique_job:'.DispatchNotifications::class.':');
    }
});
