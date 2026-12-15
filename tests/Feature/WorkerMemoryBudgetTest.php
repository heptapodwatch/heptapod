<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Symfony\Component\Yaml\Yaml;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-20T12:00:00Z'));
    $this->cgroup = storage_path('framework/testing/worker-memory-'.bin2hex(random_bytes(6)));
    File::ensureDirectoryExists($this->cgroup);
    config(['heptapod.health.worker_cgroup_path' => $this->cgroup]);
});

afterEach(function (): void {
    File::deleteDirectory($this->cgroup);
});

/** The worker cap compose.prod.yaml falls back to without WORKER_MEMORY_LIMIT, in bytes as the kernel reports memory.max. */
function shippedWorkerCapBytes(): int
{
    $worker = Yaml::parseFile(base_path('compose.prod.yaml'))['services']['worker'];
    expect($worker['mem_limit'])->toMatch('/^\$\{WORKER_MEMORY_LIMIT:-\d+m\}$/')->and($worker['memswap_limit'])->toBe($worker['mem_limit']);
    preg_match('/:-(\d+)m\}$/', $worker['mem_limit'], $match);

    return (int) $match[1] * 1024 * 1024;
}

it('ships the worker cap at exactly the budget of its pools, in .env.prod.example and as the compose fallback', function (): void {
    preg_match('/^WORKER_MEMORY_LIMIT=(\d+)m$/m', (string) file_get_contents(base_path('.env.prod.example')), $shipped);
    $capMiB = (int) $shipped[1];
    // supervisord and three workers (delivery, icons-reports, broadcasts) at 64 MiB, 64 MiB of jobs, 25% headroom.
    expect($capMiB)->toBe((int) ceil((4 * 64 + 64) * 1.25))
        ->and(shippedWorkerCapBytes())->toBe($capMiB * 1024 * 1024);
    file_put_contents($this->cgroup.'/memory.max', ($capMiB * 1024 * 1024)."\n");
    $this->artisan('heptapod:worker-memory')->assertSuccessful();
    file_put_contents($this->cgroup.'/memory.max', (($capMiB - 1) * 1024 * 1024)."\n");
    $this->artisan('heptapod:worker-memory')->expectsOutputToContain('WORKER_MEMORY_LIMIT is '.($capMiB - 1)."m; the worker pools need at least {$capMiB}m")->assertFailed();
});

it('refuses an added permanent worker without a matching budget', function (): void {
    file_put_contents($this->cgroup.'/memory.max', shippedWorkerCapBytes()."\n");
    config(['workers.pools.extra' => ['connection' => 'redis', 'queue' => ['extra'], 'processes' => 1, 'memory' => 128, 'tries' => 1, 'timeout' => 60]]);
    $this->artisan('heptapod:worker-memory')->expectsOutputToContain('the worker pools need at least 480m')->assertFailed();
});

it('counts the consolidated role processes that share the worker container', function (): void {
    file_put_contents($this->cgroup.'/memory.max', shippedWorkerCapBytes()."\n");
    $this->artisan('heptapod:worker-memory', ['--all-in-one' => true])->expectsOutputToContain('WORKER_MEMORY_LIMIT is '.intdiv(shippedWorkerCapBytes(), 1024 * 1024).'m')->assertFailed();
});

it('renders one supervisord program per pool with that pool\'s queue:work options in one drain group', function (): void {
    file_put_contents($this->cgroup.'/memory.max', "max\n");
    $path = $this->cgroup.'/workers.conf';
    $this->artisan('heptapod:worker-memory', ['--programs' => $path])->assertSuccessful();
    $programs = parse_ini_file($path, true, INI_SCANNER_RAW);
    $artisan = base_path('artisan');

    expect(array_map(static fn (array $program): string => $program['command'].' x'.$program['numprocs'], array_filter($programs, static fn (string $section): bool => str_starts_with($section, 'program:'), ARRAY_FILTER_USE_KEY)))->toBe([
        'program:delivery' => "php {$artisan} queue:work redis --name=delivery --queue=notifications --memory=256 --timeout=1230 --tries=1 --sleep=3 --json x1",
        'program:icons-reports' => "nice -n 10 php {$artisan} queue:work redis --name=icons-reports --queue=icons,reports --memory=256 --timeout=1230 --tries=1 --sleep=3 --json x1",
        'program:broadcasts' => "php {$artisan} queue:work redis-broadcasts --name=broadcasts --queue=broadcasts --memory=128 --timeout=45 --tries=3 --sleep=0 --backoff=1,5,15 --json x1",
    ])->and(array_unique(array_column($programs, 'stopwaitsecs')))->toBe(['1245'])
        // SIGTERM reaches the queue worker alone, so a running job's subprocess (a backup's pg_dump) survives the drain;
        // only the kill after stopwaitsecs takes the whole process group.
        ->and(array_unique(array_column($programs, 'stopasgroup')))->toBe(['false'])
        ->and(array_unique(array_column($programs, 'killasgroup')))->toBe(['true'])
        ->and($programs['group:workers']['programs'])->toBe('delivery,icons-reports,broadcasts');

    $this->artisan('heptapod:worker-memory', ['--all-in-one' => true, '--programs' => $path])->assertSuccessful();
    $programs = parse_ini_file($path, true, INI_SCANNER_RAW);
    expect($programs)->not->toHaveKey('program:dispatcher')
        ->and($programs['program:scheduler']['command'])->toBe('sh '.base_path('docker/prod/scheduler.sh'))
        // The loop drains its in-flight runs only when SIGTERM reaches it alone.
        ->and($programs['program:scheduler']['stopasgroup'])->toBe('false')
        ->and($programs['group:workers']['programs'])->toBe('delivery,icons-reports,broadcasts,scheduler');
});

it('never lets production switch the engine dispatch off', function (): void {
    $engine = Yaml::parseFile(base_path('compose.prod.yaml'))['services']['engine'];
    expect($engine['environment'])->not->toHaveKey('HEPTAPOD_ENGINE_DISPATCH')
        ->and((string) file_get_contents(base_path('.env.prod.example')))->not->toContain('HEPTAPOD_ENGINE_DISPATCH');
});
