<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Actions\RequestSiteDeletion;
use Heptapod\Addons\Crawl\CrawlPersistence;
use Heptapod\Addons\Crawl\LinkClassificationPolicy;
use Heptapod\Checks\Execution\ClaimService;
use Heptapod\Checks\Execution\RunOrigin;
use Heptapod\Checks\History\AddonHistoryRetention;
use Heptapod\Checks\Recording\RecordableRun;
use Heptapod\Checks\Recording\ResultRecorder;
use Heptapod\Checks\Recording\TransactionalResultRecorder;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckOutcome;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\CheckResult;
use Heptapod\Contracts\Findings\FindingStatus;
use Heptapod\Contracts\RunPhase;
use Heptapod\Contracts\RunReference;
use Heptapod\Contracts\RunResult;
use Heptapod\Events\Notifications\AlertConfirmation;
use Heptapod\Http\ListPageSize;
use Heptapod\Jobs\PurgeDeletedSite;
use Heptapod\Models\Check;
use Heptapod\Models\CheckRun;
use Heptapod\Models\CheckRunAttempt;
use Heptapod\Models\Event;
use Heptapod\Models\MaintenancePeriod;
use Heptapod\Models\Site;
use Heptapod\Models\User;
use Heptapod\Settings\InstanceSettings;
use Heptapod\Testing\ClaimedRun;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;

require_once __DIR__.'/../../../../tests/Support/NotificationChannels.php';
require_once __DIR__.'/../../../../tests/Support/EngineRuns.php';

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-28T12:00:00Z'));
});

/** @param array<string, mixed> $config */
function crawlCheck(CheckKey $key = CheckKey::BrokenLinks, string $url = 'https://fixtures.test/crawl-addon/page', array $config = []): Check
{
    $site = Site::factory()->create(['url' => $url]);

    return Check::factory()->create(['site_id' => $site->id, 'type' => $key, 'enabled' => true, 'config' => app(CheckRegistry::class)->get($key)->definition()->configSchema->validateConfig($config)]);
}

/**
 * Records one crawl of $check (see crawlOutcome()) for a new claim, or for the claim it already holds.
 *
 * @param  array<string, array{0: int|null, 1?: string|null, 2?: array<string, mixed>}>  $links
 * @param  list<string>  $mixed
 * @param  array<string, mixed>  $evidence
 */
function recordCrawl(Check $check, array $links = [], array $mixed = [], bool $claimed = false, array $evidence = []): CheckRun
{
    $context = $claimed ? ClaimedRun::begin($check, CarbonImmutable::now('UTC')) : ClaimedRun::start($check->refresh(), CarbonImmutable::now('UTC'));
    expect(app(ResultRecorder::class)->record(new RecordableRun($check->id, $context->claimToken, $context->startedAt, $context->startedAt->addSecond(),
        crawlOutcome($context, $links, $mixed, $check->type, $evidence)))->accepted)->toBeTrue();

    return $check->runs()->latest('id')->firstOrFail();
}

/** The engine's cached collection of $check's site, which only the deletion paths read here. */
function crawlCollection(Check $check): void
{
    DB::table('crawl_collections')->insert(['site_id' => $check->site_id, 'collected_at' => now(),
        'artifact' => json_encode(['site_url' => $check->site->url], JSON_THROW_ON_ERROR)]);
}

it('moves existing exclusions into crawl scope without losing patterns or other settings', function (): void {
    $check = crawlCheck(config: ['do_not_crawl_urls' => ['*/first/*', '*/shared/*'], 'exclude_patterns' => ['*/shared/*', '*/legacy/*'], 'max_depth' => 1]);
    $migration = require __DIR__.'/../../database/migrations/2026_11_28_081656_fold_exclude_patterns_into_crawl_scope.php';

    $migration->up();

    expect($check->refresh()->executionConfig())->toEqual([
        'do_not_crawl_urls' => ['*/first/*', '*/shared/*', '*/legacy/*'],
        'max_depth' => 1,
    ]);
});

it('stores only finding rows while the detail, findings API and export return every finding', function (): void {
    $root = 'https://fixtures.test/stored-findings';
    $links = ['ok' => $root.'/ok', 'image' => $root.'/ok.png', 'missing' => $root.'/missing', 'refused' => 'https://external.example/refused', 'late' => 'https://late.example/'];
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link', 'image'], 'check_include_external_links' => true]);
    $run = recordCrawl($check, [$links['ok'] => [200], $links['image'] => [200], $links['missing'] => [404], $links['refused'] => [403, 'access_refused'],
        $links['late'] => [null, 'unchecked (timeout)']]);
    $expected = [$links['refused'] => 'not_verifiable', $links['late'] => 'unchecked', $links['missing'] => 'broken'];
    ksort($expected);

    expect(DB::table('crawl_findings')->orderBy('crawled_url')->pluck('crawled_url')->all())->toBe(array_keys($expected));
    $history = app(CheckRegistry::class)->get(CheckKey::BrokenLinks)->history($check->id);
    expect(collect($history->findings)->pluck('url')->sort()->values()->all())->toBe([$links['missing'], $links['late']])
        ->and(array_column($history->not_verifiable, 'url'))->toBe([$links['refused']]);
    $export = DB::transaction(fn (): array => iterator_to_array(app(CrawlPersistence::class)->exportFindings(CheckKey::BrokenLinks, $check->id, $run->reference()), false));
    expect(collect($export)->mapWithKeys(static fn (array $row): array => [$row['url'] => $row['status']->value])->sortKeys()->all())->toBe($expected);
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $api = $this->withToken($owner->createToken('findings', ['*'])->plainTextToken)->getJson('/api/findings?'.http_build_query([
        'check_id' => $check->id, 'run_ref' => ['id' => $run->id, 'endedAt' => $run->ended_at->utc()->format('Y-m-d\TH:i:s.u\Z')],
    ]))->assertOk();
    expect(collect($api->json('rows'))->mapWithKeys(static fn (array $row): array => [$row['url'] => $row['status']])->sortKeys()->all())->toBe($expected);
});

