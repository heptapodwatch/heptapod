<?php

declare(strict_types=1);

use Heptapod\Checks\Execution\ExecutionBudget;

return [

    /*
    | Queue worker pools. heptapod:worker-memory renders one supervisord program per pool, running `processes`
    | plain `php artisan queue:work` processes with these options; the worker memory budget, System health and the
    | dev queue reset read the same list. Each queue belongs to exactly one pool. The Rust engine runs every check and
    | sends every notification but System alerts, which PHP sends in its short-lived decide and evaluation runs.
    */

    'pools' => [
        // Password reset mail goes first, then icons; backups, imports and site purges run here; icon jobs keep their own 60 s timeout.
        'icons-reports' => ['connection' => 'redis', 'queue' => ['mail', 'icons', 'reports'], 'processes' => 1, 'memory' => 256, 'tries' => 1, 'timeout' => ExecutionBudget::WorkerTimeout, 'nice' => 10],
        'broadcasts' => ['connection' => 'redis-broadcasts', 'queue' => ['broadcasts'], 'processes' => 1, 'memory' => 128, 'tries' => 3, 'sleep' => 0, 'backoff' => [1, 5, 15], 'timeout' => 45],
    ],

];
