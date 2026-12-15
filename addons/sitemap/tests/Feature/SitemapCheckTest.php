<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Addons\Sitemap\SitemapPersistence;
use Heptapod\Checks\CheckRunPresentations;
use Heptapod\Checks\History\AddonHistoryRetention;
use Heptapod\Checks\Recording\RecordableRun;
use Heptapod\Checks\Recording\ResultRecorder;
use Heptapod\Contracts\CheckContext;
use Heptapod\Contracts\CheckHeadline;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckOutcome;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\CheckResult;
use Heptapod\Contracts\CheckRunPresentationInput;
use Heptapod\Contracts\CheckRunPresentationPartData;
use Heptapod\Contracts\Mail\MailEventFacts;
use Heptapod\Contracts\Mail\TableBlock;
use Heptapod\Contracts\RunReference;
use Heptapod\Contracts\RunResult;
use Heptapod\Models\Check;
use Heptapod\Models\CheckRun;
use Heptapod\Models\Incident;
use Heptapod\Models\Site;
use Heptapod\Models\User;
use Heptapod\Support\Api\ApiHeadline;
use Heptapod\Testing\ClaimedRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class);

require_once __DIR__.'/../../../../tests/Support/EngineRuns.php';

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-05T12:00:00Z'));
});

/** @param array<string, mixed> $config */
function sitemapCheck(array $config = []): Check
{
    $site = Site::factory()->create(['url' => 'http://fixtures.test']);

    return Check::factory()->create(['site_id' => $site->id, 'type' => CheckKey::Sitemap,
        'config' => app(CheckRegistry::class)->get(CheckKey::Sitemap)->definition()->configSchema->validateConfig($config)]);
}

/**
 * Records one sitemap run of $check (see sitemapOutcome()).
 *
 * @param  array<string, int>  $issues
 * @param  array<string, array{0: string, 1: int|null}>  $notVerifiable
 * @param  list<string>  $unchecked
 * @param  list<array<string, int|string>>  $rawIssues
 * @param  array<string, int>  $carried
 * @param  array<string, mixed>  $snapshot
 * @param  array{0: string, 1: array<string, int|string>}|null  $summary
 */
function runSitemap(Check $check, array $issues = [], array $notVerifiable = [], array $unchecked = [], int $listed = 1, array $rawIssues = [],
    array $carried = [], array $snapshot = [], ?array $summary = null): CheckRun
{
    $context = ClaimedRun::start($check->refresh(), CarbonImmutable::now('UTC'));
    expect(app(ResultRecorder::class)->record(new RecordableRun($check->id, $context->claimToken, $context->startedAt, $context->startedAt->addSecond(),
        sitemapOutcome($context, $issues, $notVerifiable, $unchecked, $listed, $rawIssues, $carried, $snapshot, $summary)))->accepted)->toBeTrue();
    test()->travel(1)->minutes();

    return $check->runs()->latest('id')->firstOrFail();
}

it('rejects malformed HTTP facts in retained sitemap presentations', function (mixed $status, string $key, string $message): void {
    $run = runSitemap(sitemapCheck(), ['http://fixtures.test/page' => 404]);
    $evidence = $run->evidence;
    $evidence['issues'][0]['status'] = $status;
    $evidence['issue_counts'] = [$key => 1];

    expect(fn () => app(CheckRegistry::class)->get(CheckKey::Sitemap)->presentRun(new CheckRunPresentationInput(
        $run->result, $evidence, $run->metrics, $run->summary, $run->summary_params,
    )))->toThrow(LogicException::class, $message);
})->with([
    [99, 'http_99', 'Sitemap issue HTTP status is invalid.'],
    [1000, 'http_1000', 'Sitemap issue HTTP status is invalid.'],
    ['999', 'http_999', 'Sitemap issue HTTP status is invalid.'],
    [999.5, 'http_999', 'Sitemap issue HTTP status is invalid.'],
]);

it('reads a stored run, snapshot and findings a newer release wrote on the site, check, API and export paths', function (): void {
    $check = sitemapCheck();
    $run = runSitemap($check, ['http://fixtures.test/page' => 404]);
    $newer = static function (array $stored): array {
        $stored['issues'][0] = [...$stored['issues'][0], 'kind' => 'newer_kind', 'status' => null];
        $stored['issue_counts'] = ['newer_kind' => 1];

        return $stored;
    };
    DB::table('check_runs')->where('id', $run->id)->update(['evidence' => json_encode($newer($run->evidence), JSON_THROW_ON_ERROR)]);
    $snapshot = DB::table('sitemap_snapshots')->where('run_id', $run->id)->sole();
    DB::table('sitemap_snapshots')->where('id', $snapshot->id)->update(['snapshot' => json_encode($newer(json_decode($snapshot->snapshot, true, flags: JSON_THROW_ON_ERROR)), JSON_THROW_ON_ERROR)]);
    DB::table('sitemap_findings')->where('snapshot_id', $snapshot->id)->update(['status' => 'newer_status']);
    $owner = User::factory()->owner()->create();

    $strip = collect($this->actingAs($owner)->get('/sites/'.$check->site_id)->assertOk()->inertiaProps()['site']['checks'])->firstWhere('key', 'sitemap');
    expect($strip['presentation']['parts'][0]['key'])->toBe($run->summary);
    $this->get('/sites/'.$check->site_id.'/checks/'.$check->id)->assertOk();
    $api = $this->withToken($owner->createToken('findings', ['*'])->plainTextToken)->getJson('/api/findings?'.http_build_query([
        'check_id' => $check->id, 'run_ref' => ['id' => $run->id, 'endedAt' => $run->ended_at->utc()->format('Y-m-d\TH:i:s.u\Z')],
    ]))->assertOk();
    expect($api->json('rows'))->toBe([])
        ->and(DB::transaction(fn (): array => iterator_to_array(app(SitemapPersistence::class)->exportFindings(CheckKey::Sitemap, $check->id, $run->reference()), false)))->toBe([]);
});