it('accepts a scheme-glob whitelist through the API and excludes its confirmed broken link', function (): void {
    $site = Site::factory()->create(['url' => 'http://client-a.example/root']);
    $check = Check::factory()->create(['site_id' => $site->id, 'type' => CheckKey::BrokenLinks]);
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $this->withToken($owner->createToken('crawl-config', ['*'])->plainTextToken);
    $this->putJson('/api/monitors/'.$site->id, ['broken_links_check_settings' => [
        'whitelisted_urls' => ['*://client-a.example/*'], 'respect_robots' => false, 'types' => ['link'],
    ]])->assertOk()->assertJsonPath('broken_links_check_settings.whitelisted_urls', ['*://client-a.example/*']);
    $broken = 'http://client-a.example/missing';
    recordCrawl($check, [$broken => [404]]);
    expect(DB::table('crawl_findings')->where('crawled_url', $broken)->value('status_code'))->toBe(404)
        ->and($check->refresh()->latest_run_result)->toBe(CheckResult::Succeeded)
        ->and(CheckRun::query()->where('check_id', $check->id)->sole()->evidence['finding_ids'])->toBe([]);
});

it('fences staged findings and rolls back publication while retaining accepted baselines', function (): void {
    $check = crawlCheck(url: 'https://fixtures.test/mixed-content.html');
    $context = ClaimedRun::start($check);
    $store = app(CrawlPersistence::class);
    crawlOutcome($context);
    $run = new RunReference($context->runId, CarbonImmutable::parse('2026-10-02T12:00:00.123456Z'));
    $store->finalize($run, (string) Str::uuid());
    expect($store->baseline($check->id))->toBeNull();
    try {
        DB::transaction(function () use ($store, $run, $context): void {
            $store->finalize($run, $context->claimToken);
            throw new RuntimeException('rollback');
        });
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('rollback');
    }
    expect($store->baseline($check->id))->toBeNull();
    $store->finalize($run, $context->claimToken);
    $store->finalize($run, $context->claimToken);
    $store->discard($context->runId, $context->claimToken);
    expect($store->baseline($check->id)['run_id'])->toBe($context->runId)
        ->and(DB::table('crawl_snapshots')->value('run_ended_at'))->toContain('.123456');
    app(ClaimService::class)->revoke($check);
    $next = ClaimedRun::start($check);
    crawlOutcome($next);
    $store->discard($next->runId, $next->claimToken);
    $store->discard($next->runId, $next->claimToken);
    $store->finalize(new RunReference($next->runId, $next->startedAt), $next->claimToken);
    expect(DB::table('crawl_snapshots')->count())->toBe(1);
    expect(fn () => $store->stage($next, 'other', [[]]))->toThrow(InvalidArgumentException::class);
});

/** @param list<string> $ignored */
function crawlForIgnoredFindings(array $ignored = []): Check
{
    $root = 'https://fixtures.test/ignored-findings';
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link'], 'whitelisted_urls' => $ignored]);
    recordCrawl($check, ignoredFindingsLinks());

    return $check->refresh();
}

/** @return array<string, array{0: int}> */
function ignoredFindingsLinks(): array
{
    $root = 'https://fixtures.test/ignored-findings';

    return [$root.'/missing-internal' => [404], $root.'/missing-nested' => [404]];
}

it('hides ignored findings at once and records the recovery on the next evaluation', function (): void {
    $settings = app(InstanceSettings::class);
    $settings->alert_confirms_other_checks = false;
    $settings->save();
    $check = crawlForIgnoredFindings();
    $incident = $check->incidents()->sole();
    $original = $check->runs()->sole();
    $originalAttributes = $original->getAttributes();
    $originalSnapshot = DB::table('crawl_snapshots')->where('check_id', $check->id)->sole();
    $internal = $check->site->url.'/missing-internal';
    $nested = $check->site->url.'/missing-nested';
    $page = route('sites.checks.show', ['site' => $check->site_id, 'check' => $check->id]);
    $this->actingAs(User::factory()->owner()->create());
    $this->travel(2)->seconds();
    foreach ([$internal, $nested] as $url) {
        $this->from($page)->patch($page, ['ignore_finding' => ['url' => $url, 'ignore' => true]])->assertRedirect($page)->assertSessionHasNoErrors();
    }
    $this->get($page)->assertInertia(fn (Assert $props): AssertableInertia => $props
        ->has('history.findings', 0)->where('history.ignored_count', 2));
    expect($check->refresh()->executionConfig()['whitelisted_urls'])->toBe([$internal, $nested]);
    expect($check->latest_run_result)->toBe(CheckResult::Failed);
    expect($check->runs()->count())->toBe(1);
    expect($incident->refresh()->resolved_at)->toBeNull();

    recordCrawl($check, ignoredFindingsLinks());

    expect($check->refresh()->latest_run_result)->toBe(CheckResult::Succeeded);
    expect($check->runs()->count())->toBe(2);
    expect($original->refresh()->getAttributes())->toBe($originalAttributes);
    expect((array) DB::table('crawl_snapshots')->where('id', $originalSnapshot->id)->sole())->toBe((array) $originalSnapshot);
    expect($incident->refresh()->resolved_at)->not->toBeNull();
    expect(Event::query()->where('incident_id', $incident->id)->where('type', 'incident.resolved')->sole()->suppressed)->toBeFalse();
    $audit = Activity::query()->where('subject_type', $check->getMorphClass())->where('subject_id', $check->id)->where('event', 'updated')->whereNotNull('causer_id')->get();
    expect($audit->count())->toBe(2);
});

