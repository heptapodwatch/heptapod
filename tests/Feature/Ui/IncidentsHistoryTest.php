<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Enums\ClientScope;
use Heptapod\Enums\IncidentCause;
use Heptapod\Models\Check;
use Heptapod\Models\Client;
use Heptapod\Models\Incident;
use Heptapod\Models\Site;
use Heptapod\Models\SystemIssue;
use Heptapod\Models\User;
use Heptapod\SystemHealth\SystemIssueKind;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-29T12:00:00Z'));
    $this->withoutVite();
});

/** @return list<string> the SQL of the incident list reads of one request (its count, keys and Open count) */
function incidentListReads(Closure $request): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $request();
    DB::disableQueryLog();

    return array_values(array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $sql): bool => str_contains($sql, 'as "history"')));
}

it('lists site incidents and system issues as one history, open first, then the newest start', function (): void {
    $owner = User::factory()->owner()->create();
    $check = Check::factory()->create();
    $resolvedSite = Incident::factory()->for($check)->create(['first_failure_at' => now()->subHour(), 'opened_at' => now()->subHour(), 'resolved_at' => now()->subMinutes(30)]);
    $openSite = Incident::factory()->for($check)->create(['first_failure_at' => now()->subHours(5), 'opened_at' => now()->subHours(5)]);
    $openSystem = SystemIssue::query()->create(['kind' => SystemIssueKind::BackupFailed, 'scope' => '', 'opened_at' => now()->subHours(2), 'details' => []]);
    $resolvedSystem = SystemIssue::query()->create(['kind' => SystemIssueKind::SchedulerStale, 'scope' => '', 'opened_at' => now()->subHours(3),
        'resolved_at' => now()->subHours(2), 'details' => []]);
    // Older than 30 days and resolved: only "All time" lists it, for every type alike.
    SystemIssue::query()->create(['kind' => SystemIssueKind::BackupStale, 'scope' => '', 'opened_at' => now()->subDays(40), 'resolved_at' => now()->subDays(39), 'details' => []]);

    $this->actingAs($owner)->get('/incidents')->assertInertia(fn (Assert $page): Assert => $page
        ->where('types', ['site', 'server', 'system'])->where('open_count', 2)->where('filters.type.options.2.value', 'system')
        ->has('incidents', 4)
        ->where('incidents.0.key', 'system:'.$openSystem->id)->where('incidents.0.system_issue.title_key', 'The last backup failed')
        ->where('incidents.0.resolved_at', null)->where('incidents.0.duration_seconds', 7200)
        ->where('incidents.1.key', 'site:'.$openSite->id)
        ->where('incidents.2.key', 'site:'.$resolvedSite->id)
        ->where('incidents.3.key', 'system:'.$resolvedSystem->id)->where('incidents.3.started_at', now()->subHours(3)->toIso8601String())
        ->where('incidents.3.duration_seconds', 3600));
    $this->get('/incidents?filter[period]=all')->assertInertia(fn (Assert $page): Assert => $page->has('incidents', 5));
    $this->get('/incidents?filter[type]=system')->assertInertia(fn (Assert $page): Assert => $page
        ->where('types', ['system'])->has('incidents', 2)->where('open_count', 1));

    // A filter only site incidents have leaves the other branches out of the read.
    foreach (['client_id' => $check->site->client_id, 'check' => $check->type->value, 'cause' => IncidentCause::Failed->value] as $key => $value) {
        $reads = incidentListReads(fn () => $this->get('/incidents?filter['.$key.']='.$value)->assertInertia(fn (Assert $page): Assert => $page
            ->where('types', ['site'])->has('incidents', 2)));
        expect($reads)->not->toBeEmpty()->and(implode("\n", $reads))->not->toContain('system_issues');
    }
    // Type offers only what can match: nothing to choose while a site-only filter is set, but an active choice stays clearable.
    $client = $check->site->client_id;
    $this->get('/incidents?filter[client_id]='.$client)->assertInertia(fn (Assert $page): Assert => $page->missing('filters.type'));
    $this->get('/incidents?filter[client_id]='.$client.'&filter[type]=system')->assertInertia(fn (Assert $page): Assert => $page
        ->where('filters.type.value', 'system')->where('filters.type.options', [['value' => 'site', 'label' => 'Sites'], ['value' => 'system', 'label' => 'System']])
        ->has('incidents', 0));
});

