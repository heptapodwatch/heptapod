<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use GuzzleHttp\Psr7\Response;
use Heptapod\Actions\RequestSiteDeletion;
use Heptapod\Addons\Crawl\BrokenLinksCheck;
use Heptapod\Addons\Crawl\BrowserUrl;
use Heptapod\Addons\Crawl\CrawlArtifact;
use Heptapod\Addons\Crawl\CrawlCollector;
use Heptapod\Addons\Crawl\CrawlFinding;
use Heptapod\Addons\Crawl\CrawlMetrics;
use Heptapod\Addons\Crawl\CrawlObserver;
use Heptapod\Addons\Crawl\CrawlPersistence;
use Heptapod\Addons\Crawl\CrawlTargetUnavailable;
use Heptapod\Addons\Crawl\LinkClassificationPolicy;
use Heptapod\Addons\Crawl\MixedContentFinding;
use Heptapod\Addons\Crawl\NotCrawlableReason;
use Heptapod\Addons\Crawl\QueueCrawler;
use Heptapod\Checks\Execution\CheckExecutor;
use Heptapod\Checks\Execution\ClaimService;
use Heptapod\Checks\Execution\RunOrigin;
use Heptapod\Checks\History\AddonHistoryRetention;
use Heptapod\Checks\Recording\RecordableRun;
use Heptapod\Checks\Recording\TransactionalResultRecorder;
use Heptapod\Contracts\CheckContext;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckOutcome;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\CheckResult;
use Heptapod\Contracts\Findings\FindingStatus;
use Heptapod\Contracts\Http\FetchFailure;
use Heptapod\Contracts\Http\FetchFailureKind;
use Heptapod\Contracts\Http\FetchRequest;
use Heptapod\Contracts\Http\FetchResult;
use Heptapod\Contracts\Http\OutboundHttp;
use Heptapod\Contracts\Http\PrivateTargetGuard;
use Heptapod\Contracts\Http\PublicRequestProfile;
use Heptapod\Contracts\Http\RedirectPolicy;
use Heptapod\Contracts\Http\TargetAddressScope;
use Heptapod\Contracts\PreviousResult;
use Heptapod\Contracts\RunCancelled;
use Heptapod\Contracts\RunControl;
use Heptapod\Contracts\RunPhase;
use Heptapod\Contracts\RunReference;
use Heptapod\Contracts\RunResult;
use Heptapod\Contracts\SecretRedactor;
use Heptapod\Events\Notifications\AlertConfirmation;
use Heptapod\Http\ListPageSize;
use Heptapod\Jobs\PurgeDeletedSite;
use Heptapod\Jobs\RefreshSiteIcon;
use Heptapod\Jobs\RunCheck;
use Heptapod\Models\Check;
use Heptapod\Models\CheckRun;
use Heptapod\Models\CheckRunAttempt;
use Heptapod\Models\Event;
use Heptapod\Models\MaintenancePeriod;
use Heptapod\Models\Site;
use Heptapod\Models\User;
use Heptapod\Settings\InstanceSettings;
use Heptapod\Testing\ClaimedRun;
use Heptapod\Testing\FakeOutboundHttp;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Inertia\Testing\AssertableInertia as Assert;
use Psr\Http\Message\RequestInterface;
use Spatie\Activitylog\Models\Activity;
use Spatie\Crawler\CrawlResponse;
use Symfony\Component\Process\Process;
use Tests\Support\ClosedGuardedHttp;
use Uri\WhatWg\Url;

require_once __DIR__.'/../../../../tests/Support/NotificationChannels.php';

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-28T12:00:00Z'));
    config(['certificate_health.ca_file' => base_path('docker/fixtures/tls/ca.crt')]);
    // Retry pauses of the collector advance the frozen app clock instead of waiting.
    Sleep::fake(syncWithCarbon: true);
});

/** @param array<string, mixed> $config */
function crawlCheck(CheckKey $key = CheckKey::BrokenLinks, string $url = 'https://fixtures.test/crawl-addon/page', array $config = []): Check
{
    $site = Site::factory()->create(['url' => $url]);

    return Check::factory()->create(['site_id' => $site->id, 'type' => $key, 'enabled' => true, 'config' => app(CheckRegistry::class)->get($key)->definition()->configSchema->validateConfig($config)]);
}

/** @param list<array{name: string, value: string}> $headers */
function crawlContext(Check $check, array $headers = [], int $deadlineSeconds = 300): CheckContext
{
    $context = ClaimedRun::start($check, headers: $headers);

    return new CheckContext($context->siteId, $context->checkId, $context->runId, $context->claimToken, $context->url,
        $context->startedAt, CarbonImmutable::createFromTimestamp(microtime(true), 'UTC')->addSeconds($deadlineSeconds),
        $context->config, $context->crawlerHeaders, $context->previousResult);

}

/** @param array<string, list<string>> $headers */
function crawlHttpRequest(string $url, array $headers = [], string $siteHost = 'fixtures.test', ?int $timeoutSeconds = null): FetchRequest
{
    return new FetchRequest(
        $url,
        headers: [...$headers, ...array_map(static fn (string $value): array => [$value], PublicRequestProfile::headers()), 'Host' => [new GuzzleRequest('GET', $url)->getHeaderLine('Host')]],
        body: '',
        maxWireBytes: config('heptapod.crawl.max_response_bytes'),
        maxDecodedBytes: config('heptapod.crawl.max_response_bytes'),
        redirects: RedirectPolicy::Untrusted,
        siteHost: $siteHost,
        timeoutSeconds: $timeoutSeconds ?? config('heptapod.crawl.request_timeout_seconds'),
        acceptedStatuses: range(200, 599),
    );
}

/** Answers a link's first attempt and its retries, which allow three times the request timeout.
 * @param  array<string, list<string>>  $headers
 */
function crawlEveryAttempt(FakeOutboundHttp $fake, string $url, FetchResult $result, array $headers = []): FakeOutboundHttp
{
    return $fake->respondWith(crawlHttpRequest($url, $headers), $result)
        ->respondWith(crawlHttpRequest($url, $headers, timeoutSeconds: 3 * config('heptapod.crawl.request_timeout_seconds')), $result);
}

function crawlHeadRequest(string $url): FetchRequest
{
    return new FetchRequest($url, method: 'HEAD', maxWireBytes: config('heptapod.crawl.max_response_bytes'), maxDecodedBytes: config('heptapod.crawl.max_response_bytes'), redirects: RedirectPolicy::Untrusted, siteHost: 'fixtures.test', timeoutSeconds: config('heptapod.crawl.request_timeout_seconds'), refusalIsFinding: true);
}

/** @param list<Response> $responses
 * @param  list<RequestInterface>  $sent
 */
function crawlMockTransport(array $responses, array &$sent): MockHandler
{
    return new class($responses, $sent) extends MockHandler
    {
        /** @param list<Response> $responses
         * @param  list<RequestInterface>  $sent
         */
        public function __construct(array $responses, private array &$sent)
        {
            parent::__construct($responses);
        }

        public function __invoke(RequestInterface $request, array $options): PromiseInterface
        {
            $this->sent[] = $request;

            return parent::__invoke($request, $options);
        }
    };
}

/** @return list<string> */
function crawlDispatchedUrls(Closure $operation): array
{
    $guard = app(PrivateTargetGuard::class);
    $audit = new class($guard) implements PrivateTargetGuard
    {
        /** @var list<array<string, mixed>> */
        public array $history = [];

        public function __construct(private readonly PrivateTargetGuard $guard) {}

        public function clientConfig(?string $siteHost, bool $publicTargetsOnly = false, ?float $deadline = null, ?float $selectTimeoutSeconds = null, ?TargetAddressScope $scope = null, bool $plainHttpPrivateOnly = false): array
        {
            $config = $this->guard->clientConfig($siteHost, $publicTargetsOnly, $deadline, $selectTimeoutSeconds, $scope, $plainHttpPrivateOnly);
            $config['handler']->push(Middleware::history($this->history));

            return $config;
        }
    };
    app()->instance(PrivateTargetGuard::class, $audit);
    try {
        $operation();

        return array_map(static fn (array $entry): string => (string) $entry['request']->getUri(), $audit->history);
    } finally {
        app()->instance(PrivateTargetGuard::class, $guard);
    }
}

function recordCrawl(CheckContext $context): void
{
    $check = Check::findOrFail($context->checkId);
    $outcome = app(CheckRegistry::class)->get($check->type)->execute($context);
    expect(app(TransactionalResultRecorder::class)->record(new RecordableRun($check->id, $context->claimToken, $context->startedAt, $context->startedAt->addSecond(), $outcome))->accepted)->toBeTrue();
}

/** Every link of the site's latest collected crawl; crawl_findings keeps only the findings, not the links that answered OK.
 * @return Collection<int, object{crawled_url: string, status_code: int|null, error_message: string|null}>
 */
function collectedLinks(Check $check): Collection
{
    /** @var array{urls: list<array{crawled_url: string, status_code: int|null, error_message: string|null}>} $artifact */
    $artifact = json_decode(DB::table('crawl_collections')->where('site_id', $check->site_id)->value('artifact'), true, flags: JSON_THROW_ON_ERROR);

    return collect($artifact['urls'])->map(static fn (array $url): object => (object) $url);
}

it('collects real HTTP findings and shares one accepted artifact with the derived check', function (): void {
    $check = null;
    $dispatched = crawlDispatchedUrls(function () use (&$check): void {
        $check = crawlCheck();
        $headers = [['name' => 'X-Crawler-Secret', 'value' => 'private-token']];
        $check->site->update(['crawler_headers' => $headers]);
        recordCrawl(crawlContext($check, $check->site->crawler_headers));
    });
    expect($dispatched)->toContain('https://fixtures.test/crawl-addon/page', 'https://fixtures.test/crawl-addon/broken-a')
        ->and(array_map(static fn (string $url): string => parse_url($url, PHP_URL_HOST), $dispatched))->not->toContain('external.fixtures.test');
    expect($check->refresh()->latest_run_result)->toBe(CheckResult::Failed);
    $rows = DB::table('crawl_findings')->get();
    expect($rows->where('crawled_url', 'https://fixtures.test/crawl-addon/broken-a')->first()->status_code)->toBe(404)
        ->and($rows->whereIn('crawled_url', ['http://external.fixtures.test/crawl-addon/header-check', 'https://fixtures.test/crawl-addon/external-redirect'])->map(static fn (object $row): array => [$row->type, $row->crawled_url, $row->status_code, $row->error_message])->values()->all())->toBe([
            ['link', 'https://fixtures.test/crawl-addon/external-redirect', null, 'private_target'],
            ['link', 'http://external.fixtures.test/crawl-addon/header-check', null, 'private_target'],
        ])

        ->and(json_encode($rows))->not->toContain('user:pass', '#fragment', 'private-token');
    $snapshot = DB::table('crawl_snapshots')->first();
    expect(json_encode(app(CrawlPersistence::class)->baseline($check->id)['artifact']->privateStorage(), JSON_THROW_ON_ERROR))->not->toContain('user:pass');
    expect(json_encode(app(CrawlPersistence::class)->baseline($check->id)['artifact']->privateStorage(), JSON_THROW_ON_ERROR))->not->toContain('#fragment');
    $mixed = Check::factory()->create(['site_id' => $check->site_id, 'type' => CheckKey::MixedContent]);
    $this->travel(2)->seconds();
    recordCrawl(crawlContext($mixed, $mixed->site->crawler_headers));
    expect($mixed->refresh()->latest_run_result)->toBe(CheckResult::Failed)
        ->and(DB::table('crawl_collections')->count())->toBe(1)
        ->and(DB::table('crawl_snapshots')->where('check_id', $mixed->id)->value('collected_at'))->toBe($snapshot->collected_at)
        ->and(DB::table('mixed_content_findings')->where('snapshot_id', $snapshot->id)->value('element_name'))->toBe('img');
});

it('evaluates whitelist external-link policy robots and depth through the real crawler', function (array $config, RunResult $result, int $brokenInternal, int $brokenExternal, array $refusedUrls): void {
    $outcome = null;
    $dispatched = crawlDispatchedUrls(function () use ($config, &$outcome): void {
        $check = crawlCheck(url: 'http://fixtures.test/', config: $config);
        $outcome = app(CheckRegistry::class)->get(CheckKey::BrokenLinks)->execute(crawlContext($check));
    });
    expect($dispatched)->toContain('http://fixtures.test/')
        ->and(array_map(static fn (string $url): string => parse_url($url, PHP_URL_HOST), $dispatched))->not->toContain('external.fixtures.test');
    expect($outcome->result)->toBe($result)
        ->and($outcome->metrics->toArray()['broken_internal'])->toBe($brokenInternal)
        ->and($outcome->metrics->toArray()['broken_external'])->toBe($brokenExternal)
        ->and(DB::table('crawl_findings')->where('error_message', 'private_target')->orderBy('crawled_url')->get()->map(static fn (object $row): array => [$row->type, $row->crawled_url, $row->status_code, $row->error_message])->all())->toBe(array_map(static fn (string $url): array => ['link', $url, null, 'private_target'], $refusedUrls))

        ->and(DB::table('crawl_findings')->where('crawled_url', 'http://fixtures.test/blocked/')->exists())->toBeFalse();
})->with([
    'default' => [[], RunResult::Failed, 2, 0, ['http://external.fixtures.test/', 'http://external.fixtures.test/missing']],
    'whitelist internal' => [['whitelisted_urls' => ['http://fixtures.test/missing-internal', 'http://fixtures.test/missing-nested']], RunResult::Succeeded, 0, 0, ['http://external.fixtures.test/', 'http://external.fixtures.test/missing']],
    'internal only and whitelist' => [['check_include_external_links' => false, 'whitelisted_urls' => ['http://fixtures.test/missing-internal', 'http://fixtures.test/missing-nested']], RunResult::Succeeded, 0, 0, []],
    'depth zero' => [['max_depth' => 0], RunResult::Succeeded, 0, 0, []],
    'exclude broken' => [['do_not_crawl_urls' => ['*/missing*']], RunResult::Succeeded, 0, 0, ['http://external.fixtures.test/']],
]);

it('completes a reachable small site despite broken links and resolves recovered findings', function (): void {
    $root = 'https://fixtures.test/small-site';
    $broken = 'https://fixtures.test/small-site/missing';
    $check = crawlCheck(url: $root, config: ['respect_robots' => true, 'types' => ['link'], 'whitelisted_urls' => ['https://fixtures.test/ignored']]);
    $check->update(['failure_threshold' => 1]);
    foreach ([404, 200] as $status) {
        DB::table('crawl_collections')->delete();
        $fake = (new FakeOutboundHttp)
            ->respondWith(crawlHttpRequest('https://fixtures.test/robots.txt'), new FetchResult(404))
            ->respondWith(crawlHttpRequest($root), new FetchResult(200, '<a href="'.$broken.'">Child</a>', ['Content-Type' => ['text/html']]))
            ->respondWith(crawlHttpRequest($broken), $status === 404 ? new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)) : new FetchResult(200, 'OK', ['Content-Type' => ['text/html']]));
        app()->instance(OutboundHttp::class, $fake);
        recordCrawl(crawlContext($check));
        $artifact = app(CrawlPersistence::class)->baseline($check->id)['artifact'];
        expect($artifact->discovery_complete)->toBeTrue()->and($artifact->truncated)->toBeFalse();
    }
    expect($check->refresh()->latest_run_result)->toBe(CheckResult::Succeeded)
        ->and(DB::table('incidents')->where('check_id', $check->id)->whereNotNull('resolved_at')->count())->toBe(1);
});

it('treats query delimiters literally and keeps forced matches ahead of exclusions', function (): void {
    $root = 'https://fixtures.test/pattern-scope';
    $excluded = $root.'/archive/2026/11/item?edition=1';
    $similar = $root.'/archive/2026/11/itemXedition=1';
    $forcedImage = $root.'/archive/2026/11/image.png?edition=1';
    $feed = $root.'/feed/';
    $queryWithSlash = $root.'/a/?q=1';
    $unicode = $root.'/caf%C3%A9/';
    $check = crawlCheck(url: $root, config: [
        'respect_robots' => false,
        'types' => ['link', 'image'],
        'do_not_crawl_urls' => ['https://fixtures.test/pattern-scope/archive/*item?edition=1', $forcedImage, '*/feed/', '*/a/?q=*', '*/café/'],
        'force_crawl_urls' => ['*/archive/*/image.png?edition=1'],
    ]);
    $fake = (new FakeOutboundHttp)
        ->respondWith(crawlHttpRequest($root), new FetchResult(200,
            '<a href="'.$excluded.'">Excluded</a><a href="'.$similar.'">Similar</a><img src="'.$forcedImage.'">'
            .'<a href="'.$feed.'">Feed</a><a href="'.$queryWithSlash.'">Query</a><a href="'.$root.'/café/">Café</a>',
            ['Content-Type' => ['text/html']]))
        ->respondWith(crawlHttpRequest($excluded), new FetchResult(200, 'Excluded'))
        ->respondWith(crawlHttpRequest($feed), new FetchResult(200, 'Feed'))
        ->respondWith(crawlHttpRequest($queryWithSlash), new FetchResult(200, 'Query'))
        ->respondWith(crawlHttpRequest($unicode), new FetchResult(200, 'Cafe'))
        ->respondWith(crawlHttpRequest($similar), new FetchResult(200, 'Similar'))
        ->respondWith(crawlHttpRequest($forcedImage), new FetchResult(200, 'Image'));
    app()->instance(OutboundHttp::class, $fake);

    recordCrawl(crawlContext($check));

    $requested = array_map(static fn (array $call): string => $call['request']->url, $fake->requests);
    expect($requested)->toEqualCanonicalizing([$root, $similar, $forcedImage]);
    expect($check->refresh()->latest_run_result)->toBe(CheckResult::Succeeded);
});

it('preserves legacy full-URL scope matches except for retired glob operators', function (string $pattern, string $url, bool $expected, ?bool $legacy = null): void {
    $crawler = QueueCrawler::create('https://example.com')->scopePatterns([$pattern], [$pattern]);

    expect(fnmatch($pattern, $url))->toBe($legacy ?? $expected);
    expect($crawler->matchesNeverCrawl($url))->toBe($expected);
    expect($crawler->matchesAlwaysCrawl($url))->toBe($expected);
})->with([
    'WordPress feed' => ['*/feed/', 'https://example.com/news/feed/', true],
    'WordPress tag' => ['*/tag/*/', 'https://example.com/tag/seasonal/', true],
    'WordPress admin' => ['https://example.com/wp-admin/*', 'https://example.com/wp-admin/edit.php', true],
    'WordPress lookalike' => ['*/wp-admin/*', 'https://example.com/wp-admin-copy/edit.php', false],
    'query after slash' => ['*/a/?q=*', 'https://example.com/a/?q=pear', true],
    'exact query' => ['https://example.com/search?q=pear', 'https://example.com/search?q=pear', true],
    'different exact query' => ['https://example.com/search?q=pear', 'https://example.com/search?q=peach', false],
    'query lookalike' => ['*/a/?q=*', 'https://example.com/a/xq=pear', false, true],
    'wildcard scheme and subpaths' => ['*://example.com/archive/*/index.html', 'https://example.com/archive/2026/11/index.html', true],
    'encoded path' => ['*/caf%C3%A9/', 'https://example.com/caf%C3%A9/', true],
    'exact full URL' => ['https://example.com/about', 'https://example.com/about', true],
    'exact different host' => ['https://example.com/about', 'https://www.example.com/about', false],
    'retired single-character wildcard' => ['*/images/photo?.jpg', 'https://example.com/images/photo1.jpg', false, true],
    'retired character range' => ['*/images/photo[0-9].jpg', 'https://example.com/images/photo1.jpg', false, true],
]);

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
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(static fn (FetchRequest $request): FetchResult => match ($request->url) {
        $root => new FetchResult(200, '<a href="'.$links['ok'].'">OK</a><img src="'.$links['image'].'"><a href="'.$links['missing'].'">Missing</a><a href="'.$links['refused'].'">Refused</a><a href="'.$links['late'].'">Late</a>', ['Content-Type' => ['text/html']]),
        $links['ok'] => new FetchResult(200, '<p>OK</p>', ['Content-Type' => ['text/html']]),
        $links['image'] => new FetchResult(200),
        $links['missing'] => new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)),
        $links['refused'] => new FetchResult(403, failure: new FetchFailure(FetchFailureKind::HttpStatus, 403)),
        $links['late'] => new FetchResult(failure: new FetchFailure(FetchFailureKind::Timeout)),
    }));
    recordCrawl(crawlContext($check));
    $run = CheckRun::query()->where('check_id', $check->id)->sole();
    $expected = [$links['refused'] => 'not_verifiable', $links['late'] => 'unchecked', $links['missing'] => 'broken'];
    ksort($expected);

    expect(collectedLinks($check)->pluck('crawled_url')->all())->toContain($links['ok'], $links['image'])
        ->and($run->metrics['total'])->toBe(collectedLinks($check)->count())
        ->and(DB::table('crawl_findings')->orderBy('crawled_url')->pluck('crawled_url')->all())->toBe(array_keys($expected));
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

it('reports an external host as broken once the same DNS or TLS handshake failure has lasted three days', function (FetchFailureKind $kind, string $label, string $cause): void {
    $root = 'https://fixtures.test/dead-host';
    $gone = 'https://gone.example/';
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link'], 'check_include_external_links' => true]);
    $crawl = function (bool $hostAnswers) use ($check, $root, $gone, $kind): CheckRun {
        DB::table('crawl_collections')->delete();
        app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(static fn (FetchRequest $request): FetchResult => match ($request->url) {
            $root => new FetchResult(200, '<a href="'.$gone.'">Gone</a>', ['Content-Type' => ['text/html']]),
            $gone => $hostAnswers ? new FetchResult(200, 'OK', ['Content-Type' => ['text/html']]) : new FetchResult(failure: new FetchFailure($kind)),
        }));
        recordCrawl(crawlContext($check));

        return CheckRun::query()->where('check_id', $check->id)->orderByDesc('ended_at')->firstOrFail();
    };
    $stored = static fn (): ?string => DB::table('crawl_findings')->where('crawled_url', $gone)->orderByDesc('id')->value('error_message');

    // A new failure may be our own resolver or network: Not verifiable, and a working answer two days later resets it.
    foreach ([false, false, true] as $day => $hostAnswers) {
        $this->travelTo(CarbonImmutable::parse('2026-10-28T12:00:00Z')->addDays($day));
        expect($crawl($hostAnswers)->result)->toBe(RunResult::Succeeded);
    }
    expect($stored())->toBe($label);
    foreach ([3, 4, 5] as $day) {
        $this->travelTo(CarbonImmutable::parse('2026-10-28T12:00:00Z')->addDays($day));
        $run = $crawl(false);
        expect($stored())->toBe($label)->and($run->result)->toBe(RunResult::Succeeded);
    }
    $this->travelTo(CarbonImmutable::parse('2026-10-28T12:00:00Z')->addDays(6));
    $run = $crawl(false);

    expect($run->result)->toBe(RunResult::Warning)
        ->and($run->metrics['broken_external'])->toBe(1)
        ->and($run->evidence['not_verifiable_count'])->toBe(0)
        ->and(Event::query()->where('check_id', $check->id)->where('type', 'broken_links.new_broken_found')->sole()->payload['finding_ids'])->toBe([hash('sha256', $gone)])
        ->and(DB::table('crawl_findings')->where('crawled_url', $gone)->orderByDesc('id')->value('failing_since'))->toBe('2026-10-31 12:00:00+00');
    $history = app(CheckRegistry::class)->get(CheckKey::BrokenLinks)->history($check->id);
    $text = $kind === FetchFailureKind::Dns ? 'The domain has not resolved for 3 days' : 'The TLS handshake has failed for 3 days';
    expect($history->not_verifiable)->toBe([])
        ->and($history->findings[0]['url'])->toBe($gone)
        ->and(__($history->findings[0]['reason_key'] ?? '', $history->findings[0]['reason_params']))->toBe($text);
    $export = DB::transaction(fn (): array => iterator_to_array(app(CrawlPersistence::class)->exportFindings(CheckKey::BrokenLinks, $check->id, $run->reference()), false));
    expect($export[0]['status'])->toBe(FindingStatus::Broken)->and($export[0]['result'])->toBe($text);
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $api = $this->withToken($owner->createToken('findings', ['*'])->plainTextToken)->getJson('/api/findings?'.http_build_query([
        'check_id' => $check->id, 'run_ref' => ['id' => $run->id, 'endedAt' => $run->ended_at->utc()->format('Y-m-d\TH:i:s.u\Z')],
    ]))->assertOk();
    expect($api->json('rows.0.status'))->toBe('broken')->and($api->json('rows.0.cause'))->toBe($cause);
})->with([
    'unresolved domain' => [FetchFailureKind::Dns, 'dns_unresolved', 'dns_unresolved'],
    'failed TLS handshake' => [FetchFailureKind::Tls, 'tls_handshake_failed', 'tls_handshake_failed'],
]);