it('presents a stored XML problem whose reason only a newer release knows as invalid XML', function (): void {
    $check = sitemapCheck();
    $run = runSitemap($check, rawIssues: [['url' => 'http://fixtures.test/sitemap.xml', 'type' => 'sitemap.issue.invalid', 'xml_reason' => 'syntax', 'xml_line' => 2]]);
    $evidence = $run->evidence;
    $evidence['issues'][0]['xml_reason'] = 'newer_reason';
    DB::table('check_runs')->where('id', $run->id)->update(['evidence' => json_encode($evidence, JSON_THROW_ON_ERROR)]);

    $strip = collect($this->actingAs(User::factory()->owner()->create())->get('/sites/'.$check->site_id)->assertOk()->inertiaProps()['site']['checks'])->firstWhere('key', 'sitemap');

    expect($strip['presentation']['parts'][0]['key'])->toBe('sitemap.presentation.invalid_xml');
});

it('refuses an issue type this release does not know when a run stages its snapshot', function (): void {
    $context = ClaimedRun::start(sitemapCheck());
    $type = app(CheckRegistry::class)->get(CheckKey::Sitemap);
    sitemapOutcome($context);
    $snapshot = json_decode(DB::table('sitemap_snapshots')->sole()->snapshot, true, flags: JSON_THROW_ON_ERROR);
    $snapshot = [...$snapshot, 'comparisonIssues' => null, 'not_verifiable' => [], 'totalIssuesCount' => 1, 'hasIssues' => true, 'issue_counts' => ['http_404' => 1],
        'issues' => [['url' => 'http://fixtures.test/page', 'type' => 'sitemap.issue.newer', 'kind' => 'http_status', 'status' => 404]]];

    try {
        $type->persistence()->stage($context, 'snapshot', [$snapshot]);
        $this->fail('An unknown issue type was staged.');
    } catch (ValidationException $exception) {
        expect(array_keys($exception->errors()))->toBe(['issues.0.type']);
    }
});

it('bounds retained sitemap statuses at the persistence boundary', function (mixed $status, bool $valid, string $field): void {
    $context = ClaimedRun::start(sitemapCheck());
    $type = app(CheckRegistry::class)->get(CheckKey::Sitemap);
    sitemapOutcome($context);
    $snapshot = json_decode(DB::table('sitemap_snapshots')->sole()->snapshot, true, flags: JSON_THROW_ON_ERROR);
    $snapshot['comparisonIssues'] = null;
    $snapshot['not_verifiable'] = [['url' => 'http://fixtures.test/page', 'reason' => 'bot_protection', 'status' => $status]];
    if ($field === 'issues') {
        $snapshot['not_verifiable'] = [];
        $snapshot['issues'] = [['url' => 'http://fixtures.test/page', 'type' => 'sitemap.issue.unreachable', 'kind' => 'http_status', 'status' => $status]];
        $snapshot['totalIssuesCount'] = 1;
        $snapshot['hasIssues'] = true;
        $snapshot['issue_counts'] = ['http_'.$status => 1];
    }

    if (! $valid) {
        try {
            $type->persistence()->stage($context, 'snapshot', [$snapshot]);
            $this->fail('Invalid sitemap status accepted.');
        } catch (ValidationException $exception) {
            expect(array_keys($exception->errors()))->toBe([$field.'.0.status']);
        }

        return;
    }
    $type->persistence()->stage($context, 'snapshot', [$snapshot]);
    expect(json_decode(DB::table('sitemap_snapshots')->sole()->snapshot, true, flags: JSON_THROW_ON_ERROR)[$field][0]['status'])->toBe($status);
})->with([[600, true], [999, true], [99, false], [1000, false], ['999', false], [999.5, false]])->with(['issues', 'not_verifiable']);

it('preserves fenced staging, rollback, absent staging and idempotent publication', function (): void {
    $type = app(CheckRegistry::class)->get(CheckKey::Sitemap);
    $context = ClaimedRun::start(sitemapCheck());
    $other = new CheckContext($context->siteId, $context->checkId, $context->runId, (string) Str::uuid(), $context->url, $context->startedAt, $context->deadline, [], []);
    $run = new RunReference($context->runId, CarbonImmutable::parse('2026-10-01T12:00:00.123456Z'));
    $store = $type->persistence();
    $store->finalize($run, $context->claimToken);
    $store->discard($run->id, $context->claimToken);
    sitemapOutcome($context);
    sitemapOutcome($other);
    expect(fn () => DB::transaction(function () use ($store, $run, $context): void {
        $store->finalize($run, $context->claimToken);
        throw new RuntimeException('recorder rollback');
    }))->toThrow(RuntimeException::class, 'recorder rollback');
    expect(DB::table('sitemap_snapshots')->whereNotNull('run_ended_at')->count())->toBe(0);
    $store->finalize($run, $other->claimToken);
    $store->finalize($run, $other->claimToken);
    $store->discard($run->id, $context->claimToken);
    $store->discard($run->id, $context->claimToken);
    $store->discard($run->id, $other->claimToken);
    expect(DB::table('sitemap_snapshots')->sole()->claim_token)->toBe($other->claimToken);
    expect(DB::table('sitemap_snapshots')->value('run_ended_at'))->toContain('.123456');
    expect(fn (): CheckOutcome => sitemapOutcome($other))->toThrow(LogicException::class, 'Cannot stage an accepted');
    expect(fn () => $store->stage($context, 'other', [[]]))->toThrow(InvalidArgumentException::class);
});

it('rejects invalid path, speed and URLs per run at the configuration boundary', function (array $config): void {
    expect(fn () => app(CheckRegistry::class)->get(CheckKey::Sitemap)->definition()->configSchema->validateConfig($config))->toThrow(ValidationException::class);
})->with([[['path' => '//external.fixtures.test/sitemap.xml']], [['path' => 'http://external.fixtures.test/sitemap.xml']], [['speed' => 'turbo']],
    [['urls_per_run' => '250']], [['urls_per_run' => 100]], [['urls_per_run' => 'all']]]);

it('accepts every closed URLs-per-run choice and defaults to 500', function (): void {
    $schema = app(CheckRegistry::class)->get(CheckKey::Sitemap)->definition()->configSchema;
    foreach (['0', '100', '500', '1000', 'max'] as $choice) {
        expect($schema->validateConfig(['urls_per_run' => $choice])->public)->toBe(['urls_per_run' => $choice]);
    }
    expect($schema->fields['urls_per_run']->default)->toBe('500');
});

