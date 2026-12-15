<?php

declare(strict_types=1);

use Heptapod\Contracts\CheckResult;
use Heptapod\Contracts\RunResult;
use Heptapod\Models\Check;
use Heptapod\Models\CheckRun;
use Heptapod\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

// Rows before the engine's error codes stored a PHP class name as `error.class`; both forms must read the same.

it('shows a result that failed its validation as an invalid result, from its code and from a legacy class', function (string $error): void {
    $owner = User::factory()->owner()->create();
    $check = Check::factory()->create(['latest_run_result' => CheckResult::Errored, 'summary' => 'checks.engine.errored']);
    $run = CheckRun::factory()->for($check)->create(['result' => RunResult::Errored, 'summary' => 'checks.engine.errored', 'error' => $error]);
    $check->update(['latest_run_id' => $run->id, 'latest_run_ended_at' => $run->ended_at]);

    $this->actingAs($owner)->get('/sites/'.$check->site_id.'/checks/'.$check->id)
        ->assertInertia(fn (Assert $page): Assert => $page->where('runs.0.summary', 'causes.engine.result_invalid')->where('runs.0.summary_params', []));
})->with([
    'code' => '{"code":"validation_failed","message":"{\"metrics.total\":[\"The metrics.total field is required.\"]}"}',
    'legacy class' => '{"class":"Illuminate\\\\Validation\\\\ValidationException","message":"{\"metrics.total\":[\"The metrics.total field is required.\"]}"}',
]);
