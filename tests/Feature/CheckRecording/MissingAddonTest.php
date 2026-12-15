<?php

declare(strict_types=1);

use Heptapod\Addons\Uptime\UptimeCheck;
use Heptapod\Checks\Execution\ClaimService;
use Heptapod\Checks\Execution\RunOrigin;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\RunResult;
use Heptapod\Enums\IncidentCause;
use Heptapod\Models\Check;
use Heptapod\Models\CheckRun;
use Heptapod\Models\Event;
use Heptapod\Models\Incident;
use Illuminate\Support\Facades\DB;

it('records a run request for a check whose addon is not installed as an errored run', function (): void {
    $registry = new CheckRegistry(app());
    $registry->register(UptimeCheck::class);
    app()->instance(CheckRegistry::class, $registry);
    expect($registry->keys())->not->toContain(CheckKey::Dns);
    $missing = Check::factory()->create(['type' => CheckKey::Dns, 'next_run_at' => now()->subMinutes(2)]);

    app(ClaimService::class)->runNow($missing->id, RunOrigin::System);

    $run = CheckRun::query()->where('check_id', $missing->id)->sole();
    expect($run->result)->toBe(RunResult::Errored)->and($run->summary)->toBe('checks.engine.addon_missing')
        ->and($run->metrics)->toBeNull()
        ->and(json_decode($run->error, true, flags: JSON_THROW_ON_ERROR))->toBe([
            'class' => LogicException::class, 'message' => 'Check addon is not installed.',
        ]);
    expect(Incident::query()->where('check_id', $missing->id)->sole()->cause)->toBe(IncidentCause::Errored)
        ->and(Event::query()->where('check_id', $missing->id)->orderBy('id')->pluck('type')->all())->toBe(['incident.opened', 'check.result_changed'])
        ->and($missing->fresh()->claim_token)->toBeNull()
        ->and(DB::scalar('SELECT next_run_at > CURRENT_TIMESTAMP FROM checks WHERE id = ?', [$missing->id]))->toBeTrue();
});