it('renders historical incomplete summaries without parameters and counted summaries including zero checked', function (string $locale, string $historical, string $zero, string $partial): void {
    app()->setLocale($locale);

    expect(__('sitemap.incomplete_time_limit'))->toBe($historical)
        ->and(__('sitemap.incomplete_time_limit_progress', ['checked' => 0, 'total' => 20]))->toBe($zero)
        ->and(__('sitemap.incomplete_time_limit_progress', ['checked' => 8, 'total' => 20]))->toBe($partial);
})->with([
    ['en', 'Sitemap check incomplete (time limit reached).', 'Sitemap check incomplete (time limit reached; 0/20 discovered URLs checked).', 'Sitemap check incomplete (time limit reached; 8/20 discovered URLs checked).'],
    ['de', 'Sitemap-Prüfung unvollständig (Zeitlimit erreicht).', 'Sitemap-Prüfung unvollständig (Zeitlimit erreicht; 0/20 gefundene URLs geprüft).', 'Sitemap-Prüfung unvollständig (Zeitlimit erreicht; 8/20 gefundene URLs geprüft).'],
]);

it('names the classification of every exported sitemap row', function (): void {
    $check = Check::factory()->create(['type' => CheckKey::Sitemap]);
    $run = CheckRun::factory()->for($check)->create(['result' => RunResult::Failed, 'summary' => 'sitemap.failed',
        'started_at' => CarbonImmutable::parse('2026-10-28T11:00:00Z'), 'ended_at' => CarbonImmutable::parse('2026-10-28T11:02:00Z')]);
    DB::table('sitemap_snapshots')->insert(['site_id' => $check->site_id, 'check_id' => $check->id, 'run_id' => $run->id, 'claim_token' => (string) Str::uuid(),
        'run_ended_at' => $run->ended_at, 'created_at' => $run->ended_at, 'snapshot' => json_encode(['issues' => [
            ['url' => 'https://export.example.test/a', 'type' => 'causes.http.not_found', 'kind' => 'http_status', 'status' => 404],
            ['url' => 'https://export.example.test/sitemap.xml', 'type' => 'sitemap.issue.time_limit'],
        ], 'not_verifiable' => [['url' => 'https://export.example.test/c', 'reason' => 'bot_protection', 'status' => 403]]], JSON_THROW_ON_ERROR)]);

    $rows = DB::transaction(fn (): array => [...app(SitemapPersistence::class)->exportFindings(CheckKey::Sitemap, $check->id, $run->reference())]);
    expect(array_map(static fn (array $row): array => [$row['url'], $row['status']->value], $rows))->toBe([
        ['https://export.example.test/a', 'broken'], ['https://export.example.test/sitemap.xml', 'coverage_limit'], ['https://export.example.test/c', 'not_verifiable'],
    ]);
});

it('pages the check tab\'s sitemap issues from the retained snapshot, past the bounded run evidence', function (): void {
    $check = sitemapCheck();
    $urls = array_map(static fn (int $index): string => 'http://fixtures.test/gone-'.$index, range(1, 55));
    runSitemap($check, array_fill_keys($urls, 404), listed: 55);
    $user = User::factory()->create();
    $user->assignRole('Owner');
    $path = '/sites/'.$check->site_id.'/checks/'.$check->id;

    $urls = static fn (string $query): array => array_column(test()->get($path.$query)->assertOk()->inertiaProps()['detail']['issues'], 'url');
    $this->actingAs($user)->get($path)->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->has('detail.issues', 50)->where('detail.issues_pagination.total', 55)->where('detail.issues_pagination.page_name', 'findings_page'));
    // The run evidence keeps 50 issues; the second page reads the snapshot's 51st to 55th, in the snapshot's order.
    $all = [...$urls(''), ...$urls('?findings_page=2')];
    expect($all)->toHaveCount(55)->and(array_unique($all))->toHaveCount(55)
        ->and($urls('?findings_per_page=20&findings_page=3'))->toBe(array_slice($all, 40));
});

it('exports every sitemap not-verifiable row from sitemap_findings past the 50-row snapshot projection cap and matches This page', function (): void {
    $check = sitemapCheck();
    $brokenUrls = array_map(static fn (int $index): string => 'http://fixtures.test/gone-'.$index, range(1, 15));
    $blockedUrls = array_map(static fn (int $index): string => 'http://fixtures.test/blocked-'.$index, range(1, 55));
    runSitemap($check, array_fill_keys($brokenUrls, 404), array_fill_keys($blockedUrls, ['bot_protection', 403]), listed: 70);
    $user = User::factory()->owner()->create();
    // All scope: 15 broken + all 55 not-verifiable rows (past the 50-row snapshot projection cap).
    $detail = $this->actingAs($user)->get('/sites/'.$check->site_id.'/checks/'.$check->id.'?findings_per_page=10&findings_page=2&not_verifiable_per_page=10&not_verifiable_page=6')
        ->assertOk()->inertiaProps()['detail'];
    $exportUrl = static fn (array $query = []): string => route('sites.checks.findings', [
        'site' => $check->site_id, 'check' => $check->id, 'format' => 'csv',
        'run' => $detail['export_run']['id'], 'observed_at' => $detail['export_run']['endedAt'], ...$query,
    ]);
    $csvUrls = static fn (string $csv): array => array_map(
        static fn (string $line): string => str_getcsv($line, escape: '\\')[0] ?? '',
        array_slice(explode("\r\n", rtrim(substr($csv, 3), "\r\n")), 1),
    );
    $allExported = $csvUrls($this->get($exportUrl())->assertOk()->streamedContent());
    expect($allExported)->toHaveCount(70);

    // This page scope: matches the exact page-2 rows displayed on the check tab for both groups.
    $expectedPage = [
        ...array_column($detail['issues'], 'url'),
        ...array_column($detail['not_verifiable'], 'url'),
    ];
    expect($expectedPage)->toHaveCount(10);
    $pageExported = $csvUrls($this->get($exportUrl([
        'findings_per_page' => 10, 'findings_page' => 2,
        'not_verifiable_per_page' => 10, 'not_verifiable_page' => 6,
    ]))->assertOk()->streamedContent());
    expect($pageExported)->toBe($expectedPage);
});

