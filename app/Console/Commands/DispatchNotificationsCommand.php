<?php

declare(strict_types=1);

namespace Heptapod\Console\Commands;

use Heptapod\Actions\DispatchNotifications;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

#[Description('Decide notifications once: complete the engine\'s sends, route new events, run digests and reminders, hand due deliveries to the engine')]
#[Signature('heptapod:dispatch-notifications
    {--once : Run one bounded decide run and exit (the scheduler every minute, the engine when woken)}')]
final class DispatchNotificationsCommand extends Command
{
    /** Runs never overlap; a run woken meanwhile waits for the one in progress instead of being lost. */
    private const string LockKey = 'heptapod:dispatch-notifications';

    /** Above a run's pass budget plus its last pass, so a killed run frees the lock on its own. */
    private const int LockSeconds = 300;

    private const int WaitSeconds = 60;

    public function handle(): int
    {
        if ($this->option('once') !== true) {
            $this->error('Notifications have no resident dispatcher; run it with --once.');

            return self::FAILURE;
        }
        Cache::lock(self::LockKey, self::LockSeconds)->block(self::WaitSeconds, static function (): void {
            app()->call(new DispatchNotifications()->handle(...));
        });

        return self::SUCCESS;
    }
}