it('drops a site row whose site moved to a client the viewer cannot see after the keys were read', function (): void {
    $mine = Client::factory()->create();
    $foreign = Client::factory()->create(['name' => 'Foreign client name']);
    $member = User::factory()->member()->create(['client_scope' => ClientScope::Restricted]);
    $member->clients()->attach($mine);
    $site = Site::factory()->for($mine)->create();
    Incident::factory()->for(Check::factory()->for($site))->create(['first_failure_at' => now()->subHour()]);
    // The move commits between the page's key read and its hydration.
    $moved = false;
    DB::listen(static function (QueryExecuted $query) use (&$moved, $site, $foreign): void {
        if (! $moved && str_contains($query->sql, 'as "history"') && str_contains($query->sql, 'limit')) {
            $moved = true;
            DB::table('sites')->where('id', $site->id)->update(['client_id' => $foreign->id]);
        }
    });

    $response = $this->actingAs($member)->get('/incidents')->assertOk();

    expect($moved)->toBeTrue()->and($response->inertiaProps()['incidents'])->toBe([])
        ->and(json_encode($response->inertiaProps(), JSON_THROW_ON_ERROR))->not->toContain('Foreign client name');
});

it('keeps a system issue of a kind only a newer release knows, under a generic title, on the page and in the export', function (): void {
    $owner = User::factory()->owner()->create();
    // Written as a newer release would: system_issues.kind has no CHECK constraint. Resolved, because an open one still
    // breaks the shell's health read (SystemIssue::open), which the rollback-tolerant change owns.
    $id = DB::table('system_issues')->insertGetId(['kind' => 'kind_from_a_newer_release', 'scope' => '', 'details' => json_encode(['x' => 1]),
        'opened_at' => now()->subHour(), 'resolved_at' => now()->subMinutes(5)]);

    $this->actingAs($owner)->get('/incidents?filter[type]=system')->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->has('incidents', 1)->where('incidents.0.key', 'system:'.$id)->where('incidents.0.system_issue.title_key', 'Unknown system issue'));
    $rows = array_map(str_getcsv(...), explode("\n", trim($this->get('/incidents/export.csv?filter[type]=system')->assertOk()->streamedContent())));
    expect($rows[1][5])->toBe('Unknown system issue');
});

it('shows a Member only the site incidents of their clients, without a Type choice or the system branch', function (): void {
    $client = Client::factory()->create();
    $member = User::factory()->member()->create(['client_scope' => ClientScope::Restricted]);
    $member->clients()->attach($client);
    $mine = Incident::factory()->for(Check::factory()->for(Site::factory()->for($client)))->create(['first_failure_at' => now()->subHour()]);
    Incident::factory()->create(['first_failure_at' => now()->subHour()]);
    SystemIssue::query()->create(['kind' => SystemIssueKind::BackupFailed, 'scope' => '', 'opened_at' => now()->subHour(), 'details' => []]);
    $this->actingAs($member);

    $reads = incidentListReads(fn () => $this->get('/incidents')->assertInertia(fn (Assert $page): Assert => $page
        ->where('types', ['site'])->missing('filters.type')->has('incidents', 1)->where('incidents.0.key', 'site:'.$mine->id)->where('open_count', 1)));
    expect($reads)->not->toBeEmpty()->and(implode("\n", $reads))->not->toContain('system_issues')->not->toContain('server_issues');
    // A Member has no Type filter at all, so naming one is refused like any unknown filter.
    $this->get('/incidents?filter[type]=system')->assertSessionHasErrors('filter');
    $this->get('/incidents/export.csv?filter[type]=system')->assertSessionHasErrors('filter');
});

