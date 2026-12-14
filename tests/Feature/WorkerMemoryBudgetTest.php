<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Contracts\CheckKey;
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

/** @return array<string, string> the PHP pool profiles upgrade.sh recognises, from scripts/worker-memory-preflight.sh */
function phpPoolProfiles(): array
{
    preg_match_all('/^(php_(?:default|small)_(?:crawl_memory_limit_mb|worker_memory_limit))=(\d+m?)$/m', (string) file_get_contents(base_path('scripts/worker-memory-preflight.sh')), $matches);
    expect($matches[1])->toHaveCount(4);

    return array_combine($matches[1], $matches[2]);
}

/** @return array<string, string> the settings .env.prod.example ships, which install writes and upgrade reads as the release default */
function shippedEnvironment(): array
{
    preg_match_all('/^([A-Z_]+)=(.*)$/m', (string) file_get_contents(base_path('.env.prod.example')), $matches);

    return array_combine($matches[1], $matches[2]);
}

it('gives each PHP pool profile exactly the cap its crawl limit needs', function (string $profile): void {
    $values = phpPoolProfiles();
    $capMiB = (int) rtrim($values["php_{$profile}_worker_memory_limit"], 'm');
    config(['heptapod.worker_memory.crawl_php_limit_mib' => (int) $values["php_{$profile}_crawl_memory_limit_mb"]]);

    file_put_contents($this->cgroup.'/memory.max', ($capMiB * 1024 * 1024)."\n");
    $this->artisan('heptapod:worker-memory')->assertSuccessful();
    file_put_contents($this->cgroup.'/memory.max', (($capMiB - 1) * 1024 * 1024)."\n");
    $this->artisan('heptapod:worker-memory')->expectsOutputToContain("needs at least {$capMiB}m")->assertFailed();
})->with(['default', 'small']);

it('falls back to the default PHP pool profile in compose and config when .env.prod has no pool keys', function (): void {
    $values = phpPoolProfiles();
    expect(shippedWorkerCapBytes())->toBe((int) rtrim($values['php_default_worker_memory_limit'], 'm') * 1024 * 1024)
        ->and(config('heptapod.worker_memory.crawl_php_limit_mib'))->toBe((int) $values['php_default_crawl_memory_limit_mb']);
});

it('ships every check type on the engine, with PHP pools at exactly their budget', function (): void {
    $shipped = shippedEnvironment();
    $types = explode(',', $shipped['HEPTAPOD_RUST_ENGINE_CHECK_TYPES']);
    $expected = array_map(static fn (CheckKey $key): string => $key->value, CheckKey::cases());
    expect($types)->toEqualCanonicalizing($expected)->toHaveCount(count(array_unique($types)));

    config([
        'heptapod.rust_engine_check_types' => $types,
        'workers.pools.checks-fast.processes' => (int) $shipped['HEPTAPOD_FAST_CONCURRENCY'],
        'workers.pools.checks-heavy.processes' => (int) $shipped['HEPTAPOD_CRAWL_CONCURRENCY'],
        'heptapod.worker_memory.crawl_php_limit_mib' => (int) $shipped['HEPTAPOD_CRAWL_MEMORY_LIMIT_MB'],
    ]);
    $capMiB = (int) rtrim($shipped['WORKER_MEMORY_LIMIT'], 'm');
    // supervisord and five workers (one fast, browser, delivery, icons-reports, broadcasts) at 64 MiB, 64 MiB of jobs, 25% headroom.
    expect($capMiB)->toBe((int) ceil((6 * 64 + 64) * 1.25));
    file_put_contents($this->cgroup.'/memory.max', ($capMiB * 1024 * 1024)."\n");
    $this->artisan('heptapod:worker-memory')->assertSuccessful();
    file_put_contents($this->cgroup.'/memory.max', (($capMiB - 1) * 1024 * 1024)."\n");
    $this->artisan('heptapod:worker-memory')->expectsOutputToContain("needs at least {$capMiB}m")->assertFailed();
});

it('boots the shipped worker cap and refuses the old 832m profile by name', function (): void {
    file_put_contents($this->cgroup.'/memory.max', shippedWorkerCapBytes()."\n");
    $this->artisan('heptapod:worker-memory')->assertSuccessful();

    file_put_contents($this->cgroup.'/memory.max', (832 * 1024 * 1024)."\n");
    $this->artisan('heptapod:worker-memory')
        ->expectsOutputToContain('WORKER_MEMORY_LIMIT is 832m')
        ->assertFailed();
});

it('refuses an added permanent worker or a raised fast or crawl concurrency without a matching budget', function (): void {
    file_put_contents($this->cgroup.'/memory.max', shippedWorkerCapBytes()."\n");
    config(['workers.pools.reports' => ['connection' => 'redis', 'queue' => ['reports'], 'processes' => 1, 'memory' => 128, 'tries' => 1, 'timeout' => 60]]);
    $this->artisan('heptapod:worker-memory')->expectsOutputToContain('WORKER_MEMORY_LIMIT')->assertFailed();

    config(['workers.pools' => array_diff_key(config('workers.pools'), ['reports' => true])]);
    config(['workers.pools.checks-fast.processes' => 3]);
    $this->artisan('heptapod:worker-memory')->expectsOutputToContain('HEPTAPOD_FAST_CONCURRENCY=3, HEPTAPOD_CRAWL_CONCURRENCY=1')->assertFailed();

    // Two crawl workers at 768 MiB: eight idle workers and supervisord, the jobs, and two crawl reserves, plus 25% (the docs' 2640m).
    $twoCrawls = (int) ceil((9 * 64 + 64 + 2 * (768 + 32 - 64)) * 1.25);
    config(['workers.pools.checks-fast.processes' => 2, 'workers.pools.checks-heavy.processes' => 2]);
    $this->artisan('heptapod:worker-memory')->expectsOutputToContain("HEPTAPOD_CRAWL_CONCURRENCY=2 with HEPTAPOD_CRAWL_MEMORY_LIMIT_MB=768 needs at least {$twoCrawls}m")->assertFailed();
    file_put_contents($this->cgroup.'/memory.max', ($twoCrawls * 1024 * 1024)."\n");
    $this->artisan('heptapod:worker-memory')->assertSuccessful();
});