it('restores an exact finding through a regular evaluation and confirms it with the next one', function (): void {
    $settings = app(InstanceSettings::class);
    $settings->alert_confirms_other_checks = true;
    $settings->save();
    $root = 'https://fixtures.test/ignored-findings';
    $internal = $root.'/missing-internal';
    $check = crawlForIgnoredFindings([$internal, $root.'/missing-nested']);
    $page = route('sites.checks.show', ['site' => $check->site_id, 'check' => $check->id]);
    $ignored = $page.'?findings_view=ignored';
    $this->actingAs(User::factory()->owner()->create())->get($ignored)
        ->assertInertia(fn (Assert $props): AssertableInertia => $props->has('history.findings', 2)->where('history.findings.0.ignored_by', 'exact'));
    $this->travel(2)->seconds();
    $this->from($ignored)->patch($page, ['ignore_finding' => ['url' => $internal, 'ignore' => false]])->assertRedirect($ignored)->assertSessionHasNoErrors();
    $this->get($page)->assertInertia(fn (Assert $props): AssertableInertia => $props
        ->has('history.findings', 1)->where('history.findings.0.url', $internal)->where('history.ignored_count', 1));
    expect($check->refresh()->latest_run_result)->toBe(CheckResult::Succeeded);

    recordCrawl($check, ignoredFindingsLinks());
    expect($check->refresh()->latest_run_result)->toBe(CheckResult::Failed);
    $opening = Event::query()->where('check_id', $check->id)->where('type', 'incident.opened')->sole();
    expect(AlertConfirmation::state($opening))->toBe(AlertConfirmation::Pending);

    $this->travelTo($check->next_run_at->addSecond());
    recordCrawl($check, ignoredFindingsLinks());
    expect($check->refresh()->latest_run_result)->toBe(CheckResult::Failed);
    expect(AlertConfirmation::state($opening))->toBe(AlertConfirmation::Confirmed);
});

it('confirms a maintenance catch-up with the next evaluation after the window', function (): void {
    $settings = app(InstanceSettings::class);
    $settings->alert_confirms_other_checks = false;
    $settings->save();
    Http::fake(['https://receiver.test/*' => Http::response([], 200)]);
    $root = 'https://fixtures.test/ignored-findings';
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link']]);
    $window = MaintenancePeriod::factory()->create(['site_id' => $check->site_id, 'starts_at' => now()->subMinutes(5), 'ends_at' => now()->addMinutes(5), 'catch_up_at_end' => true]);
    recordCrawl($check, ignoredFindingsLinks());
    expect($check->incidents()->sole()->opened_during_maintenance_window_id)->toBe($window->id);
    // The crawl ran in its daily slot; the next one is a day away.
    $check->update(['next_run_at' => now()->addDay()]);
    notificationRule(notificationWebhook(), 'check.failing');

    $this->travel(6)->minutes();
    dispatchNotifications();
    $catchUp = Event::query()->where('type', 'maintenance.catch_up')->sole();
    expect(AlertConfirmation::state($catchUp))->toBe(AlertConfirmation::Pending)
        ->and($check->refresh()->next_run_at->toIso8601String())->toBe($catchUp->occurred_at->addSeconds(AlertConfirmation::rerunAfterSeconds($check))->toIso8601String());

    $this->travelTo($check->next_run_at->addSecond());
    recordCrawl($check, ignoredFindingsLinks());
    expect(AlertConfirmation::state($catchUp))->toBe(AlertConfirmation::Confirmed);
});

it('ignores unchecked and not-verifiable links like broken ones', function (): void {
    $root = 'https://fixtures.test/ignored-classes';
    $unchecked = $root.'/slow';
    $refused = 'https://refusing.example/profile';
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link']]);
    $links = [$unchecked => [null, 'unchecked (timeout)'], $refused => [403, 'access_refused']];
    recordCrawl($check, $links);
    $page = route('sites.checks.show', ['site' => $check->site_id, 'check' => $check->id]);
    $this->actingAs(User::factory()->owner()->create())->get($page)->assertInertia(fn (Assert $props): AssertableInertia => $props
        ->where('history.findings.0.url', $unchecked)->has('history.findings', 1)
        ->where('history.not_verifiable.0.url', $refused)->has('history.not_verifiable', 1));
    expect($check->refresh()->latest_run_result)->toBe(CheckResult::Warning);

    $this->travel(2)->seconds();
    foreach ([$unchecked, $refused] as $url) {
        $this->from($page)->patch($page, ['ignore_finding' => ['url' => $url, 'ignore' => true]])->assertRedirect($page)->assertSessionHasNoErrors();
    }
    $this->get($page)->assertInertia(fn (Assert $props): AssertableInertia => $props
        ->has('history.findings', 0)->has('history.not_verifiable', 0)->where('history.ignored_count', 2));
    $this->get($page.'?findings_view=ignored')->assertInertia(fn (Assert $props): AssertableInertia => $props
        ->where('history.findings.0.url', $unchecked)->where('history.findings.0.ignored_by', 'exact')
        ->where('history.findings.1.url', $refused)->where('history.findings.1.ignored_by', 'exact'));
    // This page of the Ignored view exports exactly the rows it lists, whatever their class.
    $thisPage = $this->get(route('sites.checks.findings', ['site' => $check->site_id, 'check' => $check->id, 'format' => 'csv', 'run' => $check->latest_run_id,
        'observed_at' => $check->latest_run_ended_at?->format('Y-m-d\TH:i:s.uP'), 'findings_view' => 'ignored', 'findings_page' => 1, 'findings_per_page' => ListPageSize::Default]))
        ->assertOk()->streamedContent();
    expect($thisPage)->toContain($unchecked, $refused);

    recordCrawl($check, $links);
    expect($check->refresh()->latest_run_result)->toBe(CheckResult::Succeeded)
        ->and($check->runs()->latest('id')->first()->evidence)->toMatchArray(['unchecked_count' => 0, 'not_verifiable_count' => 0]);
});

it('relabels stored 429 findings and puts the checks whose result rested on them due', function (string $scenario): void {
    $root = 'https://fixtures.test/stored-429';
    $limited = $root.'/limited';
    $unrelated = $root.'/unrelated';
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link']]);
    $check->update(['failure_threshold' => 1]);
    recordCrawl($check, [$limited => [404], ...($scenario === 'unrelated' ? [$unrelated => [404]] : [])]);
    // Before policy 1 a 429 was stored without a label and counted as broken: the check failed and opened an incident.
    $snapshot = DB::table('crawl_snapshots')->where('check_id', $check->id)->sole();
    DB::table('crawl_findings')->where('snapshot_id', $snapshot->id)->where('crawled_url', $limited)->update(['status_code' => 429, 'error_message' => null]);
    if ($scenario === 'ignored') {
        $check->update(['config' => app(CheckRegistry::class)->get(CheckKey::BrokenLinks)->definition()->configSchema->validateConfig(['respect_robots' => false, 'types' => ['link'], 'whitelisted_urls' => [$limited]])]);
    }
    $check->update(['next_run_at' => now()->addDay()]);
    $incident = $check->incidents()->sole();
    expect($check->refresh()->latest_run_result)->toBe(CheckResult::Failed);

    (require base_path('addons/crawl/database/migrations/2026_11_29_120000_label_stored_429_crawl_findings_rate_limited.php'))->up();

    expect(DB::table('crawl_findings')->where('crawled_url', $limited)->value('error_message'))->toBe('rate_limited')
        ->and($check->refresh()->next_run_at->lessThanOrEqualTo(now()))->toBeTrue()
        ->and($incident->refresh()->resolved_at)->toBeNull();
})->with([
    'the rate-limited link only' => ['limited'],
    'the rate-limited link is ignored' => ['ignored'],
    'next to an unrelated broken link' => ['unrelated'],
]);

