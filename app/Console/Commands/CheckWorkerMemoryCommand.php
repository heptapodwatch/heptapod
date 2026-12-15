<?php

declare(strict_types=1);

namespace Heptapod\Console\Commands;

use Heptapod\Checks\Execution\ExecutionBudget;
use Heptapod\Checks\Execution\WorkerMemoryBudget;
use Heptapod\Checks\Execution\WorkerPool;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

#[Description('Refuse a worker container whose memory cap is below the budget of its worker pools, and render its supervisord programs')]
#[Signature('heptapod:worker-memory
    {--all-in-one : The scheduler runs in this container too}
    {--programs= : Write the supervisord programs of this container to this file}')]
final class CheckWorkerMemoryCommand extends Command
{
    public function handle(): int
    {
        $pools = WorkerPool::all();
        $allInOne = $this->option('all-in-one');
        $required = WorkerMemoryBudget::requiredMiB($pools, $allInOne ? 1 : 0);
        $path = config()->string('heptapod.health.worker_cgroup_path').'/memory.max';
        $limit = is_file($path) ? file_get_contents($path) : false;
        if ($limit === false) {
            $this->error("Cannot read the worker memory cap from {$path}.");

            return self::FAILURE;
        }
        $limit = trim($limit);
        if ($limit === 'max') {
            $this->warn("Worker memory is not capped; the budget for this topology is {$required} MiB.");
        } else {
            $capMiB = intdiv((int) $limit, 1024 * 1024);
            if ($capMiB < $required) {
                $this->error("WORKER_MEMORY_LIMIT is {$capMiB}m; the worker pools need at least {$required}m. Set WORKER_MEMORY_LIMIT={$required}m or more in .env.prod.");

                return self::FAILURE;
            }
            $this->info("Worker memory cap {$capMiB} MiB covers the {$required} MiB budget of the worker pools.");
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
        foreach ($pools as $pool) {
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
            // The stop wait matches the scheduler service's stop_grace_period in compose.prod.yaml.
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
