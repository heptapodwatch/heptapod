<?php

declare(strict_types=1);

use Heptapod\Models\Client;
use Heptapod\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\RaceProcess;

it('rechecks actor and target permissions after a concurrent role change', function (string $change, string $action): void {
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $admin = User::factory()->create();
    $admin->assignRole('Admin');
    $target = User::factory()->create();
    $target->assignRole('Member');
    $client = Client::factory()->create();
    DB::commit();

    $process = RaceProcess::php(<<<'PHP'
        $actor = Heptapod\Models\User::findOrFail((int) getenv('RACE_ACTOR'));
        $target = Heptapod\Models\User::findOrFail((int) getenv('RACE_TARGET'));
        try {
            if (getenv('RACE_ACTION') === 'update') {
                app(Heptapod\Actions\ChangeMemberAccess::class)($actor, $target, ['role' => 'Member', 'client_ids' => [(int) getenv('RACE_CLIENT')]]);
            } else {
                app(Heptapod\Actions\DeactivateMember::class)($actor, $target);
            }
            echo '204';
        } catch (Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $exception) {
            echo $exception->getStatusCode();
        }
        PHP, ['RACE_ACTOR' => (string) $admin->id, 'RACE_TARGET' => (string) $target->id, 'RACE_CLIENT' => (string) $client->id, 'RACE_ACTION' => $action]);
    $locked = false;
    try {
        DB::beginTransaction();
        DB::table('roles')->where('name', 'Owner')->where('guard_name', 'web')->lockForUpdate()->firstOrFail();
        $locked = true;
        $process->start();
        expect(RaceProcess::await(fn (): bool => RaceProcess::lockWaiters() > 0, $process))->toBeTrue(RaceProcess::output($process));
        ($change === 'actor' ? $admin : $target)->syncRoles([$change === 'actor' ? 'Member' : 'Owner']);
        DB::commit();
        $locked = false;
        $process->wait();
        expect($process->isSuccessful())->toBeTrue($process->getOutput().$process->getErrorOutput());
        expect($process->getOutput())->toBe('403');
        expect($target->fresh()->disabled_at)->toBeNull();
        if ($change === 'target') {
            expect($target->fresh()->hasRole('Owner'))->toBeTrue();
        }
    } finally {
        if ($locked) {
            DB::rollBack();
        }
        $process->stop(1);
        DB::beginTransaction();
    }
})->with([
    'target promoted before Admin update' => ['target', 'update'],
    'target promoted before Admin deactivation' => ['target', 'deactivate'],
    'Admin demoted before member update' => ['actor', 'update'],
]);