it('reschedules a running manual crawl after ignoring a link', function (): void {
    $settings = app(InstanceSettings::class);
    $settings->alert_confirms_other_checks = false;
    $settings->save();
    $root = 'https://fixtures.test/ignored-findings';
    $missing = $root.'/missing-internal';
    $check = crawlForIgnoredFindings([$root.'/missing-nested']);
    $oldRun = $check->latest_run_id;
    $this->travel(2)->seconds();
    $owner = User::factory()->owner()->create();
    $page = route('sites.checks.show', ['site' => $check->site_id, 'check' => $check->id]);
    $attempt = app(ClaimService::class)->runNow($check->id, RunOrigin::Manual, actorUserId: $owner->id)
        ?? throw new LogicException('Manual run was not admitted.');
    $running = ClaimedRun::begin($check, CarbonImmutable::now('UTC'));
    $this->actingAs($owner)->from($page)->patch($page, ['ignore_finding' => ['url' => $missing, 'ignore' => true]])
        ->assertRedirect($page)->assertSessionHasNoErrors();

    expect($attempt->refresh()->phase)->toBe(RunPhase::Skipped)
        ->and(app(ResultRecorder::class)->record(new RecordableRun($check->id, $running->claimToken, $running->startedAt, $running->startedAt->addSecond(),
            crawlOutcome($running, [$missing => [404]])))->accepted)->toBeFalse()
        ->and($check->refresh()->next_run_at->lessThanOrEqualTo(now()))->toBeTrue();
    recordCrawl($check, [$missing => [404]]);
    expect($check->refresh()->latest_run_result)->toBe(CheckResult::Succeeded);
    expect($check->runs()->count())->toBe(2);
    expect($check->latest_run_id)->not->toBe($oldRun);
    expect(CheckRunAttempt::query()->where('check_id', $check->id)->where('check_run_id', $check->latest_run_id)->sole()->phase)->toBe(RunPhase::Done);
});

it('compares only findings in the selected view with the same ignore rules on both crawls', function (): void {
    $root = 'https://fixtures.test/weekly-ignore';
    $missing = $root.'/missing';
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link']]);
    recordCrawl($check);
    $this->travel(8)->days();
    recordCrawl($check, [$missing => [404]]);
    $params = ['site' => $check->site_id, 'check' => $check->id];
    $page = route('sites.checks.show', $params);
    $this->actingAs(User::factory()->owner()->create())->from($page)
        ->patch($page, ['ignore_finding' => ['url' => $missing, 'ignore' => true]])->assertSessionHasNoErrors();

    $this->get($page)->assertInertia(fn (Assert $props): AssertableInertia => $props
        ->has('history.findings', 0)->where('history.weekly_change.current', 0)->where('history.weekly_change.previous', 0)
        ->where('history.weekly_change.new', 0)->where('history.weekly_change.fixed', 0));
    $this->get(route('sites.checks.show', [...$params, 'findings_view' => 'ignored']))->assertInertia(fn (Assert $props): AssertableInertia => $props
        ->has('history.findings', 1)->where('history.weekly_change.current', 1)->where('history.weekly_change.previous', 0)
        ->where('history.weekly_change.new', 1)->where('history.weekly_change.fixed', 0));
});

it('keeps pattern rules in settings and refuses a Member or an invalid row URL', function (): void {
    $pattern = '*/missing-nested';
    $check = crawlForIgnoredFindings([$pattern]);
    $params = ['site' => $check->site_id, 'check' => $check->id];
    $page = route('sites.checks.show', $params);
    $ignored = route('sites.checks.show', [...$params, 'findings_view' => 'ignored']);
    $nested = $check->site->url.'/missing-nested';

    $this->actingAs(User::factory()->member()->create())->from($page)
        ->patch($page, ['ignore_finding' => ['url' => $nested, 'ignore' => true]])->assertForbidden();
    $this->get($ignored)->assertInertia(fn (Assert $props): AssertableInertia => $props
        ->where('check_settings.can_update', false)->where('history.findings.0.ignored_by', 'pattern'));

    $this->actingAs(User::factory()->owner()->create())->from($ignored)
        ->patch($page, ['ignore_finding' => ['url' => $nested, 'ignore' => false]])->assertSessionHasNoErrors();
    $this->from($page)->patch($page, ['ignore_finding' => ['url' => 'not-a-url', 'ignore' => true]])->assertSessionHasErrors('ignore_finding.url');
    $this->from($page)->patch($page, ['whitelisted_urls' => ['not-a-url']])->assertSessionHasErrors('values.whitelisted_urls.0');
    expect($check->refresh()->executionConfig()['whitelisted_urls'])->toBe([$pattern]);
});

it('exports only the selected broken-link findings view and labels it', function (): void {
    $check = crawlForIgnoredFindings(['*/missing-nested']);
    $params = ['site' => $check->site_id, 'check' => $check->id, 'run' => $check->latest_run_id,
        'observed_at' => $check->latest_run_ended_at?->format('Y-m-d\TH:i:s.uP'), 'format' => 'csv'];
    $this->actingAs(User::factory()->owner()->create(['locale' => 'en']));

    $current = $this->get(route('sites.checks.findings', [...$params, 'findings_view' => 'current']))->assertOk()->streamedContent();
    expect($current)->toContain('/missing-internal', 'Current findings')->not->toContain('/missing-nested');
    $ignored = $this->get(route('sites.checks.findings', [...$params, 'findings_view' => 'ignored']))->assertOk()->streamedContent();
    expect($ignored)->toContain('/missing-nested', 'Ignored')->not->toContain('/missing-internal');
    $history = $this->get(route('sites.checks.findings', $params))->assertOk()->streamedContent();
    expect($history)->toContain('/missing-internal', '/missing-nested');
});