it('reports a link to a malformed host as an invalid URL on its page without looking the host up or keeping its query', function (): void {
    $root = 'https://fixtures.test/malformed-host';
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link']]);
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(static fn (FetchRequest $request): FetchResult => match ($request->url) {
        $root => new FetchResult(200, '<a href="https://xaels.de\'/offer?token=s3cret-value&amp;ref=nav">Typo</a>', ['Content-Type' => ['text/html']]),
    }));
    recordCrawl(crawlContext($check));

    expect(DB::table('crawl_findings')->sole(['crawled_url', 'found_on_url', 'error_message']))->toEqual((object) ['crawled_url' => 'https://xaels.de\'/offer?…', 'found_on_url' => $root, 'error_message' => 'invalid URL'])
        ->and(CheckRun::query()->where('check_id', $check->id)->sole()->result)->toBe(RunResult::Warning)
        ->and(DB::table('crawl_collections')->value('artifact'))->not->toContain('s3cret-value');
});

it('keeps a broken link and a link that differs only in its malformed query as two findings', function (): void {
    $root = 'https://fixtures.test/malformed-query';
    $gone = 'https://fixtures.test/malformed-query/gone';
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link']]);
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(static fn (FetchRequest $request): FetchResult => match ($request->url) {
        $root => new FetchResult(200, '<a href="'.$gone.'">Gone</a><a href="'.$gone.'?x=%zz">Typo</a>', ['Content-Type' => ['text/html']]),
        $gone => new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)),
    }));
    recordCrawl(crawlContext($check));

    expect(DB::table('crawl_findings')->orderBy('crawled_url')->pluck('crawled_url')->all())->toBe([$gone, $gone.'?…'])
        ->and(CheckRun::query()->where('check_id', $check->id)->sole()->evidence['finding_ids'])->toHaveCount(2);
});

it('keeps a carried persistent failure at its confirmed days and restarts the streak after a crawl without the same failure', function (): void {
    $root = 'https://fixtures.test/carried-dead-host';
    $gone = 'https://gone.example/';
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link'], 'check_include_external_links' => true]);
    $crawl = function (int $day, FetchFailureKind $kind) use ($check, $root, $gone): void {
        $this->travelTo(CarbonImmutable::parse('2026-10-28T12:00:00Z')->addDays($day));
        DB::table('crawl_collections')->delete();
        app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(static fn (FetchRequest $request): FetchResult => match ($request->url) {
            $root => new FetchResult(200, '<a href="'.$gone.'">Gone</a>', ['Content-Type' => ['text/html']]),
            $gone => new FetchResult(failure: new FetchFailure($kind)),
        }));
        recordCrawl(crawlContext($check));
    };
    $latest = static fn (): array => (array) DB::table('crawl_findings')->where('crawled_url', $gone)->orderByDesc('id')
        ->first(['error_message', 'carried_forward', 'failing_since', 'failing_days', 'current_error_message', 'current_failing_since']);
    foreach ([0, 1, 2, 3] as $day) {
        $crawl($day, FetchFailureKind::Dns);
    }
    // A timeout is not the same failure: the Broken finding is carried, its streak ends there.
    $crawl(4, FetchFailureKind::Timeout);
    $crawl(5, FetchFailureKind::Dns);

    expect($latest())->toBe(['error_message' => 'dns_unresolved_persistent', 'carried_forward' => true, 'failing_since' => '2026-10-28 12:00:00+00', 'failing_days' => 3,
        'current_error_message' => 'dns_unresolved', 'current_failing_since' => '2026-11-02 12:00:00+00']);
    $finding = app(CheckRegistry::class)->get(CheckKey::BrokenLinks)->history($check->id)->findings[0];
    expect(__($finding['reason_key'] ?? '', $finding['reason_params']))->toBe('The domain has not resolved for 3 days')
        ->and($finding['failing_since'])->toBe('2026-10-28T12:00:00+00:00')
        // First Broken, which the New marker compares with an open incident.
        ->and($finding['first_seen_in_retained_history_at'])->toBe('2026-10-31T12:00:01+00:00');

    $crawl(8, FetchFailureKind::Dns);

    expect($latest())->toBe(['error_message' => 'dns_unresolved_persistent', 'carried_forward' => false, 'failing_since' => '2026-11-02 12:00:00+00', 'failing_days' => 3,
        'current_error_message' => null, 'current_failing_since' => null]);
});

it('crawls afresh instead of reusing a collection labeled under an older classification policy', function (): void {
    $root = 'https://fixtures.test/policy-collection';
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link']]);
    $fake = static fn (): FakeOutboundHttp => (new FakeOutboundHttp)->respondUsing(static fn (FetchRequest $request): FetchResult => match ($request->url) {
        $root => new FetchResult(200, '<p>No links</p>', ['Content-Type' => ['text/html']]),
    });
    app()->instance(OutboundHttp::class, $fake());
    recordCrawl(crawlContext($check));
    DB::table('crawl_collections')->update(['artifact' => DB::raw("jsonb_set(artifact, '{classification_policy_version}', '1')")]);
    $this->travel(1)->hours();
    app()->instance(OutboundHttp::class, $second = $fake());

    recordCrawl(crawlContext($check));

    expect($second->requests)->not->toBe([])
        ->and(json_decode(DB::table('crawl_collections')->value('artifact'), true, flags: JSON_THROW_ON_ERROR)['classification_policy_version'])->toBe(LinkClassificationPolicy::VERSION);
});

it('counts HTML link targets as pages and checks assets within a separate status budget', function (): void {
    $root = 'https://fixtures.test/page-budget';
    $child = 'https://fixtures.test/page-budget/child';
    $asset = 'https://fixtures.test/page-budget/missing.png';
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link', 'image'], 'max_pages' => 2]);
    $fake = (new FakeOutboundHttp)
        ->respondWith(crawlHttpRequest($root), new FetchResult(200, '<a href="'.$child.'">Child</a><img src="'.$asset.'">', ['Content-Type' => ['text/html']]))
        ->respondWith(crawlHttpRequest($child), new FetchResult(200, '<img src="'.$asset.'">', ['Content-Type' => ['text/html']]))
        ->respondWith(crawlHttpRequest($asset), new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)));
    app()->instance(OutboundHttp::class, $fake);
    recordCrawl(crawlContext($check));
    $artifact = app(CrawlPersistence::class)->baseline($check->id)['artifact'];
    expect($artifact->discovery_complete)->toBeTrue()->and($artifact->truncated)->toBeFalse()
        ->and($artifact->observed_pages)->toContain($root, $child)
        ->and(DB::table('crawl_findings')->where('crawled_url', $asset)->value('status_code'))->toBe(404)
        ->and($fake->requests)->toHaveCount(3);
});

it('checks discovered resources in concurrent batches through the guarded HTTP seam', function (): void {
    $check = crawlCheck(url: 'http://fixtures.test/crawl-addon/parallel-status', config: ['respect_robots' => false, 'types' => ['image']]);
    recordCrawl(crawlContext($check));
    $peak = (int) (new Client)->get('http://fixtures.test/crawl-addon/parallel-status/peak')->getBody()->getContents();
    expect($check->refresh()->latest_run_result)->toBe(CheckResult::Succeeded)
        ->and($peak)->toBe(5)
        ->and(collectedLinks($check))->toHaveCount(11);
});

it('applies robots to status-only resources with a forced-URL exception', function (bool $forced): void {
    $root = 'https://fixtures.test/robots-resource';
    $blocked = 'https://fixtures.test/robots-resource/blocked.png';
    $allowed = 'https://fixtures.test/robots-resource/allowed.png';
    $check = crawlCheck(url: $root, config: ['respect_robots' => true, 'types' => ['image'], 'force_crawl_urls' => $forced ? [$blocked] : []]);
    $fake = (new FakeOutboundHttp)
        ->respondWith(crawlHttpRequest('https://fixtures.test/robots.txt'), new FetchResult(200, "User-agent: *\nDisallow: /robots-resource/blocked.png"))
        ->respondWith(crawlHttpRequest($root), new FetchResult(200, '<img src="'.$blocked.'"><img src="'.$allowed.'">', ['Content-Type' => ['text/html']]))
        ->respondWith(crawlHttpRequest($allowed), new FetchResult(200));
    if ($forced) {
        $fake->respondWith(crawlHttpRequest($blocked), new FetchResult(200));
    }
    app()->instance(OutboundHttp::class, $fake);
    recordCrawl(crawlContext($check));
    expect($check->refresh()->latest_run_result)->toBe(CheckResult::Succeeded)
        ->and(in_array($blocked, collectedLinks($check)->pluck('crawled_url')->all(), true))->toBe($forced)
        ->and($fake->requests)->toHaveCount($forced ? 4 : 3);
})->with([false, true]);

it('reports a pending page cap even when a 404 reduces observed HTML pages', function (): void {
    $root = 'https://fixtures.test/page-cap-root';
    $broken = 'https://fixtures.test/page-cap-broken';
    $pending = 'https://fixtures.test/page-cap-pending';
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link'], 'max_pages' => 2]);
    $check->update(['failure_threshold' => 1]);
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)
        ->respondWith(crawlHttpRequest($root), new FetchResult(200, '<a href="'.$broken.'">Broken</a><a href="'.$pending.'">Pending</a>', ['Content-Type' => ['text/html']]))
        ->respondWith(crawlHttpRequest($broken), new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404))));
    recordCrawl(crawlContext($check));
    $artifact = app(CrawlPersistence::class)->baseline($check->id)['artifact'];
    expect($check->refresh()->latest_run_result)->toBe(CheckResult::Failed)
        ->and($check->summary)->toBe('broken_links.incomplete')
        ->and($artifact->truncated)->toBeTrue()
        ->and($artifact->page_cap_reached)->toBeTrue()
        ->and($artifact->observed_pages)->toHaveCount(1)
        ->and(CheckRun::query()->where('check_id', $check->id)->sole()->evidence['page_cap_reached'])->toBeTrue()
        ->and(DB::table('incidents')->where('check_id', $check->id)->whereNull('resolved_at')->count())->toBe(1);
});

it('derives page-cap state from confirmed findings while reporting the limit separately', function (?string $broken, CheckResult $expected): void {
    $root = 'https://fixtures.test/cap-state';
    $first = 'https://fixtures.test/cap-state/first';
    $pending = 'https://fixtures.test/cap-state/pending';
    $external = 'https://external.fixtures.test/cap-state/missing';
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link'], 'max_pages' => 2]);
    $body = '<a href="'.$first.'">First</a><a href="'.$pending.'">Pending</a>';
    if ($broken === 'external') {
        $body .= '<a href="'.$external.'">External</a>';
    }
    $fake = (new FakeOutboundHttp)
        ->respondWith(crawlHttpRequest($root), new FetchResult(200, $body, ['Content-Type' => ['text/html']]))
        ->respondWith(crawlHttpRequest($first), $broken === 'internal' ? new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)) : new FetchResult(200, 'OK', ['Content-Type' => ['text/html']]));
    if ($broken === 'external') {
        $fake->respondWith(crawlHttpRequest($external), new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)));
    }
    app()->instance(OutboundHttp::class, $fake);
    recordCrawl(crawlContext($check));
    $run = CheckRun::query()->where('check_id', $check->id)->sole();
    expect($check->refresh()->latest_run_result)->toBe($expected)
        ->and($check->summary)->toBe('broken_links.incomplete')
        ->and($run->result)->toBe($broken === 'internal' ? RunResult::Failed : ($broken === 'external' ? RunResult::Warning : RunResult::Succeeded))
        ->and($run->evidence['page_cap_reached'])->toBeTrue()
        ->and($run->evidence['observed_pages'])->toBe($broken === 'internal' ? 1 : 2)
        ->and($run->evidence['discovered_urls'])->toBe($broken === 'external' ? 4 : 3);
    if ($broken === null) {
        $user = User::factory()->create();
        $user->assignRole('Owner');
        config(['heptapod.features.ui_wiring' => true]);
        $this->actingAs($user)->get('/sites/'.$check->site_id.'/checks/'.$check->id)->assertOk()->assertInertia(fn (Assert $page): Assert => $page
            ->where('detail.observed_pages', 2)->where('detail.discovered_urls', 3)
            ->where('detail.page_cap_reached', true)->where('detail.crawl_truncated', true));
    }
})->with([
    'no broken links' => [null, CheckResult::Pending],
    'external broken link' => ['external', CheckResult::Pending],
    'internal broken link' => ['internal', CheckResult::Failed],
]);

it('alerts on a confirmed broken link even when another page hits the crawl cap', function (): void {
    $root = 'https://fixtures.test/cap-alert';
    $stable = 'https://fixtures.test/stable';
    $broken = 'https://fixtures.test/new-broken';
    $pending = 'https://fixtures.test/pending';
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link'], 'max_pages' => 3]);
    $check->update(['failure_threshold' => 1]);
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)
        ->respondWith(crawlHttpRequest($root), new FetchResult(200, '<a href="'.$stable.'">Stable</a>', ['Content-Type' => ['text/html']]))
        ->respondWith(crawlHttpRequest($stable), new FetchResult(200, 'OK', ['Content-Type' => ['text/html']])));
    recordCrawl(crawlContext($check));
    $check->update(['config' => app(CheckRegistry::class)->get(CheckKey::BrokenLinks)->definition()->configSchema->validateConfig(['respect_robots' => false, 'types' => ['link'], 'max_pages' => 2])]);
    DB::table('crawl_collections')->delete();
    DB::table('crawl_snapshots')->update(['collected_at' => now()->subDays(2)]);
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)
        ->respondWith(crawlHttpRequest($root), new FetchResult(200, '<a href="'.$broken.'">Broken</a><a href="'.$pending.'">Pending</a>', ['Content-Type' => ['text/html']]))
        ->respondWith(crawlHttpRequest($broken), new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404))));
    recordCrawl(crawlContext($check));
    expect($check->refresh()->latest_run_result)->toBe(CheckResult::Failed)
        ->and($check->summary)->toBe('broken_links.incomplete')
        ->and(Event::query()->where('type', 'broken_links.new_broken_found')->sole()->payload['count'])->toBe(1)
        ->and(DB::table('incidents')->where('check_id', $check->id)->whereNull('resolved_at')->count())->toBe(1);
});

it('keeps an incident open when its broken link recovers during a capped crawl', function (): void {
    $root = 'https://fixtures.test/cap-incident';
    $broken = 'https://fixtures.test/cap-incident/broken';
    $pending = 'https://fixtures.test/cap-incident/pending';
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link'], 'max_pages' => 2]);
    $check->update(['failure_threshold' => 1]);
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)
        ->respondWith(crawlHttpRequest($root), new FetchResult(200, '<a href="'.$broken.'">Broken</a>', ['Content-Type' => ['text/html']]))
        ->respondWith(crawlHttpRequest($broken), new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404))));
    recordCrawl(crawlContext($check));
    $incident = DB::table('incidents')->where('check_id', $check->id)->whereNull('resolved_at')->sole();
    DB::table('crawl_collections')->delete();
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)
        ->respondWith(crawlHttpRequest($root), new FetchResult(200, '<a href="'.$broken.'">Recovered</a><a href="'.$pending.'">Pending</a>', ['Content-Type' => ['text/html']]))
        ->respondWith(crawlHttpRequest($broken), new FetchResult(200, 'OK', ['Content-Type' => ['text/html']])));
    recordCrawl(crawlContext($check));
    $run = CheckRun::query()->where('check_id', $check->id)->orderByDesc('id')->first();
    expect($check->refresh()->latest_run_result)->toBe(CheckResult::Failed)
        ->and($run->result)->toBe(RunResult::Succeeded)
        ->and($check->summary)->toBe('broken_links.incomplete')
        ->and($run->evidence['page_cap_reached'])->toBeTrue()
        ->and($run->evidence['finding_ids'])->toBe([])
        ->and(DB::table('incidents')->where('id', $incident->id)->whereNull('resolved_at')->exists())->toBeTrue();
});

it('reaches a malformed link beyond the former 500-URL limit without exceeding the page work budget', function (): void {
    $check = crawlCheck(url: 'http://fixtures.test/crawl-addon/parity-large', config: ['respect_robots' => false, 'types' => ['link', 'image'], 'max_pages' => 200]);
    recordCrawl(crawlContext($check));
    $artifact = app(CrawlPersistence::class)->baseline($check->id)['artifact'];
    expect($artifact->discovery_complete)->toBeTrue()
        ->and($artifact->truncated)->toBeFalse()
        ->and(count($artifact->observed_pages))->toBe(161)
        ->and(count($artifact->observed_urls))->toBeGreaterThan(500)
        ->toBeLessThanOrEqual(1200)
        ->and(DB::table('crawl_findings')->where('error_message', 'invalid URL')->pluck('crawled_url')->all())->toContain('http://SOME WORDS.invalid/page');
});

it('benchmarks 2000 pages plus 10000 internal and 10000 external status URLs', function (): void {
    $check = crawlCheck(url: 'http://fixtures.test/crawl-addon/parity-benchmark', config: ['respect_robots' => false, 'types' => ['link', 'image']]);
    $started = microtime(true);
    recordCrawl(crawlContext($check));
    $elapsed = microtime(true) - $started;
    $peak = memory_get_peak_usage(true);
    $run = CheckRun::query()->where('check_id', $check->id)->sole();
    fwrite(STDERR, sprintf("Crawl budget: %.2fs, %.1f MiB peak\n", $elapsed, $peak / 1048576));
    expect($run->summary)->toBe('broken_links.warning')
        ->and($run->evidence['comparison_limit_reached'])->toBeFalse()
        ->and(DB::table('crawl_snapshots')->where('run_id', $run->id)->exists())->toBeTrue()
        ->and($run->evidence['page_cap_reached'])->toBeFalse()
        ->and($run->evidence['resource_cap_reached'])->toBeFalse()
        ->and($run->evidence['time_limit_reached'])->toBeFalse()
        ->and($run->evidence['observed_pages'])->toBe(2000)
        ->and($run->evidence['observed_urls'])->toBe(22000)
        ->and($elapsed)->toBeLessThan(300)
        ->and($peak)->toBeLessThan(400 * 1048576);
})->group('benchmark');

it('marks resource-cap truncation separately from page and time limits for both crawl checks', function (): void {
    config(['heptapod.crawl.max_status_urls' => 1]);
    $root = 'https://fixtures.test/resource-cap';
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['image']]);
    $check->update(['failure_threshold' => 1]);
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)
        ->respondWith(crawlHttpRequest($root), new FetchResult(200, '<img src="/asset-a"><img src="/asset-b">', ['Content-Type' => ['text/html']]))
        ->respondWith(crawlHttpRequest('https://fixtures.test/asset-a'), new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404))));
    recordCrawl(crawlContext($check));
    $mixed = Check::factory()->create(['site_id' => $check->site_id, 'type' => CheckKey::MixedContent]);
    recordCrawl(crawlContext($mixed));
    foreach ([$check, $mixed] as $runCheck) {
        $evidence = CheckRun::query()->where('check_id', $runCheck->id)->sole()->evidence;
        expect($runCheck->refresh()->latest_run_result)->toBe($runCheck->type === CheckKey::BrokenLinks ? CheckResult::Failed : CheckResult::Pending)
            ->and($runCheck->summary)->toBe($runCheck->type->value.'.incomplete_resources')
            ->and($evidence['resource_cap_reached'])->toBeTrue()
            ->and($evidence['page_cap_reached'])->toBeFalse()
            ->and($evidence['time_limit_reached'])->toBeFalse()
            ->and(DB::table('incidents')->where('check_id', $runCheck->id)->whereNull('resolved_at')->count())->toBe($runCheck->type === CheckKey::BrokenLinks ? 1 : 0);
    }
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
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)
        ->respondWith(crawlHttpRequest($site->url, siteHost: 'client-a.example'), new FetchResult(200, '<a href="'.$broken.'">Missing</a>', ['Content-Type' => ['text/html']]))
        ->respondWith(crawlHttpRequest($broken, siteHost: 'client-a.example'), new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404))));
    recordCrawl(crawlContext($check->refresh()));
    expect(DB::table('crawl_findings')->where('crawled_url', $broken)->value('status_code'))->toBe(404)
        ->and($check->refresh()->latest_run_result)->toBe(CheckResult::Succeeded)
        ->and(CheckRun::query()->where('check_id', $check->id)->sole()->evidence['finding_ids'])->toBe([]);
});

it('records an ignored-invalid-whitelist note without failing a previously saved check', function (string $entry): void {
    $check = crawlCheck(url: 'https://fixtures.test/invalid-whitelist', config: ['respect_robots' => false, 'types' => ['link']]);
    DB::table('checks')->where('id', $check->id)->update(['config' => json_encode([...$check->config, 'whitelisted_urls' => [$entry]], JSON_THROW_ON_ERROR)]);
    $check->refresh();
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)
        ->respondWith(crawlHttpRequest($check->site->url), new FetchResult(200, 'OK', ['Content-Type' => ['text/html']])));
    recordCrawl(crawlContext($check));
    $run = CheckRun::query()->where('check_id', $check->id)->sole();
    expect($check->refresh()->latest_run_result)->toBe(CheckResult::Succeeded)
        ->and(array_column($run->evidence['notes'], 'key'))->toBe(['broken_links.whitelist_entry_ignored_invalid'])
        ->and(json_encode($run->evidence, JSON_THROW_ON_ERROR))->not->toContain('client-a.example:abc', $entry);
})->with([
    'invalid port' => 'https://client-a.example:abc/x',
    'bare bracket is not a redaction mask' => 'https://client-a.example/[',
]);

it('ignores Cloudflare email protection only at the exact same-origin path', function (): void {
    $root = 'https://fixtures.test/email-links';
    $nearby = 'https://fixtures.test/cdn-cgi/l/email-protection-extra';
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link']]);
    $fake = (new FakeOutboundHttp)
        ->respondWith(crawlHttpRequest($root), new FetchResult(200, '<a href="/cdn-cgi/l/email-protection?hash=abc#fragment">Protected</a><a href="'.$nearby.'">Nearby</a>', ['Content-Type' => ['text/html']]))
        ->respondWith(crawlHttpRequest($nearby), new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)));
    app()->instance(OutboundHttp::class, $fake);
    recordCrawl(crawlContext($check));
    expect($fake->requests)->toHaveCount(2)
        ->and(DB::table('crawl_findings')->pluck('crawled_url')->all())->not->toContain('https://fixtures.test/cdn-cgi/l/email-protection?hash=abc')
        ->toContain($nearby);
});

it('ignores the protected path across apex and www aliases without ignoring nearby paths', function (string $root, string $alias): void {
    $protected = $alias.'/cdn-cgi/l/email-protection?key=1';
    $nearby = $alias.'/cdn-cgi/l/email-protection-extra';
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link']]);
    $fake = (new FakeOutboundHttp)->respondUsing(static fn (FetchRequest $request): FetchResult => $request->url === $root
        ? new FetchResult(200, '<a href="'.$protected.'#fragment">Protected</a><a href="'.$nearby.'">Nearby</a>', ['Content-Type' => ['text/html']])
        : new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)));
    app()->instance(OutboundHttp::class, $fake);
    recordCrawl(crawlContext($check));
    expect($fake->requests)->toHaveCount(2)
        ->and(DB::table('crawl_findings')->pluck('crawled_url')->all())->not->toContain($protected)
        ->toContain($nearby);
})->with([
    ['https://example.com/contact/', 'https://www.example.com'],
    ['https://www.example.com/contact/', 'https://example.com'],
]);

it('suppresses a legacy email-protection finding retained by an incomplete crawl', function (string $legacyUrl): void {
    $root = 'https://example.com/legacy-protection';
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['image']]);
    $html = '<img src="/legacy-a"><img src="/legacy-b">';
    $fake = (new FakeOutboundHttp)
        ->respondWith(crawlHttpRequest($root, siteHost: 'example.com'), new FetchResult(200, $html, ['Content-Type' => ['text/html']]))
        ->respondWith(crawlHttpRequest('https://example.com/legacy-a', siteHost: 'example.com'), new FetchResult(200))
        ->respondWith(crawlHttpRequest('https://example.com/legacy-b', siteHost: 'example.com'), new FetchResult(200));
    app()->instance(OutboundHttp::class, $fake);
    recordCrawl(crawlContext($check));
    DB::table('crawl_findings')->insert(['snapshot_id' => DB::table('crawl_snapshots')->where('check_id', $check->id)->value('id'), 'crawled_url' => $legacyUrl,
        'relative_crawled_url' => '/cdn-cgi/l/email-protection?key=1', 'status_code' => 404, 'found_on_url' => $root, 'relative_found_on_url' => '/legacy-protection',
        'type' => 'link', 'internal' => true]);
    DB::table('crawl_collections')->delete();
    config(['heptapod.crawl.max_status_urls' => 1]);
    recordCrawl(crawlContext($check));
    $run = CheckRun::query()->where('check_id', $check->id)->latest('id')->first();
    expect(app(CrawlPersistence::class)->baseline($check->id)['artifact']->truncated)->toBeTrue()
        ->and($run->metrics['broken_internal'])->toBe(0)
        ->and($run->metrics['broken_external'])->toBe(0)
        ->and($run->evidence['finding_ids'])->toBe([])
        ->and(app(CrawlPersistence::class)->baseline($check->id)['finding_ids'])->toBe([]);
})->with([
    'legacy query' => 'https://www.example.com/cdn-cgi/l/email-protection?key=1',
    'redacted userinfo and query' => 'https://[redacted]:[redacted]@example.com/cdn-cgi/l/email-protection?key=[redacted]',
]);

