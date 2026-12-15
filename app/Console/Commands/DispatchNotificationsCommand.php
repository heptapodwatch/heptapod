<?php

declare(strict_types=1);

namespace Heptapod\Console\Commands;

use Heptapod\Actions\DispatchNotifications;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

#[Description('Decide notifications once: complete the engine\'s sends, route new events, run digests and reminders, hand due deliveries to the engine')]
#[Signature('heptapod:dispatch-notifications
    {--once : Run one bounded decide run and exit (the scheduler every minute, the engine when woken)}')]
final class DispatchNotificationsCommand extends Command
{
    /**
     * Runs never overlap; a run woken meanwhile waits for the one in progress instead of being lost. A session advisory
     * lock, so a run that is killed (the engine's timeout, an engine stop) releases it with its database connection.
     */
    public const int LockKey = 73410203;

    private const string WaitTimeout = '60s';

    public function handle(): int
    {
        if ($this->option('once') !== true) {
            $this->error('Notifications have no resident dispatcher; run it with --once.');

            return self::FAILURE;
        }
        $previous = DB::scalar("SELECT current_setting('lock_timeout')");
        DB::select("SELECT set_config('lock_timeout', ?, false)", [self::WaitTimeout]);
        try {
            DB::select('SELECT pg_advisory_lock('.self::LockKey.')');
        } catch (QueryException $exception) {
            if ($exception->getCode() === '55P03') {
                $this->error('Another decide run held the lock for '.self::WaitTimeout.'; it carries the work.');

                return self::FAILURE;
            }
            throw $exception;
        } finally {
            DB::select("SELECT set_config('lock_timeout', ?, false)", [$previous]);
        }
        try {
            app()->call(new DispatchNotifications()->handle(...));
        } finally {
            DB::select('SELECT pg_advisory_unlock('.self::LockKey.')');
        }

        return self::SUCCESS;
    }
}