it('preserves original row indexes when validating batched findings', function (): void {
    $check = crawlCheck(config: ['respect_robots' => false, 'max_depth' => 0]);
    recordCrawl($check);
    $artifact = app(CrawlPersistence::class)->baseline($check->id)['artifact'];
    $rows = [...$artifact->privateStorage(), 'evaluated_finding_ids' => array_fill(0, 1001, str_repeat('a', 64))];
    $rows['evaluated_finding_ids'][1000] = 'invalid';
    $context = ClaimedRun::start($check);
    try {
        app(CrawlPersistence::class)->stage($context, 'artifact', [$rows]);
        $this->fail('The invalid later row must be rejected.');
    } catch (ValidationException $exception) {
        expect(array_keys($exception->errors()))->toBe(['evaluated_finding_ids.1000']);
    }
    expect(DB::table('crawl_snapshots')->where('run_id', $context->runId)->exists())->toBeFalse();
});

it('names the classification of every exported broken-links and mixed-content row', function (): void {
    $snapshotFor = function (CheckKey $type): array {
        $check = Check::factory()->create(['type' => $type]);
        $run = CheckRun::factory()->for($check)->create(['result' => RunResult::Failed, 'summary' => 'broken_links.failed',
            'started_at' => CarbonImmutable::parse('2026-10-28T11:00:00Z'), 'ended_at' => CarbonImmutable::parse('2026-10-28T11:02:00Z')]);
        $snapshot = DB::table('crawl_snapshots')->insertGetId(['site_id' => $check->site_id, 'check_id' => $check->id, 'run_id' => $run->id,
            'claim_token' => (string) Str::uuid(), 'run_ended_at' => $run->ended_at, 'collected_at' => $run->ended_at, 'settings' => '{}', 'truncated' => false,
            'observed_urls' => '[]', 'observed_pages' => '[]', 'discovered_urls' => '[]', 'discovery_complete' => true, 'evaluated_finding_ids' => '[]',
            'site_url' => 'https://export.example.test', 'target_fingerprint' => str_repeat('a', 64), 'classification_policy_version' => null]);

        return [$check, $run, $snapshot];
    };
    [$links, $linksRun, $linksSnapshot] = $snapshotFor(CheckKey::BrokenLinks);
    foreach ([['/gone', 404, null], ['/bot', 403, 'bot_protection'], ['/slow', null, 'unchecked (timeout)']] as [$path, $status, $error]) {
        DB::table('crawl_findings')->insert(['snapshot_id' => $linksSnapshot, 'crawled_url' => 'https://export.example.test'.$path, 'relative_crawled_url' => $path,
            'status_code' => $status, 'error_message' => $error, 'type' => 'link', 'internal' => true]);
    }
    [$mixed, $mixedRun, $mixedSnapshot] = $snapshotFor(CheckKey::MixedContent);
    DB::table('mixed_content_findings')->insert(['snapshot_id' => $mixedSnapshot, 'element_name' => 'img', 'mixed_content_url' => 'http://cdn.example.test/a.png',
        'source_url' => 'https://export.example.test/', 'found_on_url' => 'https://export.example.test/']);
    DB::table('crawl_findings')->insert(['snapshot_id' => $mixedSnapshot, 'crawled_url' => 'https://export.example.test/blocked', 'relative_crawled_url' => '/blocked',
        'status_code' => 403, 'error_message' => 'bot_protection', 'type' => 'link', 'internal' => true]);
    $persistence = app(CrawlPersistence::class);
    $statuses = static fn (iterable $rows): array => array_map(static fn (array $row): array => [$row['url'], $row['status']->value], [...$rows]);

    DB::transaction(function () use ($persistence, $statuses, $links, $linksRun, $mixed, $mixedRun): void {
        expect($statuses($persistence->exportFindings(CheckKey::BrokenLinks, $links->id, $linksRun->reference())))->toBe([
            ['https://export.example.test/gone', 'broken'], ['https://export.example.test/bot', 'not_verifiable'], ['https://export.example.test/slow', 'unchecked'],
        ])->and($statuses($persistence->exportFindings(CheckKey::MixedContent, $mixed->id, $mixedRun->reference())))->toBe([
            ['http://cdn.example.test/a.png', 'broken'], ['https://export.example.test/blocked', 'not_verifiable'],
        ]);
    });
});

it('rejects oversized crawl artifacts at the persistence boundary', function (): void {
    $site = Site::factory()->create(['url' => 'https://bounded-crawl.example.test']);
    $check = Check::factory()->for($site)->create(['type' => CheckKey::BrokenLinks]);
    $oversizedUrl = 'https://bounded-crawl.example.test/'.str_repeat('a', 9000);
    $artifact = [
        'evaluated_finding_ids' => [],
        'site_url' => 'https://bounded-crawl.example.test',
        'target_fingerprint' => str_repeat('a', 64),
        'config_fingerprint' => str_repeat('b', 64),
        'classification_policy_version' => LinkClassificationPolicy::VERSION,
        'collected_at' => now()->toIso8601String(),
        'truncated' => false,
        'observed_urls' => [$oversizedUrl],
        'observed_pages' => [],
        'discovered_urls' => [],
        'discovery_complete' => true,
        'notes' => [],
        'settings' => ['max_pages' => 100],
        'urls' => [],
        'mixed_content' => [],
    ];
    expect(fn () => app(CrawlPersistence::class)->stage(ClaimedRun::start($check), 'artifact', [$artifact]))
        ->toThrow(ValidationException::class);
});

