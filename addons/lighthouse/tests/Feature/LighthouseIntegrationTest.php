<?php

declare(strict_types=1);

use Heptapod\Contracts\RunResult;
use Heptapod\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../Pest.php';

it('projects the current accepted evidence and scores, never the retained comparison baseline', function (): void {
    config(['heptapod.features.ui_wiring' => true]);
    $user = User::factory()->create();
    $user->assignRole('Owner');
    $check = lighthouseCheck(['notification_settings' => ['performance' => 70]]);
    expect(runLighthouse($check, 40)->result)->toBe(RunResult::Warning);
    $url = '/sites/'.$check->site_id.'/checks/'.$check->id;
    $this->actingAs($user)->get($url)->assertInertia(fn (Assert $page): Assert => $page
        ->where('detail.check_type', 'lighthouse')->where('detail.metrics.performance_score', 40)
        ->where('detail.evidence.issues', [['category' => 'performance', 'actualScore' => 40, 'notificationThreshold' => 70]]));

    expect(runLighthouse($check, lighthouseTimeout())->result)->toBe(RunResult::Errored);
    expect(json_decode(DB::table('lighthouse_baselines')->value('scores'), true)['performance'])->toBe(40);
    $this->get($url)->assertInertia(fn (Assert $page): Assert => $page
        ->where('detail.result', 'errored-or-timed-out')->where('detail.metrics', null)->where('detail.evidence', null));

    expect(runLighthouse($check, 80)->result)->toBe(RunResult::Succeeded);
    $this->get($url)->assertInertia(fn (Assert $page): Assert => $page
        ->where('detail.metrics.performance_score', 80)->where('detail.evidence.issues', [])->where('detail.evidence.score_drops', []));
});