it('blocks a discovered private target without crashing and does not expose URL userinfo', function (): void {
    $outcome = null;
    $dispatched = crawlDispatchedUrls(function () use (&$outcome): void {
        $check = crawlCheck(url: 'http://fixtures.test/');
        $outcome = app(CheckRegistry::class)->get(CheckKey::BrokenLinks)->execute(crawlContext($check));
    });
    expect($dispatched)->toContain('http://fixtures.test/')
        ->and(array_map(static fn (string $url): string => parse_url($url, PHP_URL_HOST), $dispatched))->not->toContain('external.fixtures.test');
    expect($outcome->result)->toBe(RunResult::Failed)
        ->and(DB::table('crawl_findings')->where('internal', false)->orderBy('crawled_url')->get()->map(static fn (object $row): array => [$row->type, $row->crawled_url, $row->status_code, $row->error_message])->all())->toBe([
            ['link', 'http://external.fixtures.test/', null, 'private_target'],
            ['link', 'http://external.fixtures.test/missing', null, 'private_target'],
        ]);
});

it('crawls for mixed-content-only installations and rejects later HTTP site edits', function (): void {
    $check = crawlCheck(CheckKey::MixedContent, 'https://fixtures.test/mixed-content.html');
    $type = app(CheckRegistry::class)->get(CheckKey::MixedContent);
    $outcome = $type->execute(crawlContext($check));
    expect($outcome->result)->toBe(RunResult::Failed)->and($outcome->metrics->toArray()['mixed_content'])->toBe(3);
    $check->site->update(['url' => 'http://fixtures.test/']);
    $check->unsetRelation('site');
    app(ClaimService::class)->revoke($check);
    expect($type->execute(crawlContext($check))->summary)->toBe('mixed_content.not_https');
});

it('emits new findings once against retained accepted baselines at unchanged severity', function (CheckKey $key, string $eventType): void {
    $check = crawlCheck($key);
    recordCrawl(crawlContext($check));
    expect(Event::query()->where('type', $eventType)->count())->toBe(0);
    DB::table('crawl_collections')->delete();
    DB::table('crawl_snapshots')->update(['collected_at' => now()->subDays(2)]);
    recordCrawl(crawlContext($check, [['name' => 'X-Crawl-Variant', 'value' => 'B']]));
    expect(Event::query()->where('type', $eventType)->count())->toBe(1)
        ->and($check->refresh()->latest_run_result)->toBe(CheckResult::Failed);
    recordCrawl(crawlContext($check));
    expect(Event::query()->where('type', $eventType)->count())->toBe(1);
    app(AddonHistoryRetention::class)->prune(CarbonImmutable::now()->addDays(61));
    expect(DB::table('crawl_snapshots')->where('check_id', $check->id)->count())->toBe(1);
    $event = Event::query()->where('type', $eventType)->first();
    expect(json_encode($event->payload))->not->toContain('private-token', 'http://', 'https://');
})->with([[CheckKey::BrokenLinks, 'broken_links.new_broken_found'], [CheckKey::MixedContent, 'mixed_content.new_finding']]);

it('fences staged findings and rolls back publication while retaining accepted baselines', function (): void {
    $check = crawlCheck(url: 'https://fixtures.test/mixed-content.html');
    $context = crawlContext($check);
    $store = app(CrawlPersistence::class);
    $type = app(CheckRegistry::class)->get(CheckKey::BrokenLinks);
    $type->execute($context);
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
    $next = crawlContext($check);
    $type->execute($next);
    $store->discard($next->runId, $next->claimToken);
    $store->discard($next->runId, $next->claimToken);
    $store->finalize(new RunReference($next->runId, $next->startedAt), $next->claimToken);
    expect(DB::table('crawl_snapshots')->count())->toBe(1);
    expect(fn () => $store->stage($next, 'other', [[]]))->toThrow(InvalidArgumentException::class);
});

it('maps root HTTP seam failures to errored runs without caching a collection', function (FetchFailureKind $kind): void {
    $this->travelTo(CarbonImmutable::createFromTimestamp(microtime(true), 'UTC'));
    Queue::fake();
    $check = crawlCheck(config: ['respect_robots' => false, 'max_depth' => 0]);
    $fake = (new FakeOutboundHttp)->respondWith(crawlHttpRequest($check->site->url), new FetchResult(failure: new FetchFailure($kind)));
    if ($kind === FetchFailureKind::TooLarge) {
        $fake->respondWith(crawlHeadRequest($check->site->url), new FetchResult(failure: new FetchFailure(FetchFailureKind::Timeout)));
    }
    app()->instance(OutboundHttp::class, $fake);
    expect(app(ClaimService::class)->runNow($check->id, RunOrigin::System))->not->toBeNull();
    $job = new RunCheck($check->id, $check->refresh()->claim_token, 300, 'checks-crawl');
    app()->call($job->handle(...));
    expect($check->refresh()->latest_run_result)->toBe(CheckResult::Errored)
        ->and(CheckRun::query()->where('check_id', $check->id)->count())->toBe(1)
        ->and(DB::table('crawl_findings')->count())->toBe(0)
        ->and(DB::table('crawl_snapshots')->count())->toBe(0)
        ->and(DB::table('crawl_collections')->count())->toBe(0)
        ->and($fake->requests)->toHaveCount($kind === FetchFailureKind::TooLarge ? 2 : 1);
    if ($kind === FetchFailureKind::TooLarge) {
        $run = CheckRun::query()->forRun(new RunReference($check->latest_run_id, $check->latest_run_ended_at))->firstOrFail();
        expect(json_decode($run->error, true, flags: JSON_THROW_ON_ERROR))->toBe([
            'class' => RuntimeException::class,
            'message' => 'Crawl target could not be collected.',
        ]);
    }
})->with([FetchFailureKind::Timeout, FetchFailureKind::TooLarge, FetchFailureKind::Tls, FetchFailureKind::Dns, FetchFailureKind::Connect, FetchFailureKind::RedirectBlocked, FetchFailureKind::InvalidRequest]);

it('collects only once when two independent workers request the same site concurrently', function (): void {
    $client = new Client;
    $client->get('http://fixtures.test/crawl-addon/reset');
    $env = ['APP_ENV' => 'testing', 'DB_DATABASE' => DB::connection()->getDatabaseName()];
    // Both workers see the same committed site and check, outside this test's transaction.
    $setup = new Process(['php', base_path('addons/crawl/tests/Fixtures/collect.php'), 'setup'], base_path(), $env);
    [$siteId, $checkId] = explode(' ', trim($setup->mustRun()->getOutput()));
    $command = ['php', base_path('addons/crawl/tests/Fixtures/collect.php'), $siteId, $checkId];
    $first = new Process($command, base_path(), $env);
    $second = new Process($command, base_path(), $env);
    try {
        $first->start();
        $second->start();
        $first->wait();
        $second->wait();
        expect($first->isSuccessful())->toBeTrue($first->getErrorOutput())
            ->and($second->isSuccessful())->toBeTrue($second->getErrorOutput())
            ->and(trim($first->getOutput()))->toBe('0')
            ->and(trim($second->getOutput()))->toBe('0')
            ->and(trim((string) $client->get('http://fixtures.test/crawl-addon/count')->getBody()))->toBe('1');
    } finally {
        $first->stop();
        $second->stop();
        $cleanup = new Process([...$command, 'cleanup'], base_path(), $env);
        $cleanup->mustRun();
    }
});

/** @param list<string> $ignored */
function crawlForIgnoredFindings(array $ignored = []): Check
{
    $root = 'https://fixtures.test/ignored-findings';
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link'], 'whitelisted_urls' => $ignored]);
    $fake = (new FakeOutboundHttp)
        ->respondWith(crawlHttpRequest($root), new FetchResult(200, '<a href="'.$root.'/missing-internal">Internal</a><a href="'.$root.'/missing-nested">Nested</a>', ['Content-Type' => ['text/html']]))
        ->respondWith(crawlHttpRequest($root.'/missing-internal'), new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)))
        ->respondWith(crawlHttpRequest($root.'/missing-nested'), new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)));
    app()->instance(OutboundHttp::class, $fake);
    recordCrawl(crawlContext($check));

    return $check->refresh();
}

function evaluateDueCrawl(Check $check): void
{
    expect(app(ClaimService::class)->runNow($check->id, RunOrigin::System))->not->toBeNull();
    // The engine's scheduled claim of the due check.
    $check->refresh()->update(['manual_run' => false]);
    $token = $check->refresh()->claim_token ?? throw new LogicException('The claim must have a token.');
    app(CheckExecutor::class)->execute($check->id, $token, 300);
    $check->refresh();
}

it('hides ignored findings at once and records the recovery on a new cached evaluation', function (): void {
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

    evaluateDueCrawl($check);

    expect($check->latest_run_result)->toBe(CheckResult::Succeeded);
    expect($check->runs()->count())->toBe(2);
    expect($original->refresh()->getAttributes())->toBe($originalAttributes);
    expect((array) DB::table('crawl_snapshots')->where('id', $originalSnapshot->id)->sole())->toBe((array) $originalSnapshot);
    expect(DB::table('crawl_snapshots')->where('check_id', $check->id)->distinct()->pluck('collected_at')->all())->toBe([$originalSnapshot->collected_at]);
    expect(app(OutboundHttp::class)->requests)->toHaveCount(3);
    expect($incident->refresh()->resolved_at)->not->toBeNull();
    expect(Event::query()->where('incident_id', $incident->id)->where('type', 'incident.resolved')->sole()->suppressed)->toBeFalse();
    $audit = Activity::query()->where('subject_type', $check->getMorphClass())->where('subject_id', $check->id)->where('event', 'updated')->whereNotNull('causer_id')->get();
    expect($audit->count())->toBe(2);
});

it('restores an exact finding through a regular evaluation and confirms it with a fresh crawl', function (): void {
    // Fresh collection compares its deadline to wall time; freeze the engine clock at that same instant.
    $this->travelBack();
    $this->freezeTime();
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

    evaluateDueCrawl($check);
    expect($check->latest_run_result)->toBe(CheckResult::Failed);
    $opening = Event::query()->where('check_id', $check->id)->where('type', 'incident.opened')->sole();
    expect(AlertConfirmation::state($opening))->toBe(AlertConfirmation::Pending);
    expect(app(OutboundHttp::class)->requests)->toHaveCount(3);

    $this->travelTo($check->next_run_at->addSecond());
    evaluateDueCrawl($check);
    expect($check->latest_run_result)->toBe(CheckResult::Failed);
    expect(AlertConfirmation::state($opening))->toBe(AlertConfirmation::Confirmed);
    expect(app(OutboundHttp::class)->requests)->toHaveCount(6);
});

it('confirms a maintenance catch-up with a fresh crawl, not the cached crawl from the window', function (): void {
    $this->travelBack();
    $this->freezeTime();
    $settings = app(InstanceSettings::class);
    $settings->alert_confirms_other_checks = false;
    $settings->save();
    Http::fake(['https://receiver.test/*' => Http::response([], 200)]);
    $root = 'https://fixtures.test/ignored-findings';
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link']]);
    $window = MaintenancePeriod::factory()->create(['site_id' => $check->site_id, 'starts_at' => now()->subMinutes(5), 'ends_at' => now()->addMinutes(5), 'catch_up_at_end' => true]);
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)
        ->respondWith(crawlHttpRequest($root), new FetchResult(200, '<a href="'.$root.'/missing-internal">Internal</a><a href="'.$root.'/missing-nested">Nested</a>', ['Content-Type' => ['text/html']]))
        ->respondWith(crawlHttpRequest($root.'/missing-internal'), new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)))
        ->respondWith(crawlHttpRequest($root.'/missing-nested'), new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404))));
    recordCrawl(crawlContext($check));
    expect($check->incidents()->sole()->opened_during_maintenance_window_id)->toBe($window->id);
    // The crawl ran in its daily slot; the next one is a day away.
    $check->update(['next_run_at' => now()->addDay()]);
    notificationRule(notificationWebhook(), 'check.failing');
    expect(app(OutboundHttp::class)->requests)->toHaveCount(3);

    $this->travel(6)->minutes();
    dispatchNotifications();
    $catchUp = Event::query()->where('type', 'maintenance.catch_up')->sole();
    expect(AlertConfirmation::state($catchUp))->toBe(AlertConfirmation::Pending)
        ->and($check->refresh()->next_run_at->toIso8601String())->toBe($catchUp->occurred_at->addSeconds(AlertConfirmation::rerunAfterSeconds($check))->toIso8601String());

    $this->travelTo($check->next_run_at->addSecond());
    evaluateDueCrawl($check);
    expect(app(OutboundHttp::class)->requests)->toHaveCount(6)
        ->and(AlertConfirmation::state($catchUp))->toBe(AlertConfirmation::Confirmed);
});

it('ignores unchecked and not-verifiable links like broken ones', function (): void {
    $root = 'https://fixtures.test/ignored-classes';
    $unchecked = $root.'/slow';
    $refused = 'https://refusing.example/profile';
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link']]);
    app()->instance(OutboundHttp::class, crawlEveryAttempt((new FakeOutboundHttp)
        ->respondWith(crawlHttpRequest($root), new FetchResult(200, '<a href="'.$unchecked.'">Slow</a><a href="'.$refused.'">Profile</a>', ['Content-Type' => ['text/html']]))
        ->respondWith(crawlHttpRequest($refused), new FetchResult(403)), $unchecked, new FetchResult(failure: new FetchFailure(FetchFailureKind::Timeout))));
    recordCrawl(crawlContext($check));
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

    evaluateDueCrawl($check);
    expect($check->latest_run_result)->toBe(CheckResult::Succeeded)
        ->and($check->runs()->latest('id')->first()->evidence)->toMatchArray(['unchecked_count' => 0, 'not_verifiable_count' => 0]);
});

it('relabels stored 429 findings and re-evaluates the checks whose result rested on them', function (string $scenario): void {
    // Fresh collection compares its deadline to wall time; freeze the engine clock at that same instant.
    $this->travelBack();
    $this->freezeTime();
    $root = 'https://fixtures.test/stored-429';
    $limited = $root.'/limited';
    $unrelated = $root.'/unrelated';
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link']]);
    $check->update(['failure_threshold' => 1]);
    $links = '<a href="'.$limited.'">Limited</a>'.($scenario === 'unrelated' ? '<a href="'.$unrelated.'">Unrelated</a>' : '');
    $page = new FetchResult(200, $links, ['Content-Type' => ['text/html']]);
    $missing = new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404));
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondWith(crawlHttpRequest($root), $page)
        ->respondWith(crawlHttpRequest($limited), $missing)->respondWith(crawlHttpRequest($unrelated), $missing));
    recordCrawl(crawlContext($check));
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
        ->and($check->refresh()->next_run_at->lessThanOrEqualTo(now()))->toBeTrue();
    DB::table('crawl_collections')->delete();
    $fake = (new FakeOutboundHttp)->respondWith(crawlHttpRequest($root), $page)
        ->respondWith(crawlHttpRequest($limited), in_array($scenario, ['ignored', 'still_limited'], true) ? new FetchResult(429) : new FetchResult(200));
    app()->instance(OutboundHttp::class, $scenario === 'unrelated' ? crawlEveryAttempt($fake, $unrelated, new FetchResult(failure: new FetchFailure(FetchFailureKind::Timeout))) : $fake);
    evaluateDueCrawl($check);

    $resolves = in_array($scenario, ['answers', 'ignored'], true);
    expect($check->latest_run_result)->toBe($resolves ? CheckResult::Succeeded : CheckResult::Failed)
        ->and($incident->refresh()->resolved_at !== null)->toBe($resolves);
    if ($scenario === 'unrelated') {
        // An unrelated broken link the new crawl could not check stays reported, not fixed.
        $latest = DB::table('crawl_snapshots')->where('check_id', $check->id)->orderByDesc('run_ended_at')->first();
        expect(DB::table('crawl_findings')->where('snapshot_id', $latest->id)->where('crawled_url', $unrelated)->sole())
            ->status_code->toBe(404)->current_error_message->toBe('unchecked (timeout)');
    }
})->with([
    'the link answers again' => ['answers'],
    'the link is still rate limited but ignored' => ['ignored'],
    // Rate limited and not ignored: unverified, so the incident waits for an answer.
    'the link is still rate limited' => ['still_limited'],
    'an unrelated broken link could not be checked' => ['unrelated'],
]);

it('reschedules a running manual crawl after ignoring a link', function (): void {
    $this->travelBack();
    $this->freezeTime();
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
    Bus::fake([RunCheck::class]);
    $attempt = app(ClaimService::class)->runNow($check->id, RunOrigin::Manual, actorUserId: $owner->id)
        ?? throw new LogicException('Manual run was not admitted.');
    $edited = false;
    $fake = (new FakeOutboundHttp)->respondUsing(function (FetchRequest $request) use ($attempt, $owner, $page, $root, $missing, &$edited): FetchResult {
        if ($request->url === $root) {
            if (! $edited) {
                expect($attempt->refresh()->phase)->toBe(RunPhase::Running);
                $this->actingAs($owner)->from($page)->patch($page, ['ignore_finding' => ['url' => $missing, 'ignore' => true]])
                    ->assertRedirect($page)->assertSessionHasNoErrors();
                $edited = true;
            }

            return new FetchResult(200, '<a href="'.$missing.'">Missing</a>', ['Content-Type' => ['text/html']]);
        }

        return new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404));
    });
    app()->instance(OutboundHttp::class, $fake);

    app(CheckExecutor::class)->execute($check->id, $attempt->claim_token, 300);
    expect($edited)->toBeTrue();
    expect($attempt->refresh()->phase)->toBe(RunPhase::Skipped);
    expect($check->runs()->count())->toBe(1);
    evaluateDueCrawl($check);
    expect($check->latest_run_result)->toBe(CheckResult::Succeeded);
    expect($check->runs()->count())->toBe(2);
    expect($check->latest_run_id)->not->toBe($oldRun);
    expect(CheckRunAttempt::query()->where('check_id', $check->id)->where('check_run_id', $check->latest_run_id)->sole()->phase)->toBe(RunPhase::Done);
});

it('compares only findings in the selected view with the same ignore rules on both crawls', function (): void {
    $root = 'https://fixtures.test/weekly-ignore';
    $missing = $root.'/missing';
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link']]);
    $fake = (new FakeOutboundHttp)->respondWith(crawlHttpRequest($root), new FetchResult(200, 'OK', ['Content-Type' => ['text/html']]));
    app()->instance(OutboundHttp::class, $fake);
    recordCrawl(crawlContext($check));
    $this->travel(8)->days();
    $fake = (new FakeOutboundHttp)
        ->respondWith(crawlHttpRequest($root), new FetchResult(200, '<a href="'.$missing.'">Missing</a>', ['Content-Type' => ['text/html']]))
        ->respondWith(crawlHttpRequest($missing), new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)));
    app()->instance(OutboundHttp::class, $fake);
    recordCrawl(crawlContext($check));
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

it('re-evaluates whitelist changes without recollecting or new-finding events', function (): void {
    $check = crawlCheck(url: 'http://fixtures.test/', config: ['check_include_external_links' => false]);
    recordCrawl(crawlContext($check));
    expect($check->refresh()->latest_run_result)->toBe(CheckResult::Failed);
    $schema = app(CheckRegistry::class)->get(CheckKey::BrokenLinks)->definition()->configSchema;
    $check->update(['config' => $schema->validateConfig(['check_include_external_links' => false, 'whitelisted_urls' => ['http://fixtures.test/missing-internal', 'http://fixtures.test/missing-nested']])]);
    $this->travel(2)->seconds();
    recordCrawl(crawlContext($check));
    expect($check->refresh()->latest_run_result)->toBe(CheckResult::Succeeded)
        ->and(DB::table('crawl_snapshots')->where('check_id', $check->id)->count())->toBe(2)
        ->and(DB::table('crawl_snapshots')->distinct()->pluck('collected_at')->all())->toHaveCount(1)
        ->and(Event::query()->where('type', 'broken_links.new_broken_found')->count())->toBe(0);
});

it('reuses matching scheduled crawls but invalidates changed config and legacy snapshots', function (): void {
    $check = crawlCheck(config: ['respect_robots' => false, 'max_depth' => 0]);
    $root = $check->site->url;
    $fake = (new FakeOutboundHttp)->respondWith(crawlHttpRequest($root), new FetchResult(200, 'OK', ['Content-Type' => ['text/html']]));
    app()->instance(OutboundHttp::class, $fake);
    recordCrawl(crawlContext($check));
    recordCrawl(crawlContext($check));
    expect($fake->requests)->toHaveCount(1);

    $schema = app(CheckRegistry::class)->get(CheckKey::BrokenLinks)->definition()->configSchema;
    $check->update(['config' => $schema->validateConfig(['respect_robots' => false, 'max_depth' => 0, 'max_pages' => 1000])]);
    recordCrawl(crawlContext($check));
    expect($fake->requests)->toHaveCount(2);

    DB::table('crawl_snapshots')->where('check_id', $check->id)->update(['config_fingerprint' => null]);
    $cached = json_decode((string) DB::table('crawl_collections')->value('artifact'), true, flags: JSON_THROW_ON_ERROR);
    unset($cached['config_fingerprint']);
    DB::table('crawl_collections')->where('site_id', $check->site_id)->update(['artifact' => json_encode($cached, JSON_THROW_ON_ERROR)]);
    recordCrawl(crawlContext($check));
    expect($fake->requests)->toHaveCount(3)
        ->and(DB::table('crawl_snapshots')->orderByDesc('id')->value('config_fingerprint'))->toHaveLength(64);
});

it('crawls again for the run that confirms a Failed alert instead of reusing the cached crawl', function (bool $confirms): void {
    $settings = app(InstanceSettings::class);
    $settings->alert_confirms_other_checks = $confirms;
    $settings->save();
    $check = crawlCheck();
    $check->update(['interval_seconds' => 86400]);
    recordCrawl(crawlContext($check));
    expect($check->refresh()->latest_run_result)->toBe(CheckResult::Failed);

    // The scheduled run 10 minutes later finds the cached crawl still fresh; only a confirming run crawls again.
    $this->travel(10)->minutes();
    DB::table('checks')->where('id', $check->id)->update(['next_run_at' => now()]);
    expect(app(ClaimService::class)->runNow($check->id, RunOrigin::System))->not->toBeNull();
    $check->refresh()->update(['manual_run' => false]);
    app(CheckExecutor::class)->execute($check->id, $check->refresh()->claim_token, 300);

    $run = CheckRun::query()->where('check_id', $check->id)->orderByDesc('id')->firstOrFail();
    expect(str_contains(json_encode($run->evidence, JSON_THROW_ON_ERROR), 'crawl.collection_reused'))->toBe(! $confirms);
})->with(['confirming run' => [true], 'no confirmation' => [false]]);

it('loads legacy stored reason strings without changing their evaluation', function (string $reason, NotCrawlableReason $typed): void {
    $check = crawlCheck(config: ['respect_robots' => false, 'max_depth' => 0]);
    $fake = (new FakeOutboundHttp)->respondWith(crawlHttpRequest($check->site->url), new FetchResult(200, 'OK', ['Content-Type' => ['text/html']]));
    app()->instance(OutboundHttp::class, $fake);
    $context = crawlContext($check);
    $artifact = app(CrawlCollector::class)->ensureFresh($context)->privateStorage();
    $artifact['not_crawlable_reason'] = $reason;
    DB::table('crawl_collections')->where('site_id', $check->site_id)->update(['artifact' => json_encode($artifact, JSON_THROW_ON_ERROR)]);
    $stored = json_decode(DB::table('crawl_collections')->where('site_id', $check->site_id)->value('artifact'), true, flags: JSON_THROW_ON_ERROR);

    $loaded = CrawlArtifact::from($stored);
    $outcome = app(CheckRegistry::class)->get(CheckKey::BrokenLinks)->execute($context);

    expect($loaded->not_crawlable_reason)->toBe($typed);
    expect($loaded->privateStorage()['not_crawlable_reason'])->toBe($reason);
    // Legacy noindex collections are intentionally recollected under the current policy.
    expect($outcome->summary)->toBe($reason === 'noindex' ? 'broken_links.succeeded' : 'crawl.not_crawlable.'.$reason.'.not_checked')
        ->and($outcome->result)->toBe(RunResult::Succeeded)
        ->and($outcome->verifiedNothing)->toBe($reason !== 'noindex')
        ->and($outcome->evidence->toArray()['not_verifiable_count'])->toBe(in_array($reason, ['bot_protection', 'rate_limited'], true) ? 1 : 0);
    expect($fake->requests)->toHaveCount($reason === 'noindex' ? 2 : 1);
})->with([
    ['authentication_required', NotCrawlableReason::AuthenticationRequired],
    ['non_html', NotCrawlableReason::NonHtml],
    ['login_redirect', NotCrawlableReason::LoginRedirect],
    ['login_page', NotCrawlableReason::LoginPage],
    ['noindex', NotCrawlableReason::NoIndex],
    ['nofollow', NotCrawlableReason::Nofollow],
    ['start_url_excluded', NotCrawlableReason::StartUrlExcluded],
    ['robots_disallowed', NotCrawlableReason::RobotsDisallowed],
    ['bot_protection', NotCrawlableReason::BotProtection],
    ['rate_limited', NotCrawlableReason::RateLimited],
]);