it('bounds first-seen history to the exported historical crawl snapshot', function (): void {
    $check = Check::factory()->create(['type' => CheckKey::BrokenLinks]);
    $earlier = CarbonImmutable::parse('2026-10-28T11:00:00Z');
    $later = CarbonImmutable::parse('2026-10-29T12:00:00Z');
    $run1 = CheckRun::factory()->for($check)->create(['result' => RunResult::Warning, 'summary' => 'broken_links.warning',
        'started_at' => $earlier->subMinute(), 'ended_at' => $earlier]);
    $run2 = CheckRun::factory()->for($check)->create(['result' => RunResult::Failed, 'summary' => 'broken_links.failed',
        'started_at' => $later->subMinute(), 'ended_at' => $later]);
    $check->update(['latest_run_id' => $run2->id, 'latest_run_ended_at' => $run2->ended_at]);

    $snapshot1 = DB::table('crawl_snapshots')->insertGetId(['site_id' => $check->site_id, 'check_id' => $check->id, 'run_id' => $run1->id,
        'claim_token' => (string) Str::uuid(), 'run_ended_at' => $run1->ended_at, 'collected_at' => $run1->ended_at, 'settings' => '{}', 'truncated' => true,
        'observed_urls' => '[]', 'observed_pages' => '[]', 'discovered_urls' => '[]', 'discovery_complete' => false, 'evaluated_finding_ids' => '[]',
        'site_url' => 'https://export.example.test', 'target_fingerprint' => str_repeat('a', 64), 'classification_policy_version' => 1]);
    DB::table('crawl_findings')->insert([
        'snapshot_id' => $snapshot1, 'crawled_url' => 'https://export.example.test/later-broken', 'relative_crawled_url' => '/later-broken',
        'status_code' => null, 'error_message' => 'unchecked (timeout)', 'type' => 'link', 'internal' => true,
    ]);

    $snapshot2 = DB::table('crawl_snapshots')->insertGetId(['site_id' => $check->site_id, 'check_id' => $check->id, 'run_id' => $run2->id,
        'claim_token' => (string) Str::uuid(), 'run_ended_at' => $run2->ended_at, 'collected_at' => $run2->ended_at, 'settings' => '{}', 'truncated' => false,
        'observed_urls' => '[]', 'observed_pages' => '[]', 'discovered_urls' => '[]', 'discovery_complete' => true, 'evaluated_finding_ids' => '[]',
        'site_url' => 'https://export.example.test', 'target_fingerprint' => str_repeat('a', 64), 'classification_policy_version' => 1]);
    DB::table('crawl_findings')->insert([
        'snapshot_id' => $snapshot2, 'crawled_url' => 'https://export.example.test/later-broken', 'relative_crawled_url' => '/later-broken',
        'status_code' => 404, 'error_message' => null, 'type' => 'link', 'internal' => true,
    ]);

    $owner = User::factory()->owner()->create();
    $csv = $this->actingAs($owner)->get(route('sites.checks.findings', [
        'site' => $check->site_id, 'check' => $check->id, 'format' => 'csv',
        'run' => $run1->id, 'observed_at' => $run1->ended_at->format('Y-m-d\TH:i:s.uP'),
    ]))->assertOk()->streamedContent();
    $rows = array_map(
        static fn (string $line): array => str_getcsv($line, escape: '\\'),
        array_slice(explode("\r\n", rtrim(substr($csv, 3), "\r\n")), 1),
    );

    expect($rows)->toHaveCount(1)
        ->and($rows[0][0])->toBe('https://export.example.test/later-broken')
        ->and($rows[0][4])->toBe('Not retained')
        ->and($rows[0][5])->toBe('No');
});

it('leaves no crawl row of a deleted site, nor of a crawl still running during the deletion', function (): void {
    Queue::fake();
    $check = crawlCheck();
    recordCrawl($check, ['https://fixtures.test/crawl-addon/missing' => [404]]);
    crawlCollection($check);
    expect(DB::table('crawl_snapshots')->where('check_id', $check->id)->count())->toBe(1)
        ->and(DB::table('crawl_findings')->count())->toBeGreaterThan(0)
        ->and(DB::table('crawl_collections')->where('site_id', $check->site_id)->exists())->toBeTrue();
    $this->travel(2)->seconds();
    $live = ClaimedRun::start($check);
    $outcome = crawlOutcome($live, ['https://fixtures.test/crawl-addon/missing' => [404]]);
    app(RequestSiteDeletion::class)($check->site);

    $recorded = app(TransactionalResultRecorder::class)->record(new RecordableRun($check->id, $live->claimToken, $live->startedAt, $live->startedAt->addSecond(), $outcome));
    app()->call(Queue::pushed(PurgeDeletedSite::class)->sole()->handle(...));

    expect($recorded->accepted)->toBeFalse()
        ->and(Site::query()->find($check->site_id))->toBeNull()
        ->and(DB::table('crawl_collections')->where('site_id', $check->site_id)->exists())->toBeFalse()
        ->and(DB::table('crawl_snapshots')->where('check_id', $check->id)->exists())->toBeFalse()
        ->and(DB::table('crawl_findings')->count())->toBe(0);

    // A crawl still running after the deletion cannot stage a snapshot for the gone check: the foreign key refuses it.
    expect(fn (): CheckOutcome => crawlOutcome($live))->toThrow(QueryException::class, 'crawl_snapshots_check_id_foreign');
    expect(DB::table('crawl_snapshots')->count())->toBe(0);
});

it('deletes the crawl rows of a site whose crawl addon is not loaded with the site', function (): void {
    $check = crawlCheck();
    recordCrawl($check, ['https://fixtures.test/crawl-addon/missing' => [404]]);
    crawlCollection($check);
    app()->instance(CheckRegistry::class, new CheckRegistry(app()));
    $owner = User::factory()->create();
    $owner->assignRole('Owner');

    $this->withToken($owner->createToken('crawl-deletion', ['*'])->plainTextToken)->deleteJson('/api/monitors/'.$check->site_id)->assertNoContent();

    expect(Site::query()->find($check->site_id))->toBeNull()
        ->and(DB::table('crawl_collections')->count())->toBe(0)
        ->and(DB::table('crawl_snapshots')->count())->toBe(0)
        ->and(DB::table('crawl_findings')->count())->toBe(0);
});

