<?php

declare(strict_types=1);

use Heptapod\Checks\Execution\ExecutionBudget;

// 0 leaves the crawl types to the Rust engine; heptapod:worker-memory refuses it unless the engine list names them all.
$crawlConcurrency = filter_var(env('HEPTAPOD_CRAWL_CONCURRENCY', 1), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
if ($crawlConcurrency === false) {
    throw new InvalidArgumentException('HEPTAPOD_CRAWL_CONCURRENCY must be an integer of 0 or more.');
}
$fastConcurrency = filter_var(env('HEPTAPOD_FAST_CONCURRENCY', 2), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($fastConcurrency === false) {
    throw new InvalidArgumentException('HEPTAPOD_FAST_CONCURRENCY must be a positive integer.');
}

return [

    /*
    | Queue worker pools. heptapod:worker-memory renders one supervisord program per pool, running `processes`
    | plain `php artisan queue:work` processes with these options; the worker memory budget, System health and the
    | dev queue reset read the same list. Each queue belongs to exactly one pool. A pool of 0 processes starts no
    | program; only a check pool whose check types all run on the Rust engine may be 0. checks-fast keeps at least one
    | process: PHP alone runs mail delivery checks and the control probe there.
    */

    'pools' => [
        'checks-fast' => ['connection' => 'redis', 'queue' => ['checks-fast'], 'processes' => $fastConcurrency, 'memory' => 128, 'tries' => 1, 'timeout' => ExecutionBudget::WorkerTimeout],
        'checks-heavy' => ['connection' => 'redis', 'queue' => ['checks-crawl'], 'processes' => $crawlConcurrency, 'memory' => 128, 'tries' => 1, 'timeout' => ExecutionBudget::WorkerTimeout],
        'checks-browser' => ['connection' => 'redis', 'queue' => ['checks-browser'], 'processes' => 1, 'memory' => 256, 'tries' => 1, 'timeout' => ExecutionBudget::WorkerTimeout],
        'delivery' => ['connection' => 'redis', 'queue' => ['notifications'], 'processes' => 1, 'memory' => 256, 'tries' => 1, 'timeout' => ExecutionBudget::WorkerTimeout],
        // Backups, imports and site purges run here, never on delivery, so a long one cannot hold up alerts; icon jobs keep their own 60 s timeout.
        'icons-reports' => ['connection' => 'redis', 'queue' => ['icons', 'reports'], 'processes' => 1, 'memory' => 256, 'tries' => 1, 'timeout' => ExecutionBudget::WorkerTimeout, 'nice' => 10],
        'broadcasts' => ['connection' => 'redis-broadcasts', 'queue' => ['broadcasts'], 'processes' => 1, 'memory' => 128, 'tries' => 3, 'sleep' => 0, 'backoff' => [1, 5, 15], 'timeout' => 45],
    ],

];