it('collects afresh instead of reusing a stored collection whose not-crawlable reason only a newer release knows', function (): void {
    $check = crawlCheck(config: ['respect_robots' => false]);
    app()->instance(OutboundHttp::class, $fake = (new FakeOutboundHttp)->respondWith(crawlHttpRequest($check->site->url), new FetchResult(200, 'OK', ['Content-Type' => ['text/html']])));
    $context = crawlContext($check);
    $artifact = app(CrawlCollector::class)->ensureFresh($context)->privateStorage();
    $artifact['not_crawlable_reason'] = 'unknown_reason';
    DB::table('crawl_collections')->where('site_id', $check->site_id)->update(['artifact' => json_encode($artifact, JSON_THROW_ON_ERROR)]);

    app(CheckRegistry::class)->get(CheckKey::BrokenLinks)->execute($context);

    expect($fake->requests)->toHaveCount(2)
        ->and(json_decode(DB::table('crawl_collections')->where('site_id', $check->site_id)->value('artifact'), true, flags: JSON_THROW_ON_ERROR)['not_crawlable_reason'])->toBeNull();
});

it('reports robots before exclusion when both block the start URL', function (): void {
    $check = crawlCheck(config: ['respect_robots' => true, 'exclude_patterns' => ['*']]);
    app()->instance(OutboundHttp::class, $fake = (new FakeOutboundHttp)->respondWith(crawlHttpRequest('https://fixtures.test/robots.txt'), new FetchResult(200, "User-agent: *\nDisallow: /\n")));

    $outcome = app(CheckRegistry::class)->get(CheckKey::BrokenLinks)->execute(crawlContext($check));

    expect($outcome->summary)->toBe('crawl.not_crawlable.robots_disallowed.not_checked')
        ->and($outcome->verifiedNothing)->toBeTrue();
    expect($fake->requests)->toHaveCount(1);
});

it('reports root failure before the deadline and forced exclusion', function (): void {
    $root = 'https://fixtures.test/root-failure';
    $check = crawlCheck(url: $root, config: ['respect_robots' => true, 'exclude_patterns' => ['*'], 'force_crawl_urls' => [$root]]);
    app()->instance(OutboundHttp::class, $fake = new FakeOutboundHttp()->respondUsing(static function (FetchRequest $request, CheckContext $context) use ($root): FetchResult {
        if ($request->url === 'https://fixtures.test/robots.txt') {
            return new FetchResult(200, "User-agent: *\nDisallow: /\n");
        }
        if ($request->url !== $root) {
            throw new LogicException('Unexpected crawl request.');
        }
        CarbonImmutable::setTestNow($context->deadline->addSecond());

        return new FetchResult(failure: new FetchFailure(FetchFailureKind::Timeout));
    }));

    $outcome = app(CheckRegistry::class)->get(CheckKey::BrokenLinks)->execute(crawlContext($check));

    expect($outcome->result)->toBe(RunResult::Errored)
        ->and($outcome->summary)->toBe('crawl.start_page_unreachable.timeout')
        ->and($outcome->error->class)->toBe(CrawlTargetUnavailable::class);
    expect($fake->requests)->toHaveCount(2);
    $this->assertDatabaseMissing('crawl_collections', ['site_id' => $check->site_id]);
});

it('runs with five known resource kinds and one only a newer release offers, as the engine does', function (): void {
    $this->travelTo(CarbonImmutable::createFromTimestamp(microtime(true), 'UTC'));
    Queue::fake();
    $check = crawlCheck(config: ['respect_robots' => false, 'max_depth' => 0]);
    $config = json_decode(DB::table('checks')->where('id', $check->id)->value('config'), true, flags: JSON_THROW_ON_ERROR);
    DB::table('checks')->where('id', $check->id)->update(['config' => json_encode([...$config, 'types' => ['link', 'image', 'script', 'stylesheet', 'og:image', 'newer_kind']])]);
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondWith(crawlHttpRequest($check->site->url), new FetchResult(200, 'OK', ['Content-Type' => ['text/html']])));
    expect(app(ClaimService::class)->runNow($check->id, RunOrigin::System))->not->toBeNull();

    app()->call(new RunCheck($check->id, $check->refresh()->claim_token, 300, 'checks-crawl')->handle(...));

    expect($check->refresh()->summary)->not->toBe('causes.engine.config_invalid')
        ->and($check->latest_run_result)->not->toBe(CheckResult::Errored);
});

it('runs a manual claim through a fresh crawl despite a matching cached snapshot', function (): void {
    $this->travelTo(CarbonImmutable::createFromTimestamp(microtime(true), 'UTC'));
    Queue::fake();
    $check = crawlCheck(config: ['respect_robots' => false, 'max_depth' => 0]);
    $fake = (new FakeOutboundHttp)->respondWith(crawlHttpRequest($check->site->url), new FetchResult(200, 'OK', ['Content-Type' => ['text/html']]));
    app()->instance(OutboundHttp::class, $fake);
    recordCrawl(crawlContext($check));
    expect(app(ClaimService::class)->runNow($check->id, RunOrigin::System))->not->toBeNull();
    $job = new RunCheck($check->id, $check->refresh()->claim_token, 300, 'checks-crawl');
    app()->call($job->handle(...));
    expect($fake->requests)->toHaveCount(2)
        ->and($check->refresh()->manual_run)->toBeFalse();
});

it('shares one crawl across both checks and refreshes once for a crawl change or either manual run', function (): void {
    $this->travelTo(CarbonImmutable::createFromTimestamp(microtime(true), 'UTC'));
    Queue::fake();
    $check = crawlCheck(config: ['respect_robots' => false, 'max_depth' => 0, 'types' => ['link']]);
    $mixed = Check::factory()->create(['site_id' => $check->site_id, 'type' => CheckKey::MixedContent, 'enabled' => true]);
    $fake = (new FakeOutboundHttp)->respondWith(crawlHttpRequest($check->site->url), new FetchResult(200, '<img src="http://fixtures.test/insecure.png">', ['Content-Type' => ['text/html']]));
    app()->instance(OutboundHttp::class, $fake);

    recordCrawl(crawlContext($mixed));
    recordCrawl(crawlContext($check));
    expect($fake->requests)->toHaveCount(1)
        ->and($mixed->refresh()->latest_run_result)->toBe(CheckResult::Failed)
        ->and(DB::table('mixed_content_findings')->where('snapshot_id', DB::table('crawl_snapshots')->where('check_id', $mixed->id)->value('id'))->count())->toBe(1);

    $schema = app(CheckRegistry::class)->get(CheckKey::BrokenLinks)->definition()->configSchema;
    $check->update(['config' => $schema->validateConfig(['respect_robots' => false, 'max_depth' => 0, 'max_pages' => 1000, 'types' => ['link']])]);
    recordCrawl(crawlContext($check));
    recordCrawl(crawlContext($mixed));
    expect($fake->requests)->toHaveCount(2);

    foreach ([$mixed, $check] as $manual) {
        expect(app(ClaimService::class)->runNow($manual->id, RunOrigin::System))->not->toBeNull();
        $job = new RunCheck($manual->id, $manual->refresh()->claim_token, 300, 'checks-crawl');
        app()->call($job->handle(...));
        recordCrawl(crawlContext($manual->id === $mixed->id ? $check : $mixed));
        expect($fake->requests)->toHaveCount($manual->id === $mixed->id ? 3 : 4);
    }
});

it('refuses a private off-site start redirect before dispatching the destination', function (): void {
    $outcome = null;
    $dispatched = crawlDispatchedUrls(function () use (&$outcome): void {
        $check = crawlCheck(url: 'http://fixtures.test/crawl-addon/private-redirect');
        $outcome = app(CheckRegistry::class)->get(CheckKey::BrokenLinks)->execute(crawlContext($check));
    });
    expect($outcome->result)->toBe(RunResult::Errored)
        ->and($outcome->summary)->toBe('crawl.start_redirect_off_site')
        ->and($outcome->summaryParams)->toBe(['start_redirect_target_url' => 'http://127.0.0.1/crawl-addon/private'])
        ->and($outcome->error?->message)->toBe('Crawl start URL redirects off-site.')
        ->and($dispatched)->toBe(['http://fixtures.test/robots.txt', 'http://fixtures.test/crawl-addon/private-redirect'])
        ->and(DB::table('crawl_findings')->count())->toBe(0);
});

it('reports an unavailable root status even at the configured page limit', function (): void {
    $check = crawlCheck(url: 'http://fixtures.test/status/404', config: ['max_pages' => 1]);
    $outcome = app(CheckRegistry::class)->get(CheckKey::BrokenLinks)->execute(crawlContext($check));
    expect($outcome->result)->toBe(RunResult::Errored)
        ->and($outcome->summary)->toBe('crawl.start_page_unreachable.http_status')
        ->and($outcome->summaryParams)->toBe(['status' => 404])
        ->and($outcome->error?->message)->toBe('Crawl start page unavailable. Outbound HTTP failed: http_status (HTTP 404).')
        ->and(DB::table('crawl_findings')->count())->toBe(0);
});

it('preserves the typed timeout cause without caching a collection', function (): void {
    config(['heptapod.crawl.request_timeout_seconds' => 1]);
    $check = crawlCheck(url: 'http://fixtures.test/timeout', config: ['respect_robots' => false]);
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondWith(crawlHttpRequest($check->site->url), new FetchResult(failure: new FetchFailure(FetchFailureKind::Timeout))));
    $outcome = app(CheckRegistry::class)->get(CheckKey::BrokenLinks)->execute(crawlContext($check));
    expect($outcome->result)->toBe(RunResult::Errored)
        ->and($outcome->summary)->toBe('crawl.start_page_unreachable.timeout')
        ->and($outcome->error?->class)->toBe(CrawlTargetUnavailable::class)
        ->and($outcome->error?->message)->toBe('Crawl start page unavailable. Outbound HTTP failed: timeout.');
    expect(DB::table('crawl_collections')->count())->toBe(0)
        ->and(DB::table('crawl_snapshots')->count())->toBe(0);
});

it('reports actionable not-checked summaries when exclusion settings exclude the start URL', function (array $settings, CheckKey $key, bool $hasPrevious): void {
    $broken = crawlCheck(config: ['respect_robots' => false, ...$settings]);
    $check = $key === CheckKey::BrokenLinks ? $broken : Check::factory()->create(['site_id' => $broken->site_id, 'type' => $key, 'enabled' => true]);
    $http = new FakeOutboundHttp;
    app()->instance(OutboundHttp::class, $http);
    $claimed = crawlContext($check);
    $previous = $hasPrevious ? new PreviousResult(new RunReference(1, CarbonImmutable::parse('2026-10-27T12:00:00Z')), RunResult::Failed, null, 'previous', [], null) : null;
    $context = new CheckContext($claimed->siteId, $claimed->checkId, $claimed->runId, $claimed->claimToken, $claimed->url,
        $claimed->startedAt, $claimed->deadline, $claimed->config, $claimed->crawlerHeaders, $previous);

    $outcome = app(CheckRegistry::class)->get($key)->execute($context);

    expect($outcome)->toBeInstanceOf(CheckOutcome::class)
        ->result->toBe(RunResult::Succeeded)
        ->incomplete->toBeTrue()
        ->verifiedNothing->toBeTrue()
        ->error->toBeNull()
        ->summary->toBe($hasPrevious ? 'crawl.not_crawlable.start_url_excluded' : 'crawl.not_crawlable.start_url_excluded.not_checked');
    expect(__($outcome->summary, [], 'en'))->toBe($hasPrevious
        ? "Not crawlable: your exclusion settings exclude the start page. Remove it from 'Do not crawl URLs' or 'Exclude patterns'."
        : "Not checked: your exclusion settings exclude the start page. Remove it from 'Do not crawl URLs' or 'Exclude patterns'.")
        ->and(__($outcome->summary, [], 'de'))->toBe($hasPrevious
            ? 'Nicht crawlbar: Ihre Ausschlusseinstellungen schließen die Startseite aus. Entfernen Sie sie aus „Nicht crawlen“ oder „Ausschlussmuster“.'
            : 'Nicht geprüft: Ihre Ausschlusseinstellungen schließen die Startseite aus. Entfernen Sie sie aus „Nicht crawlen“ oder „Ausschlussmuster“.');
    expect($http->requests)->toBeEmpty();
    $this->assertDatabaseHas('crawl_collections', ['site_id' => $check->site_id]);
    expect(app(TransactionalResultRecorder::class)->record(new RecordableRun($check->id, $context->claimToken, $context->startedAt, $context->startedAt->addSecond(), $outcome))->accepted)->toBeTrue();
    $this->assertDatabaseMissing('crawl_snapshots', ['site_id' => $check->site_id]);
})->with([
    'explicit start URL' => [['do_not_crawl_urls' => ['https://fixtures.test/crawl-addon/page']]],
    'catch-all exclude pattern' => [['exclude_patterns' => ['*']]],
])->with([CheckKey::BrokenLinks, CheckKey::MixedContent])->with(['first check' => false, 'previous result' => true]);

it('checks an oversized external resource by HEAD without aborting collection', function (): void {
    $check = crawlCheck(config: ['respect_robots' => false]);
    $external = 'http://external.fixtures.test/large';
    $fake = (new FakeOutboundHttp)
        ->respondWith(crawlHttpRequest($check->site->url), new FetchResult(200, '<a href="'.$external.'">External</a>', ['Content-Type' => ['text/html']]))
        ->respondWith(crawlHttpRequest($external), new FetchResult(200, failure: new FetchFailure(FetchFailureKind::TooLarge, 200)))
        ->respondWith(crawlHeadRequest($external), new FetchResult(405, failure: new FetchFailure(FetchFailureKind::HttpStatus, 405)));
    app()->instance(OutboundHttp::class, $fake);
    recordCrawl(crawlContext($check));
    expect($check->refresh()->latest_run_result)->toBe(CheckResult::Succeeded)
        ->and(collectedLinks($check)->firstWhere('crawled_url', $external)->status_code)->toBe(200)
        ->and($fake->requests)->toHaveCount(3);
});

it('overlaps slow pages at the configured crawl concurrency', function (): void {
    $token = (string) Str::uuid();
    $check = crawlCheck(url: 'http://fixtures.test/crawl-addon/benchmark?token='.$token, config: ['respect_robots' => false, 'max_depth' => 1]);
    recordCrawl(crawlContext($check));
    $peak = trim((string) (new Client)->get('http://fixtures.test/crawl-addon/benchmark/peak?token='.$token)->getBody());

    expect($check->refresh()->latest_run_result)->toBe(CheckResult::Succeeded)
        ->and((int) $peak)->toBe(5);
});

it('isolates oversized pages and malformed URLs in real-shaped fixture collection', function (): void {
    $check = crawlCheck(url: 'https://fixtures.test/crawl-addon/real-shaped', config: ['respect_robots' => false, 'check_include_external_links' => false]);
    recordCrawl(crawlContext($check, [['name' => 'X-Secret', 'value' => 'private-token']]));
    $findings = DB::table('crawl_findings')->get();
    $missing = $findings->where('crawled_url', 'https://fixtures.test/status/404')->first();
    $artifact = app(CrawlPersistence::class)->baseline($check->id)['artifact'];
    $diagnostic = json_encode([
        'result' => $check->refresh()->latest_run_result?->value,
        'missing_status' => $missing?->status_code,
        'missing_error' => $missing?->error_message,
        'findings' => $findings->count(),
        'request_failures' => $findings->where('error_message', 'request_failed')->count(),
        'observed_pages' => count($artifact->observed_pages),
        'discovered_urls' => count($artifact->discovered_urls),
        'complete' => $artifact->discovery_complete,
        'truncated' => $artifact->truncated,
    ], JSON_THROW_ON_ERROR);
    expect($missing?->status_code)->toBe(404, $diagnostic)
        ->and($check->latest_run_result)->toBe(CheckResult::Failed, $diagnostic)
        ->and($findings->where('crawled_url', 'https://fixtures.test/crawl-addon/oversized-page')->first()->status_code)->toBe(200)
        ->and($findings->where('crawled_url', 'https://fixtures.test/crawl-addon/oversized-page')->first()->error_message)->toBe('page too large (links not extracted)')
        ->and(collectedLinks($check)->firstWhere('crawled_url', 'https://fixtures.test/crawl-addon/oversized-asset')->status_code)->toBe(200)
        ->and(collectedLinks($check)->firstWhere('crawled_url', 'https://fixtures.test/crawl-addon/valid-child')->status_code)->toBe(200)
        ->and($findings->where('crawled_url', 'https://fixtures.test/crawl-addon/after-cap')->count())->toBe(0)
        ->and($findings->where('crawled_url', 'https://xn--bcher-kva.example/')->count())->toBe(0)
        ->and($findings->where('error_message', 'invalid URL')->where('status_code', null)->pluck('crawled_url')->all())->toContain('http://LOUD NOISE: Notes from a Demo…')
        ->and($findings->where('error_message', 'invalid URL')->where('status_code', null)->count())->toBe(8)
        ->and($findings->where('error_message', 'invalid URL')->where('status_code', null)->first()->found_on_url)->toBe($check->site->url)
        ->and(json_encode($findings))->not->toContain('javascript:', 'mailto:', 'tel:', 'data:', 'user:pass', 'private-token');
    $mixed = Check::factory()->create(['site_id' => $check->site_id, 'type' => CheckKey::MixedContent]);
    recordCrawl(crawlContext($mixed));
    expect($mixed->refresh()->latest_run_result)->toBe(CheckResult::Failed)
        ->and(DB::table('mixed_content_findings')->where('snapshot_id', DB::table('crawl_snapshots')->where('check_id', $mixed->id)->value('id'))->orderBy('mixed_content_url')->pluck('mixed_content_url')->all())->toBe(['http://fixtures.test/crawl-addon/image', 'http://xn--bcher-kva.example/image']);
});

it('status-checks browser-encoded spaces, matches the whitelist and rejects malformed hosts', function (string $whitelist): void {
    $url = 'http://fixtures.test/section/Some%20Title%20_%201996/';
    $check = crawlCheck(url: 'https://fixtures.test/crawl-addon/browser-urls', config: ['respect_robots' => false, 'types' => ['link'], 'whitelisted_urls' => [$whitelist]]);
    recordCrawl(crawlContext($check));
    expect(collectedLinks($check)->firstWhere('crawled_url', $url)->status_code)->toBe(200)
        ->and(collectedLinks($check)->firstWhere('crawled_url', $url)->error_message)->toBeNull()
        ->and(DB::table('crawl_findings')->where('crawled_url', 'http://fixtures.test/section/Missing%20Title/')->value('status_code'))->toBe(404)
        ->and(CheckRun::query()->where('check_id', $check->id)->sole()->evidence['finding_ids'])->toHaveCount(1)
        ->and(DB::table('crawl_findings')->where('error_message', 'invalid URL')->pluck('crawled_url')->all())->toContain('http://SOME WORDS: Invalid');
})->with([
    'exact URL' => 'http://fixtures.test/section/Missing Title/',
    'wildcard scheme and path' => '*://fixtures.test/section/Missing Title*',
]);

it('keeps malformed multibyte labels valid at the byte cap', function (): void {
    $check = crawlCheck(config: ['respect_robots' => false, 'types' => ['link'], 'max_pages' => 1]);
    $prefix = 'http://exa mple/';
    $malformed = $prefix.str_repeat('a', 399 - strlen($prefix)).'ü'.str_repeat('b', 10);
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondWith(crawlHttpRequest($check->site->url), new FetchResult(200, '<a href="'.$malformed.'">Invalid</a>', ['Content-Type' => ['text/html']])));
    recordCrawl(crawlContext($check));
    $finding = DB::table('crawl_findings')->where('error_message', 'invalid URL')->sole();
    expect($check->refresh()->latest_run_result)->toBe(CheckResult::Warning)
        ->and($finding->status_code)->toBeNull()
        ->and(str_starts_with($finding->crawled_url, $prefix))->toBeTrue()
        ->and(mb_check_encoding($finding->crawled_url, 'UTF-8'))->toBeTrue();
});

it('removes credentials and fragments from malformed browser-style HTTP references', function (): void {
    $check = crawlCheck(config: ['respect_robots' => false, 'types' => ['link'], 'max_pages' => 1]);
    $body = '<a href="http:user:pw@exa mple#fragment">Colon</a><a href="http:\\user:pw@ano ther#fragment">Slash</a>';
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondWith(crawlHttpRequest($check->site->url), new FetchResult(200, $body, ['Content-Type' => ['text/html']])));
    recordCrawl(crawlContext($check));
    $labels = DB::table('crawl_findings')->where('error_message', 'invalid URL')->pluck('crawled_url')->all();
    expect($labels)->toHaveCount(2);
    foreach ($labels as $label) {
        expect(str_contains($label, 'user:pw'))->toBeFalse()
            ->and(str_contains($label, 'fragment'))->toBeFalse();
    }
    $stored = json_encode([DB::table('crawl_findings')->get(), DB::table('crawl_collections')->get()], JSON_THROW_ON_ERROR);
    expect(str_contains($stored, 'user:pw'))->toBeFalse()
        ->and(str_contains($stored, 'fragment'))->toBeFalse();
});

it('bounds duplicate and distinct malformed links on one page', function (): void {
    $check = crawlCheck(config: ['respect_robots' => false, 'types' => ['link']]);
    $body = str_repeat('<a href="http://exa mple/repeated">Repeated</a>', 150);
    foreach (range(1, 150) as $index) {
        $body .= '<a href="http://exa mple/'.$index.'">Distinct</a>';
    }
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondWith(crawlHttpRequest($check->site->url), new FetchResult(200, $body, ['Content-Type' => ['text/html']])));
    recordCrawl(crawlContext($check));
    $artifact = app(CrawlPersistence::class)->baseline($check->id)['artifact'];
    expect(DB::table('crawl_findings')->where('error_message', 'invalid URL')->count())->toBe(100)
        ->and($artifact->truncated)->toBeTrue()
        ->and($artifact->discovery_complete)->toBeFalse();
});

it('retains descendant broken links when their parent HTML grows past the body cap', function (): void {
    $root = 'https://fixtures.test/crawl-addon/size-carry-root';
    $page = 'https://fixtures.test/crawl-addon/size-carry-page';
    $broken = 'https://fixtures.test/crawl-addon/size-carry-broken';
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link'], 'max_pages' => 3]);
    $check->update(['failure_threshold' => 1]);
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)
        ->respondWith(crawlHttpRequest($root), new FetchResult(200, '<a href="'.$page.'">Page</a>', ['Content-Type' => ['text/html']]))
        ->respondWith(crawlHttpRequest($page), new FetchResult(200, '<a href="'.$broken.'">Broken</a>', ['Content-Type' => ['text/html']]))
        ->respondWith(crawlHttpRequest($broken), new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404))));
    recordCrawl(crawlContext($check));
    $before = app(CrawlPersistence::class)->baseline($check->id)['finding_ids'];
    DB::table('crawl_collections')->delete();
    DB::table('crawl_snapshots')->update(['collected_at' => now()->subDays(2)]);
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)
        ->respondWith(crawlHttpRequest($root), new FetchResult(200, '<a href="'.$page.'">Page</a>', ['Content-Type' => ['text/html']]))
        ->respondWith(crawlHttpRequest($page), new FetchResult(failure: new FetchFailure(FetchFailureKind::TooLarge)))
        ->respondWith(crawlHeadRequest($page), new FetchResult(200, headers: ['Content-Type' => ['text/html']])));
    recordCrawl(crawlContext($check));
    expect($check->refresh()->latest_run_result)->toBe(CheckResult::Failed)
        ->and(app(CrawlPersistence::class)->baseline($check->id)['finding_ids'])->toBe($before)
        ->and(DB::table('crawl_findings')->where('crawled_url', $broken)->orderByDesc('id')->value('status_code'))->toBe(404)
        ->and(DB::table('incidents')->where('check_id', $check->id)->whereNull('resolved_at')->count())->toBe(1)
        ->and(Event::query()->where('type', 'incident.resolved')->count())->toBe(0);
});

