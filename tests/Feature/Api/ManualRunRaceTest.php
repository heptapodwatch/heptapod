<?php

declare(strict_types=1);

use Heptapod\Models\Check;
use Heptapod\Models\CheckRunAttempt;
use Heptapod\Models\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Symfony\Component\Process\Process;

it('starts one run for two overlapping manual requests and answers both with it', function (): void {
    $roleIds = Role::query()->pluck('id')->all();
    $check = Check::factory()->create();
    // Two users, so the per-user budget lock does not serialize the requests before the check's row lock does.
    $tokens = [];
    $owners = [];
    for ($i = 0; $i < 2; $i++) {
        $owners[$i] = User::factory()->create();
        $owners[$i]->assignRole('Owner');
        $tokens[$i] = $owners[$i]->createToken('race', ['*'])->plainTextToken;
    }
    $gate = random_int(100000, 2000000000);
    $name = 'manual_run_race_'.$gate;
    // Hold the first request after it locked the check, just before it stores its attempt.
    DB::unprepared("CREATE FUNCTION {$name}() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN IF NEW.check_id = {$check->id} THEN PERFORM pg_advisory_xact_lock({$gate}); END IF; RETURN NEW; END \$\$;
        CREATE TRIGGER {$name} BEFORE INSERT ON check_run_attempts FOR EACH ROW EXECUTE FUNCTION {$name}()");
    DB::select('SELECT pg_advisory_lock(?)', [$gate]);
    $locked = true;
    DB::commit();
    $script = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
        $kernel->bootstrap();
        Illuminate\Support\Facades\Queue::fake();
        Illuminate\Support\Facades\DB::statement("SET application_name = '".getenv('RACE_CONNECTION')."'");
        $request = Illuminate\Http\Request::create('/api/checks/'.getenv('RACE_CHECK').'/runs', 'POST');
        $request->headers->replace(['Authorization' => 'Bearer '.getenv('RACE_TOKEN'), 'Accept' => 'application/json']);
        $response = $kernel->handle($request);
        echo json_encode(['status' => $response->getStatusCode(), 'body' => json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)], JSON_THROW_ON_ERROR);
        $kernel->terminate($request, $response);
        PHP;
    $processes = [];
    $waitUntil = static function (Closure $condition, Process $process): void {
        $deadline = hrtime(true) + 20_000_000_000;
        while (! $condition() && hrtime(true) < $deadline && $process->isRunning()) {
            usleep(10000);
        }
        expect($condition())->toBeTrue($process->getOutput().$process->getErrorOutput());
    };
    try {
        foreach ($tokens as $index => $token) {
            $process = new Process([PHP_BINARY, '-r', $script], base_path(), [
                'APP_ENV' => 'testing', 'DB_DATABASE' => config('database.connections.pgsql.database'), 'DB_URL' => '',
                'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'RACE_CHECK' => (string) $check->id, 'RACE_TOKEN' => $token,
                'RACE_CONNECTION' => $name.'_'.$index,
            ], timeout: 30);
            $process->start();
            $processes[$index] = $process;
            // The first request waits at the gate holding the check's row lock; the second then waits for that lock.
            $waitUntil(static fn (): bool => DB::scalar('SELECT wait_event_type FROM pg_stat_activity WHERE application_name = ?', [$name.'_'.$index]) === 'Lock', $process);
        }
        DB::select('SELECT pg_advisory_unlock(?)', [$gate]);
        $locked = false;
        $responses = [];
        foreach ($processes as $process) {
            $process->wait();
            expect($process->isSuccessful())->toBeTrue($process->getOutput().$process->getErrorOutput());
            $responses[] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        }
        expect(array_column($responses, 'status'))->toBe([202, 202])
            ->and($responses[1]['body']['attempt_ref'])->toBe($responses[0]['body']['attempt_ref'])
            ->and(CheckRunAttempt::query()->where('check_id', $check->id)->count())->toBe(1);
    } finally {
        if ($locked) {
            DB::select('SELECT pg_advisory_unlock(?)', [$gate]);
        }
        foreach ($processes as $process) {
            $process->stop(1);
        }
        DB::unprepared("DROP TRIGGER {$name} ON check_run_attempts; DROP FUNCTION {$name}()");
        CheckRunAttempt::query()->where('check_id', $check->id)->delete();
        $site = $check->site;
        $site->delete();
        $site->client?->delete();
        foreach ($owners as $owner) {
            $owner->tokens()->delete();
            $owner->delete();
        }
        Role::query()->whereNotIn('id', $roleIds)->delete();
        DB::beginTransaction();
    }
});
