<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Actions\RecordSchedulerTick;
use Heptapod\Checks\Execution\WorkerPool;
use Heptapod\Enums\HealthStatus;
use Heptapod\Models\DispatcherHeartbeat;
use Heptapod\SystemHealth\PublishWorkerMemory;
use Heptapod\SystemHealth\ReadSystemHealth;
use Heptapod\SystemHealth\SystemHealthData;
use Heptapod\SystemHealth\WorkerHeartbeat;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-01T12:00:00Z'));
});

it('reports the worker cgroup memory headroom from the worker loop', function (): void {
    $directory = sys_get_temp_dir().'/worker-cgroup-'.Str::uuid();
    mkdir($directory);
    config(['heptapod.health.worker_cgroup_path' => $directory, 'heptapod.health.browser_urls' => []]);
    $cache = Cache::store('redis');
    $cache->forget(PublishWorkerMemory::Key);
    $cache->forget(PublishWorkerMemory::Key.':throttle');
    try {
        expect(app(ReadSystemHealth::class)()->workerMemory->status)->toBe(HealthStatus::NotConfigured);
        file_put_contents($directory.'/memory.stat', "anon 770\nfile 1200\nkernel 40\n");
        file_put_contents($directory.'/memory.max', '1000');
        app(PublishWorkerMemory::class)();
        expect(app(ReadSystemHealth::class)()->workerMemory->status)->toBe(HealthStatus::Warn)
            ->and(app(ReadSystemHealth::class)()->workerMemory->value)->toBe(81);
        $cache->forget(PublishWorkerMemory::Key.':throttle');
        file_put_contents($directory.'/memory.stat', "anon 750\nfile 1200\nkernel 40\n");
        app(PublishWorkerMemory::class)();
        expect(app(ReadSystemHealth::class)()->workerMemory->status)->toBe(HealthStatus::Ok);
        unlink($directory.'/memory.max');
        $cache->forget(PublishWorkerMemory::Key.':throttle');
        app(PublishWorkerMemory::class)();
        expect(app(ReadSystemHealth::class)()->workerMemory->status)->toBe(HealthStatus::NotConfigured);
    } finally {
        $cache->forget(PublishWorkerMemory::Key);
        $cache->forget(PublishWorkerMemory::Key.':throttle');
        unlink($directory.'/memory.stat');
        rmdir($directory);
    }
});

it('reports the private Reverb endpoint as healthy, down, or not configured', function (): void {
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'test-key',
        'broadcasting.connections.reverb.secret' => 'test-secret',
        'broadcasting.connections.reverb.app_id' => 'test-app',
        'broadcasting.connections.reverb.options.host' => config('database.redis.default.host'),
        'broadcasting.connections.reverb.options.port' => config('database.redis.default.port'),
    ]);

    expect(app(ReadSystemHealth::class)()->reverb->status)->toBe(HealthStatus::Ok);

    config(['broadcasting.connections.reverb.options.port' => 1]);
    expect(app(ReadSystemHealth::class)()->reverb->status)->toBe(HealthStatus::Down);

    config(['broadcasting.connections.reverb.options.port' => 'invalid']);
    expect(fn (): SystemHealthData => app(ReadSystemHealth::class)())->toThrow(UnexpectedValueException::class, 'Reverb port');

    config(['broadcasting.connections.reverb.options.host' => null, 'broadcasting.connections.reverb.options.port' => 8080]);
    expect(fn (): SystemHealthData => app(ReadSystemHealth::class)())->toThrow(UnexpectedValueException::class, 'Reverb publishing host');

    config(['broadcasting.default' => 'log']);
    expect(app(ReadSystemHealth::class)()->reverb->status)->toBe(HealthStatus::NotConfigured);

    config(['broadcasting.default' => null]);
    expect(app(ReadSystemHealth::class)()->reverb->status)->toBe(HealthStatus::NotConfigured);
});

