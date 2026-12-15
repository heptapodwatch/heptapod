<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Checks\Execution\ClaimService;
use Heptapod\Checks\Execution\ExecutionBudget;
use Heptapod\Checks\Execution\RunOrigin;
use Heptapod\Checks\Execution\WorkerPool;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\InstanceFeature;
use Heptapod\Jobs\RunCheck;
use Heptapod\Models\Check;
use Heptapod\Settings\CanaryMailRelaySecret;
use Heptapod\Settings\InstanceSettings;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-28T12:00:00Z'));
});

it('keeps worker deadlines below reservation and grants queued claims a separate stale window', function (): void {
    // Every bundled type, the experimental mail delivery switched on with its relay, so each one can claim a run.
    config(['heptapod.features.mail_delivery' => true]);
    InstanceFeature::MailDelivery->turn(true);
    app(InstanceSettings::class)->fill(['canary_mail_address' => 'canary@example.com'])->save();
    app(CanaryMailRelaySecret::class)->replace('hpm_runtime');
    Queue::fake();
    expect(config('queue.connections.redis.retry_after'))->toBe(1260);
    foreach (['compose.yaml', 'compose.prod.yaml'] as $file) {
        $compose = Yaml::parseFile(base_path($file));
        expect($compose['services']['worker']['stop_grace_period'])->toBe(ExecutionBudget::ContainerStopGrace.'s');
    }
    expect(ExecutionBudget::StopGrace)->toBe(1245)->toBeGreaterThan(ExecutionBudget::WorkerTimeout)
        ->and(ExecutionBudget::ContainerStopGrace)->toBe(1275);
    $pools = WorkerPool::all();
    foreach ($pools as $name => $pool) {
        expect($pool->timeout)->toBe($name === 'broadcasts' ? 45 : 1230)->toBeLessThan(config('queue.connections.'.$pool->connection.'.retry_after'));
    }
    $queues = array_merge(...array_values(array_map(static fn (WorkerPool $pool): array => $pool->queues, $pools)));
    // No queue worker sends alerts, so a long backup or import can never hold one up: the engine sends them.
    expect($queues)->not->toContain('notifications');
    // Each queue belongs to exactly one pool: worker liveness maps a job's queue back to its pool.
    expect($queues)->toHaveCount(count(array_unique($queues)));
    foreach (app(CheckRegistry::class)->keys() as $key) {
        $definition = app(CheckRegistry::class)->get($key)->definition();
        expect($definition->timeout)->toBeLessThanOrEqual(1200);
        $check = Check::factory()->create(['type' => $key]);
        expect(app(ClaimService::class)->runNow($check->id, RunOrigin::System))->not->toBeNull();
        $check->refresh();
        expect($check->lease_expires_at->diffInSeconds($check->dispatched_at, true))->toBe((float) ExecutionBudget::queuedLease($definition->timeout, $definition->queue));
    }
    $maximumJob = new RunCheck(1, 'maximum-budget-claim', 1200, 'checks-crawl');
    expect($maximumJob->timeout)->toBe(1215)->toBeLessThan(ExecutionBudget::WorkerTimeout)
        ->and(ExecutionBudget::lease(1200))->toBe(1290)
        ->and(config('heptapod.crawl.timeout_seconds'))->toBe(1200)
        ->and(ExecutionBudget::queuedStaleTimeout('checks-fast'))->toBe(600)
        ->and(ExecutionBudget::queuedStaleTimeout('checks-crawl'))->toBe(1500);
});

it('queues every job and notification on a queue that exactly one worker pool consumes', function (): void {
    // Parity references only tests queue; the Rust engine does their work in production (see their class comments).
    // SendNotification needs no entry: it names no queue.
    $parityReferences = ['app/Jobs/RunCheck.php', 'app/Jobs/RunControlProbe.php'];
    $consumed = array_count_values(array_merge(...array_values(array_map(static fn (WorkerPool $pool): array => $pool->queues, WorkerPool::all()))));
    $root = base_path();
    $used = [];
    $skipped = [];
    foreach (['app', ...array_map(static fn (string $path): string => substr($path, strlen($root) + 1), glob($root.'/addons/*/src', GLOB_ONLYDIR) ?: [])] as $directory) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$directory)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $path = substr($file->getPathname(), strlen($root) + 1);
            $source = (string) file_get_contents($file->getPathname());
            preg_match_all('/->onQueue\(\s*([^)]*?)\s*\)|#\[Queue\(\s*([^)]*?)\s*\)\]|\$queue\s*=\s*(\'[^\']*\')\s*;/', $source, $calls, PREG_SET_ORDER);
            $names = array_map(static fn (array $call): string => end($call), $calls);
            if (preg_match('/function viaQueues\(\).*?\{(.*?)\n    \}/s', $source, $viaQueues) === 1) {
                preg_match_all('/=>\s*([^,\]]+)/', $viaQueues[1], $routes);
                $names = [...$names, ...$routes[1]];
            }
            if ($names === []) {
                continue;
            }
            if (in_array($path, $parityReferences, true)) {
                $skipped[] = $path;

                continue;
            }
            foreach ($names as $name) {
                expect($name)->toMatch('/^\'[a-z0-9-]+\'$/', "{$path} names a queue that is not a literal: {$name}");
                $used[trim($name, "'")][] = $path;
            }
        }
    }
    sort($skipped);
    expect($skipped)->toBe($parityReferences)->and($used)->not->toBeEmpty();
    foreach ($used as $queue => $paths) {
        expect($consumed[$queue] ?? 0)->toBe(1, "Queue {$queue} (".implode(', ', $paths).') must belong to exactly one worker pool.');
    }
});