it('refuses query strings in sitemap paths while keeping legacy paths masked and flagged for attention', function (): void {
    $owner = User::factory()->owner()->create(['locale' => 'en']);
    $member = User::factory()->create();
    $member->assignRole('Member');
    $schema = app(CheckRegistry::class)->get(CheckKey::Sitemap)->definition()->configSchema;
    $check = Check::factory()->create([
        'type' => CheckKey::Sitemap,
        'config' => $schema->validateConfig(['path' => '/sitemap.xml']),
    ]);
    $url = '/sites/'.$check->site_id.'/checks/'.$check->id;

    // EN + DE refusal on settings update and API update
    $this->actingAs($owner)->patchJson($url, ['path' => '/sitemap.xml?token=secret-123'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('values.path');
    $enMessage = $this->actingAs($owner)->patchJson($url, ['path' => '/sitemap.xml?token=secret-123'])
        ->json('errors')['values.path'][0] ?? '';
    expect($enMessage)->toBe(__('sitemap.path_no_query', locale: 'en'))
        ->and(strtolower($enMessage))->toContain('crawler headers');

    $owner->update(['locale' => 'de']);
    $deMessage = $this->actingAs($owner)->patchJson($url, ['path' => '/sitemap.xml?token=secret-123'])
        ->json('errors')['values.path'][0] ?? '';
    expect($deMessage)->toBe(__('sitemap.path_no_query', locale: 'de'))
        ->and(strtolower($deMessage))->toContain('crawler-header');
    $owner->update(['locale' => 'en']);

    $writeToken = $owner->createToken('monitors-write', ['monitors:write'])->plainTextToken;
    $this->app['auth']->forgetGuards();
    $this->withToken($writeToken)->putJson('/api/monitors/'.$check->site_id, [
        'sitemap_check_settings' => ['path' => '/sitemap.xml?token=secret-123'],
    ])->assertUnprocessable();

    // Legacy check stored with a query string: keeps running, masks the query in API/UI, flags needs attention, clears once cleaned.
    DB::table('checks')->where('id', $check->id)->update([
        'config' => json_encode(['path' => '/sitemap.xml?custom_auth=legacy-secret-123'], JSON_THROW_ON_ERROR),
    ]);
    $check->refresh();

    $readToken = $owner->createToken('monitors-read', ['monitors:read'])->plainTextToken;
    $this->app['auth']->forgetGuards();
    $api = $this->withToken($readToken)->getJson('/api/monitors/'.$check->site_id)->assertOk();
    $api->assertDontSee('legacy-secret-123');
    $sitemapCheck = collect($api->json('checks'))->firstWhere('type', 'sitemap');
    expect($sitemapCheck['settings']['sitemap_check_settings']['path'])->toBe('/sitemap.xml?********');

    $this->app['auth']->forgetGuards();
    $memberProps = $this->actingAs($member)->get($url)->assertOk()->assertDontSee('legacy-secret-123')->inertiaProps();
    expect($memberProps['check_settings']['settings']['path'])->toBe('/sitemap.xml?********')
        ->and($memberProps['check_settings']['attention_reason'])->toBe('sitemap.path_no_query');

    // Saving a clean path clears the attention flag.
    $this->actingAs($owner)->patchJson($url, ['path' => '/custom-sitemap.xml'])->assertRedirect();
    $cleanProps = $this->actingAs($owner)->get($url)->assertOk()->inertiaProps();
    expect($cleanProps['check_settings']['settings']['path'])->toBe('/custom-sitemap.xml')
        ->and($cleanProps['check_settings']['attention_reason'])->toBeNull();
});

it('exports broken issues, unchecked URLs and all not-verifiable rows from sitemap_findings', function (): void {
    $check = sitemapCheck(['urls_per_run' => '100']);
    $blockedUrls = array_map(static fn (int $index): string => 'http://fixtures.test/blocked-'.$index, range(1, 55));
    $uncheckedUrls = ['http://fixtures.test/unchecked-1', 'http://fixtures.test/unchecked-2'];
    $partial = runSitemap($check, ['http://fixtures.test/carried-broken' => 404], array_fill_keys($blockedUrls, ['bot_protection', 403]), $uncheckedUrls, 103);

    $user = User::factory()->owner()->create();
    $csv = $this->actingAs($user)->get(route('sites.checks.findings', [
        'site' => $check->site_id, 'check' => $check->id, 'format' => 'csv',
        'run' => $partial->id, 'observed_at' => $partial->ended_at->format('Y-m-d\TH:i:s.uP'),
    ]))->assertOk()->streamedContent();
    $rows = array_map(
        static fn (string $line): array => str_getcsv($line, escape: '\\'),
        array_slice(explode("\r\n", rtrim(substr($csv, 3), "\r\n")), 1),
    );
    $urls = array_column($rows, 0);
    $byUrlAndResult = array_map(static fn (array $row): string => $row[0].'|'.$row[1], $rows);

    expect($byUrlAndResult)->toContain('http://fixtures.test/carried-broken|404 · URL did not return HTTP 200.')
        ->and($byUrlAndResult)->toContain('http://fixtures.test/unchecked-1|Not checked')
        ->and($byUrlAndResult)->toContain('http://fixtures.test/unchecked-2|Not checked')
        ->and(array_values(array_filter($urls, static fn (string $url): bool => str_contains($url, '/blocked-'))))->toHaveCount(55);
});

it('keeps the unchecked URLs of the two latest runs only once check data maintenance compacts older snapshots', function (): void {
    $check = sitemapCheck(['urls_per_run' => '100']);
    // 301 listed URLs, 100 checked per run: every run leaves 201 unchecked.
    $unchecked = array_map(static fn (int $index): string => 'http://fixtures.test/page-'.$index, range(100, 300));
    $runs = array_map(static fn (int $run): CheckRun => runSitemap($check, ['http://fixtures.test/broken' => 404], unchecked: $unchecked, listed: 301), range(1, 3));
    $snapshots = array_map(static fn (CheckRun $run): int => DB::table('sitemap_snapshots')->where('run_id', $run->id)->value('id'), $runs);
    $counts = static fn (string $status): array => array_map(static fn (int $snapshot): int => DB::table('sitemap_findings')->where('snapshot_id', $snapshot)->where('status', $status)->count(), $snapshots);
    $uncheckedAvailable = static fn (): array => array_map(static fn (int $snapshot): bool => json_decode(DB::table('sitemap_snapshots')->where('id', $snapshot)->value('findings_coverage'), true)['unchecked_rows_available'], $snapshots);
    $user = User::factory()->owner()->create();
    // URL|Result of each exported row.
    $export = function (CheckRun $run) use ($check, $user): array {
        $csv = $this->actingAs($user)->get(route('sites.checks.findings', [
            'site' => $check->site_id, 'check' => $check->id, 'format' => 'csv', 'run' => $run->id, 'observed_at' => $run->ended_at->format('Y-m-d\TH:i:s.uP'),
        ]))->assertOk()->streamedContent();

        return array_map(static fn (string $line): string => implode('|', array_slice(str_getcsv($line, escape: '\\'), 0, 2)),
            array_slice(explode("\r\n", rtrim(substr($csv, 3), "\r\n")), 1));
    };
    expect($counts('unchecked'))->toBe([201, 201, 201]);

    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();
    $this->artisan('heptapod:maintain-check-data')->assertSuccessful();

    expect($counts('unchecked'))->toBe([0, 201, 201])
        ->and($counts('broken'))->toBe([1, 1, 1])
        ->and($uncheckedAvailable())->toBe([false, true, true]);
    $oldest = $export($runs[0]);
    $latest = $export($runs[2]);
    expect($oldest)->toBe(['http://fixtures.test/broken|404 · URL did not return HTTP 200.'])
        ->and($latest)->toContain('http://fixtures.test/broken|404 · URL did not return HTTP 200.')
        ->and(array_filter($latest, static fn (string $row): bool => str_ends_with($row, '|Not checked')))->toHaveCount(201);
});

it('still renders a stored run that counted its own URL limit as issues', function (): void {
    $check = Check::factory()->create(['site_id' => Site::factory()->create(['url' => 'https://large.example.test'])->id, 'type' => CheckKey::Sitemap, 'latest_run_result' => CheckResult::Failed]);
    $files = array_map(static fn (string $name): string => 'https://large.example.test/sitemap-'.$name.'.xml', ['collections', 'editions', 'events', 'opportunities', 'pages']);
    $run = CheckRun::factory()->for($check)->create(['result' => RunResult::Failed, 'summary' => 'sitemap.summary.issues', 'summary_params' => ['count' => 5],
        'evidence' => ['checkUrl' => 'https://large.example.test/sitemap.xml', 'totalIssuesCount' => 5, 'totalUrlCount' => 10000, 'hasIssues' => true,
            'issues' => array_map(static fn (string $url): array => ['url' => $url, 'type' => 'sitemap.issue.url_limit'], $files), 'issue_counts' => ['url_limit' => 5],
            'sitemapIndexes' => [], 'sitemaps' => [], 'notes' => [], 'not_verifiable' => []],
        'started_at' => CarbonImmutable::now()->subMinute(), 'ended_at' => CarbonImmutable::now()]);
    $check->update(['latest_run_id' => $run->id, 'latest_run_ended_at' => $run->ended_at]);

    $presentation = app(CheckRunPresentations::class)->forRun($check, $run);

    expect(CheckHeadline::format($presentation, 'en'))->toBe('5 sitemaps reached the URL limit.')
        ->and($presentation->details)->toBe([]);
    $this->actingAs(User::factory()->owner()->create())->get('/sites/'.$check->site_id.'/checks/'.$check->id)->assertOk();
});

it('refuses sitemap limits it cannot use when loading the configuration', function (string $name, string $value): void {
    $previous = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null, getenv($name)];
    $_ENV[$name] = $_SERVER[$name] = $value;
    putenv($name.'='.$value);
    try {
        expect(fn (): array => require dirname(__DIR__, 2).'/config/sitemap.php')->toThrow(InvalidArgumentException::class, $name.' must be an integer from 1 to ');
    } finally {
        [$env, $server, $process] = $previous;
        if ($env === null) {
            unset($_ENV[$name]);
        } else {
            $_ENV[$name] = $env;
        }
        if ($server === null) {
            unset($_SERVER[$name]);
        } else {
            $_SERVER[$name] = $server;
        }
        putenv($process === false ? $name : $name.'='.$process);
    }
})->with([
    'zero URLs' => ['HEPTAPOD_SITEMAP_MAX_URLS', '0'],
    'files past the index maximum' => ['HEPTAPOD_SITEMAP_MAX_SITEMAPS', '50001'],
    'files that overflow' => ['HEPTAPOD_SITEMAP_MAX_SITEMAPS', (string) PHP_INT_MAX],
    'XML MiB that overflow bytes' => ['HEPTAPOD_SITEMAP_MAX_TOTAL_XML_MB', '9007199254740993'],
    'URL MiB past the bound' => ['HEPTAPOD_SITEMAP_MAX_TOTAL_URL_MB', '1025'],
    'not a number' => ['HEPTAPOD_SITEMAP_MAX_URLS', 'many'],
]);

it('explains each XML rejection through accepted runs in English and German', function (string $reason, int $line, ?string $element, string $en, string $de): void {
    $check = sitemapCheck();
    $issue = ['url' => 'http://fixtures.test/sitemap.xml', 'type' => 'sitemap.issue.invalid', 'xml_reason' => $reason, 'xml_line' => $line,
        ...($element === null ? [] : ['xml_element' => $element])];

    $run = runSitemap($check, rawIssues: [$issue]);

    expect($run->result)->toBe(RunResult::Failed)
        ->and($run->summary)->toBe('sitemap.summary.invalid_xml')
        ->and($run->summary_params['xml_reason'])->toBe($reason)
        ->and($run->summary_params['xml_line'])->toBe($line);
    $type = app(CheckRegistry::class)->get(CheckKey::Sitemap);
    $input = new CheckRunPresentationInput($run->result, $run->evidence, $run->metrics, $run->summary, $run->summary_params);
    $presentation = app(CheckRunPresentations::class)->forRun($check, $run);
    foreach (['en' => $en, 'de' => $de] as $locale => $expected) {
        app()->setLocale($locale);
        expect(CheckHeadline::format($presentation, $locale))->toBe($expected);
        expect(__($presentation->history_label->key, $presentation->history_label->params, $locale))->toBe($expected);
        $mail = $type->mailEvidence($input, $run->ended_at, $locale, 'UTC', new MailEventFacts('check.result_changed', [], $run->check_id, null, null, $run->reference()));
        expect($mail[0]->rows[0][1]->text)->toBe($expected);
        $export = DB::transaction(fn (): array => [...app(SitemapPersistence::class)->exportFindings(CheckKey::Sitemap, $run->check_id, $run->reference())]);
        expect($export[0]['result'])->toBe($expected);
        $api = ApiHeadline::project($presentation, 'generic', CheckKey::Sitemap, false);
        expect($api['headline_parts']['reasons'][0]['key'])->toBe('sitemap.xml.'.$reason)
            ->and((array) $api['headline_parts']['reasons'][0]['params'])->toHaveKey('xml_line', $line);
    }
})->with([
    'empty' => ['empty_body', 1, null, 'The sitemap response is empty.', 'Die Sitemap-Antwort ist leer.'],
    'HTML' => ['html', 1, null, 'The server returned an HTML page instead of the sitemap (bot protection or an error page?).', 'Der Server hat statt der Sitemap eine HTML-Seite geliefert (Bot-Schutz oder eine Fehlerseite?).'],
    'not XML' => ['syntax', 1, null, 'The sitemap is not valid XML: syntax error on line 1.', 'Die Sitemap ist kein gültiges XML: Syntaxfehler in Zeile 1.'],
    'unclosed tag' => ['unclosed_tag', 2, null, 'The sitemap is not valid XML: unclosed tag on line 2.', 'Die Sitemap ist kein gültiges XML: nicht geschlossenes Tag in Zeile 2.'],
    'mismatched tags' => ['mismatched_tag', 2, null, 'The sitemap is not valid XML: mismatched tags on line 2.', 'Die Sitemap ist kein gültiges XML: nicht übereinstimmende Tags in Zeile 2.'],
    'encoding' => ['invalid_encoding', 2, null, 'The sitemap is not valid XML: invalid encoding on line 2.', 'Die Sitemap ist kein gültiges XML: ungültige Zeichenkodierung in Zeile 2.'],
    'DOCTYPE' => ['doctype', 1, null, 'The sitemap contains a forbidden DOCTYPE declaration.', 'Die Sitemap enthält eine unzulässige DOCTYPE-Deklaration.'],
    'wrong root' => ['root', 1, 'feed', 'The sitemap has the wrong root element: feed (line 1).', 'Die Sitemap hat ein falsches Wurzelelement: feed (Zeile 1).'],
    'namespace' => ['namespace', 1, null, 'The sitemap root has the wrong XML namespace (line 1).', 'Das Wurzelelement der Sitemap hat einen falschen XML-Namensraum (Zeile 1).'],
    'child' => ['child', 2, 'image', 'The sitemap contains an unexpected element: image (line 2).', 'Die Sitemap enthält ein unerwartetes Element: image (Zeile 2).'],
    'missing loc' => ['missing_loc', 2, null, 'A sitemap entry is missing a direct <loc> element (line 2).', 'Einem Sitemap-Eintrag fehlt ein direktes <loc>-Element (Zeile 2).'],
    'duplicate loc' => ['duplicate_loc', 1, null, 'A sitemap entry contains more than one <loc> element (line 1).', 'Ein Sitemap-Eintrag enthält mehr als ein <loc>-Element (Zeile 1).'],
    'invalid loc' => ['invalid_loc', 2, null, 'A sitemap <loc> is not a valid HTTP(S) URL (line 2).', 'Ein <loc>-Element der Sitemap enthält keine gültige HTTP(S)-URL (Zeile 2).'],
    'no entries' => ['no_entries', 1, null, 'The sitemap contains no URL entries.', 'Die Sitemap enthält keine URL-Einträge.'],
    'gzip' => ['gzip', 1, null, 'The sitemap gzip file could not be decompressed or is truncated.', 'Die Gzip-Datei der Sitemap konnte nicht entpackt werden oder ist abgeschnitten.'],
    'more entries than the protocol allows' => ['too_many_entries', 1, null, 'The sitemap lists more than 50,000 entries, the maximum of the sitemap protocol (line 1).', 'Die Sitemap enthält mehr als 50.000 Einträge, das Maximum des Sitemap-Protokolls (Zeile 1).'],
]);

it('reports HTTP statuses as sitemap issues with localized counts', function (int $status, string $locale, string $headline, string $historyLabel, string $problem): void {
    app()->setLocale($locale);
    $check = sitemapCheck();

    $run = runSitemap($check, ['http://fixtures.test/page' => $status]);

    expect($run->error)->toBeNull()
        ->and($run->summary)->toBe($status === 404 ? 'sitemap.summary.url_404' : 'sitemap.summary.issue')
        ->and($run->summary_params)->toBe(['count' => 1]);
    $input = new CheckRunPresentationInput($run->result, $run->evidence, $run->metrics, $run->summary, $run->summary_params);
    $presentation = app(CheckRunPresentations::class)->forRun($check, $run);
    expect(CheckHeadline::format($presentation, $locale))->toBe($headline);
    expect(__($presentation->history_label->key, $presentation->history_label->params, $locale))->toBe($historyLabel);
    $mail = app(CheckRegistry::class)->get(CheckKey::Sitemap)->mailEvidence($input, $run->ended_at, $locale, 'UTC',
        new MailEventFacts('check.result_changed', [], $run->check_id, null, null, $run->reference()));
    expect($mail[0]->rows[0][1]->text)->toBe((string) $status);
    $export = DB::transaction(fn (): array => [...app(SitemapPersistence::class)->exportFindings(CheckKey::Sitemap, $run->check_id, $run->reference())]);
    expect($export[0]['result'])->toBe($status.' · '.$problem);
})->with([
    [404, 'en', '1 sitemap URL returns 404.', 'HTTP 404', 'URL did not return HTTP 200.'],
    [404, 'de', '1 Sitemap-URL antwortet mit 404.', 'HTTP 404', 'URL hat nicht mit HTTP 200 geantwortet.'],
    [600, 'en', '1 sitemap URL returns HTTP 600.', 'HTTP 600', 'URL did not return HTTP 200.'],
    [600, 'de', '1 Sitemap-URL antwortet mit HTTP 600.', 'HTTP 600', 'URL hat nicht mit HTTP 200 geantwortet.'],
    [999, 'en', '1 sitemap URL returns HTTP 999.', 'HTTP 999', 'URL did not return HTTP 200.'],
    [999, 'de', '1 Sitemap-URL antwortet mit HTTP 999.', 'HTTP 999', 'URL hat nicht mit HTTP 200 geantwortet.'],
]);

it('labels a sitemap that timed out as Timeout in the history', function (): void {
    $check = sitemapCheck();

    $run = runSitemap($check, rawIssues: [['url' => 'http://fixtures.test/sitemap.xml', 'type' => 'sitemap.issue.unreachable', 'kind' => 'timeout']]);

    $history = app(CheckRunPresentations::class)->forRun($check, $run)->history_label;
    expect(__($history->key, $history->params, 'en'))->toBe('Timeout');
});

it('lists, marks and counts carried page findings beside the current issues wherever the run surfaces', function (): void {
    $check = sitemapCheck();
    $broken = ['kind' => 'http_status', 'status' => 404, 'type' => 'sitemap.issue.unreachable', 'url' => 'http://fixtures.test/broken'];
    $missing = ['kind' => 'http_status', 'status' => 404, 'type' => 'sitemap.issue.unreachable', 'url' => 'http://fixtures.test/missing.xml'];

    $run = runSitemap($check, [$missing['url'] => 404], carried: [$broken['url'] => 404]);

    $row = DB::table('sitemap_snapshots')->where('run_id', $run->id)->sole();
    expect(DB::table('sitemap_findings')->where('snapshot_id', $row->id)->where('status', 'broken')->orderBy('url')->get(['url', 'carried_forward'])->map(fn (object $finding): array => (array) $finding)->all())
        ->toBe([['url' => $broken['url'], 'carried_forward' => true], ['url' => $missing['url'], 'carried_forward' => false]]);
    $owner = User::factory()->owner()->create();
    $this->actingAs($owner)->get('/sites/'.$check->site_id.'/checks/'.$check->id)->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->where('detail.issues', [[...$missing, 'carried_forward' => false], [...$broken, 'carried_forward' => true]])
        ->where('detail.issues_pagination.total', 2));
    $presentation = app(CheckRunPresentations::class)->forRun($check, $run);
    expect(CheckHeadline::format($presentation, 'en'))->toBe('1 sitemap URL returns 404, 1 earlier sitemap issue not rechecked in this run.');
    $mail = app(CheckRegistry::class)->get(CheckKey::Sitemap)->mailEvidence(new CheckRunPresentationInput($run->result, $run->evidence, $run->metrics, $run->summary, $run->summary_params),
        $run->ended_at, 'en', 'UTC', new MailEventFacts('check.result_changed', [], $run->check_id, null, null, $run->reference()));
    expect($mail[1]->text)->toBe('1 earlier issue was not rechecked in this run; the check page lists it.');
    $api = $this->withToken($owner->createToken('findings', ['*'])->plainTextToken)->getJson('/api/findings?'.http_build_query([
        'check_id' => $check->id, 'run_ref' => ['id' => $run->id, 'endedAt' => $run->ended_at->utc()->format('Y-m-d\TH:i:s.u\Z')],
    ]))->assertOk();
    expect(collect($api->json('rows'))->where('status', 'broken')->map(static fn (array $finding): array => [$finding['url'], $finding['carried_forward']])->values()->all())
        ->toBe([[$missing['url'], false], [$broken['url'], true]]);
    $export = DB::transaction(fn (): array => iterator_to_array(app(SitemapPersistence::class)->exportFindings(CheckKey::Sitemap, $check->id, $run->reference()), false));
    expect(array_column(array_slice($export, 0, 2), 'result', 'url'))->toBe([$missing['url'] => '404 · URL did not return HTTP 200.', $broken['url'] => '404 · URL did not return HTTP 200. · Not rechecked in this run']);
});