/** @param array{lighthouse: string|null} $expectedUrls */
it('derives browser health URLs for boolean environment spellings and unset service URLs', function (string $enabled, bool $expected, ?string $lighthouseUrl, array $expectedUrls): void {
    $previousServer = $_SERVER;
    $previousEnvironment = $_ENV;
    $previousProcess = [];
    foreach (['HEPTAPOD_BROWSER_ENABLED' => $enabled, 'LIGHTHOUSE_URL' => $lighthouseUrl] as $name => $value) {
        $previousProcess[$name] = getenv($name);
        if ($value === null) {
            unset($_SERVER[$name], $_ENV[$name]);
            putenv($name);
        } else {
            $_SERVER[$name] = $_ENV[$name] = $value;
            putenv($name.'='.$value);
        }
    }
    try {
        $config = require base_path('config/heptapod.php');
        expect($config['browser']['enabled'])->toBe($expected)
            ->and($config['health']['browser_urls'])->toBe($expectedUrls);
    } finally {
        $_SERVER = $previousServer;
        $_ENV = $previousEnvironment;
        foreach ($previousProcess as $name => $value) {
            putenv($value === false ? $name : $name.'='.$value);
        }
    }
})->with([
    'enabled true' => ['true', true, 'http://lighthouse.test:3000/', ['lighthouse' => 'http://lighthouse.test:3000/health']],
    'enabled 1' => ['1', true, 'http://lighthouse.test:3000/', ['lighthouse' => 'http://lighthouse.test:3000/health']],
    'disabled false' => ['false', false, 'http://lighthouse.test:3000/', ['lighthouse' => null]],
    'disabled 0' => ['0', false, 'http://lighthouse.test:3000/', ['lighthouse' => null]],
    'default service URL' => ['true', true, null, ['lighthouse' => 'http://lighthouse:3000/health']],
]);

