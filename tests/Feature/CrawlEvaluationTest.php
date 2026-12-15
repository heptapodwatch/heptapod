<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Addons\Crawl\CrawlArtifact;
use Heptapod\Addons\Crawl\CrawlEvidence;
use Heptapod\Addons\Crawl\CrawlMetrics;
use Heptapod\Addons\Crawl\CrawlPersistence;
use Heptapod\Addons\Crawl\LinkClassificationPolicy;
use Heptapod\Checks\CheckFreshness;
use Heptapod\Checks\Recording\RecordableRun;
use Heptapod\Checks\Recording\ResultRecorder;
use Heptapod\Contracts\AddonEvent;
use Heptapod\Contracts\CheckContext;
use Heptapod\Contracts\CheckError;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckOutcome;
use Heptapod\Contracts\CheckResult;
use Heptapod\Contracts\CheckRunPresentationPartData;
use Heptapod\Contracts\Http\OutboundHttp;
use Heptapod\Contracts\RunResult;
use Heptapod\Models\Check;
use Heptapod\Models\CheckRun;
use Heptapod\Models\CheckRunAttempt;
use Heptapod\Models\DispatcherHeartbeat;
use Heptapod\Models\Site;
use Heptapod\Models\SystemIssue;
use Heptapod\Models\User;
use Heptapod\Testing\ClaimedRun;
use Heptapod\Testing\FakeOutboundHttp;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-21T12:00:00Z'));
    // Public-suffix fixtures retain their real host spelling, but even automatic icon discovery stays offline.
    app()->instance(OutboundHttp::class, new FakeOutboundHttp);
    $prefix = 'crawl-evaluation-test:'.Str::uuid().':';
    config(['database.redis.options.prefix' => $prefix, 'cache.prefix' => $prefix]);
    Redis::purge('default');
    Redis::purge('cache');
    Cache::purge('redis');
});

it('renders the sites page for a retained crawl observation without crawl metrics', function (): void {
    $owner = User::factory()->owner()->create(['locale' => 'en']);
    $check = Check::factory()->create(['type' => CheckKey::MixedContent, 'latest_run_result' => CheckResult::Errored]);
    $run = CheckRun::factory()->for($check)->create(['result' => RunResult::Errored, 'summary' => 'checks.engine.errored',
        'metrics' => [], 'evidence' => new CrawlEvidence([], false, 0, true, false, 2000, 0, 0, 0)->toArray(),
        'error' => json_encode(['class' => RuntimeException::class, 'message' => 'Retained check error'], JSON_THROW_ON_ERROR)]);
    $check->update(['latest_run_id' => $run->id, 'latest_run_ended_at' => $run->ended_at]);

    $this->actingAs($owner)->get('/sites')->assertInertia(fn (Assert $page): Assert => $page->component('sites/index'));
});

it('shows only the latest enabled crawl result start-redirect hint', function (string $summary, bool $newerSuccess): void {
    $owner = User::factory()->owner()->create(['locale' => 'en']);
    $site = Site::factory()->create();
    $error = Check::factory()->for($site)->create(['type' => CheckKey::BrokenLinks, 'latest_run_ended_at' => now()->subMinute(),
        'latest_run_result' => CheckResult::Errored, 'summary' => $summary,
        'summary_params' => ['start_redirect_target_url' => 'https://www.example.com/']]);
    Check::factory()->for($site)->create(['type' => CheckKey::MixedContent, 'latest_run_ended_at' => $newerSuccess ? now() : now()->subMinutes(2),
        'latest_run_result' => CheckResult::Succeeded, 'summary' => 'mixed_content.succeeded', 'summary_params' => []]);

    $this->actingAs($owner)->get('/sites/'.$site->id.'/settings')->assertInertia(fn (Assert $page): Assert => $page
        ->where('start_redirect_summary_key', $newerSuccess ? null : $summary)
        ->where('start_redirect_target_url', $newerSuccess ? null : 'https://www.example.com/'));

    $error->update(['enabled' => false]);
    $this->actingAs($owner)->get('/sites/'.$site->id.'/settings')->assertInertia(fn (Assert $page): Assert => $page
        ->where('start_redirect_summary_key', null)
        ->where('start_redirect_target_url', null));
})->with([
    'newest off-site error' => ['crawl.start_redirect_off_site', false],
    'newest credential-origin error' => ['crawl.start_redirect_credentials_origin', false],
    'newer success clears older off-site hint' => ['crawl.start_redirect_off_site', true],
    'newer success clears older credential hint' => ['crawl.start_redirect_credentials_origin', true],
]);

/** @param array<string, mixed> $metadata
 * @return array<string, mixed>
 */
