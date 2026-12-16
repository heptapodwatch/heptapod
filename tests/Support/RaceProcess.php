<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/**
 * Real contention between database connections: a second PHP process booted against this test database races what this
 * connection holds. Such tests commit their fixtures; the commit makes the next test start from a freshly migrated
 * database (Tests\TestCase), so they need no cleanup of their own.
 */
final class RaceProcess
{
    /**
     * A process (not started) that boots the application against this test database and then runs $code, with the
     * command line $arguments after it.
     *
     * @param  array<string, string>  $environment  added to or overriding environment()
     * @param  list<string>  $arguments
     */
    public static function php(string $code, array $environment = [], array $arguments = []): Process
    {
        $boot = "require 'vendor/autoload.php';\n\$app = require 'bootstrap/app.php';\n\$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();\n";

        return new Process([PHP_BINARY, '-r', $boot.$code, ...$arguments], base_path(), [...self::environment(), ...$environment], timeout: 30);
    }

    /** @return array<string, string> the environment of a process booted against this test database */
    public static function environment(): array
    {
        return ['APP_ENV' => 'testing', 'DB_DATABASE' => (string) config('database.connections.pgsql.database'), 'DB_URL' => '',
            'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'BROADCAST_CONNECTION' => 'null'];
    }

    /**
     * Polls $reached on a fresh activity snapshot until it returns true; false once any of $processes has ended first
     * or after 20 s.
     *
     * @param  Closure(): bool  $reached
     */
    public static function await(Closure $reached, Process ...$processes): bool
    {
        $deadline = hrtime(true) + 20_000_000_000;
        do {
            DB::select('SELECT pg_stat_clear_snapshot()');
            if ($reached()) {
                return true;
            }
            if (array_any($processes, static fn (Process $process): bool => ! $process->isRunning())) {
                return false;
            }
            // Postgres does not signal when a session starts to wait; poll its activity view.
            usleep(10_000);
        } while (hrtime(true) < $deadline);

        return false;
    }

    /** Sessions of this database, other than this connection, that wait on a lock. */
    public static function lockWaiters(): int
    {
        return (int) DB::scalar("SELECT count(*) FROM pg_stat_activity WHERE datname = current_database() AND pid <> pg_backend_pid() AND wait_event_type = 'Lock'");
    }

    /** Whether the session named $application waits on a lock. */
    public static function waitsOnLock(string $application): bool
    {
        return DB::table('pg_stat_activity')->where('application_name', $application)->where('wait_event_type', 'Lock')->exists();
    }

    /** The output and error output of $processes, for a failure message. */
    public static function output(Process ...$processes): string
    {
        return implode("\n", array_map(static fn (Process $process): string => $process->getOutput().$process->getErrorOutput(), $processes));
    }
}