it('words a carried finding beside a URL that now answers with a rate limit', function (): void {
    $check = sitemapCheck();

    $run = runSitemap($check, notVerifiable: ['http://fixtures.test/broken' => ['rate_limited', 429]], listed: 2, carried: ['http://fixtures.test/broken' => 404]);

    expect($run->result)->toBe(RunResult::Failed)->and($run->evidence['issues'])->toBe([])->and($run->evidence['carried_count'])->toBe(1);
    expect(CheckHeadline::format(app(CheckRunPresentations::class)->forRun($check, $run), 'en'))->toBe('1 earlier sitemap issue not rechecked in this run, 1 URL not verifiable.');
    $mail = app(CheckRegistry::class)->get(CheckKey::Sitemap)->mailEvidence(new CheckRunPresentationInput($run->result, $run->evidence, $run->metrics, $run->summary, $run->summary_params),
        $run->ended_at, 'en', 'UTC', new MailEventFacts('check.result_changed', [], $run->check_id, null, null, $run->reference()));
    expect(array_map(static fn (object $block): string => $block::class, $mail))->not->toContain(TableBlock::class);
});

it('lists the carried rows of a run recorded before carried_count', function (): void {
    $check = sitemapCheck(['urls_per_run' => '0']);
    $broken = array_map(static fn (int $index): string => 'http://fixtures.test/page-'.$index, range(1, 8));
    $run = runSitemap($check, listed: 9, carried: array_fill_keys($broken, 404));
    // Shaped like a run recorded before the count existed: no current issues, eight carried rows.
    $evidence = $run->evidence;
    unset($evidence['carried_count']);
    $run->forceFill(['evidence' => $evidence])->save();
    expect($run->refresh()->evidence)->not->toHaveKey('carried_count')->and($run->evidence['issues'])->toBe([]);

    $this->actingAs(User::factory()->owner()->create())->get('/sites/'.$check->site_id.'/checks/'.$check->id)->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->where('detail.carried_count', 8)->where('detail.issues_pagination.total', 8)
        ->where('detail.issues', array_map(static fn (string $url): array => ['kind' => 'http_status', 'status' => 404, 'type' => 'sitemap.issue.unreachable', 'url' => $url, 'carried_forward' => true], $broken)));
});