it('removes the crawl rows earlier deletions left behind and then keeps every crawl row tied to its check and site', function (): void {
    $migration = 'addons/crawl/database/migrations/2026_11_28_130000_cascade_crawl_rows_with_their_check.php';
    $kept = crawlCheck();
    recordCrawl($kept, ['https://fixtures.test/crawl-addon/missing' => [404]], ['http://cdn.example.test/kept.png']);
    crawlCollection($kept);
    $orphaned = crawlCheck(CheckKey::MixedContent, 'https://fixtures.test/mixed-content.html');
    recordCrawl($orphaned, mixed: ['http://cdn.example.test/orphaned.png']);
    crawlCollection($orphaned);
    (include base_path($migration))->down();
    // A deletion before the keys existed: the check and site went, their crawl rows stayed.
    DB::table('sites')->where('id', $orphaned->site_id)->delete();
    DB::table('migrations')->where('migration', basename($migration, '.php'))->delete();
    $findingsOf = static fn (string $table, Check $check): int => DB::table($table)->whereIn('snapshot_id', DB::table('crawl_snapshots')->where('check_id', $check->id)->select('id'))->count();
    $keptFindings = [$findingsOf('crawl_findings', $kept), $findingsOf('mixed_content_findings', $kept)];
    expect($findingsOf('mixed_content_findings', $orphaned))->toBeGreaterThan(0)
        ->and(DB::table('crawl_collections')->count())->toBe(2);

    $this->artisan('migrate', ['--path' => $migration, '--force' => true])->assertSuccessful();

    expect(DB::table('crawl_snapshots')->pluck('check_id')->all())->toBe([$kept->id])
        ->and([DB::table('crawl_findings')->count(), DB::table('mixed_content_findings')->count()])->toBe($keptFindings)
        ->and(DB::table('crawl_collections')->pluck('site_id')->all())->toBe([$kept->site_id]);
    // A rerun (as after a failed VALIDATE) keeps the keys it finds instead of dropping and re-adding them.
    $keys = DB::table('pg_constraint')->where('conname', 'like', 'crawl_%_id_foreign')->orderBy('conname')->pluck('oid', 'conname')->all();
    DB::table('migrations')->where('migration', basename($migration, '.php'))->delete();
    $this->artisan('migrate', ['--path' => $migration, '--force' => true])->assertSuccessful();
    expect(DB::table('pg_constraint')->where('conname', 'like', 'crawl_%_id_foreign')->orderBy('conname')->pluck('oid', 'conname')->all())->toBe($keys);
    DB::table('sites')->where('id', $kept->site_id)->delete();
    expect(DB::table('crawl_snapshots')->count())->toBe(0)
        ->and(DB::table('crawl_findings')->count())->toBe(0)
        ->and(DB::table('mixed_content_findings')->count())->toBe(0)
        ->and(DB::table('crawl_collections')->count())->toBe(0);
});

it('sorts the broken links by since, result or found-on page and mixed content by found-on page, empty values last, and keeps the stored order otherwise', function (): void {
    $snapshotFor = function (CheckKey $type): array {
        $check = Check::factory()->create(['type' => $type]);
        $run = CheckRun::factory()->for($check)->create(['result' => RunResult::Failed, 'summary' => 'broken_links.failed',
            'started_at' => CarbonImmutable::parse('2026-10-28T11:00:00Z'), 'ended_at' => CarbonImmutable::parse('2026-10-28T11:02:00Z')]);
        $check->update(['latest_run_id' => $run->id, 'latest_run_ended_at' => $run->ended_at]);
        $snapshot = DB::table('crawl_snapshots')->insertGetId(['site_id' => $check->site_id, 'check_id' => $check->id, 'run_id' => $run->id,
            'claim_token' => (string) Str::uuid(), 'run_ended_at' => $run->ended_at, 'collected_at' => $run->ended_at, 'settings' => '{}', 'truncated' => false,
            'observed_urls' => '[]', 'observed_pages' => '[]', 'discovered_urls' => '[]', 'discovery_complete' => true, 'evaluated_finding_ids' => '[]',
            'site_url' => 'https://sort.example.test', 'target_fingerprint' => str_repeat('a', 64), 'classification_policy_version' => 1]);

        return [$check, $snapshot];
    };
    [$links, $linksSnapshot] = $snapshotFor(CheckKey::BrokenLinks);
    foreach ([['/a', 404, null, '2026-10-20T00:00:00Z', '/z'], ['/b', 500, null, '2026-10-25T00:00:00Z', '/m'], ['/c', 410, null, null, null],
        ['/d', null, 'unchecked (timeout)', null, '/a']] as [$path, $status, $error, $since, $foundOn]) {
        DB::table('crawl_findings')->insert(['snapshot_id' => $linksSnapshot, 'crawled_url' => 'https://sort.example.test'.$path, 'relative_crawled_url' => $path,
            'status_code' => $status, 'error_message' => $error, 'type' => 'link', 'internal' => true, 'failing_since' => $since,
            'found_on_url' => $foundOn === null ? null : 'https://sort.example.test'.$foundOn]);
    }
    [$mixed, $mixedSnapshot] = $snapshotFor(CheckKey::MixedContent);
    foreach (['/z', '/a'] as $foundOn) {
        DB::table('mixed_content_findings')->insert(['snapshot_id' => $mixedSnapshot, 'element_name' => 'img', 'mixed_content_url' => 'http://cdn.example.test'.$foundOn.'.png',
            'source_url' => 'https://sort.example.test'.$foundOn, 'found_on_url' => 'https://sort.example.test'.$foundOn]);
    }
    $this->actingAs(User::factory()->owner()->create());
    $read = function (Check $check, string $query): array {
        $history = $this->get(route('sites.checks.show', ['site' => $check->site_id, 'check' => $check->id]).$query)->assertOk()->inertiaProps('history');

        return [$history['findings_sort'], array_map(static fn (array $finding): string => (string) parse_url($finding['url'], PHP_URL_PATH), $history['findings'])];
    };

    expect($read($links, ''))->toBe([null, ['/a', '/b', '/c', '/d']])
        ->and($read($links, '?findings_sort=since'))->toBe(['since', ['/b', '/a', '/c', '/d']])
        ->and($read($links, '?findings_sort=-since'))->toBe(['-since', ['/a', '/b', '/c', '/d']])
        ->and($read($links, '?findings_sort=result'))->toBe(['result', ['/a', '/c', '/b', '/d']])
        ->and($read($links, '?findings_sort=-result'))->toBe(['-result', ['/b', '/c', '/a', '/d']])
        ->and($read($links, '?findings_sort=found_on'))->toBe(['found_on', ['/d', '/b', '/a', '/c']])
        ->and($read($links, '?findings_sort=-found_on'))->toBe(['-found_on', ['/a', '/b', '/d', '/c']])
        ->and($read($mixed, '?findings_sort=found_on'))->toBe(['found_on', ['/a.png', '/z.png']])
        // Mixed content has no Since column: the stored order.
        ->and($read($mixed, '?findings_sort=since'))->toBe([null, ['/z.png', '/a.png']]);
    $this->get(route('sites.checks.show', ['site' => $links->site_id, 'check' => $links->id]).'?findings_sort=link_text')->assertSessionHasErrors('findings_sort');
});