it('retains mixed-content findings when a previously parsed page becomes oversized', function (): void {
    $root = 'https://fixtures.test/crawl-addon/mixed-size-root';
    $child = 'https://fixtures.test/crawl-addon/mixed-size-child';
    $settings = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link']]);
    $check = Check::factory()->create(['site_id' => $settings->site_id, 'type' => CheckKey::MixedContent, 'failure_threshold' => 1]);
    $first = (new FakeOutboundHttp)
        ->respondWith(crawlHttpRequest($root), new FetchResult(200, '<a href="'.$child.'">Child</a>', ['Content-Type' => ['text/html']]))
        ->respondWith(crawlHttpRequest($child), new FetchResult(200, '<img src="http://fixtures.test/mixed-image">', ['Content-Type' => ['text/html']]));
    app()->instance(OutboundHttp::class, $first);
    recordCrawl(crawlContext($check));
    $baseline = app(CrawlPersistence::class)->baseline($check->id)['finding_ids'];
    DB::table('crawl_collections')->delete();
    DB::table('crawl_snapshots')->update(['collected_at' => now()->subDays(2)]);
    $next = (new FakeOutboundHttp)
        ->respondWith(crawlHttpRequest($root), new FetchResult(200, '<a href="'.$child.'">Child</a>', ['Content-Type' => ['text/html']]))
        ->respondWith(crawlHttpRequest($child), new FetchResult(failure: new FetchFailure(FetchFailureKind::TooLarge)))
        ->respondWith(crawlHeadRequest($child), new FetchResult(200, headers: ['Content-Type' => ['text/html']]));
    app()->instance(OutboundHttp::class, $next);
    recordCrawl(crawlContext($check));
    expect($check->refresh()->latest_run_result)->toBe(CheckResult::Failed)
        ->and(app(CrawlPersistence::class)->baseline($check->id)['finding_ids'])->toBe($baseline)
        ->and(DB::table('incidents')->where('check_id', $check->id)->whereNull('resolved_at')->count())->toBe(1)
        ->and(DB::table('crawl_findings')->where('crawled_url', $child)->orderByDesc('id')->value('error_message'))->toBe('page too large (links not extracted)');
});

it('keeps child transport and redirect failures as per-URL findings', function (FetchFailureKind $kind): void {
    $check = crawlCheck(config: ['respect_robots' => false, 'types' => ['link']]);
    $child = 'https://fixtures.test/crawl-addon/failed-child';
    $healthy = 'https://fixtures.test/crawl-addon/healthy-child';
    $fake = crawlEveryAttempt((new FakeOutboundHttp)
        ->respondWith(crawlHttpRequest($check->site->url), new FetchResult(200, '<a href="'.$child.'">Failed</a><a href="'.$healthy.'">Healthy</a>', ['Content-Type' => ['text/html']]))
        ->respondWith(crawlHttpRequest($healthy), new FetchResult(200)), $child, new FetchResult(failure: new FetchFailure($kind)));
    app()->instance(OutboundHttp::class, $fake);
    recordCrawl(crawlContext($check));
    expect($check->refresh()->latest_run_result)->toBe(in_array($kind, [FetchFailureKind::Timeout, FetchFailureKind::Connect], true) ? CheckResult::Warning : CheckResult::Failed)
        ->and(DB::table('crawl_findings')->where('crawled_url', $child)->value('status_code'))->toBeNull()
        ->and(DB::table('crawl_findings')->where('crawled_url', $child)->value('error_message'))->toBe(match ($kind) {
            FetchFailureKind::Timeout => 'unchecked (timeout)',
            FetchFailureKind::Connect => 'unchecked (connect)',
            FetchFailureKind::Tls => 'tls_handshake_failed',
            FetchFailureKind::TooManyRedirects => 'too_many_redirects',
            default => 'request_failed',
        })
        ->and(collectedLinks($check)->firstWhere('crawled_url', $healthy)->status_code)->toBe(200);
})->with([FetchFailureKind::Timeout, FetchFailureKind::Tls, FetchFailureKind::TooManyRedirects, FetchFailureKind::InvalidRequest, FetchFailureKind::Connect]);

it('marks a timed-out or disconnected child unchecked without resolving its prior broken status', function (FetchFailureKind $kind): void {
    $root = 'https://fixtures.test/crawl-addon/page';
    $child = 'https://fixtures.test/status/404';
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link']]);
    $check->update(['failure_threshold' => 1]);
    $rootResponse = new FetchResult(200, '<a href="'.$child.'">Missing</a>', ['Content-Type' => ['text/html']]);
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)
        ->respondWith(crawlHttpRequest($root), $rootResponse)
        ->respondWith(crawlHttpRequest($child), new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404))));
    recordCrawl(crawlContext($check));
    $previous = app(CrawlPersistence::class)->baseline($check->id)['finding_ids'];
    expect($check->refresh()->latest_run_result)->toBe(CheckResult::Failed)
        ->and($previous)->toHaveCount(1);

    DB::table('crawl_collections')->delete();
    app()->instance(OutboundHttp::class, crawlEveryAttempt((new FakeOutboundHttp)
        ->respondWith(crawlHttpRequest($root), $rootResponse), $child, new FetchResult(failure: new FetchFailure($kind))));
    recordCrawl(crawlContext($check));
    $snapshot = DB::table('crawl_snapshots')->where('check_id', $check->id)->orderByDesc('run_id')->first();
    $rows = DB::table('crawl_findings')->where('snapshot_id', $snapshot->id)->where('crawled_url', $child)->get();
    expect($check->refresh()->latest_run_result)->toBe(CheckResult::Failed)
        ->and($rows->where('status_code', 404)->count())->toBe(1)
        ->and($rows)->toHaveCount(1)
        ->and($rows->first()->current_error_message)->toBe($kind === FetchFailureKind::Timeout ? 'unchecked (timeout)' : 'unchecked (connect)')
        ->and(CheckRun::query()->where('check_id', $check->id)->orderByDesc('id')->first()->evidence['unchecked_count'])->toBe(0)
        ->and(app(CrawlPersistence::class)->baseline($check->id)['finding_ids'])->toBe($previous)
        ->and(DB::table('incidents')->where('check_id', $check->id)->whereNull('resolved_at')->count())->toBe(1)
        ->and(Event::query()->whereIn('type', ['incident.resolved', 'broken_links.new_broken_found'])->count())->toBe(0);

    DB::table('crawl_collections')->delete();
    $other = crawlCheck(url: 'https://fixtures.test/crawl-addon/other', config: ['respect_robots' => false, 'types' => ['link']]);
    app()->instance(OutboundHttp::class, crawlEveryAttempt((new FakeOutboundHttp)
        ->respondWith(crawlHttpRequest($other->site->url), $rootResponse), $child, new FetchResult(failure: new FetchFailure($kind))));
    recordCrawl(crawlContext($other));
    expect($other->refresh()->latest_run_result)->toBe(CheckResult::Warning)
        ->and(app(CrawlPersistence::class)->baseline($other->id)['finding_ids'])->toBe([])
        ->and(CheckRun::query()->where('check_id', $other->id)->orderByDesc('id')->first()->evidence['unchecked_count'])->toBe(1)
        ->and(DB::table('crawl_findings')->where('snapshot_id', DB::table('crawl_snapshots')->where('check_id', $other->id)->value('id'))->where('crawled_url', $child)->value('error_message'))->toBe($kind === FetchFailureKind::Timeout ? 'unchecked (timeout)' : 'unchecked (connect)');
})->with([FetchFailureKind::Timeout, FetchFailureKind::Connect]);

it('accepts an oversized root status without parsing beyond the cap', function (): void {
    $check = crawlCheck(url: 'https://fixtures.test/crawl-addon/oversized-page', config: ['respect_robots' => false]);
    recordCrawl(crawlContext($check));
    expect($check->refresh()->latest_run_result)->toBe(CheckResult::Pending)
        ->and(CheckRun::query()->where('check_id', $check->id)->sole()->result)->toBe(RunResult::Succeeded)
        ->and($check->summary)->toBe('broken_links.incomplete_other')
        ->and(DB::table('crawl_findings')->value('status_code'))->toBe(200)
        ->and(DB::table('crawl_findings')->value('error_message'))->toBe('page too large (links not extracted)')
        ->and(DB::table('crawl_findings')->where('crawled_url', 'https://fixtures.test/crawl-addon/before-cap')->exists())->toBeFalse();
});

it('redacts reflected URL and header secrets before persistence whitelist matching and finding identity', function (): void {
    $secret = 'crawler-secret';
    $querySecret = 'query-secret';
    $check = crawlCheck(url: 'https://fixtures.test/crawl-addon/reflected?token='.$querySecret, config: ['respect_robots' => false, 'types' => ['link'], 'whitelisted_urls' => ['https://fixtures.test/crawl-addon/reflected-whitelisted/'.$secret.'?credential='.$querySecret]]);
    $baseline = null;
    foreach ([['lower', false], ['upper', false], ['upper', true]] as [$case, $new]) {
        $headers = [
            ['name' => 'X-Site-Secret', 'value' => $secret],
            ['name' => 'X-Mask-Substring', 'value' => 'dact'],
            ['name' => 'X-Overlapping-Secret', 'value' => 'crawler'],
            ['name' => 'X-Crawl-Case', 'value' => $case],
            ['name' => 'X-Crawl-New', 'value' => $new ? 'true' : 'false'],
        ];
        $check->site->update(['crawler_headers' => $headers]);
        recordCrawl(crawlContext($check, $headers));
        $snapshot = DB::table('crawl_snapshots')->where('check_id', $check->id)->orderByDesc('run_id')->first();
        $identity = app(CrawlPersistence::class)->baseline($check->id)['finding_ids'];
        $persisted = json_encode([
            DB::table('crawl_findings')->get(), DB::table('mixed_content_findings')->get(),
            DB::table('crawl_snapshots')->get(), DB::table('crawl_collections')->get(),
            CheckRun::query()->get(), Event::query()->get(),
        ], JSON_THROW_ON_ERROR);
        expect(strtolower($persisted))->not->toContain($secret)
            ->and(strtolower($persisted))->not->toContain($querySecret)
            ->and($persisted)->toContain('[redacted]', 'public-marker')
            ->and($identity)->toHaveCount(1)
            ->and(DB::table('crawl_findings')->where('snapshot_id', $snapshot->id)->where('crawled_url', 'https://fixtures.test/crawl-addon/reflected-broken/[redacted]'.($new ? '-new' : '').'?credential=[redacted]')->value('link_text'))->toBe('[redacted]|[redacted]|[redacted]|[redacted]|[redacted]|public-marker');
        if ($baseline !== null) {
            if ($new) {
                expect($identity)->not->toBe($baseline);
            } else {
                expect($identity)->toBe($baseline);
            }
        }
        expect(Event::query()->where('type', 'broken_links.new_broken_found')->count())->toBe($new ? 1 : 0);
        $baseline = $identity;
        $collectedAt = DB::table('crawl_collections')->value('collected_at');
        recordCrawl(crawlContext($check, $headers));
        expect(DB::table('crawl_collections')->value('collected_at'))->toBe($collectedAt)
            ->and(app(CrawlPersistence::class)->baseline($check->id)['finding_ids'])->toBe($identity)
            ->and(Event::query()->where('type', 'broken_links.new_broken_found')->count())->toBe($new ? 1 : 0);
        DB::table('crawl_collections')->delete();
    }
});

it('records bodyless HTTP status failures without exposing crawler headers in findings diagnostics or logs', function (): void {
    $this->travelTo(CarbonImmutable::createFromTimestamp(microtime(true), 'UTC'));
    Queue::fake();
    $check = crawlCheck(config: ['respect_robots' => false]);
    $check->site->update(['crawler_headers' => [['name' => 'X-Site-Secret', 'value' => 'secret-header']]]);
    $child = 'https://fixtures.test/bodyless-failed';
    $fake = (new FakeOutboundHttp)
        ->respondWith(crawlHttpRequest($check->site->url, ['X-Site-Secret' => ['secret-header']]), new FetchResult(200, '<a href="'.$child.'">Broken</a>', ['Content-Type' => ['text/html']]))
        ->respondWith(crawlHttpRequest($child, ['X-Site-Secret' => ['secret-header']]), new FetchResult(500, failure: new FetchFailure(FetchFailureKind::HttpStatus, 500)))
        ->respondWith(crawlHttpRequest($child, ['X-Site-Secret' => ['secret-header']], timeoutSeconds: 3 * config('heptapod.crawl.request_timeout_seconds')), new FetchResult(500, failure: new FetchFailure(FetchFailureKind::HttpStatus, 500)));
    app()->instance(OutboundHttp::class, $fake);
    $logs = [];
    Illuminate\Support\Facades\Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logs): void {
        $logs[] = [$event->message, $event->context];
    });
    expect(app(ClaimService::class)->runNow($check->id, RunOrigin::System))->not->toBeNull();
    $job = new RunCheck($check->id, $check->refresh()->claim_token, 300, 'checks-crawl');
    app()->call($job->handle(...));
    expect($check->refresh()->latest_run_result)->toBe(CheckResult::Failed)
        ->and(json_encode([DB::table('crawl_findings')->get(), CheckRun::query()->first()->error, $logs]))->not->toContain('secret-header')
        ->and($fake->requests[0]['request']->headers['X-Site-Secret'])->toBe(['secret-header'])
        ->and(CheckRun::query()->first()->error)->toBeNull()
        ->and(DB::table('crawl_findings')->where('crawled_url', $child)->value('status_code'))->toBe(500);
});

it('distinguishes secret query target edits without exposing its keyed cache identity', function (): void {
    $headerSecret = 'crawler-header-secret';
    $headers = [['name' => 'X-Site-Secret', 'value' => $headerSecret]];
    $firstUrl = 'https://fixtures.test/crawl-addon/page?token=first-secret';
    $secondUrl = 'https://fixtures.test/crawl-addon/page?token=second-secret';
    $check = crawlCheck(url: $firstUrl, config: ['respect_robots' => false, 'max_depth' => 0]);
    $check->site->update(['crawler_headers' => $headers]);
    $fake = (new FakeOutboundHttp)
        ->respondWith(crawlHttpRequest($firstUrl, ['X-Site-Secret' => [$headerSecret]]), new FetchResult(200, 'First public marker', ['Content-Type' => ['text/html']]))
        ->respondWith(crawlHttpRequest($secondUrl, ['X-Site-Secret' => [$headerSecret]]), new FetchResult(200, 'Second public marker', ['Content-Type' => ['text/html']]));
    app()->instance(OutboundHttp::class, $fake);
    recordCrawl(crawlContext($check, $headers));
    recordCrawl(crawlContext($check, $headers));
    expect($fake->requests)->toHaveCount(1);
    Bus::fake([RefreshSiteIcon::class]);
    $check->site->update(['url' => $secondUrl]);
    recordCrawl(crawlContext($check, $headers));
    expect($fake->requests)->toHaveCount(2);
    $fingerprints = DB::table('crawl_snapshots')->distinct()->pluck('target_fingerprint')->all();
    expect($fingerprints)->toHaveCount(2);
    $artifact = app(CrawlPersistence::class)->latestAccepted($check->site_id);
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $token = $owner->createToken('crawl-identity', ['*'])->plainTextToken;
    $response = $this->withToken($token)->getJson('/api/monitors/'.$check->site_id)->assertOk();
    $public = json_encode([$response->json(), $artifact->toArray(), Event::query()->get()], JSON_THROW_ON_ERROR);
    expect($public)->not->toContain($headerSecret);
    foreach ($fingerprints as $fingerprint) {
        expect($public)->not->toContain($fingerprint);
    }
    $stored = json_encode([DB::table('crawl_snapshots')->get(), DB::table('crawl_collections')->get()], JSON_THROW_ON_ERROR);
    expect($stored)->not->toContain('first-secret');
    expect($stored)->not->toContain('second-secret');
});

it('projects OpenGraph resources with the canonical API resource type', function (): void {
    $check = crawlCheck(config: ['respect_robots' => false, 'types' => ['og:image']]);
    $fake = (new FakeOutboundHttp)
        ->respondWith(crawlHttpRequest($check->site->url), new FetchResult(200, '<meta property="og:image" content="/crawl-addon/meta-missing">', ['Content-Type' => ['text/html']]))
        ->respondWith(crawlHttpRequest('https://fixtures.test/crawl-addon/meta-missing'), new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)));
    app()->instance(OutboundHttp::class, $fake);
    recordCrawl(crawlContext($check));
    expect(DB::table('crawl_findings')->where('status_code', 404)->value('type'))->toBe('og:image')
        ->and($fake->requests)->toHaveCount(2);
});

it('carries unobserved findings across page caps without recovery or rediscovery', function (CheckKey $key): void {
    $root = 'https://fixtures.test/limited';
    $page = 'https://fixtures.test/unobserved-a';
    $settings = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link']]);
    $check = $key === CheckKey::BrokenLinks ? $settings : Check::factory()->create(['site_id' => $settings->site_id, 'type' => $key]);
    $check->update(['failure_threshold' => 1]);
    $ids = null;
    foreach ([500, 1, 500] as $limit) {
        $settings->update(['config' => app(CheckRegistry::class)->get(CheckKey::BrokenLinks)->definition()->configSchema->validateConfig(['respect_robots' => false, 'types' => ['link'], 'max_pages' => $limit])]);
        DB::table('crawl_collections')->delete();
        DB::table('crawl_snapshots')->update(['collected_at' => now()->subDays(2)]);
        $fake = (new FakeOutboundHttp)->respondWith(crawlHttpRequest($root), new FetchResult(200, '<a href="'.$page.'">A</a>', ['Content-Type' => ['text/html']]));
        if ($limit > 1) {
            $fake->respondWith(crawlHttpRequest($page), $key === CheckKey::BrokenLinks
                ? new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404))
                : new FetchResult(200, '<img src="http://fixtures.test/image">', ['Content-Type' => ['text/html']]));
        }
        app()->instance(OutboundHttp::class, $fake);
        recordCrawl(crawlContext($check));
        expect($check->refresh()->latest_run_result)->toBe(CheckResult::Failed)
            ->and(DB::table('incidents')->where('check_id', $check->id)->whereNull('resolved_at')->count())->toBe(1);
        if ($limit === 1) {
            $user = User::factory()->create();
            $user->assignRole('Owner');
            config(['heptapod.features.ui_wiring' => true]);
            expect($check->refresh()->summary)->toBe($key->value.'.incomplete');
            $this->actingAs($user)->get('/sites/'.$check->site_id.'/checks/'.$check->id)->assertOk()->assertInertia(fn (Assert $page): Assert => $page
                ->where('detail.crawl_truncated', true)->where('detail.discovery_complete', false)->where('detail.page_cap', 1)->where('detail.observed_pages', 1));
        }
        $current = app(CrawlPersistence::class)->baseline($check->id)['finding_ids'];
        expect($current)->toHaveCount(1);
        if ($ids !== null) {
            expect($current)->toBe($ids);
        }
        $ids = $current;
        expect(Event::query()->where('type', $key === CheckKey::BrokenLinks ? 'broken_links.new_broken_found' : 'mixed_content.new_finding')->count())->toBe(0);
    }
})->with([CheckKey::BrokenLinks, CheckKey::MixedContent]);

it('updates observed URLs while retaining a failure Spatie drops after the page cap', function (): void {
    $check = crawlCheck(config: ['respect_robots' => false, 'types' => ['link']]);
    $root = $check->site->url;
    $a = 'https://fixtures.test/observed-a';
    $b = 'https://fixtures.test/dropped-b';
    foreach ([false, true, false] as $index => $limited) {
        $check->update(['config' => app(CheckRegistry::class)->get(CheckKey::BrokenLinks)->definition()->configSchema->validateConfig(['respect_robots' => false, 'types' => ['link'], 'max_pages' => $limited ? 2 : 500])]);
        DB::table('crawl_collections')->delete();
        $fake = (new FakeOutboundHttp)
            ->respondWith(crawlHttpRequest($root), new FetchResult(200, '<a href="'.$a.'">A</a><a href="'.$b.'">B</a>', ['Content-Type' => ['text/html']]))
            ->respondWith(crawlHttpRequest($a), $index === 0 ? new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)) : new FetchResult(200))
            ->respondWith(crawlHttpRequest($b), $limited ? new FetchResult(failure: new FetchFailure(FetchFailureKind::Timeout)) : new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)));
        app()->instance(OutboundHttp::class, $fake);
        recordCrawl(crawlContext($check));
        expect($check->refresh()->latest_run_result)->toBe(CheckResult::Failed)
            ->and(app(CrawlPersistence::class)->baseline($check->id)['finding_ids'])->toHaveCount($index === 0 ? 2 : 1)
            ->and(Event::query()->where('type', 'broken_links.new_broken_found')->count())->toBe(0);
        if ($limited) {
            $snapshot = DB::table('crawl_snapshots')->orderByDesc('run_id')->first();
            expect(json_decode($snapshot->observed_urls, true, flags: JSON_THROW_ON_ERROR))->not->toContain($b);
            expect(DB::table('crawl_findings')->where('snapshot_id', $snapshot->id)->where('crawled_url', $b)->value('status_code'))->toBe(404);
        }
    }
});

it('retains mixed findings and incidents when required HTML becomes unavailable', function (string $failure): void {
    $root = 'https://fixtures.test/mixed-observation';
    $child = 'https://fixtures.test/mixed-child';
    $settings = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link']]);
    $check = Check::factory()->create(['site_id' => $settings->site_id, 'type' => CheckKey::MixedContent, 'failure_threshold' => 1]);
    $ids = null;
    foreach ([false, true, false] as $unavailable) {
        DB::table('crawl_collections')->delete();
        DB::table('crawl_snapshots')->update(['collected_at' => now()->subDays(2)]);
        $fake = (new FakeOutboundHttp)->respondWith(crawlHttpRequest($root), $unavailable && $failure === 'root-status'
            ? new FetchResult(500, failure: new FetchFailure(FetchFailureKind::HttpStatus, 500))
            : new FetchResult(200, '<a href="'.$child.'">Child</a>', ['Content-Type' => ['text/html']]));
        if (! $unavailable || $failure !== 'root-status') {
            crawlEveryAttempt($fake, $child, $unavailable
                ? ($failure === 'child-timeout' ? new FetchResult(failure: new FetchFailure(FetchFailureKind::Timeout)) : new FetchResult(500, failure: new FetchFailure(FetchFailureKind::HttpStatus, 500)))
                : new FetchResult(200, '<img src="http://fixtures.test/mixed-image">', ['Content-Type' => ['text/html'], ...($failure === 'child-redirect-status' ? ['X-Guzzle-Redirect-History' => ['https://fixtures.test/mixed-final']] : [])]));
        }
        app()->instance(OutboundHttp::class, $fake);
        recordCrawl(crawlContext($check));
        $baseline = app(CrawlPersistence::class)->baseline($check->id);
        expect(json_encode($baseline['artifact']->toArray(), JSON_THROW_ON_ERROR))->not->toContain('source_url');
        $current = $baseline['finding_ids'];
        expect($check->refresh()->latest_run_result)->toBe($unavailable && $failure === 'root-status' ? CheckResult::Errored : CheckResult::Failed)
            ->and($current)->toHaveCount(1)
            ->and(DB::table('incidents')->where('check_id', $check->id)->whereNull('resolved_at')->count())->toBe(1)
            ->and(Event::query()->where('type', 'mixed_content.new_finding')->count())->toBe(0);
        if ($ids !== null) {
            expect($current)->toBe($ids);
        }
        $ids = $current;
        if ($unavailable && $failure !== 'root-status') {
            recordCrawl(crawlContext($check));
            expect(CheckRun::query()->where('check_id', $check->id)->orderByDesc('id')->first()->metrics['mixed_content'])->toBe(1);
        }
    }
})->with(['root-status', 'child-status', 'child-timeout', 'child-redirect-status']);

it('reports a root status error for both checks without inventing finding baselines', function (): void {
    $broken = crawlCheck(config: ['respect_robots' => false]);
    $mixed = Check::factory()->create(['site_id' => $broken->site_id, 'type' => CheckKey::MixedContent]);
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondWith(crawlHttpRequest($broken->site->url), new FetchResult(500, failure: new FetchFailure(FetchFailureKind::HttpStatus, 500))));
    recordCrawl(crawlContext($broken));
    recordCrawl(crawlContext($mixed));
    expect($broken->refresh()->latest_run_result)->toBe(CheckResult::Errored)
        ->and($broken->summary)->toBe('crawl.start_page_unreachable.http_status')
        ->and($broken->summary_params)->toBe(['status' => 500])
        ->and(json_decode(CheckRun::query()->where('check_id', $broken->id)->sole()->error, true, flags: JSON_THROW_ON_ERROR)['message'])->toBe('Crawl start page unavailable. Outbound HTTP failed: http_status (HTTP 500).')
        ->and($mixed->refresh()->latest_run_result)->toBe(CheckResult::Errored)
        ->and($mixed->summary)->toBe('crawl.start_page_unreachable.http_status')
        ->and($mixed->summary_params)->toBe(['status' => 500])
        ->and(CheckRun::query()->where('check_id', $mixed->id)->count())->toBe(1)
        ->and(app(CrawlPersistence::class)->baseline($mixed->id))->toBeNull()
        ->and(Event::query()->where('type', 'mixed_content.new_finding')->count())->toBe(0);
});