it('boots Artisan without Reverb credentials', function (): void {
    $process = new Process([PHP_BINARY, 'artisan', 'list', '--raw', '--no-interaction'], base_path(), [
        'BROADCAST_CONNECTION' => 'reverb',
        'REVERB_APP_ID' => false,
        'REVERB_APP_KEY' => false,
        'REVERB_APP_SECRET' => false,
    ]);
    $process->mustRun();
    expect($process->getOutput())->toContain('package:discover');
});

it('runs the CI route and type generators without Reverb credentials', function (): void {
    $environment = [
        'APP_ENV' => 'local',
        'BROADCAST_CONNECTION' => 'reverb',
        'REVERB_APP_ID' => false,
        'REVERB_APP_KEY' => false,
        'REVERB_APP_SECRET' => false,
    ];
    foreach ([
        [PHP_BINARY, 'artisan', 'route:list', '--no-interaction'],
        [PHP_BINARY, 'artisan', 'wayfinder:generate', '--with-form', '--no-interaction'],
        [PHP_BINARY, 'artisan', 'typescript:transform', '--no-interaction'],
        [PHP_BINARY, 'artisan', 'boost:update', '--no-interaction'],
    ] as $command) {
        $process = new Process($command, base_path(), $environment)->mustRun();
        expect($process->getExitCode())->toBe(0);
    }
});

it('returns a configured-service error when broadcast authorization has no Reverb credentials', function (): void {
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => null,
        'broadcasting.connections.reverb.secret' => null,
        'broadcasting.connections.reverb.app_id' => null,
    ]);
    $this->postJson('/broadcasting/auth', ['socket_id' => '1.1', 'channel_name' => 'presence-instance'])
        ->assertServiceUnavailable()->assertJsonPath('message', 'Live updates are not configured.');

    config(['broadcasting.default' => null]);
    $this->postJson('/broadcasting/auth', ['socket_id' => '1.1', 'channel_name' => 'presence-instance'])
        ->assertServiceUnavailable()->assertJsonPath('message', 'Live updates are not configured.');
});

it('restricts Reverb origins to the application host and explicitly trusted extras', function (): void {
    $script = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        echo json_encode(['origins' => config('reverb.apps.apps.0.allowed_origins'), 'limit' => config('reverb.apps.apps.0.max_connections')], JSON_THROW_ON_ERROR);
        PHP;
    $options = ['APP_URL' => 'https://origin.example.test:8443', 'REVERB_APP_ALLOWED_ORIGINS' => '', 'REVERB_APP_MAX_CONNECTIONS' => '500'];
    $default = new Process([PHP_BINARY, '-r', $script], base_path(), $options);
    $default->mustRun();
    expect(json_decode($default->getOutput(), true, flags: JSON_THROW_ON_ERROR))->toBe(['origins' => ['origin.example.test'], 'limit' => 500]);

    $extra = new Process([PHP_BINARY, '-r', $script], base_path(), [...$options, 'REVERB_APP_ALLOWED_ORIGINS' => 'trusted.example.test, second.example.test']);
    $extra->mustRun();
    expect(json_decode($extra->getOutput(), true, flags: JSON_THROW_ON_ERROR)['origins'])->toBe(['origin.example.test', 'trusted.example.test', 'second.example.test']);

    $wildcard = new Process([PHP_BINARY, '-r', $script], base_path(), [...$options, 'REVERB_APP_ALLOWED_ORIGINS' => '*']);
    $wildcard->run();
    expect($wildcard->isSuccessful())->toBeFalse()->and($wildcard->getOutput().$wildcard->getErrorOutput())->toContain('Reverb allowed origins cannot contain *');
});

it('has no registration entry point in a separately booted production application', function (): void {
    $script = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
        foreach (['GET', 'POST'] as $method) {
            $request = Illuminate\Http\Request::create('/register', $method);
            $request->headers->set('Accept', 'application/json');
            $response = $kernel->handle($request);
            echo $method.':'.$response->getStatusCode()."\n";
            $kernel->terminate($request, $response);
        }
        PHP;
    // Use an unavailable database name so a guest 404 cannot secretly depend on a migrated DB (e.g. parallel workers leave heptapod_test unmigrated).
    $process = new Process([PHP_BINARY, '-r', $script], base_path(), ['APP_ENV' => 'production', 'APP_DEBUG' => 'false', 'DB_DATABASE' => 'heptapod_unavailable_for_404']);
    $process->mustRun();
    expect($process->getOutput())->toBe("GET:404\nPOST:404\n");
});
