<?php

declare(strict_types=1);

use Heptapod\Actions\ClaimNotificationDelivery;
use Heptapod\Actions\DispatchNotifications;
use Heptapod\Contracts\Notifications\DeliveryHandOff;
use Heptapod\Testing\PhpDeliveryHandOff;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require dirname(__DIR__, 3).'/vendor/autoload.php';
$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['queue.default' => 'sync', 'notifications.renotify_intervals_seconds' => null]);
// As in TestCase: the PHP parity reference stands in for the engine's send.
app()->instance(DeliveryHandOff::class, new PhpDeliveryHandOff);

$mode = $argv[1];
if ($mode === 'claim-kill') {
    $claim = app(ClaimNotificationDelivery::class)((int) $argv[2]);
    if ($claim === null) {
        throw new LogicException('Expected a claim before process death.');
    }
    posix_kill(getmypid(), SIGKILL);
} elseif ($mode === 'decide-hold') {
    // The decide command, stopped mid-pass (at its routing scan) until the test kills the process.
    DB::listen(static function (QueryExecuted $query) use ($argv): void {
        if (str_contains($query->sql, '"notification_routed_at" is null')) {
            file_put_contents($argv[2], 'deciding');
            while (true) {
                usleep(10000);
            }
        }
    });
    Artisan::call('heptapod:dispatch-notifications', ['--once' => true]);
} else {
    Http::preventStrayRequests();
    Http::fake(['https://receiver.test/alerts' => function () use ($argv, $mode) {
        file_put_contents($argv[2], "sent\n", FILE_APPEND | LOCK_EX);
        if ($mode === 'dispatch-hold') {
            file_put_contents($argv[3], 'sending');
            while (! file_exists($argv[4])) {
                usleep(10000);
            }
        }

        return Http::response([], 200);
    }]);
    app()->call(new DispatchNotifications()->handle(...));
}
