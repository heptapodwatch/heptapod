<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckResult;
use Heptapod\Enums\ClientScope;
use Heptapod\Models\Check;
use Heptapod\Models\Client;
use Heptapod\Models\Event;
use Heptapod\Models\Site;
use Heptapod\Models\User;

require_once __DIR__.'/../../Support/ActivityFeed.php';

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-04T00:30:00Z'));
});

it('omits initial scheduled-task observations from the activity feed', function (): void {
    $owner = User::factory()->owner()->create();
    $check = Check::factory()->create(['type' => CheckKey::Cron]);
    Event::factory()->for($check)->create(['type' => 'cron.task_result_changed', 'occurred_at' => now()->subMinutes(2),
        'from_result' => CheckResult::Pending, 'to_result' => CheckResult::Succeeded,
        'payload' => ['name' => 'Routine sync', 'from_result' => null, 'result' => 'succeeded']]);
    $changed = Event::factory()->for($check)->create(['type' => 'cron.task_result_changed', 'occurred_at' => now()->subMinute(),
        'from_result' => CheckResult::Succeeded, 'to_result' => CheckResult::Failed,
        'payload' => ['name' => 'Routine sync', 'from_result' => 'succeeded', 'result' => 'failed']]);

    $feed = activityFeed($owner);
    expect($feed)->toHaveCount(1)->and($feed[0]['event_id'])->toBe($changed->id)->and($feed[0]['event_count'])->toBe(1);
});

it('lists state changes newest first within visible clients only', function (): void {
    $visible = Client::factory()->create(['name' => 'Visible']);
    $hidden = Client::factory()->create(['name' => 'Hidden']);
    $member = User::factory()->member()->create(['client_scope' => ClientScope::Restricted]);
    $member->clients()->attach($visible);
    $check = Check::factory()->for(Site::factory()->for($visible)->create(['friendly_name' => 'Needle']))->create(['type' => CheckKey::Uptime]);
    $other = Check::factory()->for(Site::factory()->for($hidden)->create(['friendly_name' => 'Hidden needle']))->create();
    $events = [];
    foreach (range(1, 23) as $index) {
        $events[] = Event::factory()->for($check)->create(['occurred_at' => now()->subMinutes($index), 'from_result' => CheckResult::Succeeded, 'to_result' => CheckResult::Warning]);
    }
    Event::factory()->for($other)->create(['occurred_at' => now()->subMinute(), 'from_result' => CheckResult::Succeeded, 'to_result' => CheckResult::Warning]);

    $first = activityFeed($member, '?limit=20');
    expect(array_column($first, 'event_id'))->toBe(array_column(array_slice($events, 0, 20), 'id'))
        ->and(array_unique(array_column($first, 'client_name')))->toBe(['Visible']);
    expect(json_encode(activityFeed($member, '?limit=100'), JSON_THROW_ON_ERROR))->not->toContain('client:'.$hidden->id)
        ->and(array_column(activityFeed($member, '?limit=100'), 'event_id'))->toBe(array_column($events, 'id'));
});