it('canonicalizes slashless roots without altering query tokens or accepting root timeouts', function (string $raw, string $canonical, bool $timeout): void {
    $this->travelTo(CarbonImmutable::createFromTimestamp(microtime(true), 'UTC'));
    Queue::fake();
    $check = crawlCheck(url: $raw, config: ['respect_robots' => false, 'max_depth' => 0]);
    $fake = (new FakeOutboundHttp)->respondWith(crawlHttpRequest($canonical), $timeout ? new FetchResult(failure: new FetchFailure(FetchFailureKind::Timeout)) : new FetchResult(200, 'Root public marker', ['Content-Type' => ['text/html']]));
    app()->instance(OutboundHttp::class, $fake);
    expect(app(ClaimService::class)->runNow($check->id, RunOrigin::System))->not->toBeNull();
    app()->call(new RunCheck($check->id, $check->refresh()->claim_token, 300, 'checks-crawl')->handle(...));
    expect($check->refresh()->latest_run_result)->toBe($timeout ? CheckResult::Errored : CheckResult::Succeeded)
        ->and($fake->requests)->toHaveCount(1)
        ->and($fake->requests[0]['request']->url)->toBe($canonical)
        ->and(DB::table('crawl_collections')->count())->toBe($timeout ? 0 : 1)
        ->and(DB::table('crawl_snapshots')->count())->toBe($timeout ? 0 : 1);
})->with([
    ['https://fixtures.test', 'https://fixtures.test/'],
    ['https://fixtures.test?token=query-secret', 'https://fixtures.test/?token=query-secret'],
])->with([false, true]);

it('checks public external status without inspecting it or spending the internal page budget', function (): void {
    $root = 'https://fixtures.test/external-scope';
    $a = 'https://fixtures.test/internal-a';
    $b = 'https://fixtures.test/internal-b';
    $external = 'https://external.fixtures.test/status-only';
    $port = 'https://fixtures.test:8443/status-only';
    $headers = [['name' => 'X-Site-Secret', 'value' => 'site-private-secret']];
    $sent = [];
    $responses = [
        $root => new Response(200, ['Content-Type' => 'text/html'], '<a href="'.$external.'">External</a><a href="'.$port.'">Port</a><a href="'.$a.'">Internal</a>'),
        $a => new Response(200, ['Content-Type' => 'text/html'], '<a href="'.$b.'">B</a>'),
        $b => new Response(200, ['Content-Type' => 'text/html'], '<p>Clean</p>'),
        $external => new Response(404),
        $port => new Response(200, ['Content-Type' => 'text/html'], '<img src="http://evil.test/image"><a href="https://fixtures.test/not-from-site">Nested</a>'),
    ];
    $transport = crawlMockTransport(array_values($responses), $sent);
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link'], 'max_pages' => 3]);
    $mixed = Check::factory()->create(['site_id' => $check->site_id, 'type' => CheckKey::MixedContent]);
    $context = crawlContext($check, $headers);
    $mixedContext = crawlContext($mixed, $headers);
    ClosedGuardedHttp::run(['fixtures.test' => [['8.8.8.8']], 'external.fixtures.test' => [['1.1.1.1']]], $transport, function () use ($check, $context, $mixed, $mixedContext, $b, $external, &$sent, $transport): void {
        recordCrawl($context);
        expect($check->refresh()->latest_run_result)->toBe(CheckResult::Warning)
            ->and(collectedLinks($check)->firstWhere('crawled_url', $b)->status_code)->toBe(200)
            ->and(DB::table('crawl_findings')->where('crawled_url', $external)->value('status_code'))->toBe(404)
            ->and(collectedLinks($check)->firstWhere('crawled_url', 'https://fixtures.test/not-from-site'))->toBeNull();
        recordCrawl($mixedContext);
        expect($mixed->refresh()->latest_run_result)->toBe(CheckResult::Succeeded)
            ->and($sent)->toHaveCount(5)
            ->and($transport->count())->toBe(0);
        foreach (array_slice($sent, 3) as $request) {
            expect($request->hasHeader('X-Site-Secret'))->toBeFalse()
                ->and($request->getHeaderLine('Accept'))->toBe('text/html,application/xhtml+xml;q=0.9,*/*;q=0.8');
        }
    });
});

it('strips site headers on a guarded public redirect without crawling the external response', function (): void {
    $root = 'https://fixtures.test/public-redirect-root';
    $hop = 'https://fixtures.test/public-redirect-child';
    $target = 'https://external.fixtures.test/header-check';
    $sent = [];
    $responses = [
        $root => new Response(200, ['Content-Type' => 'text/html'], '<a href="'.$hop.'">Redirect</a>'),
        $hop => new Response(302, ['Location' => $target]),
        $target => new Response(200, ['Content-Type' => 'text/html'], '<a href="https://fixtures.test/from-external">Do not follow</a><img src="http://evil.test/image">'),
    ];
    $transport = crawlMockTransport(array_values($responses), $sent);
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link']]);
    $context = crawlContext($check, [['name' => 'X-Crawler-Secret', 'value' => 'private-token']]);
    ClosedGuardedHttp::run(['fixtures.test' => [['8.8.8.8']], 'external.fixtures.test' => [['1.1.1.1']]], $transport, function () use ($check, $context, $root, $hop, $target, &$sent, $transport): void {
        recordCrawl($context);
        expect($check->refresh()->latest_run_result)->toBe(CheckResult::Succeeded)
            ->and(collectedLinks($check)->firstWhere('crawled_url', $hop)->status_code)->toBe(200)
            ->and(array_map(static fn (RequestInterface $request): string => (string) $request->getUri(), $sent))->toBe([$root, $hop, $target])
            ->and($sent[0]->getHeaderLine('X-Crawler-Secret'))->toBe('private-token')
            ->and($sent[2]->hasHeader('X-Crawler-Secret'))->toBeFalse()
            ->and(DB::table('mixed_content_findings')->count())->toBe(0)
            ->and($transport->count())->toBe(0);
    });
});

it('retains unchecked external findings when the status check bound is reached', function (): void {
    $root = 'https://fixtures.test/external-bound';
    $a = 'https://external.fixtures.test/a';
    $b = 'https://external.fixtures.test/b';
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link']]);
    foreach ([5000, 1, 5000] as $limit) {
        config(['heptapod.crawl.max_status_urls' => $limit]);
        DB::table('crawl_collections')->delete();
        $fake = (new FakeOutboundHttp)->respondWith(crawlHttpRequest($root), new FetchResult(200, '<a href="'.$a.'">A</a><a href="'.$b.'">B</a>', ['Content-Type' => ['text/html']]));
        foreach (array_slice([$a, $b], 0, $limit) as $url) {
            $fake->respondWith(crawlHttpRequest($url), $url === $a ? new FetchResult(200) : new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)));
        }
        app()->instance(OutboundHttp::class, $fake);
        recordCrawl(crawlContext($check));
        expect($check->refresh()->latest_run_result)->toBe(CheckResult::Warning)
            ->and(app(CrawlPersistence::class)->baseline($check->id)['finding_ids'])->toHaveCount(1)
            ->and($fake->requests)->toHaveCount($limit === 1 ? 2 : 3)
            ->and(Event::query()->where('type', 'broken_links.new_broken_found')->count())->toBe(0);
    }
});

it('keeps partial findings and prior broken links without change events when crawl time runs out', function (): void {
    $root = 'https://fixtures.test/time-budget';
    $old = 'https://fixtures.test/old-broken';
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link']]);
    $check->update(['failure_threshold' => 1]);
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)
        ->respondWith(crawlHttpRequest($root), new FetchResult(200, '<a href="'.$old.'">Old</a>', ['Content-Type' => ['text/html']]))
        ->respondWith(crawlHttpRequest($old), new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404))));
    recordCrawl(crawlContext($check));
    $priorIds = app(CrawlPersistence::class)->baseline($check->id)['finding_ids'];
    DB::table('crawl_collections')->delete();
    $context = crawlContext($check);
    $fake = (new FakeOutboundHttp)->respondUsing(function (FetchRequest $request) use ($root, $old, $context): FetchResult {
        if ($request->url === $old) {
            CarbonImmutable::setTestNow($context->deadline->addSecond());

            return new FetchResult(200);
        }
        expect($request->url)->toBe($root);

        return new FetchResult(200, '<a href="http://exa mple/new">New invalid</a><a href="'.$old.'">Recovered</a>', ['Content-Type' => ['text/html']]);
    });
    app()->instance(OutboundHttp::class, $fake);
    try {
        recordCrawl($context);
        $baseline = app(CrawlPersistence::class)->baseline($check->id);
        expect($check->refresh()->latest_run_result)->toBe(CheckResult::Failed)
            ->and($check->summary)->toBe('broken_links.incomplete_time_limit')
            ->and($baseline['artifact']->time_limit_reached)->toBeTrue()
            ->and($baseline['artifact']->discovery_complete)->toBeFalse()
            ->and($baseline['finding_ids'])->toContain(...$priorIds)
            ->and(DB::table('crawl_findings')->where('snapshot_id', DB::table('crawl_snapshots')->where('run_id', $context->runId)->value('id'))->where('error_message', 'invalid URL')->count())->toBe(1)
            ->and(DB::table('crawl_findings')->where('snapshot_id', DB::table('crawl_snapshots')->where('run_id', $context->runId)->value('id'))->where('crawled_url', $old)->pluck('status_code')->all())->toBe([404])
            ->and(collectedLinks($check)->firstWhere('crawled_url', $old)->status_code)->toBe(200)
            ->and(CheckRun::query()->where('check_id', $check->id)->orderByDesc('id')->first()->evidence['time_limit_reached'])->toBeTrue()
            ->and(DB::table('incidents')->where('check_id', $check->id)->whereNull('resolved_at')->count())->toBe(1)
            ->and(Event::query()->whereIn('type', ['incident.resolved', 'broken_links.new_broken_found'])->count())->toBe(0)
            ->and($fake->requests)->toHaveCount(2);
    } finally {
        CarbonImmutable::setTestNow();
    }
});

it('records an incomplete mixed-content observation when the deadline expires before the start', function (): void {
    $settings = crawlCheck(url: 'https://fixtures.test/time-budget', config: ['respect_robots' => false]);
    $check = Check::factory()->create(['site_id' => $settings->site_id, 'type' => CheckKey::MixedContent]);
    $context = crawlContext($check);
    app()->instance(OutboundHttp::class, $fake = new FakeOutboundHttp);
    CarbonImmutable::setTestNow($context->deadline->addSecond());
    try {
        recordCrawl($context);
        expect($check->refresh()->latest_run_result)->toBe(CheckResult::Pending)
            ->and(CheckRun::query()->where('check_id', $check->id)->sole()->result)->toBe(RunResult::Succeeded)
            ->and(CheckRun::query()->where('check_id', $check->id)->sole()->evidence['verified_nothing'])->toBeTrue()
            ->and($check->summary)->toBe('mixed_content.incomplete_time_limit')
            ->and(app(CrawlPersistence::class)->baseline($check->id)['artifact']->time_limit_reached)->toBeTrue()
            ->and(CheckRun::query()->where('check_id', $check->id)->sole()->evidence['time_limit_reached'])->toBeTrue()
            ->and($fake->requests)->toBe([]);
    } finally {
        CarbonImmutable::setTestNow();
    }
});

it('reports the time limit, not the exclusion, when Always crawl forces an excluded start URL', function (): void {
    $settings = crawlCheck(url: 'https://fixtures.test/time-budget', config: ['respect_robots' => false, 'exclude_patterns' => ['*'], 'force_crawl_urls' => ['https://fixtures.test/time-budget']]);
    $check = Check::factory()->create(['site_id' => $settings->site_id, 'type' => CheckKey::MixedContent]);
    $context = crawlContext($check);
    app()->instance(OutboundHttp::class, $fake = new FakeOutboundHttp);
    CarbonImmutable::setTestNow($context->deadline->addSecond());
    try {
        recordCrawl($context);
        expect($check->refresh()->summary)->toBe('mixed_content.incomplete_time_limit')
            ->and(app(CrawlPersistence::class)->baseline($check->id)['artifact']->not_crawlable_reason)->toBeNull()
            ->and($fake->requests)->toBe([]);
    } finally {
        CarbonImmutable::setTestNow();
    }
});

it('retains confirmed external findings when the deadline expires during a status check', function (): void {
    $root = 'https://fixtures.test/external-deadline';
    $external = 'https://external.fixtures.test/slow-broken';
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link']]);
    foreach ([false, true, false] as $expired) {
        $this->travelTo(CarbonImmutable::parse('2026-10-28T12:00:00Z'));
        DB::table('crawl_collections')->delete();
        $claimed = crawlContext($check);
        $context = $expired ? new CheckContext($claimed->siteId, $claimed->checkId, $claimed->runId, $claimed->claimToken, $claimed->url,
            // The root fetch, parse and collection locks must finish before this deadline; 2 s leaves a wide margin on a loaded CI shard.
            $claimed->startedAt, CarbonImmutable::createFromTimestamp(microtime(true) + 2.0, 'UTC'),
            $claimed->config, $claimed->crawlerHeaders, $claimed->previousResult) : $claimed;
        $fake = (new FakeOutboundHttp)->respondUsing(function (FetchRequest $request) use ($root, $external, $expired, $context): FetchResult {
            if ($request->url === $root) {
                return new FetchResult(200, '<a href="'.$external.'">External</a>', ['Content-Type' => ['text/html']]);
            }
            expect($request->url)->toBe($external);
            if ($expired) {
                $waitUntil = $context->deadline->getTimestampMs() / 1000 + 0.5;
                $waitCap = microtime(true) + 5;
                while (microtime(true) < $waitUntil) {
                    if (microtime(true) >= $waitCap) {
                        throw new RuntimeException('Deadline condition was not reached within five seconds.');
                    }
                    usleep(10_000);
                }

                return new FetchResult(failure: new FetchFailure(FetchFailureKind::Timeout));
            }

            return new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404));
        });
        app()->instance(OutboundHttp::class, $fake);
        recordCrawl($context);
        $baseline = app(CrawlPersistence::class)->baseline($check->id);
        $run = CheckRun::query()->where('check_id', $check->id)->latest('id')->first();
        expect($check->refresh()->latest_run_result)->toBe(CheckResult::Warning)
            ->and($baseline['finding_ids'])->toBe([hash('sha256', $external)])
            ->and($run->evidence['time_limit_reached'])->toBe($expired)
            ->and($run->summary)->toBe($expired ? 'broken_links.incomplete_time_limit' : 'broken_links.warning')
            ->and(Event::query()->where('type', 'broken_links.new_broken_found')->count())->toBe(0)
            ->and($fake->requests)->toHaveCount(2);
        if ($expired) {
            $finding = DB::table('crawl_findings')->where('snapshot_id', DB::table('crawl_snapshots')->where('run_id', $run->id)->value('id'))->where('crawled_url', $external)->sole();
            expect($finding->status_code)->toBe(404)
                ->and($finding->error_message)->toBe('request_failed')
                ->and($finding->current_error_message)->toBeNull()
                ->and($finding->carried_forward)->toBeTrue();
        }
    }
});

it('matches supported rel tokens across HTML whitespace without substring matches', function (string $rel, int $expected): void {
    $settings = crawlCheck(config: ['respect_robots' => false, 'types' => ['link']]);
    $check = Check::factory()->create(['site_id' => $settings->site_id, 'type' => CheckKey::MixedContent]);
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondWith(crawlHttpRequest($check->site->url), new FetchResult(200, '<link rel="'.$rel.'" href="http://fixtures.test/style.css">', ['Content-Type' => ['text/html']])));
    recordCrawl(crawlContext($check));
    expect(DB::table('mixed_content_findings')->count())->toBe($expected)
        ->and($check->refresh()->latest_run_result)->toBe($expected > 0 ? CheckResult::Failed : CheckResult::Succeeded);
})->with([
    ['alternate StyleSheet', 1],
    ["other\tpreload\r\nnext", 1],
    'form-feed whitespace' => ["modulepreload\x0Calternate", 1],
    ['alternate icon', 1],
    ['notstylesheet notpreload', 0],
]);

it('carries child broken findings through an unavailable root without rediscovery', function (): void {
    $check = crawlCheck(config: ['respect_robots' => false, 'types' => ['link']]);
    $root = $check->site->url;
    $child = 'https://fixtures.test/root-unavailable-child';
    foreach ([200, 500, 200] as $status) {
        DB::table('crawl_collections')->delete();
        $fake = (new FakeOutboundHttp)->respondWith(crawlHttpRequest($root), $status === 500
            ? new FetchResult(500, failure: new FetchFailure(FetchFailureKind::HttpStatus, 500))
            : new FetchResult(200, '<a href="'.$child.'">Child</a>', ['Content-Type' => ['text/html']]));
        if ($status === 200) {
            $fake->respondWith(crawlHttpRequest($child), new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)));
        }
        app()->instance(OutboundHttp::class, $fake);
        recordCrawl(crawlContext($check));
        expect($check->refresh()->latest_run_result)->toBe($status === 500 ? CheckResult::Errored : CheckResult::Failed)
            ->and(app(CrawlPersistence::class)->baseline($check->id)['finding_ids'])->toHaveCount(1)
            ->and(DB::table('incidents')->where('check_id', $check->id)->whereNull('resolved_at')->count())->toBe(1);
    }
    expect(Event::query()->where('type', 'broken_links.new_broken_found')->count())->toBe(0);
});

it('keeps external status checks on noindex follow pages at their traversal depth', function (): void {
    $root = 'https://fixtures.test/noindex-root';
    $child = 'https://fixtures.test/noindex-child';
    $external = 'https://external.fixtures.test/noindex-broken';
    $check = crawlCheck(url: $root, config: ['respect_robots' => true, 'types' => ['link'], 'max_depth' => 2]);
    $ids = null;
    foreach ([false, true, false] as $noindex) {
        DB::table('crawl_collections')->delete();
        $fake = (new FakeOutboundHttp)
            ->respondWith(crawlHttpRequest('https://fixtures.test/robots.txt'), new FetchResult(404))
            ->respondWith(crawlHttpRequest($root), new FetchResult(200, '<a href="'.$child.'">Child</a>', ['Content-Type' => ['text/html']]))
            ->respondWith(crawlHttpRequest($child), new FetchResult(200, ($noindex ? '<meta name="robots" content="noindex,follow">' : '').'<a href="'.$external.'">External</a>', ['Content-Type' => ['text/html']]))
            ->respondWith(crawlHttpRequest($external), new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)));
        app()->instance(OutboundHttp::class, $fake);
        recordCrawl(crawlContext($check));
        $current = app(CrawlPersistence::class)->baseline($check->id)['finding_ids'];
        expect($check->refresh()->latest_run_result)->toBe(CheckResult::Warning)
            ->and($current)->toHaveCount(1)
            ->and($fake->requests)->toHaveCount(4)
            ->and(Event::query()->where('type', 'broken_links.new_broken_found')->count())->toBe(0);
        if ($ids !== null) {
            expect($current)->toBe($ids);
        }
        $ids = $current;
    }
});

it('normalizes accepted findings under current secrets before carry and comparison', function (CheckKey $key, string $state): void {
    $root = 'https://fixtures.test/current-secret';
    $child = 'https://fixtures.test/second-secret-child';
    $settings = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link'], 'max_pages' => 2]);
    $check = $key === CheckKey::BrokenLinks ? $settings : Check::factory()->create(['site_id' => $settings->site_id, 'type' => $key]);
    foreach ([false, true] as $changed) {
        DB::table('crawl_collections')->delete();
        DB::table('crawl_snapshots')->update(['collected_at' => now()->subDays(2)]);
        $headers = $changed ? ['X-Crawl-Secret' => ['second-secret']] : [];
        $limit = $changed && $state === 'unobserved' ? 1 : 2;
        $settings->update(['config' => app(CheckRegistry::class)->get(CheckKey::BrokenLinks)->definition()->configSchema->validateConfig(['respect_robots' => false, 'types' => ['link'], 'max_pages' => $limit])]);
        $fake = (new FakeOutboundHttp)->respondWith(crawlHttpRequest($root, $headers), new FetchResult(200, '<a href="'.$child.'">Child</a>', ['Content-Type' => ['text/html']]));
        if ($limit > 1) {
            $recovered = $changed && $state === 'recovered';
            $fake->respondWith(crawlHttpRequest($child, $headers), $key === CheckKey::BrokenLinks
                ? ($recovered ? new FetchResult(200) : new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)))
                : new FetchResult(200, $recovered ? 'Public' : '<img src="http://fixtures.test/second-secret-image">', ['Content-Type' => ['text/html']]));
        }
        app()->instance(OutboundHttp::class, $fake);
        recordCrawl(crawlContext($check, $changed ? [['name' => 'X-Crawl-Secret', 'value' => 'second-secret']] : []));
    }
    $baseline = app(CrawlPersistence::class)->baseline($check->id);
    expect($check->refresh()->latest_run_result)->toBe($state === 'recovered' ? CheckResult::Succeeded : CheckResult::Failed)
        ->and(json_encode($baseline['artifact']->privateStorage(), JSON_THROW_ON_ERROR))->not->toContain('second-secret')
        ->and($baseline['finding_ids'])->toHaveCount($state === 'recovered' ? 0 : 1)
        ->and(Event::query()->whereIn('type', ['broken_links.new_broken_found', 'mixed_content.new_finding'])->count())->toBe(0);
})->with([CheckKey::BrokenLinks, CheckKey::MixedContent])->with(['recovered', 'unchanged', 'unobserved']);

it('prunes out of scope findings when discovery is complete or their source page was read again', function (CheckKey $key, string $phase): void {
    $root = 'https://fixtures.test/scope-root';
    $old = 'https://fixtures.test/old-scope';
    $stable = 'https://fixtures.test/stable-scope';
    $settings = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link']]);
    $check = $key === CheckKey::BrokenLinks ? $settings : Check::factory()->create(['site_id' => $settings->site_id, 'type' => $key]);
    foreach ([false, true] as $changed) {
        DB::table('crawl_collections')->delete();
        DB::table('crawl_snapshots')->update(['collected_at' => now()->subDays(2)]);
        $limit = $changed && $phase === 'complete-cap' ? 2 : 500;
        $settings->update(['config' => app(CheckRegistry::class)->get(CheckKey::BrokenLinks)->definition()->configSchema->validateConfig(['respect_robots' => false, 'types' => ['link'], 'max_pages' => $limit])]);
        $fake = (new FakeOutboundHttp)->respondWith(crawlHttpRequest($root), $changed && $phase === 'root-unavailable'
            ? new FetchResult(500, failure: new FetchFailure(FetchFailureKind::HttpStatus, 500))
            : new FetchResult(200, '<a href="'.$stable.'">Stable</a>'.($changed ? '<a href="https://fixtures.test/new-scope">New</a>' : '<a href="'.$old.'">Old</a>'), ['Content-Type' => ['text/html']]));
        if (! $changed || $phase !== 'root-unavailable') {
            foreach ($changed ? [$stable] : [$stable, $old] as $url) {
                crawlEveryAttempt($fake, $url, $changed && $phase === 'timeout'
                    ? new FetchResult(failure: new FetchFailure(FetchFailureKind::Timeout))
                    : ($key === CheckKey::BrokenLinks ? ($changed && str_starts_with($phase, 'complete') ? new FetchResult(200) : new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404))) : new FetchResult(200, '<img src="http://fixtures.test/scope-image">', ['Content-Type' => ['text/html']])));
            }
            if ($changed && $phase !== 'complete-cap') {
                $fake->respondWith(crawlHttpRequest('https://fixtures.test/new-scope'), new FetchResult(200));
            }
        }
        app()->instance(OutboundHttp::class, $fake);
        recordCrawl(crawlContext($check));
    }
    $baseline = app(CrawlPersistence::class)->baseline($check->id);
    $values = $key === CheckKey::BrokenLinks ? array_column($baseline['artifact']->urls, 'crawled_url') : array_column($baseline['artifact']->mixed_content, 'source_url');
    // The old link's source page, the root, was read again without it; the old mixed-content page itself was not read.
    $pruned = $phase === 'complete' || ($key === CheckKey::BrokenLinks && $phase !== 'root-unavailable');
    if ($pruned) {
        expect($values)->not->toContain($old);
    } else {
        expect($values)->toContain($old);
    }
    expect($check->refresh()->latest_run_result)->toBe($phase === 'root-unavailable' ? CheckResult::Errored : ($key === CheckKey::BrokenLinks && $phase === 'complete' ? CheckResult::Succeeded : CheckResult::Failed))
        ->and(Event::query()->whereIn('type', ['broken_links.new_broken_found', 'mixed_content.new_finding'])->count())->toBe(0);
})->with([CheckKey::BrokenLinks, CheckKey::MixedContent])->with(['complete', 'complete-cap', 'timeout', 'root-unavailable']);