it('exports system issues in the incident columns: the name under Site, the type under Check, no number', function (): void {
    $owner = User::factory()->owner()->create();
    SystemIssue::query()->create(['kind' => SystemIssueKind::BackupFailed, 'scope' => '', 'opened_at' => now()->subHour(), 'details' => []]);

    $rows = array_map(str_getcsv(...), explode("\n", trim($this->actingAs($owner)->get('/incidents/export.csv')->streamedContent())));

    expect($rows)->toHaveCount(2)
        ->and(array_slice($rows[1], 0, 7))->toBe(['', 'Open', 'System health', '', 'System', 'The last backup failed', '']);
});

it('sorts every listed incident by state, start or duration in both directions, pages stably, and exports in that order', function (): void {
    $owner = User::factory()->owner()->create();
    $site = static fn (int $hoursAgo, ?int $lastedMinutes): Incident => Incident::factory()->for(Check::factory())->create([
        'first_failure_at' => now()->subHours($hoursAgo), 'opened_at' => now()->subHours($hoursAgo),
        'resolved_at' => $lastedMinutes === null ? null : now()->subHours($hoursAgo)->addMinutes($lastedMinutes)]);
    $openSite = 'site:'.$site(5, null)->id;
    $resolvedSite = 'site:'.$site(1, 30)->id;
    $resolvedSystem = 'system:'.SystemIssue::query()->create(['kind' => SystemIssueKind::SchedulerStale, 'scope' => '', 'opened_at' => now()->subHours(3),
        'resolved_at' => now()->subHours(2), 'details' => []])->id;
    $openSystem = 'system:'.SystemIssue::query()->create(['kind' => SystemIssueKind::BackupFailed, 'scope' => '', 'opened_at' => now()->subHours(2), 'details' => []])->id;
    $keys = fn (string $sort): array => array_column($this->get('/incidents?sort='.$sort)->assertOk()->inertiaProps('incidents'), 'key');
    $this->actingAs($owner);

    // An open incident lasts up to now: the one open for five hours is the longest.
    expect($keys('state'))->toBe([$openSystem, $openSite, $resolvedSite, $resolvedSystem])
        ->and($keys('-state'))->toBe([$resolvedSite, $resolvedSystem, $openSystem, $openSite])
        ->and($keys('started'))->toBe([$resolvedSite, $openSystem, $resolvedSystem, $openSite])
        ->and($keys('-started'))->toBe([$openSite, $resolvedSystem, $openSystem, $resolvedSite])
        ->and($keys('duration'))->toBe([$openSite, $openSystem, $resolvedSystem, $resolvedSite])
        ->and($keys('-duration'))->toBe([$resolvedSite, $resolvedSystem, $openSystem, $openSite])
        ->and($this->get('/incidents')->inertiaProps('sort'))->toBe('state');
    $this->get('/incidents?sort=cause')->assertSessionHasErrors('sort');

    $started = array_column(array_slice(array_map(str_getcsv(...), explode("\n", trim($this->get('/incidents/export.csv?sort=-started')->assertOk()->streamedContent()))), 1), 7);
    expect($started)->toBe([...$started])->and($started)->toEqual(collect($started)->sort()->values()->all());

    // Equal durations keep one order across pages: every incident once.
    foreach (range(1, 12) as $index) {
        $site(10 + $index, 60);
    }
    $paged = [...array_column($this->get('/incidents?sort=-duration&per_page=10')->inertiaProps('incidents'), 'key'),
        ...array_column($this->get('/incidents?sort=-duration&per_page=10&page=2')->inertiaProps('incidents'), 'key')];
    expect($paged)->toHaveCount(16)->and(array_unique($paged))->toHaveCount(16)->and(array_slice($paged, 0, 2))->toBe([$resolvedSite, $resolvedSystem]);
});