it('runs a crawl pool of 0 only while the engine list names every crawl type, and then starts and budgets no crawl worker', function (): void {
    file_put_contents($this->cgroup.'/memory.max', "max\n");
    $path = $this->cgroup.'/workers.conf';
    config(['workers.pools.checks-heavy.processes' => 0, 'heptapod.rust_engine_check_types' => ['uptime', 'broken_links', 'mixed_content']]);
    $this->artisan('heptapod:worker-memory', ['--programs' => $path])
        ->expectsOutputToContain('No PHP worker runs sitemap, and HEPTAPOD_RUST_ENGINE_CHECK_TYPES does not list them')->assertFailed();
    expect($path)->not->toBeFile();

    config(['heptapod.rust_engine_check_types' => ['broken_links', 'mixed_content', 'sitemap']]);
    // supervisord and the six other default workers at 64 MiB each, 64 MiB of active jobs, 25% headroom: no crawl reserve.
    $budgetMiB = (int) ceil((7 * 64 + 64) * 1.25);
    file_put_contents($this->cgroup.'/memory.max', ($budgetMiB * 1024 * 1024)."\n");
    $this->artisan('heptapod:worker-memory', ['--programs' => $path])->expectsOutputToContain('HEPTAPOD_CRAWL_CONCURRENCY=0')->assertSuccessful();
    $programs = parse_ini_file($path, true, INI_SCANNER_RAW);
    expect($programs)->not->toHaveKey('program:checks-heavy')
        ->and($programs['group:workers']['programs'])->toBe('checks-fast,checks-browser,delivery,icons-reports,broadcasts');
    file_put_contents($this->cgroup.'/memory.max', (($budgetMiB - 1) * 1024 * 1024)."\n");
    $this->artisan('heptapod:worker-memory')->expectsOutputToContain("needs at least {$budgetMiB}m")->assertFailed();

    config(['workers.pools.delivery.processes' => 0]);
    $this->artisan('heptapod:worker-memory')->expectsOutputToContain('Worker pool delivery runs 0 processes, but only a check pool may')->assertFailed();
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
        'program:checks-fast' => "php {$artisan} queue:work redis --name=checks-fast --queue=checks-fast --memory=128 --timeout=1230 --tries=1 --sleep=3 --json x2",
        'program:checks-heavy' => "php {$artisan} queue:work redis --name=checks-heavy --queue=checks-crawl --memory=128 --timeout=1230 --tries=1 --sleep=3 --json x1",
        'program:checks-browser' => "php {$artisan} queue:work redis --name=checks-browser --queue=checks-browser --memory=256 --timeout=1230 --tries=1 --sleep=3 --json x1",
        'program:delivery' => "php {$artisan} queue:work redis --name=delivery --queue=notifications --memory=256 --timeout=1230 --tries=1 --sleep=3 --json x1",
        'program:icons-reports' => "nice -n 10 php {$artisan} queue:work redis --name=icons-reports --queue=icons,reports --memory=256 --timeout=1230 --tries=1 --sleep=3 --json x1",
        'program:broadcasts' => "php {$artisan} queue:work redis-broadcasts --name=broadcasts --queue=broadcasts --memory=128 --timeout=45 --tries=3 --sleep=0 --backoff=1,5,15 --json x1",
    ])->and(array_unique(array_column($programs, 'stopwaitsecs')))->toBe(['1245'])
        // SIGTERM reaches the queue worker alone, so a running job's subprocess (a backup's pg_dump) survives the drain;
        // only the kill after stopwaitsecs takes the whole process group.
        ->and(array_unique(array_column($programs, 'stopasgroup')))->toBe(['false'])
        ->and(array_unique(array_column($programs, 'killasgroup')))->toBe(['true'])
        ->and($programs['group:workers']['programs'])->toBe('checks-fast,checks-heavy,checks-browser,delivery,icons-reports,broadcasts');

    $this->artisan('heptapod:worker-memory', ['--all-in-one' => true, '--programs' => $path])->assertSuccessful();
    $programs = parse_ini_file($path, true, INI_SCANNER_RAW);
    expect($programs['program:dispatcher']['command'])->toBe("php {$artisan} heptapod:dispatch")
        ->and($programs['program:scheduler']['command'])->toBe('sh '.base_path('docker/prod/scheduler.sh'))
        // The loop drains its in-flight runs only when SIGTERM reaches it alone.
        ->and($programs['program:scheduler']['stopasgroup'])->toBe('false')
        ->and($programs['group:workers']['programs'])->toEndWith(',broadcasts,dispatcher,scheduler');
});