it('keeps a carried finding and its incident open through a run the time budget cut while reading', function (): void {
    config(['heptapod.features.ui_wiring' => true]);
    $check = sitemapCheck();
    runSitemap($check, ['http://fixtures.test/broken' => 404]);
    $incident = Incident::where('check_id', $check->id)->sole();

    $partial = runSitemap($check, carried: ['http://fixtures.test/broken' => 404], snapshot: ['sitemaps' => [], 'time_limit' => ['phase' => 'reading', 'done' => 0, 'total' => 1]],
        summary: ['sitemap.not_checked.time_limit', []]);

    expect($partial->result)->toBe(RunResult::Failed)
        ->and($partial->evidence['time_limit'])->toEqual(['phase' => 'reading', 'done' => 0, 'total' => 1]);
    expect(app(CheckRunPresentations::class)->forRun($check, $partial)?->details)
        ->toEqual([new CheckRunPresentationPartData('sitemap.coverage.time_limit_reading', ['done' => 0, 'count' => 1])]);
    $this->actingAs(User::factory()->owner()->create())->get('/sites/'.$check->site_id.'/checks/'.$check->id)->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->where('check.result', 'failed')->where('site.state', 'failed')
        ->where('detail.check_type', 'sitemap')->where('detail.issues.0.url', 'http://fixtures.test/broken')->where('detail.issues.0.carried_forward', true)->has('detail.sitemaps', 0));
    expect($incident->refresh()->resolved_at)->toBeNull();
    $this->get('/sites')->assertInertia(fn (Assert $page): Assert => $page
        ->where('sites.0.state', 'failed')->where('sites.0.checks.0.open_incident_id', $incident->id)
        ->where('tiles.check_errors', 0)->where('tiles.failed', 1)->where('tiles.open_incidents', 1));
    $this->get('/status')->assertInertia(fn (Assert $page): Assert => $page
        ->where('attention_total', 1)->where('sites.0.state', 'failed')->where('sites.0.checks.0.open_incident_id', $incident->id));
    $this->getIncidentPage($incident)->assertInertia(fn (Assert $page): Assert => $page
        ->where('incident_block.incident.resolved_at', null)->where('incident_block.incident.cause', 'failed')->where('site.checks.0.open_incident_id', $incident->id));

    runSitemap($check);

    expect($incident->refresh()->resolved_at)->not->toBeNull();
    $this->get('/sites/'.$check->site_id)->assertInertia(fn (Assert $page): Assert => $page->where('site.state', 'ok')->where('site.checks.0.open_incident_id', null));
    $this->get('/status')->assertInertia(fn (Assert $page): Assert => $page->where('attention_total', 0)->has('sites', 0));
});

