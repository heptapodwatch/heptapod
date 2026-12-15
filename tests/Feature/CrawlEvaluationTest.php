<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Addons\Crawl\CrawlArtifact;
use Heptapod\Addons\Crawl\CrawlEvidence;
use Heptapod\Addons\Crawl\CrawlPersistence;
use Heptapod\Addons\Crawl\LinkClassificationPolicy;
use Heptapod\Contracts\CheckContext;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckResult;
use Heptapod\Contracts\Http\OutboundHttp;
use Heptapod\Contracts\RunResult;
use Heptapod\Models\Check;
use Heptapod\Models\CheckRun;
use Heptapod\Models\Site;
use Heptapod\Models\User;
use Heptapod\Testing\ClaimedRun;
use Heptapod\Testing\FakeOutboundHttp;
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