it('presents a lasting DNS or TLS failure of an external host as broken in the history, export and findings API', function (string $label, string $text, string $cause): void {
    $root = 'https://fixtures.test/dead-host';
    $gone = 'https://gone.example/';
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link'], 'check_include_external_links' => true]);

    $run = recordCrawl($check, [$gone => [null, $label, ['failing_since' => '2026-10-25T12:00:00+00:00', 'failing_days' => 3]]]);

    expect($run->result)->toBe(RunResult::Warning)->and($run->metrics['broken_external'])->toBe(1)->and($run->evidence['not_verifiable_count'])->toBe(0);
    $history = app(CheckRegistry::class)->get(CheckKey::BrokenLinks)->history($check->id);
    expect($history->not_verifiable)->toBe([])
        ->and($history->findings[0]['url'])->toBe($gone)
        ->and(__($history->findings[0]['reason_key'] ?? '', $history->findings[0]['reason_params']))->toBe($text);
    $export = DB::transaction(fn (): array => iterator_to_array(app(CrawlPersistence::class)->exportFindings(CheckKey::BrokenLinks, $check->id, $run->reference()), false));
    expect($export[0]['status'])->toBe(FindingStatus::Broken)->and($export[0]['result'])->toBe($text);
    $owner = User::factory()->owner()->create();
    $api = $this->withToken($owner->createToken('findings', ['*'])->plainTextToken)->getJson('/api/findings?'.http_build_query([
        'check_id' => $check->id, 'run_ref' => ['id' => $run->id, 'endedAt' => $run->ended_at->utc()->format('Y-m-d\TH:i:s.u\Z')],
    ]))->assertOk();
    expect($api->json('rows.0.status'))->toBe('broken')->and($api->json('rows.0.cause'))->toBe($cause);
})->with([
    'unresolved domain' => ['dns_unresolved_persistent', 'The domain has not resolved for 3 days', 'dns_unresolved'],
    'failed TLS handshake' => ['tls_handshake_failed_persistent', 'The TLS handshake has failed for 3 days', 'tls_handshake_failed'],
]);

it('shows a carried persistent failure at its confirmed days and first broken crawl', function (): void {
    $root = 'https://fixtures.test/carried-dead-host';
    $gone = 'https://gone.example/';
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link'], 'check_include_external_links' => true]);
    $this->travelTo(CarbonImmutable::parse('2026-10-31T12:00:00Z'));
    recordCrawl($check, [$gone => [null, 'dns_unresolved_persistent', ['failing_since' => '2026-10-28T12:00:00+00:00', 'failing_days' => 3]]]);
    // A later crawl timed out on the host: the Broken finding is carried with the current observation beside it.
    $this->travelTo(CarbonImmutable::parse('2026-11-02T12:00:00Z'));
    recordCrawl($check, [$gone => [null, 'dns_unresolved_persistent', ['failing_since' => '2026-10-28T12:00:00+00:00', 'failing_days' => 3, 'carried_forward' => true,
        'current_error_message' => 'dns_unresolved', 'current_failing_since' => '2026-11-02T12:00:00+00:00']]]);

    $finding = app(CheckRegistry::class)->get(CheckKey::BrokenLinks)->history($check->id)->findings[0];
    expect(__($finding['reason_key'] ?? '', $finding['reason_params']))->toBe('The domain has not resolved for 3 days')
        ->and($finding['failing_since'])->toBe('2026-10-28T12:00:00+00:00')
        // First Broken, which the New marker compares with an open incident.
        ->and($finding['first_seen_in_retained_history_at'])->toBe('2026-10-31T12:00:01+00:00');
});

it('presents the coverage of a crawl that reached its page cap in the check detail', function (CheckKey $key): void {
    config(['heptapod.features.ui_wiring' => true]);
    $settings = crawlCheck(url: 'https://fixtures.test/cap-state', config: ['respect_robots' => false, 'types' => ['link'], 'max_pages' => 2]);
    $check = $key === CheckKey::BrokenLinks ? $settings : Check::factory()->create(['site_id' => $settings->site_id, 'type' => $key]);

    $run = recordCrawl($check, ['https://fixtures.test/cap-state/first' => [200], 'https://fixtures.test/cap-state/pending' => [200]], evidence: [
        'page_cap' => 2, 'page_cap_reached' => true, 'crawl_truncated' => true, 'discovery_complete' => false, 'observed_pages' => 2, 'discovered_urls' => 3,
    ]);

    expect($run->evidence['page_cap_reached'])->toBeTrue();
    $this->actingAs(User::factory()->owner()->create())->get('/sites/'.$check->site_id.'/checks/'.$check->id)->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->where('detail.observed_pages', 2)->where('detail.discovered_urls', 3)->where('detail.page_cap', 2)
        ->where('detail.page_cap_reached', true)->where('detail.crawl_truncated', true)->where('detail.discovery_complete', false));
})->with([CheckKey::BrokenLinks, CheckKey::MixedContent]);

it('keeps the newest accepted crawl snapshot of each check through raw retention', function (CheckKey $key): void {
    $check = crawlCheck($key, 'https://fixtures.test/mixed-content.html');
    recordCrawl($check, ['https://fixtures.test/missing' => [404]], ['http://cdn.example.test/a.png']);
    $this->travel(1)->minutes();
    $latest = recordCrawl($check, ['https://fixtures.test/missing' => [404]], ['http://cdn.example.test/a.png']);

    app(AddonHistoryRetention::class)->prune(CarbonImmutable::now()->addDays(61));

    expect(DB::table('crawl_snapshots')->where('check_id', $check->id)->pluck('run_id')->all())->toBe([$latest->id])
        ->and(app(CrawlPersistence::class)->baseline($check->id)['run_id'])->toBe($latest->id);
})->with([CheckKey::BrokenLinks, CheckKey::MixedContent]);