it('reads real Redis queue depth and per-pool worker liveness with operational thresholds and optional browser health', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-01 12:00:00Z'));
    config(['database.redis.options.prefix' => 'health_'.Str::uuid().':']);
    Redis::purge('default');
    Redis::purge('cache');
    $pool = ['connection' => 'redis', 'processes' => 1, 'memory' => 128, 'tries' => 1, 'timeout' => 1230];
    config(['workers.pools' => ['checks-fast' => [...$pool, 'queue' => ['checks-fast'], 'processes' => 2], 'delivery' => [...$pool, 'queue' => ['notifications']]]]);
    $cgroup = sys_get_temp_dir().'/worker-cgroup-'.Str::uuid();
    mkdir($cgroup);
    file_put_contents($cgroup.'/memory.stat', "anon 300\nfile 1200\nkernel 100\n");
    file_put_contents($cgroup.'/memory.max', '1000');
    config(['heptapod.health.worker_cgroup_path' => $cgroup]);
    Cache::store('redis')->forget(PublishWorkerMemory::Key.':throttle');
    Http::preventStrayRequests();
    Http::fake(['http://lighthouse.test/health' => Http::response('', 200)]);
    config(['heptapod.health.browser_urls' => ['lighthouse' => 'http://lighthouse.test/health']]);
    try {
        $data = app(ReadSystemHealth::class)();
        expect($data->workers->status)->toBe(HealthStatus::Down)->and($data->workers->value)->toBe(0)
            ->and($data->workerPools['checks-fast']->status)->toBe(HealthStatus::Down)->and($data->workerPools['delivery']->status)->toBe(HealthStatus::Down);

        // A busy worker stays live until its job's timeout plus grace, so a long crawl is not reported dead.
        dispatch(static function (): void {
            $now = CarbonImmutable::now();
            $observations = [];
            foreach (['during' => $now, 'before deadline' => $now->addSeconds(1259), 'after deadline' => $now->addSeconds(1261)] as $moment => $at) {
                CarbonImmutable::setTestNow($at);
                $pool = app(ReadSystemHealth::class)()->workerPools['checks-fast'];
                $observations[$moment] = $pool->value.' '.$pool->status->value;
            }
            CarbonImmutable::setTestNow($now);
            Cache::store('array')->forever('worker-liveness', $observations);
        })->onConnection('redis')->onQueue('checks-fast');
        $this->artisan('queue:work', ['connection' => 'redis', '--name' => 'checks-fast', '--queue' => 'checks-fast', '--stop-when-empty' => true, '--memory' => 4096])->assertSuccessful();
        expect(Cache::store('array')->get('worker-liveness'))->toBe(['during' => '1 warn', 'before deadline' => '1 warn', 'after deadline' => '0 down']);

        for ($i = 0; $i < 100; $i++) {
            Redis::connection('default')->rpush('queues:checks-fast', '{}');
        }
        DispatcherHeartbeat::factory()->create(['last_seen_at' => now()->subSeconds(61)]);
        app(RecordSchedulerTick::class)();
        Cache::store('redis')->forever(config('heptapod.health.external_ping_cache_key'), '2026-10-01T11:59:00+00:00');
        DB::table('failed_jobs')->insert(['uuid' => Str::uuid(), 'connection' => 'redis', 'queue' => 'checks-fast', 'payload' => '{}', 'exception' => 'Old failure', 'failed_at' => now()->subDays(2)]);
        $data = app(ReadSystemHealth::class)();
        expect(array_keys($data->queues))->toBe(['redis:checks-fast', 'redis:notifications']);
        expect($data->queues['redis:checks-fast']->status)->toBe(HealthStatus::Warn)->and($data->queues['redis:checks-fast']->value)->toBe(100)
            // The stopped worker left the set; its loop published the worker cgroup sample.
            ->and($data->workerPools['checks-fast']->value)->toBe(0)->and($data->workerMemory->value)->toBe(40)
            ->and($data->dispatcher->status)->toBe(HealthStatus::Warn)->and($data->scheduler->status)->toBe(HealthStatus::Ok)
            ->and($data->browserServices['lighthouse']->status)->toBe(HealthStatus::Ok)
            ->and($data->databaseBytes)->toBeGreaterThan(0)->and($data->failedJobsTotal)->toBe(1)->and($data->recentFailedJobs->status)->toBe(HealthStatus::Ok)
            ->and($data->lastExternalPing)->toBe('2026-10-01T11:59:00+00:00');
        for ($i = 0; $i < 900; $i++) {
            Redis::connection('default')->rpush('queues:checks-fast', '{}');
        }
        DB::table('failed_jobs')->insert(['uuid' => Str::uuid(), 'connection' => 'redis', 'queue' => 'checks-fast', 'payload' => '{}', 'exception' => 'Recent failure', 'failed_at' => now()]);
        $this->travel(91)->seconds();
        $data = app(ReadSystemHealth::class)();
        expect($data->queues['redis:checks-fast']->status)->toBe(HealthStatus::Down)->and($data->scheduler->status)->toBe(HealthStatus::Warn)
            ->and($data->recentFailedJobs->status)->toBe(HealthStatus::Warn)->and($data->recentFailedJobs->value)->toBe(1);
        $this->travel(90)->seconds();
        config(['heptapod.health.browser_urls' => ['lighthouse' => null]]);
        $data = app(ReadSystemHealth::class)();
        expect($data->dispatcher->status)->toBe(HealthStatus::Down)->and($data->scheduler->status)->toBe(HealthStatus::Down)
            ->and($data->browserServices['lighthouse']->status)->toBe(HealthStatus::NotConfigured);
    } finally {
        Queue::connection('redis')->clear('checks-fast');
        Cache::store('redis')->forget(config('heptapod.health.scheduler_cache_key'));
        Cache::store('redis')->forget(config('heptapod.health.external_ping_cache_key'));
        Cache::store('redis')->forget(PublishWorkerMemory::Key);
        Cache::store('redis')->forget(PublishWorkerMemory::Key.':throttle');
        Redis::connection('cache')->command('del', [WorkerHeartbeat::Key]);
        array_map(unlink(...), glob($cgroup.'/*') ?: []);
        rmdir($cgroup);
    }
});

it('names every configured worker pool and queue on the System health page', function (): void {
    // The page throws for a queue or pool it has no label for, so a new queue must get one here.
    $page = file_get_contents(base_path('resources/js/pages/system/health.tsx'));
    foreach (WorkerPool::all() as $pool) {
        expect($page)->toMatch('/^\s+\'?'.preg_quote($pool->name, '/').'\'?: \'system\.pool\./m');
        foreach ($pool->queues as $queue) {
            expect($page)->toMatch('/^\s+\'?'.preg_quote($queue, '/').'\'?: \'system\.queue\./m');
        }
    }
});