it('withholds the comparison at its ceiling and shows the current evidence with a note', function (): void {
    config(['heptapod.features.ui_wiring' => true]);
    $check = sitemapCheck();

    $run = runSitemap($check, ['http://fixtures.test/b' => 404, 'http://fixtures.test/b2' => 404], listed: 3, snapshot: ['notes' => ['sitemap.note.comparison_limit']]);

    expect(DB::table('sitemap_snapshots')->where('run_id', $run->id)->value('comparison_issues'))->toBeNull()
        ->and(json_encode($run->evidence, JSON_THROW_ON_ERROR))->not->toContain('comparisonIssues', 'comparison_issues');
    $this->actingAs(User::factory()->owner()->create())->get('/sites/'.$check->site_id.'/checks/'.$check->id)->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->where('detail.notes.0', 'sitemap.note.comparison_limit')->where('detail.check_type', 'sitemap')
        ->where('detail.issues', fn (Collection $issues): bool => $issues->pluck('url')->all() === ['http://fixtures.test/b', 'http://fixtures.test/b2']));
});

it('presents the reading limits of a run as coverage notes, not as issues', function (array $readingLimit, array $details): void {
    $check = sitemapCheck(['urls_per_run' => '0']);

    $run = runSitemap($check, listed: $readingLimit['urls_read'], snapshot: ['reading_limit' => $readingLimit], summary: ['sitemap.succeeded_structure_only', []]);

    expect($run->result)->toBe(RunResult::Succeeded)
        ->and(app(CheckRunPresentations::class)->forRun($check, $run)?->details)->toEqual($details);
})->with([
    'URL limit inside an index' => [['urls_read' => 100, 'documents_read' => 11, 'documents_total' => 15, 'documents_total_is_minimum' => false, 'limits' => [['reason' => 'url_limit', 'limit' => 100]]],
        [new CheckRunPresentationPartData('sitemap.coverage.read', ['urls' => 100, 'read' => 11, 'count' => 15]), new CheckRunPresentationPartData('sitemap.coverage.url_limit', ['limit' => 100])]],
    'file size and URL limits' => [['urls_read' => 50, 'documents_read' => 6, 'documents_total' => 15, 'documents_total_is_minimum' => false,
        'limits' => [['reason' => 'file_bytes_limit', 'limit' => 50 * 1024 * 1024], ['reason' => 'url_limit', 'limit' => 50]]],
        [new CheckRunPresentationPartData('sitemap.coverage.read', ['urls' => 50, 'read' => 6, 'count' => 15]),
            new CheckRunPresentationPartData('sitemap.coverage.file_bytes_limit', ['limit' => 50]), new CheckRunPresentationPartData('sitemap.coverage.url_limit', ['limit' => 50])]],
    'more files in robots.txt than the cap' => [['urls_read' => 2, 'documents_read' => 2, 'documents_total' => 3, 'documents_total_is_minimum' => true, 'limits' => [['reason' => 'sitemap_limit', 'limit' => 2]]],
        [new CheckRunPresentationPartData('sitemap.coverage.read_at_least', ['urls' => 2, 'read' => 2, 'count' => 3]), new CheckRunPresentationPartData('sitemap.coverage.sitemap_limit', ['limit' => 2])]],
]);