it('carries a previous broken link only while this crawl has not read its source page again', function (array $first, array $second, ?array $expected): void {
    $url = static fn (string $path): string => 'https://fixtures.test/'.$path;
    $html = static fn (array $paths): string => implode('', array_map(static fn (string $path): string => '<a href="'.$url($path).'">Link</a>', $paths));
    $check = crawlCheck(url: $url('carry-root'), config: ['respect_robots' => true, 'types' => ['link']]);
    $check->update(['failure_threshold' => 1]);
    foreach ([$first, $second] as $run => $pages) {
        DB::table('crawl_collections')->delete();
        // The nofollow page leaves discovery incomplete in every run without making the crawl incomplete.
        $pages['carry-root'][] = 'carry-nofollow';
        app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(static fn (FetchRequest $request): FetchResult => match ($request->url) {
            $url('robots.txt') => new FetchResult(404),
            $url('carry-nofollow') => new FetchResult(200, '<meta name="robots" content="nofollow">', ['Content-Type' => ['text/html']]),
            $url('carry-broken') => new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)),
            default => new FetchResult(200, $html($pages[substr($request->url, strlen($url('')))] ?? throw new LogicException('Unexpected request '.$request->url)), ['Content-Type' => ['text/html']]),
        }));
        recordCrawl(crawlContext($check));
        $artifact = app(CrawlPersistence::class)->baseline($check->id)['artifact'];
        $finding = DB::table('crawl_findings')->where('snapshot_id', DB::table('crawl_snapshots')->where('check_id', $check->id)->orderByDesc('run_id')->value('id'))->where('crawled_url', $url('carry-broken'))->first(['found_on_url', 'carried_forward']);
        expect($artifact->discovery_complete)->toBeFalse()
            ->and($artifact->truncated)->toBeFalse();
        if ($run === 0) {
            // A link on several pages is one finding with the first page that linked it.
            expect($finding->found_on_url)->toBe(SecretRedactor::redact($url(array_key_first(array_filter($first, static fn (array $links): bool => in_array('carry-broken', $links, true)))), []))
                ->and(DB::table('incidents')->where('check_id', $check->id)->whereNull('resolved_at')->count())->toBe(1);
        }
    }
    expect($finding === null ? null : [$finding->found_on_url, $finding->carried_forward])->toBe($expected === null ? null : [$url($expected[0]), $expected[1]])
        ->and($check->refresh()->latest_run_result)->toBe($expected === null ? CheckResult::Succeeded : CheckResult::Failed)
        ->and(DB::table('incidents')->where('check_id', $check->id)->whereNull('resolved_at')->count())->toBe($expected === null ? 0 : 1)
        ->and(Event::query()->where('type', 'incident.resolved')->count())->toBe($expected === null ? 1 : 0)
        ->and(Event::query()->where('type', 'broken_links.new_broken_found')->count())->toBe(0);
})->with([
    'link removed from the read source page' => [['carry-root' => ['carry-broken']], ['carry-root' => []], null],
    'source page not read again' => [['carry-root' => ['carry-source'], 'carry-source' => ['carry-broken']], ['carry-root' => []], ['carry-source', true]],
    'still linked from another read page' => [['carry-root' => ['carry-broken', 'carry-source'], 'carry-source' => ['carry-broken']], ['carry-root' => ['carry-source'], 'carry-source' => ['carry-broken']], ['carry-source', false]],
    // Known gap: only the first linking page is recorded, so another linking page that this crawl did not read cannot keep the finding.
    'other linking page not read again' => [['carry-root' => ['carry-broken', 'carry-source'], 'carry-source' => ['carry-broken']], ['carry-root' => []], null],
    // Both source URLs are stored as ?token=[redacted], so reading the second one proves nothing about the first.
    'only another page with the same redacted URL read' => [['carry-root' => ['carry-source?token=first'], 'carry-source?token=first' => ['carry-broken']], ['carry-root' => ['carry-source?token=second'], 'carry-source?token=second' => []], ['carry-source?token=[redacted]', true]],
]);

it('matches a redirected source page with the pages this crawl read', function (string $final, bool $carried): void {
    $root = 'https://fixtures.test/redirect-root';
    $child = 'https://fixtures.test/redirect-child';
    $nofollow = 'https://fixtures.test/redirect-nofollow';
    $broken = 'https://fixtures.test/redirect-broken';
    $check = crawlCheck(url: $root, config: ['respect_robots' => true, 'types' => ['link']]);
    $check->update(['failure_threshold' => 1]);
    $html = ['Content-Type' => ['text/html']];
    foreach ([0, 1] as $run) {
        DB::table('crawl_collections')->delete();
        // Run 2 reads the redirect target again: the long one has become nofollow, the slashless one is linked with its slash.
        app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(static fn (FetchRequest $request): FetchResult => match ($request->url) {
            'https://fixtures.test/robots.txt' => new FetchResult(404),
            $root => new FetchResult(200, '<a href="'.$nofollow.'">Nofollow</a><a href="'.($run === 1 && ! $carried ? 'https://fixtures.test/' : $child).'">Child</a>', $html),
            $nofollow => new FetchResult(200, '<meta name="robots" content="nofollow">', $html),
            $child => new FetchResult(200, ($run === 1 ? '<meta name="robots" content="nofollow">' : '').'<a href="'.$broken.'">Broken</a>', [...$html, 'X-Guzzle-Redirect-History' => [$final]]),
            'https://fixtures.test/' => new FetchResult(200, 'Fixed', $html),
            $broken => new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)),
            default => throw new LogicException('Unexpected request '.$request->url),
        }));
        recordCrawl(crawlContext($check));
        $finding = DB::table('crawl_findings')->where('snapshot_id', DB::table('crawl_snapshots')->where('check_id', $check->id)->orderByDesc('run_id')->value('id'))->where('crawled_url', $broken)->first(['found_on_url', 'carried_forward']);
        if ($run === 0) {
            expect($finding->found_on_url)->toBe(BrowserUrl::boundedEvidenceUrl($final));
        }
    }
    expect(app(CrawlPersistence::class)->baseline($check->id)['artifact']->discovery_complete)->toBeFalse()
        ->and($finding?->carried_forward)->toBe($carried ? true : null)
        ->and(DB::table('incidents')->where('check_id', $check->id)->whereNull('resolved_at')->count())->toBe($carried ? 1 : 0);
})->with([
    'long target now nofollow' => ['https://fixtures.test/redirect-final?'.str_repeat('a', CrawlPersistence::MAX_URL_BYTES), true],
    'slashless target read again with its slash' => ['https://fixtures.test', false],
]);

it('resolves a findings incident when the only incompleteness is rate-limited external links without a confirmed failure', function (array $first, array $second, bool $resolves): void {
    $url = static fn (string $name): string => $name === 'external' ? 'https://external.fixtures.test/rl-external' : 'https://fixtures.test/rl-'.$name;
    $check = crawlCheck(url: $url('root'), config: ['respect_robots' => false, 'types' => ['link']]);
    $check->update(['failure_threshold' => 1]);
    foreach ([$first, $second] as $run => $links) {
        DB::table('crawl_collections')->delete();
        app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(static fn (FetchRequest $request): FetchResult => match ($request->url) {
            $url('root') => new FetchResult(200, implode('', array_map(static fn (string $name): string => '<a href="'.$url($name).'">Link</a>', $links)), ['Content-Type' => ['text/html']]),
            $url('fixed') => new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)),
            $url('external') => $run === 0 ? new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)) : new FetchResult(429),
            $url('page') => new FetchResult(429),
            default => throw new LogicException('Unexpected request '.$request->url),
        }));
        recordCrawl(crawlContext($check));
        if ($run === 0) {
            expect(DB::table('incidents')->where('check_id', $check->id)->whereNull('resolved_at')->count())->toBe(1);
        }
    }
    $run = CheckRun::query()->where('check_id', $check->id)->latest('id')->first();
    expect($run->summary)->toBe('broken_links.incomplete_rate_limited_urls')
        ->and($run->evidence['crawl_truncated'])->toBeTrue()
        ->and(DB::table('incidents')->where('check_id', $check->id)->whereNull('resolved_at')->count())->toBe($resolves ? 0 : 1)
        ->and(Event::query()->where('type', 'incident.resolved')->count())->toBe($resolves ? 1 : 0);
})->with([
    'fixed link and rate-limited external link' => [['fixed'], ['external'], true],
    'confirmed broken external link now rate-limited' => [['fixed', 'external'], ['external'], false],
    'rate-limited internal page' => [['fixed'], ['page'], false],
]);

it('keeps an open finding baseline and incident when discovery exceeds the comparison limit', function (CheckKey $key, bool $external): void {
    $root = 'https://fixtures.test/overflow-root';
    $child = $external ? 'https://external.fixtures.test/overflow-old' : 'https://fixtures.test/overflow-old';
    $request = crawlHttpRequest($child);
    $settings = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link']]);
    $check = $key === CheckKey::BrokenLinks ? $settings : Check::factory()->create(['site_id' => $settings->site_id, 'type' => $key, 'failure_threshold' => 1]);
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)
        ->respondWith(crawlHttpRequest($root), new FetchResult(200, '<a href="'.$child.'">Old</a>', ['Content-Type' => ['text/html']]))
        ->respondWith($request, $key === CheckKey::BrokenLinks ? new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)) : new FetchResult(200, '<img src="http://fixtures.test/overflow-image">', ['Content-Type' => ['text/html']])));
    recordCrawl(crawlContext($check));
    $baseline = app(CrawlPersistence::class)->baseline($check->id);
    $events = Event::query()->count();
    $settings->update(['config' => app(CheckRegistry::class)->get(CheckKey::BrokenLinks)->definition()->configSchema->validateConfig(['respect_robots' => false, 'types' => ['link'], 'max_pages' => 1])]);
    DB::table('crawl_collections')->delete();
    DB::table('crawl_snapshots')->update(['collected_at' => now()->subDays(2)]);
    $body = implode('', array_map(static fn (int $index): string => '<a href="/overflow-new-'.$index.'">New</a>', range(1, 25000)));
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondWith(crawlHttpRequest($root), new FetchResult(200, $body, ['Content-Type' => ['text/html']])));
    recordCrawl(crawlContext($check));
    expect($check->refresh()->latest_run_result)->toBe($external ? CheckResult::Warning : CheckResult::Failed)
        ->and($check->summary)->toBe($key->value.'.comparison_limit')
        ->and(CheckRun::query()->where('check_id', $check->id)->orderByDesc('id')->first()->evidence['comparison_limit_reached'])->toBeTrue()
        ->and(app(CrawlPersistence::class)->baseline($check->id)['run_id'])->toBe($baseline['run_id'])
        ->and(app(CrawlPersistence::class)->baseline($check->id)['finding_ids'])->toBe($baseline['finding_ids'])
        ->and(Event::query()->count())->toBe($events)
        ->and(DB::table('incidents')->where('check_id', $check->id)->whereNull('resolved_at')->count())->toBe($external ? 0 : 1)
        ->and(CheckRun::query()->where('check_id', $check->id)->orderByDesc('id')->first()->metrics[$key === CheckKey::BrokenLinks ? 'broken_internal' : 'mixed_content'])->toBe(0);
    foreach (['en', 'de'] as $locale) {
        expect(__($check->summary, ['limit' => 25000], $locale))->not->toBe($check->summary);
    }
})->with([[CheckKey::BrokenLinks, false], [CheckKey::BrokenLinks, true], [CheckKey::MixedContent, false]]);

it('preserves original row indexes when validating batched findings', function (): void {
    $check = crawlCheck(config: ['respect_robots' => false, 'max_depth' => 0]);
    recordCrawl(crawlContext($check));
    $artifact = app(CrawlPersistence::class)->baseline($check->id)['artifact'];
    $rows = [...$artifact->privateStorage(), 'evaluated_finding_ids' => array_fill(0, 1001, str_repeat('a', 64))];
    $rows['evaluated_finding_ids'][1000] = 'invalid';
    $context = crawlContext($check);
    try {
        app(CrawlPersistence::class)->stage($context, 'artifact', [$rows]);
        $this->fail('The invalid later row must be rejected.');
    } catch (ValidationException $exception) {
        expect(array_keys($exception->errors()))->toBe(['evaluated_finding_ids.1000']);
    }
    expect(DB::table('crawl_snapshots')->where('run_id', $context->runId)->exists())->toBeFalse();
});

it('keeps the baseline when carried rows exceed the comparison ceiling', function (CheckKey $key): void {
    $root = 'https://fixtures.test/carried-overflow';
    $child = 'https://fixtures.test/carried-old';
    $settings = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link']]);
    $check = $key === CheckKey::BrokenLinks ? $settings : Check::factory()->create(['site_id' => $settings->site_id, 'type' => $key, 'failure_threshold' => 1]);
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)
        ->respondWith(crawlHttpRequest($root), new FetchResult(200, '<a href="'.$child.'">Old</a>', ['Content-Type' => ['text/html']]))
        ->respondWith(crawlHttpRequest($child), $key === CheckKey::BrokenLinks ? new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)) : new FetchResult(200, '<img src="http://fixtures.test/carried-image">', ['Content-Type' => ['text/html']])));
    recordCrawl(crawlContext($check));
    $artifact = app(CrawlPersistence::class)->baseline($check->id)['artifact'];
    $rows = $artifact->privateStorage();
    unset($artifact);
    $memoryBefore = memory_get_usage(true);
    memory_reset_peak_usage();
    if ($key === CheckKey::BrokenLinks) {
        // Rows are carried only while their source page is not read again.
        $rows['urls'][0] = $sample = [...$rows['urls'][0], 'found_on_url' => 'https://fixtures.test/carried-unread', 'relative_found_on_url' => '/carried-unread'];
        $ids = [hash('sha256', $sample['crawled_url'])];
        for ($index = 1; $index < 25000; $index++) {
            $finding = $sample;
            $finding['crawled_url'] = 'https://fixtures.test/carried-'.$index;
            $finding['relative_crawled_url'] = '/carried-'.$index;
            $rows['urls'][] = $finding;
            $ids[] = hash('sha256', $finding['crawled_url']);
        }
    } else {
        $sample = $rows['mixed_content'][0];
        $ids = [MixedContentFinding::from($sample)->identity()];
        for ($index = 1; $index < 25000; $index++) {
            $finding = $sample;
            $finding['mixed_content_url'] = 'http://fixtures.test/carried-image-'.$index;
            $rows['mixed_content'][] = $finding;
            $ids[] = MixedContentFinding::from($finding)->identity();
        }
    }
    $context = crawlContext($check);
    app(CrawlPersistence::class)->stage($context, 'artifact', [[...$rows, 'evaluated_finding_ids' => $ids]]);
    unset($rows, $sample, $finding, $ids);
    $outcome = new CheckOutcome(RunResult::Failed, $key->value.'.failed', [], new CrawlMetrics(25000, 25000, 0, $key === CheckKey::BrokenLinks ? 24999 : 0, 0, $key === CheckKey::MixedContent ? 25000 : 0));
    expect(app(TransactionalResultRecorder::class)->record(new RecordableRun($check->id, $context->claimToken, $context->startedAt, $context->startedAt->addSecond(), $outcome))->accepted)->toBeTrue();
    $baseline = app(CrawlPersistence::class)->baseline($check->id);
    unset($baseline['artifact']);
    $events = Event::query()->count();
    DB::table('crawl_collections')->delete();
    DB::table('crawl_snapshots')->update(['collected_at' => now()->subDays(2)]);
    app()->instance(OutboundHttp::class, crawlEveryAttempt((new FakeOutboundHttp)
        ->respondWith(crawlHttpRequest($root), new FetchResult(200, '<img src="http://fixtures.test/new-root-image"><a href="https://fixtures.test/new-timeout">New</a>', ['Content-Type' => ['text/html']])), 'https://fixtures.test/new-timeout', new FetchResult(failure: new FetchFailure(FetchFailureKind::Timeout))));
    recordCrawl(crawlContext($check));
    expect($check->refresh()->latest_run_result)->toBe(CheckResult::Failed)
        ->and($check->summary)->toBe($key->value.'.comparison_limit')
        ->and(app(CrawlPersistence::class)->baseline($check->id)['run_id'])->toBe($baseline['run_id'])
        ->and(app(CrawlPersistence::class)->baseline($check->id)['finding_ids'])->toBe($baseline['finding_ids'])
        ->and(Event::query()->count())->toBe($events)
        ->and(memory_get_peak_usage(true) - $memoryBefore)->toBeLessThan(144 * 1024 * 1024);
})->with([CheckKey::BrokenLinks, CheckKey::MixedContent]);

it('combines a page cap root failure and redirected child without losing mixed evidence', function (): void {
    $root = 'https://fixtures.test/combined-root';
    $child = 'https://fixtures.test/second-secret-alias';
    $final = 'https://fixtures.test/combined-final';
    $settings = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link']]);
    $check = Check::factory()->create(['site_id' => $settings->site_id, 'type' => CheckKey::MixedContent, 'failure_threshold' => 1]);
    $ids = null;
    foreach (['initial', 'cap', 'root-failure', 'child-failure', 'returned'] as $phase) {
        $limit = $phase === 'cap' ? 1 : 500;
        $settings->update(['config' => app(CheckRegistry::class)->get(CheckKey::BrokenLinks)->definition()->configSchema->validateConfig(['respect_robots' => false, 'types' => ['link'], 'max_pages' => $limit])]);
        DB::table('crawl_collections')->delete();
        DB::table('crawl_snapshots')->update(['collected_at' => now()->subDays(2)]);
        $headers = $phase === 'initial' ? [] : ['X-Crawl-Secret' => ['second-secret']];
        $fake = (new FakeOutboundHttp)->respondWith(crawlHttpRequest($root, $headers), $phase === 'root-failure'
            ? new FetchResult(500, failure: new FetchFailure(FetchFailureKind::HttpStatus, 500))
            : new FetchResult(200, '<a href="'.$child.'">Alias</a>', ['Content-Type' => ['text/html']]));
        if (! in_array($phase, ['cap', 'root-failure'], true)) {
            crawlEveryAttempt($fake, $child, result: $phase === 'child-failure'
                ? new FetchResult(500, failure: new FetchFailure(FetchFailureKind::HttpStatus, 500))
                : new FetchResult(200, '<img src="http://fixtures.test/combined-image">', ['Content-Type' => ['text/html'], 'X-Guzzle-Redirect-History' => [$final]]), headers: $headers);
        }
        app()->instance(OutboundHttp::class, $fake);
        $secrets = $phase === 'initial' ? [] : [['name' => 'X-Crawl-Secret', 'value' => 'second-secret']];
        if ($phase === 'root-failure') {
            recordCrawl(crawlContext($settings, $secrets));
            expect($settings->refresh()->latest_run_result)->toBe(CheckResult::Errored)
                ->and($settings->summary)->toBe('crawl.start_page_unreachable.http_status')
                ->and($settings->summary_params)->toBe(['status' => 500]);
        }
        recordCrawl(crawlContext($check, $secrets));
        $baseline = app(CrawlPersistence::class)->baseline($check->id);
        expect($check->refresh()->latest_run_result)->toBe($phase === 'root-failure' ? CheckResult::Errored : CheckResult::Failed)
            ->and($baseline['finding_ids'])->toHaveCount(1)
            ->and(DB::table('incidents')->where('check_id', $check->id)->whereNull('resolved_at')->count())->toBe(1)
            ->and(Event::query()->where('type', 'mixed_content.new_finding')->count())->toBe(0);
        if ($ids !== null) {
            expect($baseline['finding_ids'])->toBe($ids)
                ->and(json_encode($baseline['artifact']->privateStorage(), JSON_THROW_ON_ERROR))->not->toContain('second-secret');
        }
        $ids = $baseline['finding_ids'];
    }
});

it('retains unseen descendant findings until internal traversal actually completes', function (CheckKey $key, string $interruption): void {
    $root = 'https://fixtures.test/nested-root';
    $middle = 'https://fixtures.test/nested-middle';
    $leaf = 'https://fixtures.test/nested-leaf';
    $settings = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link']]);
    $check = $key === CheckKey::BrokenLinks ? $settings : Check::factory()->create(['site_id' => $settings->site_id, 'type' => $key, 'failure_threshold' => 1]);
    $leafIds = null;
    foreach ([false, true, false] as $interrupted) {
        DB::table('crawl_collections')->delete();
        DB::table('crawl_snapshots')->update(['collected_at' => now()->subDays(2)]);
        $limit = $interrupted && $interruption === 'cap' ? 1 : 500;
        $settings->update(['config' => app(CheckRegistry::class)->get(CheckKey::BrokenLinks)->definition()->configSchema->validateConfig(['respect_robots' => false, 'types' => ['link'], 'max_pages' => $limit])]);
        $fake = (new FakeOutboundHttp)->respondWith(crawlHttpRequest($root), new FetchResult(200, '<a href="'.$middle.'">Middle</a>', ['Content-Type' => ['text/html']]));
        if ($limit > 1) {
            crawlEveryAttempt($fake, $middle, $interrupted
                ? ($interruption === 'transport' ? new FetchResult(failure: new FetchFailure(FetchFailureKind::Connect)) : new FetchResult(500, failure: new FetchFailure(FetchFailureKind::HttpStatus, 500)))
                : new FetchResult(200, '<a href="'.$leaf.'">Leaf</a>', ['Content-Type' => ['text/html']]));
            if (! $interrupted) {
                $fake->respondWith(crawlHttpRequest($leaf), $key === CheckKey::BrokenLinks
                    ? new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404))
                    : new FetchResult(200, '<img src="http://fixtures.test/nested-image">', ['Content-Type' => ['text/html']]));
            }
        }
        app()->instance(OutboundHttp::class, $fake);
        recordCrawl(crawlContext($check));
        $baseline = app(CrawlPersistence::class)->baseline($check->id);
        expect($check->refresh()->latest_run_result)->toBe(CheckResult::Failed)
            ->and(DB::table('incidents')->where('check_id', $check->id)->whereNull('resolved_at')->count())->toBe(1);
        if ($leafIds === null) {
            $leafIds = $baseline['finding_ids'];
            expect($leafIds)->toHaveCount(1);
        }
        foreach ($leafIds as $id) {
            expect($baseline['finding_ids'])->toContain($id);
        }
        if ($interrupted) {
            expect($baseline['artifact']->discovery_complete)->toBeFalse();
        } else {
            expect($baseline['finding_ids'])->toBe($leafIds);
        }
    }
    expect(Event::query()->whereIn('type', ['broken_links.new_broken_found', 'mixed_content.new_finding'])->count())->toBe($key === CheckKey::BrokenLinks && $interruption === 'http-error' ? 1 : 0);
})->with([CheckKey::BrokenLinks, CheckKey::MixedContent])->with(['cap', 'http-error', 'transport']);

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

it('bounds collected link text and rejects oversized crawl artifacts at the persistence boundary', function (): void {
    $site = Site::factory()->create(['url' => 'https://bounded-crawl.example.test']);
    $check = Check::factory()->for($site)->create(['type' => CheckKey::BrokenLinks]);
    $hugeText = str_repeat('word ', 1000);
    $fake = (new FakeOutboundHttp)->respondUsing(static function (FetchRequest $request) use ($hugeText): FetchResult {
        if (str_ends_with($request->url, '/robots.txt')) {
            return new FetchResult(404, '');
        }
        if (str_ends_with($request->url, '/broken')) {
            return new FetchResult(404, 'missing', ['Content-Type' => ['text/html']]);
        }

        return new FetchResult(200, '<html lang="en"><body><a href="/broken">'.$hugeText.'</a></body></html>', ['Content-Type' => ['text/html']]);
    });
    app()->instance(OutboundHttp::class, $fake);

    recordCrawl(crawlContext($check));

    $stored = DB::table('crawl_findings')->where('crawled_url', 'https://bounded-crawl.example.test/broken')->value('link_text');
    expect(is_string($stored))->toBeTrue()
        ->and(strlen($stored))->toBeLessThanOrEqual(1000);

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
    expect(fn () => app(CrawlPersistence::class)->stage(crawlContext($check), 'artifact', [$artifact]))
        ->toThrow(ValidationException::class);
});

it('withholds page coverage when a mixed-content scan stops early at the comparison cap', function (): void {
    $site = Site::factory()->create(['url' => 'https://mixed-cap.example.test']);
    $check = Check::factory()->for($site)->create(['type' => CheckKey::MixedContent]);
    $observer = new CrawlObserver($site->url, new FakeOutboundHttp, crawlContext($check), 100);
    $observer->mixed = array_fill(0, CrawlPersistence::COMPARISON_LIMIT, new MixedContentFinding('img', 'http://cdn.example.test/existing.png', $site->url, $site->url));
    $response = new CrawlResponse(
        new Response(200, ['Content-Type' => 'text/html'], '<html lang="en"><body><img src="http://cdn.example.test/insecure.png"></body></html>'),
        foundOnUrl: $site->url,
    );

    $observer->inspectPage($site->url, $response);

    expect($observer->mixedCapReached)->toBeTrue()
        ->and($observer->observedPages)->toBe([])
        ->and($observer->mixed)->toHaveCount(CrawlPersistence::COMPARISON_LIMIT);
});

