<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Models\Check;
use Heptapod\Models\Incident;
use Heptapod\Models\MaintenancePeriod;
use Heptapod\Models\User;
use Illuminate\Support\Arr;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-29T12:00:00Z'));
    $this->withoutVite();
});

// The lists leave a filter at its default out of the URL (useListFilters); a bookmark that names it shows the same list.
it('shows the same rows and filters whether the URL names the default or leaves it out', function (string $named, string $bare, string $rows): void {
    $owner = User::factory()->owner()->create();
    // Rows on both sides of each default: 30 days, 24 hours and the window states.
    $recent = Check::factory()->create();
    $old = Check::factory()->create();
    Incident::factory()->for($recent)->create(['first_failure_at' => now()->subHour(), 'opened_at' => now()->subHour()]);
    Incident::factory()->for($old)->create(['first_failure_at' => now()->subDays(40), 'opened_at' => now()->subDays(40), 'resolved_at' => now()->subDays(39)]);
    MaintenancePeriod::factory()->create(['starts_at' => now()->addDay(), 'ends_at' => now()->addDays(2)]);
    MaintenancePeriod::factory()->create(['starts_at' => now()->subDays(2), 'ends_at' => now()->subDay()]);
    $this->actingAs($owner);
    $this->travelTo(now()->subDays(3));
    $this->post("/sites/{$old->site_id}/checks/{$old->id}/run")->assertRedirect();
    $this->travelTo(CarbonImmutable::parse('2026-10-29T12:00:00Z'));
    $this->post("/sites/{$recent->site_id}/checks/{$recent->id}/run")->assertRedirect();

    $read = fn (string $url): array => Arr::only($this->get($url)->assertOk()->inertiaPage()['props'], [$rows, 'filters']);
    expect($read($named))->toEqual($read($bare))
        ->and($read($bare)[$rows])->not->toBeEmpty();
})->with([
    'Incidents, the last 30 days' => ['/incidents?filter[period]=30d', '/incidents', 'incidents'],
    'Maintenance, every window state' => ['/maintenance?state=all', '/maintenance', 'windows'],
    'Runs, the last 24 hours' => ['/system/runs?period=24h', '/system/runs', 'runs'],
]);