function crawlNoteArtifact(CheckContext $context, array $metadata): array
{
    $artifact = new CrawlArtifact($context->url, $context->startedAt->toIso8601String(), ['max_pages' => 2000], [], [],
        str_repeat('a', 64), false, [], [], [], true, config_fingerprint: str_repeat('b', 64),
        classification_policy_version: LinkClassificationPolicy::VERSION);

    return [...$artifact->privateStorage(), 'evaluated_finding_ids' => [],
        'notes' => [['key' => 'crawl.collection_reused', 'params' => ['date' => $context->startedAt->toIso8601String()], 'labels' => [], ...$metadata]]];
}

it('stages crawl notes with legacy or typed list metadata', function (array $metadata): void {
    $context = ClaimedRun::start(Check::factory()->create(['type' => CheckKey::BrokenLinks]));

    app(CrawlPersistence::class)->stage($context, 'artifact', [crawlNoteArtifact($context, $metadata)]);

    $this->assertDatabaseHas('crawl_snapshots', ['run_id' => $context->runId, 'claim_token' => $context->claimToken, 'check_id' => $context->checkId]);
})->with([
    'legacy note without lists' => [[]],
    'empty list metadata' => [['lists' => []]],
    'named string list' => [['lists' => ['types' => ['A', 'AAAA']]]],
]);

it('rejects malformed crawl note lists before staging an artifact', function (mixed $lists, string $field): void {
    $context = ClaimedRun::start(Check::factory()->create(['type' => CheckKey::BrokenLinks]));

    try {
        app(CrawlPersistence::class)->stage($context, 'artifact', [crawlNoteArtifact($context, ['lists' => $lists])]);
        $this->fail('Malformed presentation lists must not be staged.');
    } catch (ValidationException $exception) {
        expect(array_keys($exception->errors()))->toContain($field);
    }

    $this->assertDatabaseMissing('crawl_snapshots', ['run_id' => $context->runId]);
})->with([
    'metadata is not an array' => ['A', 'notes.0.lists'],
    'numeric list name' => [[['A']], 'notes.0.lists'],
    'list is not an array' => [['types' => 'A'], 'notes.0.lists.types'],
    'list has named entries' => [['types' => ['first' => 'A']], 'notes.0.lists.types'],
    'list has non-string entry' => [['types' => [42]], 'notes.0.lists.types.0'],
]);

/** Records $outcome for a new claim of $check, as the engine records a crawl run it evaluated. */
function recordCrawlRun(Check $check, CheckOutcome $outcome): CheckRun
{
    $context = ClaimedRun::start($check->refresh(), CarbonImmutable::now('UTC'));
    expect(app(ResultRecorder::class)->record(new RecordableRun($check->id, $context->claimToken, $context->startedAt, $context->startedAt->addSecond(), $outcome))->accepted)->toBeTrue();

    return CheckRun::query()->where('check_id', $check->id)->orderByDesc('ended_at')->orderByDesc('id')->firstOrFail();
}

/**
 * The engine's outcome of a crawl whose rate-limited links blocked $rateLimited URLs, with the limit flags and notes it set.
 *
 * @param  array<string, mixed>  $evidence
 * @param  array<string, int>  $params
 * @param  list<AddonEvent>  $events
 */
function rateLimitedCrawlOutcome(CheckKey $type, RunResult $result, string $suffix, array $params, CrawlMetrics $metrics, int $rateLimited, array $evidence = [], array $events = []): CheckOutcome
{
    return new CheckOutcome($result, $type->value.'.'.$suffix, $params, $metrics, new CrawlEvidence(...[
        'finding_ids' => [], 'truncated' => false, 'unchecked_count' => 0, 'discovery_complete' => true, 'crawl_truncated' => true, 'page_cap' => 2000,
        'observed_pages' => 1, 'observed_urls' => 1 + $rateLimited, 'discovered_urls' => 1 + $rateLimited,
        'not_verifiable_count' => $rateLimited, 'not_verifiable_reasons' => ['rate_limited' => $rateLimited], ...$evidence,
    ]), $events, incomplete: true);
}