it('fails with the typed resource-cap result without writing oversized crawl collections', function (): void {
    $site = Site::factory()->create(['url' => 'https://oversized-artifact.example.test']);
    $check = Check::factory()->for($site)->create(['type' => CheckKey::BrokenLinks]);
    $longSegment = str_repeat('a', 7000);
    $pageLinks = [];
    for ($page = 1; $page <= 10; $page++) {
        $links = [];
        for ($i = 1; $i <= 140; $i++) {
            $links[] = '<a href="/p'.$page.'/'.$i.'/'.$longSegment.'">x</a>';
        }
        $pageLinks['https://oversized-artifact.example.test/page-'.$page] = '<html lang="en"><body>'.implode('', $links).'</body></html>';
    }
    $rootHtml = '<html lang="en"><body>'.implode('', array_map(
        static fn (int $page): string => '<a href="/page-'.$page.'">p'.$page.'</a>',
        range(1, 10),
    )).'</body></html>';
    $fake = (new FakeOutboundHttp)->respondUsing(static function (FetchRequest $request) use ($rootHtml, $pageLinks): FetchResult {
        if (str_ends_with($request->url, '/robots.txt')) {
            return new FetchResult(404, '');
        }
        if ($request->url === 'https://oversized-artifact.example.test' || $request->url === 'https://oversized-artifact.example.test/') {
            return new FetchResult(200, $rootHtml, ['Content-Type' => ['text/html']]);
        }
        if (isset($pageLinks[$request->url])) {
            return new FetchResult(200, $pageLinks[$request->url], ['Content-Type' => ['text/html']]);
        }

        return new FetchResult(404, 'missing', ['Content-Type' => ['text/html']]);
    });
    app()->instance(OutboundHttp::class, $fake);

    recordCrawl(crawlContext($check));

    $run = CheckRun::query()->where('check_id', $check->id)->sole();
    expect($run->result)->toBe(RunResult::Errored)
        ->and($run->summary)->toBe('broken_links.incomplete_resources')
        ->and($run->evidence['resource_cap_reached'])->toBeTrue()
        ->and($run->evidence['notes'][0]['key'])->toBe('crawl.coverage.storage_limit')
        ->and(DB::table('crawl_collections')->where('site_id', $site->id)->exists())->toBeFalse()
        ->and(DB::table('crawl_snapshots')->where('check_id', $check->id)->exists())->toBeFalse();
    foreach (['en', 'de'] as $locale) {
        expect(__('crawl.coverage.storage_limit', locale: $locale))->not->toBe('crawl.coverage.storage_limit');
    }
});

it('routes final staging payload byte overflow through the same typed storage-limit result', function (): void {
    $site = Site::factory()->create(['url' => 'https://staging-overflow.example.test']);
    $check = Check::factory()->for($site)->create(['type' => CheckKey::BrokenLinks]);
    // Cache a collection that fits just below MAX_ARTIFACT_BYTES before evaluated_finding_ids and comparison_key are appended.
    $longSegment = str_repeat('b', 7000);
    $urls = [];
    $observedUrls = [$site->url];
    $discoveredUrls = [$site->url];
    for ($i = 1; $i <= 575; $i++) {
        $url = $site->url.'/missing-'.$i.'/'.$longSegment;
        $relative = '/missing-'.$i.'/'.$longSegment;
        $urls[] = new CrawlFinding($url, $relative, 404, $site->url, '/', null, 'link', null, true);
        $observedUrls[] = $url;
        $discoveredUrls[] = $url;
    }
    $config = BrokenLinksCheck::configSchema()->defaults();
    $crawlSettings = array_diff_key($config, array_flip(['whitelisted_urls', 'new_links_only']));
    $runtimeSettings = array_diff_key(config('heptapod.crawl'), array_flip(['defaults', 'interval_seconds', 'lock_wait_seconds']));
    $fingerprint = hash_hmac('sha256', json_encode([14, $crawlSettings, [], $runtimeSettings], JSON_THROW_ON_ERROR), Crypt::getKey());
    $targetFingerprint = hash_hmac('sha256', new Url($site->url)->toAsciiString(), Crypt::getKey());
    $artifact = new CrawlArtifact(
        $site->url, now()->toIso8601String(), $config, $urls, [], $targetFingerprint,
        false, $observedUrls, [$site->url], $discoveredUrls, true, config_fingerprint: $fingerprint,
        classification_policy_version: LinkClassificationPolicy::VERSION, start_page_final_url: $site->url,
    );
    $encoded = json_encode($artifact->privateStorage(), JSON_THROW_ON_ERROR);
    // Pad discovered_urls to sit within ~10 KiB of MAX_ARTIFACT_BYTES so appending 575 finding hashes (~40 KiB) crosses the cap.
    $padCount = max(0, (int) floor((CrawlPersistence::MAX_ARTIFACT_BYTES - strlen($encoded) - 10_000) / 7045));
    for ($p = 1; $p <= $padCount; $p++) {
        $discoveredUrls[] = $site->url.'/pad-'.$p.'/'.$longSegment;
    }
    $artifact = new CrawlArtifact(
        $site->url, now()->toIso8601String(), $config, $urls, [], $targetFingerprint,
        false, $observedUrls, [$site->url], $discoveredUrls, true, config_fingerprint: $fingerprint,
        classification_policy_version: LinkClassificationPolicy::VERSION, start_page_final_url: $site->url,
    );
    $encoded = json_encode($artifact->privateStorage(), JSON_THROW_ON_ERROR);
    expect(strlen($encoded))->toBeLessThanOrEqual(CrawlPersistence::MAX_ARTIFACT_BYTES);
    DB::table('crawl_collections')->insert(['site_id' => $site->id, 'artifact' => $encoded, 'collected_at' => $artifact->collected_at]);

    recordCrawl(crawlContext($check));

    $run = CheckRun::query()->where('check_id', $check->id)->sole();
    expect($run->result)->toBe(RunResult::Errored)
        ->and($run->summary)->toBe('broken_links.incomplete_resources')
        ->and($run->evidence['resource_cap_reached'])->toBeTrue()
        ->and($run->evidence['notes'][0]['key'])->toBe('crawl.coverage.storage_limit')
        ->and(DB::table('crawl_snapshots')->where('check_id', $check->id)->exists())->toBeFalse();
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
    recordCrawl(crawlContext($check));
    expect(DB::table('crawl_snapshots')->where('check_id', $check->id)->count())->toBe(1)
        ->and(DB::table('crawl_findings')->count())->toBeGreaterThan(0)
        ->and(DB::table('crawl_collections')->where('site_id', $check->site_id)->exists())->toBeTrue();
    $this->travel(2)->seconds();
    $live = crawlContext($check);
    app(RequestSiteDeletion::class)($check->site);

    $outcome = app(CheckRegistry::class)->get($check->type)->execute($live);
    $recorded = app(TransactionalResultRecorder::class)->record(new RecordableRun($check->id, $live->claimToken, $live->startedAt, $live->startedAt->addSecond(), $outcome));
    app()->call(Queue::pushed(PurgeDeletedSite::class)->sole()->handle(...));

    expect($recorded->accepted)->toBeFalse()
        ->and(Site::query()->find($check->site_id))->toBeNull()
        ->and(DB::table('crawl_collections')->where('site_id', $check->site_id)->exists())->toBeFalse()
        ->and(DB::table('crawl_snapshots')->where('check_id', $check->id)->exists())->toBeFalse()
        ->and(DB::table('crawl_findings')->count())->toBe(0);

    // A worker still crawling after the deletion stores no cache for the gone check and site, and the foreign key refuses its snapshot.
    expect(fn () => app(CheckRegistry::class)->get(CheckKey::BrokenLinks)->execute($live))->toThrow(QueryException::class, 'crawl_snapshots_check_id_foreign');
    expect(DB::table('crawl_collections')->where('site_id', $check->site_id)->exists())->toBeFalse()
        ->and(DB::table('crawl_snapshots')->count())->toBe(0);
});

it('deletes the crawl rows of a site whose crawl addon is not loaded with the site', function (): void {
    $check = crawlCheck();
    recordCrawl(crawlContext($check));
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
    recordCrawl(crawlContext($kept));
    $orphaned = crawlCheck(CheckKey::MixedContent, 'https://fixtures.test/mixed-content.html');
    recordCrawl(crawlContext($orphaned));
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

/** @param list<string> $links External links on fixtures.test:81.
 * @param  list<string>  $pages  Same-site pages.
 * @param  list<string>  $images  Same-site images.
 */
/** The site URL carries the run token, so stored URLs show it redacted. */
function crawlRetryCheck(string $token, array $links, array $pages = [], array $images = []): Check
{
    return crawlCheck(url: 'http://fixtures.test/crawl-retry?'.http_build_query(['run' => $token, 'links' => implode(',', $links), 'pages' => implode(',', $pages), 'images' => implode(',', $images)]),
        config: ['respect_robots' => false, 'types' => ['link', 'image']]);
}

function crawlRetryCount(string $token, string $case): int
{
    return (int) trim((string) (new Client)->get('http://fixtures.test/crawl-retry/count?'.http_build_query(['run' => $token, 'case' => $case]))->getBody());
}

function crawlRetryElapsed(CarbonImmutable $started): float
{
    return $started->diffInMilliseconds(CarbonImmutable::now()) / 1000;
}

it('retries transient link failures one request per host at a time and reports only what keeps failing', function (): void {
    config(['heptapod.crawl.request_timeout_seconds' => 1]);
    $token = (string) Str::uuid();
    $links = ['timeout-once', 'reset-once', '502-once', 'head-405', 'gone', 'cap-1', 'cap-2', 'cap-3'];
    $cases = [...$links, 'page-timeout-once', 'asset-502-once'];
    $check = crawlRetryCheck($token, $links, pages: ['page-timeout-once'], images: ['asset-502-once']);
    $started = CarbonImmutable::now();
    recordCrawl(crawlContext($check));
    $findings = DB::table('crawl_findings')->where(static fn ($query) => $query->where('status_code', '>=', 400)->orWhereNull('status_code'))->pluck('crawled_url');
    expect($findings->all())->toBe(['http://fixtures.test:81/crawl-retry/gone?run=[redacted]'])
        ->and(array_combine($cases, array_map(static fn (string $case): int => crawlRetryCount($token, $case), $cases)))
        ->toBe(['timeout-once' => 2, 'reset-once' => 2, '502-once' => 2, 'head-405' => 1, 'gone' => 1, 'cap-1' => 2, 'cap-2' => 2, 'cap-3' => 2, 'page-timeout-once' => 2, 'asset-502-once' => 2])
        // All retried links share one host, so their retries never overlap.
        ->and((int) trim((string) (new Client)->get('http://fixtures.test/crawl-retry/peak?run='.$token)->getBody()))->toBe(1)
        // The page that answered only on retry was never read, so the crawl is incomplete.
        ->and(DB::table('crawl_snapshots')->sole()->truncated)->toBeTrue()
        ->and(CheckRun::query()->where('check_id', $check->id)->sole()->evidence['unchecked_count'])->toBe(0)
        // One retry round after the 2-second pause.
        ->and(crawlRetryElapsed($started))->toBe(2.0);
});

it('waits for a link\'s own Retry-After of at most 60 seconds and never holds back another link', function (array $links, array $requests, float $elapsed, int $rateLimited, int $broken): void {
    config(['heptapod.crawl.request_timeout_seconds' => 1, 'heptapod.crawl.concurrency' => 1]);
    $token = (string) Str::uuid();
    $check = crawlRetryCheck($token, $links);
    $started = CarbonImmutable::now();
    recordCrawl(crawlContext($check));
    expect(array_combine(array_keys($requests), array_map(static fn (string $case): int => crawlRetryCount($token, $case), array_keys($requests))))->toBe($requests)
        ->and(DB::table('crawl_findings')->where('error_message', 'rate_limited')->where('status_code', 429)->count())->toBe($rateLimited)
        ->and(DB::table('crawl_findings')->where('status_code', '>=', 400)->where('status_code', '!=', 429)->orWhereNull('status_code')->count())->toBe($broken)
        ->and(crawlRetryElapsed($started))->toBe($elapsed);
})->with([
    // 7 seconds, then the second answer's 120 seconds: more than we wait, so the link is not asked a third time.
    'the latest Retry-After decides' => [['ra-7-then-120'], ['ra-7-then-120' => 2], 7.0, 1, 0],
    'a 503 that asks for longer is not retried' => [['503-ra-120'], ['503-ra-120' => 1], 0.0, 0, 1],
    'a 503 without Retry-After is not retried' => [['down-1'], ['down-1' => 1], 0.0, 0, 1],
    'a malformed Retry-After is no hint' => [['ra-soon'], ['ra-soon' => 1], 0.0, 1, 0],
    'an HTTP-date Retry-After is waited for' => [['ra-date'], ['ra-date' => 2], 5.0, 0, 0],
    'an HTTP date not in GMT is no hint' => [['ra-utc'], ['ra-utc' => 1], 0.0, 1, 0],
    'an obsolete RFC 850 date is no hint' => [['ra-rfc850'], ['ra-rfc850' => 1], 0.0, 1, 0],
    'an obsolete asctime date is no hint' => [['ra-asctime'], ['ra-asctime' => 1], 0.0, 1, 0],
    'a relative word is no hint' => [['ra-now'], ['ra-now' => 1], 0.0, 1, 0],
    // Every link gets its first request in the main pass, whatever another link of the host asked for.
    'a Retry-After never holds back another link' => [['ra-120', 'gone'], ['ra-120' => 1, 'gone' => 1], 0.0, 1, 1],
]);

/**
 * @param  list<FetchResult>  $answers  The retries' answers in order; the last one repeats.
 */
function crawlConclusiveRetry(FetchResult $first, array $answers, string $link, string $tag): array
{
    $root = 'https://fixtures.test/conclusive';
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link', 'image']]);
    $retries = 0;
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(function (FetchRequest $request) use ($root, $link, $tag, $first, &$answers, &$retries): FetchResult {
        if ($request->url === $root) {
            return new FetchResult(200, $tag === 'img' ? '<img src="'.$link.'" alt="">' : '<a href="'.$link.'">Link</a>', ['Content-Type' => ['text/html']]);
        }
        if ($request->url !== $link) {
            // The destination of a redirect the client followed.
            return new FetchResult(200);
        }
        if ($request->timeoutSeconds > config('heptapod.crawl.request_timeout_seconds')) {
            $retries++;

            return count($answers) > 1 ? array_shift($answers) : $answers[0];
        }

        return $first;
    }));
    recordCrawl(crawlContext($check));

    $observed = collectedLinks($check)->firstWhere('crawled_url', $link);

    return [$retries, (object) ['status_code' => $observed->status_code, 'error_message' => $observed->error_message]];
}

it('lets a retry replace the main-pass observation only when it is conclusive', function (FetchResult $first, array $answers, int $retries, ?int $status, ?string $label, string $link = 'https://elsewhere.example/page', string $tag = 'a'): void {
    [$sent, $row] = crawlConclusiveRetry($first, $answers, $link, $tag);
    expect($sent)->toBe($retries)
        ->and($row)->toEqual((object) ['status_code' => $status, 'error_message' => $label]);
})->with([
    // Conclusive: a real 2xx after following redirects, or a 404/410 the policy counts as broken.
    '502 then 200' => [new FetchResult(502), [new FetchResult(200)], 1, 200, null],
    '502 then a redirect to 200' => [new FetchResult(502), [new FetchResult(302, headers: ['Location' => ['https://elsewhere.example/moved']])], 1, 200, null],
    '502 then 404 external' => [new FetchResult(502), [new FetchResult(404)], 1, 404, 'request_failed'],
    'internal timeout then 404 on a child page' => [new FetchResult(failure: new FetchFailure(FetchFailureKind::Timeout)), [new FetchResult(404)], 1, 404, 'request_failed', 'https://fixtures.test/conclusive/page'],
    // Everything else keeps the first observation.
    '502 then a redirect without Location' => [new FetchResult(502), [new FetchResult(302)], 1, 502, 'request_failed'],
    '502 then 403' => [new FetchResult(502), [new FetchResult(403)], 1, 502, 'request_failed'],
    '429 then 403' => [new FetchResult(429, headers: ['Retry-After' => ['1']]), [new FetchResult(403)], 1, 429, 'rate_limited'],
    'internal 429 then 403' => [new FetchResult(429, headers: ['Retry-After' => ['1']]), [new FetchResult(403)], 1, 429, 'rate_limited', 'https://fixtures.test/conclusive/image.png', 'img'],
    '502 then too large with 302' => [new FetchResult(502), [new FetchResult(failure: new FetchFailure(FetchFailureKind::TooLarge, 302))], 1, 502, 'request_failed'],
    'timeout then timeout' => [new FetchResult(failure: new FetchFailure(FetchFailureKind::Timeout)), [new FetchResult(failure: new FetchFailure(FetchFailureKind::Timeout))], 2, null, 'unchecked (timeout)'],
    // A 5xx on retry does not promote an internal timeout to a failure.
    'internal timeout then 503 then timeout' => [new FetchResult(failure: new FetchFailure(FetchFailureKind::Timeout)), [new FetchResult(503, headers: ['Retry-After' => ['1']]), new FetchResult(failure: new FetchFailure(FetchFailureKind::Timeout))], 2, null, 'unchecked (timeout)', 'https://fixtures.test/conclusive/page'],
    // On an internal page a challenge 404 is bot protection (Not verifiable), not a missing page.
    'internal challenge 404' => [new FetchResult(failure: new FetchFailure(FetchFailureKind::Timeout)), [new FetchResult(404, headers: ['cf-mitigated' => ['challenge']])], 1, null, 'unchecked (timeout)', 'https://fixtures.test/conclusive/page'],
]);

it('clears a child page\'s coverage failure when a retry finds it missing', function (FetchResult $first): void {
    $root = 'https://fixtures.test/coverage';
    $child = $root.'/child';
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link']]);
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(static function (FetchRequest $request) use ($root, $child, $first): FetchResult {
        if ($request->url === $root) {
            return new FetchResult(200, '<a href="'.$child.'">Child</a>', ['Content-Type' => ['text/html']]);
        }

        return $request->timeoutSeconds > config('heptapod.crawl.request_timeout_seconds') ? new FetchResult(404) : $first;
    }));
    recordCrawl(crawlContext($check));
    $snapshot = DB::table('crawl_snapshots')->sole();
    // Like a 404 in the main pass, the missing page is a finding and the crawl is complete.
    expect(DB::table('crawl_findings')->where('crawled_url', $child)->first(['status_code', 'error_message']))->toEqual((object) ['status_code' => 404, 'error_message' => 'request_failed'])
        ->and($snapshot->discovery_complete)->toBeTrue()
        ->and(array_filter(array_column(CheckRun::query()->where('check_id', $check->id)->sole()->evidence['notes'], 'key'), static fn (string $key): bool => str_starts_with($key, 'crawl.discovery.')))->toBe([])
        ->and($check->refresh()->latest_run_result)->toBe(CheckResult::Failed);
})->with([
    'a 502' => [new FetchResult(502)],
    'a timeout' => [new FetchResult(failure: new FetchFailure(FetchFailureKind::Timeout))],
]);

it('never retries the start URL', function (): void {
    $root = 'https://fixtures.test/oversized-root';
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link']]);
    $retried = 0;
    // An oversized start page answering 502 whose HEAD names a non-HTML type is recorded as a 502 row of the start URL.
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(function (FetchRequest $request) use (&$retried): FetchResult {
        if ($request->method === 'HEAD') {
            return new FetchResult(200, headers: ['Content-Type' => ['application/pdf']]);
        }
        if ($request->timeoutSeconds > config('heptapod.crawl.request_timeout_seconds')) {
            $retried++;
        }

        return new FetchResult(failure: new FetchFailure(FetchFailureKind::TooLarge, 502));
    }));
    recordCrawl(crawlContext($check));
    expect(DB::table('crawl_findings')->where('crawled_url', $root)->value('status_code'))->toBe(502)
        ->and($retried)->toBe(0);
});

it('checks the deadline when a retry is sent, not when it is scheduled', function (): void {
    // The deadline is wall time; freeze the app clock at that instant. A slow retry answer moves it on.
    $this->travelBack();
    $this->freezeTime();
    config(['heptapod.crawl.request_timeout_seconds' => 1, 'heptapod.crawl.concurrency' => 1]);
    $root = 'https://fixtures.test/dispatch-deadline';
    $check = crawlCheck(url: $root, config: ['respect_robots' => false, 'types' => ['link']]);
    $retried = [];
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(function (FetchRequest $request) use ($root, &$retried): FetchResult {
        if ($request->url === $root) {
            return new FetchResult(200, '<a href="https://slow.example/">Slow</a><a href="https://late.example/">Late</a>', ['Content-Type' => ['text/html']]);
        }
        if ($request->timeoutSeconds > config('heptapod.crawl.request_timeout_seconds')) {
            $retried[] = $request->url;
            $this->travel(3)->seconds();

            return new FetchResult(200);
        }

        return new FetchResult(failure: new FetchFailure(FetchFailureKind::Timeout));
    }));
    // Both retries are due at 2 s and would end by 5 s. The first answer takes until 5 s, so the second would end at 8 s.
    recordCrawl(crawlContext($check, deadlineSeconds: 6));
    expect($retried)->toBe(['https://slow.example/'])
        ->and(DB::table('crawl_findings')->where('crawled_url', 'https://late.example/')->value('error_message'))->toBe('unchecked (timeout)');
});

it('keeps the crawl incomplete when a failed page answers only on retry', function (): void {
    config(['heptapod.crawl.request_timeout_seconds' => 1]);
    $token = (string) Str::uuid();
    $check = crawlRetryCheck($token, [], pages: ['page-502-once']);
    recordCrawl(crawlContext($check));
    // The retry sees the page, but its links were never read.
    expect(crawlRetryCount($token, 'page-502-once'))->toBe(2)
        ->and(DB::table('crawl_snapshots')->sole()->truncated)->toBeTrue()
        ->and(CheckRun::query()->where('check_id', $check->id)->sole()->summary)->toBe('broken_links.incomplete_other');
});

it('spends at most ten retries on one host per crawl', function (): void {
    $token = (string) Str::uuid();
    $links = array_map(static fn (int $number): string => 'fail-'.$number, range(1, 12));
    $check = crawlRetryCheck($token, $links);
    recordCrawl(crawlContext($check));
    expect(array_sum(array_map(static fn (string $case): int => crawlRetryCount($token, $case), $links)))->toBe(12 + 10)
        ->and(DB::table('crawl_findings')->where('status_code', 502)->count())->toBe(12);
});

it('keeps a link unchecked only after every retry that fits before the crawl deadline', function (int $deadlineSeconds, int $requests, float $elapsed): void {
    // The deadline is wall time; freeze the app clock at that instant, so only the faked retry pauses move it.
    $this->travelBack();
    $this->freezeTime();
    config(['heptapod.crawl.request_timeout_seconds' => 1]);
    $token = (string) Str::uuid();
    $check = crawlRetryCheck($token, ['always-reset']);
    $started = CarbonImmutable::now();
    recordCrawl(crawlContext($check, deadlineSeconds: $deadlineSeconds));
    expect(DB::table('crawl_findings')->where('internal', false)->sole()->error_message)->toBe('unchecked (connection reset)')
        ->and(crawlRetryCount($token, 'always-reset'))->toBe($requests)
        ->and(DB::table('crawl_snapshots')->sole()->time_limit_reached)->toBeFalse()
        ->and($check->refresh()->latest_run_result)->toBe(CheckResult::Warning)
        ->and(crawlRetryElapsed($started))->toBe($elapsed);
})->with([
    'two retries after 2 and 10 seconds, each with three times the timeout' => [300, 3, 12.0],
    // A retry after 2 seconds with a 3-second timeout would end after 4 seconds.
    'no retry that would end after the deadline' => [4, 1, 0.0],
]);

it('stops waiting for a Retry-After as soon as the run is cancelled', function (): void {
    $token = (string) Str::uuid();
    $check = crawlRetryCheck($token, ['ra-50']);
    $started = CarbonImmutable::now();
    $control = new readonly class($started->addSeconds(5)) implements RunControl
    {
        public function __construct(private CarbonImmutable $cancelledAt) {}

        public function assertActive(): void
        {
            if (CarbonImmutable::now()->greaterThanOrEqualTo($this->cancelledAt)) {
                throw new RunCancelled('Cancelled.');
            }
        }
    };
    $base = crawlContext($check);
    $context = new CheckContext($base->siteId, $base->checkId, $base->runId, $base->claimToken, $base->url, $base->startedAt, $base->deadline,
        $base->config, $base->crawlerHeaders, $base->previousResult, runControl: $control);
    expect(static fn (): CrawlArtifact => app(CrawlCollector::class)->ensureFresh($context))->toThrow(RunCancelled::class)
        ->and(crawlRetryElapsed($started))->toBe(5.0)
        ->and(crawlRetryCount($token, 'ra-50'))->toBe(1);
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