it('names a location longer than the reader keeps in English and German', function (): void {
    $check = sitemapCheck();

    $run = runSitemap($check, rawIssues: [['url' => 'http://fixtures.test/sitemap.xml', 'type' => 'sitemap.issue.long_location']]);

    $presentation = app(CheckRunPresentations::class)->forRun($check, $run);
    expect($run->result)->toBe(RunResult::Failed)
        ->and(CheckHeadline::format($presentation, 'en'))->toBe('1 sitemap contains a URL longer than 8 KB.')
        ->and(CheckHeadline::format($presentation, 'de'))->toBe('1 Sitemap enthält eine URL, die länger als 8 KB ist.');
});

it('keeps the newest accepted sitemap snapshot and its comparison baseline through raw retention', function (): void {
    $check = sitemapCheck();
    runSitemap($check, ['http://fixtures.test/a' => 404]);
    $latest = runSitemap($check, ['http://fixtures.test/b' => 500]);

    app(AddonHistoryRetention::class)->prune(CarbonImmutable::now()->addDays(61));

    expect(DB::table('sitemap_snapshots')->pluck('run_id')->all())->toBe([$latest->id])
        ->and(app(SitemapPersistence::class)->baseline($check->id)['issues'])->toEqual([['url' => 'http://fixtures.test/b', 'type' => 'sitemap.issue.unreachable', 'kind' => 'http_status', 'status' => 500]]);
});