it('exposes rate-limited counts and collection reuse without hiding higher priority limits', function (CheckKey $type, ?string $limit, string $suffix, int $count = 2): void {
    $owner = User::factory()->owner()->create(['locale' => 'en']);
    $site = Site::factory()->create(['url' => 'https://crawl.example.test/']);
    $check = Check::factory()->for($site)->create(['type' => $type]);
    $metrics = new CrawlMetrics(1 + $count, 1 + $count, 0, 0, 0, 0);
    $result = $type === CheckKey::BrokenLinks ? RunResult::Warning : RunResult::Succeeded;
    $fresh = recordCrawlRun($check, rateLimitedCrawlOutcome($type, $result, 'incomplete_rate_limited_urls', ['count' => $count], $metrics, $count));
    $this->travelTo(CarbonImmutable::parse('2026-10-21T13:00:00Z'));
    $params = match ($limit) {
        null => ['count' => $count],
        'page_cap_reached' => ['cap' => 2000],
        default => [],
    };

    $reused = recordCrawlRun($check, rateLimitedCrawlOutcome($type, $result, $suffix, $params, $metrics, $count, [
        'notes' => [new CheckRunPresentationPartData('crawl.collection_reused', ['date' => '2026-10-21T12:00:00+00:00'])],
        ...($limit === null ? [] : [$limit => true]),
    ]));

    expect(array_column($fresh->evidence['notes'], 'key'))->not->toContain('crawl.collection_reused');
    $presentationKey = $type === CheckKey::BrokenLinks && $limit !== null
        ? 'broken_links.presentation.'.($limit === 'time_limit_reached' ? 'time_limit' : 'page_limit')
        : $type->value.'.'.$suffix;
    $reuseNote = static fn (array|Collection $details): bool => collect($details)->contains(static fn (array $detail): bool => $detail['key'] === 'crawl.collection_reused' && $detail['params']['date'] === '2026-10-21T12:00:00+00:00');
    $this->actingAs($owner)->get('/sites/'.$site->id.'/checks/'.$check->id)->assertInertia(fn (Assert $page): Assert => $page
        ->where('check.presentation.parts.0.key', $presentationKey)
        ->where('check.presentation.details', $reuseNote)
        ->where('runs.0.presentation.details', $reuseNote)
        ->where('runs.1.presentation.details', static fn (Collection $details): bool => ! $details->contains('key', 'crawl.collection_reused')));
    $attempt = CheckRunAttempt::query()->where('check_run_id', $reused->id)->sole();
    $response = $this->withToken($owner->createToken('crawl-read', ['checks:read'])->plainTextToken)
        ->getJson('/api/runs/attempt:'.$attempt->id)
        ->assertJsonPath('result.headline_parts.reasons.0.key', $presentationKey)
        ->assertJsonPath('result.headline_parts.details', $reuseNote);
    if ($limit === null) {
        $response->assertJsonPath('result.headline_parts.reasons.0.params.count', $count)
            ->assertJsonPath('result.headline', ($type === CheckKey::BrokenLinks ? 'Broken links' : 'Mixed content').': Crawl incomplete: rate limiting blocked '.$count.($count === 1 ? ' URL.' : ' URLs.'));
    }
})->with([
    'single rate-limited URL' => [CheckKey::BrokenLinks, null, 'incomplete_rate_limited_urls', 1],
    'broken links rate limit' => [CheckKey::BrokenLinks, null, 'incomplete_rate_limited_urls'],
    'mixed content rate limit' => [CheckKey::MixedContent, null, 'incomplete_rate_limited_urls'],
    'broken links time limit first' => [CheckKey::BrokenLinks, 'time_limit_reached', 'incomplete_time_limit'],
    'mixed content time limit first' => [CheckKey::MixedContent, 'time_limit_reached', 'incomplete_time_limit'],
    'broken links page cap first' => [CheckKey::BrokenLinks, 'page_cap_reached', 'incomplete'],
    'mixed content resource cap first' => [CheckKey::MixedContent, 'resource_cap_reached', 'incomplete_resources'],
]);

