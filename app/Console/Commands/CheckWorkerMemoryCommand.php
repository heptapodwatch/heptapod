<?php

declare(strict_types=1);

namespace Heptapod\Console\Commands;

use Heptapod\Checks\Execution\ExecutionBudget;
use Heptapod\Checks\Execution\WorkerMemoryBudget;
use Heptapod\Checks\Execution\WorkerPool;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckRegistry;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

#[Description('Refuse a worker container whose memory cap is below the budget of its worker pools or whose empty pool would strand check types, and render its supervisord programs')]
#[Signature('heptapod:worker-memory
    {--all-in-one : The dispatcher and scheduler run in this container too}
    {--programs= : Write the supervisord programs of this container to this file}')]
final class CheckWorkerMemoryCommand extends Command
{
    public function handle(CheckRegistry $registry): int
    {
        $pools = WorkerPool::all();
        $checkQueues = array_map(static fn (CheckKey $key): string => $registry->definition($key)->queue, $registry->keys());
        foreach ($pools as $pool) {
            if ($pool->processes === 0 && array_intersect($pool->queues, $checkQueues) === []) {
                $this->error("Worker pool {$pool->name} runs 0 processes, but only a check pool may: its jobs have no other runner.");

                return self::FAILURE;
            }
        }
        // The dispatcher leaves these types to the engine for good (ClaimService), so the engine must be meant to run them.
        /** @var list<string> $engineTypes Validated in config/heptapod.php. */
        $engineTypes = config()->array('heptapod.rust_engine_check_types');
        $phpOnly = array_diff(WorkerPool::checkTypesWithoutWorkers($registry), $engineTypes);
        if ($phpOnly !== []) {
            $this->error('No PHP worker runs '.implode(', ', $phpOnly).', and HEPTAPOD_RUST_ENGINE_CHECK_TYPES does not list them. Add them to the list, or set HEPTAPOD_CRAWL_CONCURRENCY to 1 or more in .env.prod.');

            return self::FAILURE;
        }
        $allInOne = $this->option('all-in-one');
        $crawlLimit = config()->integer('heptapod.worker_memory.crawl_php_limit_mib');
        $required = WorkerMemoryBudget::requiredMiB($pools, $crawlLimit, $allInOne ? 2 : 0);
        $path = config()->string('heptapod.health.worker_cgroup_path').'/memory.max';
        $limit = is_file($path) ? file_get_contents($path) : false;
        if ($limit === false) {
            $this->error("Cannot read the worker memory cap from {$path}.");

            return self::FAILURE;
        }
        $limit = trim($limit);
        $crawlWorkers = WorkerMemoryBudget::queueWorkers($pools, 'checks-crawl');
        $fastWorkers = WorkerMemoryBudget::queueWorkers($pools, 'checks-fast');
        if ($limit === 'max') {
            $this->warn("Worker memory is not capped; the budget for this topology is {$required} MiB.");
        } else {
            $capMiB = intdiv((int) $limit, 1024 * 1024);
            if ($capMiB < $required) {
                $this->error("WORKER_MEMORY_LIMIT is {$capMiB}m; HEPTAPOD_FAST_CONCURRENCY={$fastWorkers}, HEPTAPOD_CRAWL_CONCURRENCY={$crawlWorkers} with HEPTAPOD_CRAWL_MEMORY_LIMIT_MB={$crawlLimit} needs at least {$required}m. Set WORKER_MEMORY_LIMIT={$required}m or more in .env.prod.");

                return self::FAILURE;
            }
            $this->info("Worker memory cap {$capMiB} MiB covers the {$required} MiB budget (HEPTAPOD_FAST_CONCURRENCY={$fastWorkers}, HEPTAPOD_CRAWL_CONCURRENCY={$crawlWorkers}, HEPTAPOD_CRAWL_MEMORY_LIMIT_MB={$crawlLimit}).");
        }
        $programs = $this->option('programs');
        if (is_string($programs) && $programs !== '') {
            File::put($programs, $this->supervisorPrograms($pools, $allInOne));
        }

        return self::SUCCESS;
    }

    /**
     * One supervisord program per pool, all in one group: supervisord drains a group's processes in parallel but
     * stops separate groups one after another, which would multiply the drain time.
     *
     * @param  array<string, WorkerPool>  $pools
     */
    private function supervisorPrograms(array $pools, bool $allInOne): string
    {
        $artisan = base_path('artisan');
        $workerIni = 'environment=PHP_INI_SCAN_DIR="%(ENV_HEPTAPOD_WORKER_PHP_INI_SCAN_DIR)s"';
        $sections = [];
        // A pool of 0 processes gets no program, so the healthcheck never waits for it.
        foreach (array_filter($pools, static fn (WorkerPool $pool): bool => $pool->processes > 0) as $pool) {
            $command = implode(' ', [...($pool->nice > 0 ? ['nice', '-n', (string) $pool->nice] : []), 'php', $artisan, ...$pool->workArguments()]);
            $sections[$pool->name] = [
                "command={$command}",
                'process_name=%(program_name)s-%(process_num)d',
                "numprocs={$pool->processes}",
                $workerIni,
                'stopwaitsecs='.ExecutionBudget::StopGrace,
                // queue:work exits 12 after a job left it above --memory; supervisord restarts it like any exit.
                'exitcodes=0,12',
                // SIGTERM goes to the worker alone: it finishes its job, whose subprocesses (a backup's pg_dump) must
                // live on. Only the kill after stopwaitsecs takes the whole group.
                'stopasgroup=false',
                'killasgroup=true',
            ];
        }
        if ($allInOne) {
            // Stop waits match the dispatcher and scheduler services' stop_grace_period in compose.prod.yaml.
            $sections['dispatcher'] = ["command=php {$artisan} heptapod:dispatch", 'stopwaitsecs=15', 'stopasgroup=true', 'killasgroup=true'];
            // SIGTERM goes to the loop alone: it drains its runs, whose timeout runs in its own process group.
            $sections['scheduler'] = ['command=sh '.base_path('docker/prod/scheduler.sh'), $workerIni, 'stopwaitsecs=150', 'stopasgroup=false', 'killasgroup=true'];
        }
        $common = ['autorestart=true', 'startsecs=5', 'startretries=3',
            'stdout_logfile=/dev/stdout', 'stdout_logfile_maxbytes=0', 'stderr_logfile=/dev/stderr', 'stderr_logfile_maxbytes=0'];
        $conf = "; Rendered by php artisan heptapod:worker-memory from config/workers.php.\n";
        foreach ($sections as $name => $lines) {
            $conf .= "\n[program:{$name}]\n".implode("\n", [...$lines, ...$common])."\n";
        }

        return $conf."\n[group:workers]\nprograms=".implode(',', array_keys($sections))."\n";
    }
}
