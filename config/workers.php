<?php

declare(strict_types=1);

use Heptapod\Checks\Execution\ExecutionBudget;

return [

    /*
    | Queue worker pools. heptapod:worker-memory renders one supervisord program per pool, running `processes`
    | plain `php artisan queue:work` processes with these options; the worker memory budget, System health and the
    | dev queue reset read the same list. Each queue belongs to exactly one pool. The Rust engine runs every check.
    */

    'pools' => [
        'delivery' => ['connection' => 'redis', 'queue' => ['notifications'], 'processes' => 1, 'memory' => 256, 'tries' => 1, 'timeout' => ExecutionBudget::WorkerTimeout],
        // Backups, imports and site purges run here, never on delivery, so a long one cannot hold up alerts; icon jobs keep their own 60 s timeout.
        'icons-reports' => ['connection' => 'redis', 'queue' => ['icons', 'reports'], 'processes' => 1, 'memory' => 256, 'tries' => 1, 'timeout' => ExecutionBudget::WorkerTimeout, 'nice' => 10],
        'broadcasts' => ['connection' => 'redis-broadcasts', 'queue' => ['broadcasts'], 'processes' => 1, 'memory' => 128, 'tries' => 3, 'sleep' => 0, 'backoff' => [1, 5, 15], 'timeout' => 45],
    ],

];