it('keeps confirmed failures and change facts beside rate limiting', function (CheckKey $type, bool $timeLimit = false): void {
    $owner = User::factory()->owner()->create(['locale' => 'en']);
    $site = Site::factory()->create(['url' => 'https://crawl.example.test/']);
    $check = Check::factory()->for($site)->create(['type' => $type]);
    $missing = hash('sha256', 'https://crawl.example.test/missing');
    $broken = $type === CheckKey::BrokenLinks;
    // A 404 link and a 429 link (Broken links), or an insecure image and a 429 link (Mixed content), against an empty baseline.
    $run = recordCrawlRun($check, rateLimitedCrawlOutcome($type, RunResult::Failed, $timeLimit ? 'incomplete_time_limit' : 'incomplete_rate_limited_urls',
        $timeLimit ? [] : ['count' => 1], new CrawlMetrics(3, 3, 0, $broken ? 1 : 0, 0, $broken ? 0 : 1), 1, [
            'finding_ids' => [$missing], 'time_limit_reached' => $timeLimit,
        ], $broken ? [new AddonEvent('broken_links.new_broken_found', 'broken_links.new_broken_found:'.$check->id.':1:'.$missing, 1,
            ['count' => 1, 'finding_ids' => [$missing], 'truncated' => false], presentationParams: ['count' => 1])] : []));

    expect($run->result)->toBe(RunResult::Failed);
    $failureKey = $broken ? 'broken_links.presentation.internal' : 'mixed_content.presentation.resources';
    $this->actingAs($owner)->get('/sites/'.$site->id.'/checks/'.$check->id)->assertInertia(fn (Assert $page): Assert => $page
        ->where('check.presentation.parts.0.key', $failureKey)
        ->where('check.presentation.parts.0.params.count', 1)
        ->where('check.presentation.parts', static fn (Collection $parts): bool => $timeLimit
            ? $parts->contains('key', 'mixed_content.presentation.not_verifiable')
            : $parts->contains('key', $type->value.'.presentation.rate_limited')));
    $attempt = CheckRunAttempt::query()->where('check_run_id', $run->id)->sole();
    $response = $this->withToken($owner->createToken('combined-crawl-read', ['checks:read'])->plainTextToken)
        ->getJson('/api/runs/attempt:'.$attempt->id)
        ->assertJsonPath('result.headline_parts.reasons.0.key', $failureKey)
        ->assertJsonPath('result.headline_parts.reasons.0.params.count', 1);
    if ($broken) {
        $response->assertJsonPath('result.headline', '1 broken internal link, rate limiting blocked 1 URL.')
            ->assertJsonPath('result.headline_parts.changes.0.key', 'broken_links.presentation.new')
            ->assertJsonPath('result.headline_parts.changes.0.params.count', 1)
            ->assertJsonPath('result.headline_parts.changes.0.params.total', 1)
            ->assertJsonPath('result.headline_parts.details.0.key', 'broken_links.presentation.not_verifiable');
    } else {
        $response->assertJsonPath('result.headline_parts.reasons.1.key', 'mixed_content.presentation.not_verifiable');
    }
})->with([
    'broken links with a new 404 and a 429' => [CheckKey::BrokenLinks],
    'mixed content with an insecure resource and a 429' => [CheckKey::MixedContent],
    'mixed content keeps findings when time limit takes precedence' => [CheckKey::MixedContent, true],
]);

it('marks a start redirect target as untrusted and resolves the waiting freshness issue', function (string $summary): void {
    $owner = User::factory()->owner()->create(['locale' => 'en']);
    $site = Site::factory()->create(['url' => 'https://example.com/']);
    $check = Check::factory()->for($site)->create(['type' => CheckKey::BrokenLinks]);
    Cache::store('redis')->forever(config('heptapod.health.scheduler_cache_key'), now()->toIso8601String());
    DispatcherHeartbeat::query()->create(['id' => '00000000-0000-0000-0000-000000000094', 'last_seen_at' => now()]);
    CheckRun::factory()->create(['ended_at' => now()]);
    $check->update(['awaiting_result_since' => now()->subDays(3)]);
    $this->artisan('heptapod:evaluate-system-issues')->assertSuccessful();
    $issue = SystemIssue::open()->where('kind', 'check_not_fresh')->where('scope', (string) $check->id)->sole();
    $target = 'https://other.test/';

    $run = recordCrawlRun($check, new CheckOutcome(RunResult::Errored, $summary, ['start_redirect_target_url' => $target], null,
        error: new CheckError(RuntimeException::class, 'The start URL redirects elsewhere.')));

    expect(app(CheckFreshness::class)->state($check->refresh(), now())->state)->toBe('fresh');
    $this->artisan('heptapod:evaluate-system-issues')->assertSuccessful();
    expect($issue->refresh()->resolved_at)->not->toBeNull()->and($issue->details['resolution'])->toBe('result_accepted');
    $attempt = CheckRunAttempt::query()->where('check_run_id', $run->id)->sole();
    $this->withToken($owner->createToken('redirect-read', ['checks:read'])->plainTextToken)
        ->getJson('/api/runs/attempt:'.$attempt->id)
        ->assertJsonPath('result.headline_data.start_redirect_target_url.0', $target)
        ->assertJsonPath('result.headline_parts.reasons.0.untrusted_fields.start_redirect_target_url', 'start_redirect_target_url')
        ->assertJsonPath('result.display_headline_untrusted', true);
    $this->actingAs($owner)->get('/sites/'.$site->id.'/settings')->assertInertia(fn (Assert $page): Assert => $page
        ->where('start_redirect_target_url', $target));
    $check->update(['enabled' => false]);
    $this->get('/sites/'.$site->id.'/settings')->assertInertia(fn (Assert $page): Assert => $page->where('start_redirect_target_url', null));
})->with(['crawl.start_redirect_off_site', 'crawl.start_redirect_credentials_origin']);
