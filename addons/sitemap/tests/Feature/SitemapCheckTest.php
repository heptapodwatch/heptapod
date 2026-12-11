<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Uri as PsrUri;
use Heptapod\Addons\Sitemap\SitemapCheck;
use Heptapod\Addons\Sitemap\SitemapDocumentReader;
use Heptapod\Addons\Sitemap\SitemapPersistence;
use Heptapod\Checks\CheckRunPresentations;
use Heptapod\Checks\Execution\ClaimService;
use Heptapod\Checks\Execution\RunOrigin;
use Heptapod\Checks\History\AddonHistoryRetention;
use Heptapod\Checks\Recording\RecordableRun;
use Heptapod\Checks\Recording\TransactionalResultRecorder;
use Heptapod\Contracts\CheckContext;
use Heptapod\Contracts\CheckHeadline;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\CheckResult;
use Heptapod\Contracts\CheckRunPresentationInput;
use Heptapod\Contracts\CheckRunPresentationPartData;
use Heptapod\Contracts\Http\FetchFailure;
use Heptapod\Contracts\Http\FetchFailureKind;
use Heptapod\Contracts\Http\FetchRequest;
use Heptapod\Contracts\Http\FetchResult;
use Heptapod\Contracts\Http\OutboundHttp;
use Heptapod\Contracts\Http\PacedHttpClient;
use Heptapod\Contracts\Http\PublicRequestProfile;
use Heptapod\Contracts\Http\RedirectPolicy;
use Heptapod\Contracts\Mail\MailEventFacts;
use Heptapod\Contracts\Mail\TableBlock;
use Heptapod\Contracts\RunReference;
use Heptapod\Contracts\RunResult;
use Heptapod\Jobs\BroadcastLiveSignal;
use Heptapod\Jobs\RunCheck;
use Heptapod\Models\Check;
use Heptapod\Models\CheckRun;
use Heptapod\Models\CheckRunAttempt;
use Heptapod\Models\Event;
use Heptapod\Models\Incident;
use Heptapod\Models\Site;
use Heptapod\Models\User;
use Heptapod\Support\Api\ApiHeadline;
use Heptapod\Testing\ClaimedRun;
use Heptapod\Testing\FakeMonotonicClock;
use Heptapod\Testing\FakeOutboundHttp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-05T12:00:00Z'));
    Sleep::fake(syncWithCarbon: true);
});

/** @param array<string, mixed> $config */
function sitemapContext(array $config = [], ?CheckContext $previous = null): CheckContext
{
    $site = $previous instanceof CheckContext ? Site::findOrFail($previous->siteId) : Site::factory()->create(['url' => getenv('SITEMAP_FIXTURE_URL') ?: 'http://fixtures.test']);
    $check = $previous instanceof CheckContext ? Check::findOrFail($previous->checkId) : Check::factory()->create(['site_id' => $site->id, 'type' => CheckKey::Sitemap,
        'config' => app(CheckRegistry::class)->get(CheckKey::Sitemap)->definition()->configSchema->validateConfig($config)]);
    $at = CarbonImmutable::now();

    return new CheckContext($site->id, $check->id, (int) DB::scalar("SELECT nextval('check_runs_id_seq')"), (string) Str::uuid(), $site->url, $at, $at->addMinutes(5), $config, [], null);
}

function acceptSitemap(CheckContext $context): void
{
    $check = Check::query()->findOrFail($context->checkId);
    $context = ClaimedRun::start($check, $context->startedAt, $context->runId, $context->config, $context->crawlerHeaders);
    $outcome = app(CheckRegistry::class)->get(CheckKey::Sitemap)->execute($context);
    expect(app(TransactionalResultRecorder::class)->record(new RecordableRun($context->checkId, $context->claimToken, $context->startedAt, $context->startedAt->addSecond(), $outcome))->accepted)->toBeTrue();
}

function runSitemap(CheckContext $context): CheckRun
{
    Queue::fake();
    $check = Check::findOrFail($context->checkId);
    expect(app(ClaimService::class)->runNow($check->id, RunOrigin::System))->not->toBeNull();
    app()->call(new RunCheck($check->id, $check->refresh()->claim_token, 300, 'checks-crawl')->handle(...));

    return CheckRun::query()->latest('id')->firstOrFail();
}

/** @param list<string> $urls */
function sitemapXml(array $urls, bool $index = false): string
{
    $root = $index ? 'sitemapindex' : 'urlset';
    $tag = $index ? 'sitemap' : 'url';

    return '<'.$root.' xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'.implode('', array_map(static fn (string $url): string => '<'.$tag.'><loc>'.htmlspecialchars($url, ENT_XML1).'</loc></'.$tag.'>', $urls)).'</'.$root.'>';
}

function sitemapRequest(string $path = '/sitemap.xml', string $method = 'GET', bool $operator = true, ?int $maxBytes = null): FetchRequest
{
    $isProbe = ! $operator && ! str_ends_with($path, '.xml');
    $bytes = $maxBytes ?? ($isProbe ? SitemapCheck::MaxReachabilityProbeBytes : ($path === '/robots.txt' ? SitemapCheck::MaxRobotsBytes : SitemapDocumentReader::MaxBytes));

    return sitemapLibraryRequest(new FetchRequest('http://fixtures.test'.$path, $method, maxWireBytes: $bytes, maxDecodedBytes: $bytes,
        redirects: $operator ? RedirectPolicy::Operator : RedirectPolicy::Untrusted, siteHost: 'fixtures.test', timeoutSeconds: 10.0, acceptedStatuses: range(200, 599)));
}

/** Library integration fakes observe the public request profile, PSR-generated Host and an empty stream body. */
function sitemapLibraryRequest(FetchRequest $request): FetchRequest
{
    $message = new Request($request->method, $request->url, $request->headers, $request->body);
    $headers = $message->getHeaders();
    foreach (array_reverse(PublicRequestProfile::headers()) as $name => $value) {
        if (! $message->hasHeader($name)) {
            $headers = [$name => [$value]] + $headers;
        }
    }

    return new FetchRequest($request->url, $request->method, $headers, (string) $message->getBody(), $request->maxWireBytes, $request->maxDecodedBytes,
        $request->redirects, $request->maxRedirects, $request->siteHost, $request->timeoutSeconds, $request->acceptedStatuses, $request->strictRedirects, $request->withCertificateInfo, $request->publicTargetsOnly);
}

/** @return array<string, list<string>> */
function sitemapPublicProfile(): array
{
    return array_map(static fn (string $value): array => [$value], PublicRequestProfile::headers());
}

function fakeSitemap(string $body, int $maxBytes = SitemapDocumentReader::MaxBytes): FakeOutboundHttp
{
    $fake = (new FakeOutboundHttp)->respondWith(sitemapRequest(maxBytes: $maxBytes), new FetchResult(200, $body));
    app()->instance(OutboundHttp::class, $fake);

    return $fake;
}

it('runs through the seam and engine with guarded child sitemaps and HEAD to GET fallback', function (): void {
    Sleep::fake(syncWithCarbon: true);
    $fake = fakeSitemap(sitemapXml(['http://fixtures.test/child.xml'], true))
        ->respondWith(sitemapRequest('/child.xml', operator: false), new FetchResult(200, sitemapXml(['http://fixtures.test/page'])))
        ->respondWith(sitemapRequest('/page', 'HEAD', false), new FetchResult(405, failure: new FetchFailure(FetchFailureKind::HttpStatus, 405)))
        ->respondWith(sitemapRequest('/page', operator: false), new FetchResult(200, 'page'));

    $run = runSitemap(sitemapContext());

    expect($run->result)->toBe(RunResult::Succeeded);
    expect($run->metrics)->toEqual(['totalIssuesCount' => 0, 'totalUrlCount' => 1, 'hasIssues' => false]);
    $row = DB::table('sitemap_snapshots')->sole();
    expect($row->run_id)->toBe($run->id);
    expect($row->run_ended_at)->not->toBeNull();
    expect(json_decode($row->snapshot, true, flags: JSON_THROW_ON_ERROR))->toEqual([
        'checkUrl' => 'http://fixtures.test/sitemap.xml', 'totalIssuesCount' => 0, 'totalUrlCount' => 1, 'hasIssues' => false, 'issues' => [], 'notes' => [],
        'issue_counts' => [], 'not_verifiable' => [], 'rotation_next' => 0, 'carried_count' => 0,
        'sitemapIndexes' => [['url' => 'http://fixtures.test/sitemap.xml', 'issues' => []]],
        'sitemaps' => [['url' => 'http://fixtures.test/child.xml', 'urlCount' => 1, 'checkedReachabilityOfAllUrls' => true, 'issuesCount' => 0, 'issues' => []]],
        'reading_limit' => null, 'time_limit' => null,
    ]);
    expect($fake->requests)->toHaveCount(4);
});

it('passes crawler headers only for the trusted site host and treats external child indexes as untrusted', function (): void {
    $headers = [['name' => 'X-Crawler-Key', 'value' => 'first'], ['name' => 'X-Crawler-Key', 'value' => 'second']];
    $fake = (new FakeOutboundHttp)->respondWith(sitemapLibraryRequest(new FetchRequest('http://fixtures.test/sitemap.xml', headers: ['x-crawler-key' => ['first', 'second']],
        maxWireBytes: SitemapDocumentReader::MaxBytes, maxDecodedBytes: SitemapDocumentReader::MaxBytes, redirects: RedirectPolicy::Operator, siteHost: 'fixtures.test', timeoutSeconds: 10.0, acceptedStatuses: range(200, 599))),
        new FetchResult(200, sitemapXml(['http://external.fixtures.test/child.xml'], true)))
        ->respondWith(sitemapLibraryRequest(new FetchRequest('http://external.fixtures.test/child.xml', maxWireBytes: SitemapDocumentReader::MaxBytes, maxDecodedBytes: SitemapDocumentReader::MaxBytes,
            redirects: RedirectPolicy::Untrusted, siteHost: 'fixtures.test', timeoutSeconds: 10.0, acceptedStatuses: range(200, 599))), new FetchResult(200, sitemapXml(['http://external.fixtures.test/page'])))
        ->respondWith(sitemapLibraryRequest(new FetchRequest('http://external.fixtures.test/page', 'HEAD', maxWireBytes: SitemapCheck::MaxReachabilityProbeBytes, maxDecodedBytes: SitemapCheck::MaxReachabilityProbeBytes,
            redirects: RedirectPolicy::Untrusted, siteHost: 'fixtures.test', timeoutSeconds: 10.0, acceptedStatuses: range(200, 599))), new FetchResult(200));
    app()->instance(OutboundHttp::class, $fake);
    $context = sitemapContext();
    $context = new CheckContext($context->siteId, $context->checkId, $context->runId, $context->claimToken, $context->url, $context->startedAt, $context->deadline, [], $headers, null);
    acceptSitemap($context);
    expect(CheckRun::query()->sole()->result)->toBe(RunResult::Succeeded);
    expect($fake->requests)->toHaveCount(3);
    expect(DB::table('sitemap_snapshots')->value('snapshot'))->not->toContain('first', 'second');
});

it('grants crawler headers only to discovered targets on the site origin', function (): void {
    $context = sitemapContext(['speed' => 'fastest']);
    $headers = ['x-crawler-key' => ['origin-secret42']];
    Site::findOrFail($context->siteId)->update(['url' => 'https://fixtures.test', 'crawler_headers' => [['name' => 'X-Crawler-Key', 'value' => 'origin-secret42']]]);
    $children = ['http://fixtures.test/child.xml', 'https://fixtures.test:8443/child.xml', 'https://fixtures.test/child.xml', 'https://fixtures.test:443/child.xml'];
    $fake = (new FakeOutboundHttp)->respondUsing(static function (FetchRequest $request) use ($children): FetchResult {
        if ($request->url === 'https://fixtures.test/sitemap.xml') {
            return new FetchResult(200, sitemapXml($children, true));
        }

        return $request->method === 'HEAD' ? new FetchResult(200) : new FetchResult(200, sitemapXml([str_replace('/child.xml', '/page', $request->url)]));
    });
    app()->instance(OutboundHttp::class, $fake);
    $run = runSitemap($context);
    $requests = [];
    foreach ($fake->requests as $request) {
        $requests[$request['request']->url] = $request['request']->headers;
    }

    $generated = [...sitemapPublicProfile(), 'Host' => ['fixtures.test']];
    $alternate = [...sitemapPublicProfile(), 'Host' => ['fixtures.test:8443']];
    expect($requests['http://fixtures.test/child.xml'])->toBe($generated);
    expect($requests['https://fixtures.test:8443/child.xml'])->toBe($alternate);
    expect($requests['http://fixtures.test/page'])->toBe($generated);
    expect($requests['https://fixtures.test:8443/page'])->toBe($alternate);
    expect($requests['https://fixtures.test/child.xml'])->toBe($generated + $headers);
    expect($requests['https://fixtures.test/page'])->toBe($generated + $headers);
    expect($requests[(string) new PsrUri('https://fixtures.test:443/child.xml')])->toBe($generated + $headers);
    expect($requests[(string) new PsrUri('https://fixtures.test:443/page')])->toBe($generated + $headers);
    expect($run->result)->toBe(RunResult::Succeeded);
    expect($run->metrics['totalUrlCount'])->toBe(3);
});

it('fails malformed XML and bare gzip bombs before any listed target is fetched', function (string $body, string $issue): void {
    $fake = fakeSitemap($body);
    $context = sitemapContext();

    acceptSitemap($context);

    expect(CheckRun::query()->sole()->result)->toBe(RunResult::Failed);
    expect(app(CheckRegistry::class)->get(CheckKey::Sitemap)->persistence()->baseline($context->checkId)['issues'])->toEqual([['url' => 'http://fixtures.test/sitemap.xml', 'type' => $issue]]);
    expect($fake->requests)->toHaveCount(1);
})->with([
    'malformed' => ['<urlset><url>', 'sitemap.issue.invalid'],
    'wrong root' => ['<html><url><loc>http://fixtures.test/page</loc></url></html>', 'sitemap.issue.invalid'],
    'missing location' => ['<urlset><url/></urlset>', 'sitemap.issue.invalid'],
    'invalid scheme' => ['<urlset><url><loc>file:///etc/passwd</loc></url></urlset>', 'sitemap.issue.invalid'],
    'XXE' => ['<!DOCTYPE urlset [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><urlset><url><loc>&xxe;</loc></url></urlset>', 'sitemap.issue.invalid'],
    'truncated gzip' => [substr(gzencode('<urlset/>'), 0, -4), 'sitemap.issue.invalid'],
]);

it('maps typed operator fetch failures without confusing invalid configuration with target downtime', function (FetchFailureKind $kind, string $issue): void {
    $fake = new FakeOutboundHttp;
    app()->instance(OutboundHttp::class, $fake);
    $status = $kind === FetchFailureKind::HttpStatus ? 404 : null;
    $fake->respondWith(sitemapRequest('/custom.xml'), new FetchResult($status, failure: new FetchFailure($kind, $status)));
    $context = sitemapContext(['path' => '/custom.xml']);

    $run = runSitemap($context);

    if ($kind === FetchFailureKind::InvalidRequest) {
        expect($run->result)->toBe(RunResult::Errored);
        expect($run->error)->toContain('invalid_request');
        expect(DB::table('sitemap_snapshots')->count())->toBe(0);
    } else {
        expect($run->result)->toBe(RunResult::Failed);
        if ($kind === FetchFailureKind::HttpStatus) {
            expect($run->summary)->toBe('sitemap.summary.not_found')
                ->and($run->summary_params)->toBe(['path' => 'custom.xml']);
        }
        expect(app(CheckRegistry::class)->get(CheckKey::Sitemap)->persistence()->baseline($context->checkId)['issues'])->toEqual([
            ['url' => 'http://fixtures.test/custom.xml', 'type' => $issue, 'kind' => $kind->value, 'status' => $status],
        ]);
    }
})->with([
    [FetchFailureKind::Timeout, 'sitemap.issue.unreachable'], [FetchFailureKind::Tls, 'sitemap.issue.unreachable'],
    [FetchFailureKind::Dns, 'sitemap.issue.unreachable'], [FetchFailureKind::Connect, 'sitemap.issue.unreachable'],
    [FetchFailureKind::HttpStatus, 'sitemap.issue.unreachable'],
    [FetchFailureKind::PrivateTarget, 'sitemap.issue.blocked'], [FetchFailureKind::RedirectBlocked, 'sitemap.issue.blocked'],
    [FetchFailureKind::TooManyRedirects, 'sitemap.issue.unreachable'],
    [FetchFailureKind::InvalidRequest, ''],
]);

it('reports HTTP statuses as sitemap issues with localized counts instead of engine errors', function (int $status, string $locale, string $headline, string $historyLabel, string $problem, string $target): void {
    app()->setLocale($locale);
    $failure = new FetchResult($status, failure: new FetchFailure(FetchFailureKind::HttpStatus, $status));
    $fake = $target === 'document'
        ? (new FakeOutboundHttp)->respondWith(sitemapRequest('/custom.xml'), $failure)
        : fakeSitemap(sitemapXml(['http://fixtures.test/page']))
            ->respondWith(sitemapRequest('/page', 'HEAD', false), $failure)
            ->respondWith(sitemapRequest('/page', operator: false), $failure);
    app()->instance(OutboundHttp::class, $fake);

    $run = runSitemap(sitemapContext(['speed' => 'fastest', 'path' => $target === 'document' ? '/custom.xml' : '/sitemap.xml']));

    expect($run->error)->toBeNull();
    expect($run->result)->toBe(RunResult::Failed)
        ->and($run->summary)->toBe($status === 404 ? ($target === 'document' ? 'sitemap.summary.not_found' : 'sitemap.summary.url_404') : 'sitemap.summary.issue')
        ->and($run->summary_params)->toBe($status === 404 && $target === 'document' ? ['path' => 'custom.xml'] : ['count' => 1]);
    $snapshot = json_decode(DB::table('sitemap_snapshots')->where('run_id', $run->id)->sole()->snapshot, true, flags: JSON_THROW_ON_ERROR);
    expect($snapshot['issue_counts'])->toBe(['http_'.$status => 1])
        ->and($snapshot['issues'])->toEqual([[
            'url' => 'http://fixtures.test/'.($target === 'document' ? 'custom.xml' : 'page'),
            'type' => 'sitemap.issue.unreachable', 'kind' => 'http_status', 'status' => $status,
        ]]);
    $type = app(CheckRegistry::class)->get(CheckKey::Sitemap);
    $input = new CheckRunPresentationInput($run->result, $run->evidence, $run->metrics, $run->summary, $run->summary_params);
    $presentation = app(CheckRunPresentations::class)->forRun(Check::findOrFail($run->check_id), $run);
    expect(CheckHeadline::format($presentation, $locale))->toBe($headline);
    expect(__($presentation->history_label->key, $presentation->history_label->params, $locale))->toBe($historyLabel);
    $mail = $type->mailEvidence($input, $run->ended_at, $locale, 'UTC', new MailEventFacts('check.result_changed', [], $run->check_id, null, null, $run->reference()));
    expect($mail[0]->rows[0][1]->text)->toBe((string) $status);
    $export = DB::transaction(fn (): array => [...app(SitemapPersistence::class)->exportFindings(CheckKey::Sitemap, $run->check_id, $run->reference())]);
    expect($export[0]['result'])->toBe($status.' · '.$problem);
    expect($fake->requests)->toHaveCount($target === 'document' ? 1 : 3);
})->with([
    [404, 'en', '1 sitemap URL returns 404.', 'HTTP 404', 'URL did not return HTTP 200.'],
    [404, 'de', '1 Sitemap-URL antwortet mit 404.', 'HTTP 404', 'URL hat nicht mit HTTP 200 geantwortet.'],
    [600, 'en', '1 sitemap URL returns HTTP 600.', 'HTTP 600', 'URL did not return HTTP 200.'],
    [600, 'de', '1 Sitemap-URL antwortet mit HTTP 600.', 'HTTP 600', 'URL hat nicht mit HTTP 200 geantwortet.'],
    [999, 'en', '1 sitemap URL returns HTTP 999.', 'HTTP 999', 'URL did not return HTTP 200.'],
    [999, 'de', '1 Sitemap-URL antwortet mit HTTP 999.', 'HTTP 999', 'URL hat nicht mit HTTP 200 geantwortet.'],
])->with(['page', 'document']);

it('keeps the fake HTTP seam rejecting out-of-range statuses without staging findings', function (int $status): void {
    fakeSitemap(sitemapXml(['http://fixtures.test/page']))
        ->respondWith(sitemapRequest('/page', 'HEAD', false), new FetchResult($status, failure: new FetchFailure(FetchFailureKind::HttpStatus, $status)))
        ->respondWith(sitemapRequest('/page', operator: false), new FetchResult($status, failure: new FetchFailure(FetchFailureKind::HttpStatus, $status)));

    $run = runSitemap(sitemapContext(['speed' => 'fastest']));

    expect($run->result)->toBe(RunResult::Errored)
        ->and(json_decode($run->error, true, flags: JSON_THROW_ON_ERROR))->toBe([
            'class' => InvalidArgumentException::class, 'message' => 'Status code must be an integer value between 1xx and 5xx.',
        ]);
    expect(DB::table('sitemap_snapshots')->count())->toBe(0);
})->with([99, 1000]);

it('rejects malformed HTTP facts in retained sitemap presentations', function (mixed $status, string $key, string $message): void {
    fakeSitemap(sitemapXml(['http://fixtures.test/page']))
        ->respondWith(sitemapRequest('/page', 'HEAD', false), new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)))
        ->respondWith(sitemapRequest('/page', operator: false), new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)));
    $run = runSitemap(sitemapContext(['speed' => 'fastest']));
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
    fakeSitemap(sitemapXml(['http://fixtures.test/page']))
        ->respondWith(sitemapRequest('/page', 'HEAD', false), new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)))
        ->respondWith(sitemapRequest('/page', operator: false), new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)));
    $context = sitemapContext(['speed' => 'fastest']);
    $run = runSitemap($context);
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

    $strip = collect($this->actingAs($owner)->get('/sites/'.$context->siteId)->assertOk()->inertiaProps()['site']['checks'])->firstWhere('key', 'sitemap');
    expect($strip['presentation']['parts'][0]['key'])->toBe($run->summary);
    $this->get('/sites/'.$context->siteId.'/checks/'.$context->checkId)->assertOk();
    $api = $this->withToken($owner->createToken('findings', ['*'])->plainTextToken)->getJson('/api/findings?'.http_build_query([
        'check_id' => $context->checkId, 'run_ref' => ['id' => $run->id, 'endedAt' => $run->ended_at->utc()->format('Y-m-d\TH:i:s.u\Z')],
    ]))->assertOk();
    expect($api->json('rows'))->toBe([])
        ->and(DB::transaction(fn (): array => iterator_to_array(app(SitemapPersistence::class)->exportFindings(CheckKey::Sitemap, $context->checkId, $run->reference()), false)))->toBe([]);
});

it('presents a stored XML problem whose reason only a newer release knows as invalid XML', function (): void {
    fakeSitemap("<urlset>\n<url/></urlset>");
    $context = sitemapContext();
    $run = runSitemap($context);
    $evidence = $run->evidence;
    $evidence['issues'][0]['xml_reason'] = 'newer_reason';
    DB::table('check_runs')->where('id', $run->id)->update(['evidence' => json_encode($evidence, JSON_THROW_ON_ERROR)]);

    $strip = collect($this->actingAs(User::factory()->owner()->create())->get('/sites/'.$context->siteId)->assertOk()->inertiaProps()['site']['checks'])->firstWhere('key', 'sitemap');

    expect($strip['presentation']['parts'][0]['key'])->toBe('sitemap.presentation.invalid_xml');
});

it('refuses an issue type this release does not know when a run stages its snapshot', function (): void {
    fakeSitemap(sitemapXml(['http://fixtures.test/page']))->respondWith(sitemapRequest('/page', 'HEAD', false), new FetchResult(200));
    $context = sitemapContext(['speed' => 'fastest']);
    $type = app(CheckRegistry::class)->get(CheckKey::Sitemap);
    $type->execute($context);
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
    fakeSitemap(sitemapXml(['http://fixtures.test/page']))->respondWith(sitemapRequest('/page', 'HEAD', false), new FetchResult(200));
    $context = sitemapContext(['speed' => 'fastest']);
    $type = app(CheckRegistry::class)->get(CheckKey::Sitemap);
    $type->execute($context);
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

it('records the default sitemap as not published when neither the path nor robots advertises one', function (): void {
    $fake = (new FakeOutboundHttp)
        ->respondWith(sitemapRequest(), new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)))
        ->respondWith(sitemapRequest('/robots.txt'), new FetchResult(200, "User-agent: *\nDisallow:\n"));
    app()->instance(OutboundHttp::class, $fake);

    $run = runSitemap(sitemapContext());

    expect($run->result)->toBe(RunResult::Succeeded)
        ->and($run->summary)->toBe('sitemap.not_published')
        ->and($run->summary_params)->toBe([])
        ->and($run->metrics)->toBe(['hasIssues' => false, 'totalUrlCount' => 0, 'totalIssuesCount' => 0])
        ->and($fake->requests)->toHaveCount(2);
});

it('records discovered invalid URLs as issues but propagates header configuration failures', function (bool $headerFailure): void {
    $fake = fakeSitemap(sitemapXml(['http://fixtures.test/page']))->respondWith(sitemapRequest('/page', 'HEAD', false),
        new FetchResult(failure: new FetchFailure(FetchFailureKind::InvalidRequest, headerName: $headerFailure ? 'Host' : null, headerPosition: $headerFailure ? 0 : null)));
    $context = sitemapContext(['speed' => 'fastest']);

    $run = runSitemap($context);

    expect($run->result)->toBe($headerFailure ? RunResult::Errored : RunResult::Failed);
    if (! $headerFailure) {
        expect(app(CheckRegistry::class)->get(CheckKey::Sitemap)->persistence()->baseline($context->checkId)['issues'])->toEqual([
            ['url' => 'http://fixtures.test/page', 'type' => 'sitemap.issue.invalid_url', 'kind' => 'invalid_request', 'status' => null],
        ]);
    }
    expect($fake->requests)->toHaveCount(2);
})->with([false, true]);

it('caps reachability without presenting unchecked URLs as checked', function (): void {
    $pages = array_map(static fn (int $index): string => 'http://fixtures.test/page-'.$index, range(1, 102));
    $fake = fakeSitemap(sitemapXml($pages));
    foreach (array_slice($pages, 0, 100) as $page) {
        $fake->respondWith(sitemapRequest(substr($page, strlen('http://fixtures.test')), 'HEAD', false), new FetchResult(200));
    }
    config(['sitemap.max_urls' => 101]);
    acceptSitemap(sitemapContext(['speed' => 'fastest', 'urls_per_run' => '100']));
    $snapshot = json_decode(DB::table('sitemap_snapshots')->value('snapshot'), true, flags: JSON_THROW_ON_ERROR);
    expect($snapshot['totalUrlCount'])->toBe(101);
    expect($snapshot['sitemaps'][0]['checkedReachabilityOfAllUrls'])->toBeFalse();
    expect($snapshot['issues'])->toBe([])
        ->and($snapshot['reading_limit'])->toEqual(['urls_read' => 101, 'documents_read' => 1, 'documents_total' => 1, 'documents_total_is_minimum' => false, 'limits' => [['reason' => 'url_limit', 'limit' => 101]]]);
    expect($fake->requests)->toHaveCount(101);
});

it('checks structure only without page requests and carries earlier page findings forward', function (): void {
    $fake = (new FakeOutboundHttp)->respondUsing(static fn (FetchRequest $request): FetchResult => match ($request->url) {
        'http://fixtures.test/sitemap.xml' => new FetchResult(200, sitemapXml(['http://fixtures.test/child.xml', 'http://fixtures.test/missing.xml'], true)),
        'http://fixtures.test/child.xml' => new FetchResult(200, sitemapXml(['http://fixtures.test/broken', 'http://fixtures.test/fine'])),
        'http://fixtures.test/fine' => new FetchResult(200),
        default => new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)),
    });
    app()->instance(OutboundHttp::class, $fake);
    $context = sitemapContext(['speed' => 'fastest']);
    runSitemap($context);
    $incident = Incident::where('check_id', $context->checkId)->sole();
    $broken = ['kind' => 'http_status', 'status' => 404, 'type' => 'sitemap.issue.unreachable', 'url' => 'http://fixtures.test/broken'];
    $missing = ['kind' => 'http_status', 'status' => 404, 'type' => 'sitemap.issue.unreachable', 'url' => 'http://fixtures.test/missing.xml'];
    Check::findOrFail($context->checkId)->update(['config' => app(CheckRegistry::class)->get(CheckKey::Sitemap)->definition()->configSchema->validateConfig(['speed' => 'fastest', 'urls_per_run' => '0'])]);
    $fake->requests = [];

    $run = runSitemap($context);

    expect(array_map(static fn (array $entry): string => $entry['request']->method.' '.$entry['request']->url, $fake->requests))
        ->toBe(['GET http://fixtures.test/sitemap.xml', 'GET http://fixtures.test/child.xml', 'GET http://fixtures.test/missing.xml']);
    expect($run->result)->toBe(RunResult::Failed);
    $row = DB::table('sitemap_snapshots')->where('run_id', $run->id)->sole();
    expect(json_decode($row->snapshot, true)['issues'])->toEqual([$missing]);
    expect(DB::table('sitemap_findings')->where('snapshot_id', $row->id)->where('status', 'broken')->orderBy('url')->get(['url', 'carried_forward'])->map(fn (object $finding): array => (array) $finding)->all())
        ->toBe([['url' => 'http://fixtures.test/broken', 'carried_forward' => true], ['url' => 'http://fixtures.test/missing.xml', 'carried_forward' => false]]);
    expect(app(CheckRegistry::class)->get(CheckKey::Sitemap)->persistence()->baseline($context->checkId)['issues'])->toEqual([$broken, $missing]);
    expect(Event::where('type', 'sitemap.issues_changed')->count())->toBe(0);
    expect($incident->refresh()->resolved_at)->toBeNull();

    // The carried finding is listed, marked, and counted wherever the run's findings surface.
    $owner = User::factory()->create();
    $owner->assignRole('Owner');
    $this->actingAs($owner)->get('/sites/'.$context->siteId.'/checks/'.$context->checkId)->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->where('detail.issues', [[...$missing, 'carried_forward' => false], [...$broken, 'carried_forward' => true]])
        ->where('detail.issues_pagination.total', 2));
    $presentation = app(CheckRunPresentations::class)->forRun(Check::findOrFail($context->checkId), $run);
    expect(CheckHeadline::format($presentation, 'en'))->toBe('1 sitemap URL returns 404, 1 earlier sitemap issue not rechecked in this run.');
    $mail = app(CheckRegistry::class)->get(CheckKey::Sitemap)->mailEvidence(new CheckRunPresentationInput($run->result, $run->evidence, $run->metrics, $run->summary, $run->summary_params),
        $run->ended_at, 'en', 'UTC', new MailEventFacts('check.result_changed', [], $run->check_id, null, null, $run->reference()));
    expect($mail[1]->text)->toBe('1 earlier issue was not rechecked in this run; the check page lists it.');
    $api = $this->withToken($owner->createToken('findings', ['*'])->plainTextToken)->getJson('/api/findings?'.http_build_query([
        'check_id' => $context->checkId, 'run_ref' => ['id' => $run->id, 'endedAt' => $run->ended_at->utc()->format('Y-m-d\TH:i:s.u\Z')],
    ]))->assertOk();
    expect(collect($api->json('rows'))->where('status', 'broken')->map(static fn (array $finding): array => [$finding['url'], $finding['carried_forward']])->values()->all())
        ->toBe([[$missing['url'], false], [$broken['url'], true]]);
    $export = DB::transaction(fn (): array => iterator_to_array(app(SitemapPersistence::class)->exportFindings(CheckKey::Sitemap, $context->checkId, $run->reference()), false));
    expect(array_column(array_slice($export, 0, 2), 'result', 'url'))->toBe([$missing['url'] => '404 · URL did not return HTTP 200.', $broken['url'] => '404 · URL did not return HTTP 200. · Not rechecked in this run']);
});

/** @return list<string> */
function sitemapPages(int $count): array
{
    return array_map(static fn (int $index): string => 'http://fixtures.test/page-'.$index, range(1, $count));
}

/** @return list<string> */
function probedSitemapPages(FakeOutboundHttp $fake): array
{
    $probed = array_map(static fn (array $entry): string => $entry['request']->url, array_filter($fake->requests, static fn (array $entry): bool => $entry['request']->method === 'HEAD'));
    $fake->requests = [];

    return array_values($probed);
}

it('rotates the probe window through the discovered list and wraps around', function (): void {
    $fake = (new FakeOutboundHttp)->respondUsing(static fn (FetchRequest $request): FetchResult => $request->url === 'http://fixtures.test/sitemap.xml'
        ? new FetchResult(200, sitemapXml(sitemapPages(250))) : new FetchResult(200));
    app()->instance(OutboundHttp::class, $fake);
    $context = sitemapContext(['speed' => 'fastest', 'urls_per_run' => '100']);

    foreach ([[1, 100], [101, 200], [201, 250], [1, 100]] as [$first, $last]) {
        expect(runSitemap($context)->result)->toBe(RunResult::Succeeded);
        expect(probedSitemapPages($fake))->toBe(array_slice(sitemapPages(250), $first - 1, $last - $first + 1));
    }
});

it('reports probed URLs of its window as run progress', function (): void {
    $fake = (new FakeOutboundHttp)->respondUsing(static fn (FetchRequest $request): FetchResult => $request->url === 'http://fixtures.test/sitemap.xml'
        ? new FetchResult(200, sitemapXml(sitemapPages(250))) : new FetchResult(200));
    app()->instance(OutboundHttp::class, $fake);
    $context = sitemapContext(['speed' => 'fastest', 'urls_per_run' => '100']);

    runSitemap($context);

    expect(CheckRunAttempt::query()->where('check_id', $context->checkId)->sole()->only(['progress_total', 'phase_label']))
        ->toBe(['progress_total' => 100, 'phase_label' => 'sitemap']);
});

it('broadcasts run progress between the chunks of one probe batch', function (): void {
    $broadcastBeforeThirdChunk = null;
    $elapsed = FakeMonotonicClock::use();
    $fake = (new FakeOutboundHttp)->respondUsing(static function (FetchRequest $request) use (&$broadcastBeforeThirdChunk, $elapsed): FetchResult {
        if ($request->url === 'http://fixtures.test/sitemap.xml') {
            return new FetchResult(200, sitemapXml(sitemapPages(300)));
        }
        // Each chunk of 100 probes takes longer than the one-second progress throttle.
        if (in_array($request->url, ['http://fixtures.test/page-1', 'http://fixtures.test/page-101'], true)) {
            $elapsed->advanceSeconds(2);
        }
        // Page 50 refuses HEAD; it counts as checked only once its fallback GET answers, after the HEAD chunks.
        if ($request->url === 'http://fixtures.test/page-50') {
            if ($request->method === 'HEAD') {
                return new FetchResult(405, failure: new FetchFailure(FetchFailureKind::HttpStatus, 405));
            }
            $elapsed->advanceSeconds(2);
        }
        if ($request->url === 'http://fixtures.test/page-201') {
            $broadcastBeforeThirdChunk = Queue::pushed(BroadcastLiveSignal::class)
                ->map(static fn (BroadcastLiveSignal $job): ?array => $job->signal->run)
                ->filter(static fn (?array $run): bool => $run !== null && $run['phase'] === 'progress' && ($run['phase_label'] ?? null) === 'sitemap')
                ->map(static fn (array $run): array => [$run['progress_n'], $run['progress_total'], $run['attempt_id']])
                ->values()->all();
        }

        return new FetchResult(200);
    });
    app()->instance(OutboundHttp::class, $fake);
    // A window of 500 probes the whole 300-URL list in one batch.
    $context = sitemapContext(['speed' => 'fastest', 'urls_per_run' => '500']);

    runSitemap($context);

    $attemptId = CheckRunAttempt::query()->where('check_id', $context->checkId)->sole()->id;
    expect($broadcastBeforeThirdChunk)->toBe([[0, 300, $attemptId], [99, 300, $attemptId], [199, 300, $attemptId]])
        ->and(CheckRunAttempt::query()->findOrFail($attemptId)->progress_done)->toBe(300);
});

it('reports the sitemap files as run progress while it reads them', function (): void {
    $whileReading = null;
    $fake = (new FakeOutboundHttp)->respondUsing(static function (FetchRequest $request, CheckContext $context) use (&$whileReading): FetchResult {
        if ($request->url === 'http://fixtures.test/sitemap.xml') {
            return new FetchResult(200, sitemapXml(['http://fixtures.test/child.xml'], true));
        }
        if ($request->url === 'http://fixtures.test/child.xml') {
            $whileReading = CheckRunAttempt::query()->where('check_id', $context->checkId)->sole()->only(['progress_done', 'progress_total', 'phase_label']);

            return new FetchResult(200, sitemapXml(['http://fixtures.test/page']));
        }

        return new FetchResult(200);
    });
    app()->instance(OutboundHttp::class, $fake);

    runSitemap(sitemapContext(['speed' => 'fastest']));

    expect($whileReading)->toBe(['progress_done' => 0, 'progress_total' => 1, 'phase_label' => 'sitemap_files']);
});

it('rechecks an open finding outside the rotation window in the next run until it recovers', function (): void {
    $brokenPage = true;
    $fake = (new FakeOutboundHttp)->respondUsing(static function (FetchRequest $request) use (&$brokenPage): FetchResult {
        if ($request->url === 'http://fixtures.test/sitemap.xml') {
            return new FetchResult(200, sitemapXml(sitemapPages(250)));
        }

        return $brokenPage && $request->url === 'http://fixtures.test/page-7' ? new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)) : new FetchResult(200);
    });
    app()->instance(OutboundHttp::class, $fake);
    $context = sitemapContext(['speed' => 'fastest', 'urls_per_run' => '100']);
    $store = app(CheckRegistry::class)->get(CheckKey::Sitemap)->persistence();
    $broken = ['kind' => 'http_status', 'status' => 404, 'type' => 'sitemap.issue.unreachable', 'url' => 'http://fixtures.test/page-7'];

    expect(runSitemap($context)->result)->toBe(RunResult::Failed);
    expect(probedSitemapPages($fake))->toContain('http://fixtures.test/page-7');
    $incident = Incident::where('check_id', $context->checkId)->sole();

    // Still broken: re-confirmed by this run, not carried; the rotation continues with the rest of the window.
    $run = runSitemap($context);
    expect($run->result)->toBe(RunResult::Failed);
    expect(probedSitemapPages($fake))->toBe(['http://fixtures.test/page-7', ...array_slice(sitemapPages(250), 100, 99)]);
    expect($run->evidence['issues'])->toEqual([$broken])->and($run->evidence['carried_count'])->toBe(0);
    expect(DB::table('sitemap_findings')->where('status', 'broken')->where('snapshot_id', DB::table('sitemap_snapshots')->where('run_id', $run->id)->value('id'))->pluck('carried_forward')->all())->toBe([false]);
    expect(Event::where('type', 'sitemap.issues_changed')->count())->toBe(0);

    // Fixed: it clears in the next run although the rotation window has moved on.
    $brokenPage = false;
    expect(runSitemap($context)->result)->toBe(RunResult::Succeeded);
    expect(probedSitemapPages($fake))->toBe(['http://fixtures.test/page-7', ...array_slice(sitemapPages(250), 199, 51)]);
    expect($store->baseline($context->checkId)['issues'])->toBe([]);
    expect($incident->refresh()->resolved_at)->not->toBeNull();
    expect(Event::where('type', 'sitemap.issues_changed')->sole()->payload['resolved'])->toEqual([$broken]);
});

it('rechecks open findings with at most half the window and carries the rest', function (): void {
    $fake = (new FakeOutboundHttp)->respondUsing(static fn (FetchRequest $request): FetchResult => match (true) {
        $request->url === 'http://fixtures.test/sitemap.xml' => new FetchResult(200, sitemapXml(sitemapPages(250))),
        in_array($request->url, [...array_slice(sitemapPages(250), 0, 60), ...array_slice(sitemapPages(250), 150, 10)], true) => new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)),
        default => new FetchResult(200),
    });
    app()->instance(OutboundHttp::class, $fake);
    $context = sitemapContext(['speed' => 'fastest', 'urls_per_run' => '100']);
    runSitemap($context);
    $incident = Incident::where('check_id', $context->checkId)->sole();
    $fake->requests = [];

    $run = runSitemap($context);

    expect(probedSitemapPages($fake))->toBe([...array_slice(sitemapPages(250), 0, 50), ...array_slice(sitemapPages(250), 100, 50)]);
    expect($run->result)->toBe(RunResult::Failed)
        ->and($run->evidence['totalIssuesCount'])->toBe(50)->and($run->evidence['carried_count'])->toBe(10);
    $carried = DB::table('sitemap_findings')->where('status', 'broken')->where('carried_forward', true)
        ->where('snapshot_id', DB::table('sitemap_snapshots')->where('run_id', $run->id)->value('id'))->pluck('url')->sort()->values()->all();
    expect($carried)->toBe(collect(array_slice(sitemapPages(250), 50, 10))->sort()->values()->all());
    expect(app(SitemapPersistence::class)->rotationStart($context->checkId))->toBe(150);
    expect(Event::where('type', 'sitemap.issues_changed')->count())->toBe(0)
        ->and($incident->refresh()->resolved_at)->toBeNull();

    // Unrelated new failures are announced; the carried URLs are not announced again.
    runSitemap($context);
    expect(Arr::only(Event::where('type', 'sitemap.issues_changed')->sole()->payload, ['new', 'resolved']))->toEqual([
        'new' => array_map(static fn (string $url): array => ['kind' => 'http_status', 'status' => 404, 'type' => 'sitemap.issue.unreachable', 'url' => $url], array_slice(sitemapPages(250), 150, 10)),
        'resolved' => [],
    ]);
});

it('advances the rotation in max mode when open findings exceed what a run can probe', function (): void {
    $fake = (new FakeOutboundHttp)->respondUsing(function (FetchRequest $request): FetchResult {
        if ($request->url === 'http://fixtures.test/sitemap.xml') {
            return new FetchResult(200, sitemapXml(sitemapPages(300)));
        }
        // One second per request: a run fits one batch of 100.
        $this->travel(1)->seconds();

        return in_array($request->url, array_slice(sitemapPages(300), 0, 150), true) ? new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)) : new FetchResult(200);
    });
    app()->instance(OutboundHttp::class, $fake);
    $context = sitemapContext(['speed' => 'fastest', 'urls_per_run' => 'max']);
    runSitemap($context);
    expect(probedSitemapPages($fake))->toBe(array_slice(sitemapPages(300), 0, 100));

    $run = runSitemap($context);

    expect(probedSitemapPages($fake))->toBe([...array_slice(sitemapPages(300), 0, 50), ...array_slice(sitemapPages(300), 100, 50)]);
    expect($run->result)->toBe(RunResult::Failed)->and($run->evidence['carried_count'])->toBe(50);
    expect(app(SitemapPersistence::class)->rotationStart($context->checkId))->toBe(150);
});

it('keeps a rechecked finding carried when the URL now answers with a rate limit', function (): void {
    $answer = new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404));
    $fake = (new FakeOutboundHttp)->respondUsing(static function (FetchRequest $request) use (&$answer): FetchResult {
        return match ($request->url) {
            'http://fixtures.test/sitemap.xml' => new FetchResult(200, sitemapXml(['http://fixtures.test/broken', 'http://fixtures.test/fine'])),
            'http://fixtures.test/broken' => $answer,
            default => new FetchResult(200),
        };
    });
    app()->instance(OutboundHttp::class, $fake);
    $context = sitemapContext(['speed' => 'fastest', 'urls_per_run' => '100']);
    runSitemap($context);
    $answer = new FetchResult(429);

    $run = runSitemap($context);

    expect($run->result)->toBe(RunResult::Failed)
        ->and($run->evidence['issues'])->toBe([])->and($run->evidence['carried_count'])->toBe(1);
    expect(DB::table('sitemap_findings')->where('status', 'broken')->where('snapshot_id', DB::table('sitemap_snapshots')->where('run_id', $run->id)->value('id'))->pluck('carried_forward')->all())->toBe([true]);
    expect(CheckHeadline::format(app(CheckRunPresentations::class)->forRun(Check::findOrFail($context->checkId), $run), 'en'))->toBe('1 earlier sitemap issue not rechecked in this run, 1 URL not verifiable.');
    $mail = app(CheckRegistry::class)->get(CheckKey::Sitemap)->mailEvidence(new CheckRunPresentationInput($run->result, $run->evidence, $run->metrics, $run->summary, $run->summary_params),
        $run->ended_at, 'en', 'UTC', new MailEventFacts('check.result_changed', [], $run->check_id, null, null, $run->reference()));
    expect(array_map(static fn (object $block): string => $block::class, $mail))->not->toContain(TableBlock::class);
});

it('lists the carried rows of a run recorded before carried_count', function (): void {
    $broken = array_slice(sitemapPages(9), 0, 8);
    $fake = (new FakeOutboundHttp)->respondUsing(static fn (FetchRequest $request): FetchResult => match (true) {
        $request->url === 'http://fixtures.test/sitemap.xml' => new FetchResult(200, sitemapXml(sitemapPages(9))),
        in_array($request->url, $broken, true) => new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)),
        default => new FetchResult(200),
    });
    app()->instance(OutboundHttp::class, $fake);
    $context = sitemapContext(['speed' => 'fastest', 'urls_per_run' => '100']);
    runSitemap($context);
    Check::findOrFail($context->checkId)->update(['config' => app(CheckRegistry::class)->get(CheckKey::Sitemap)->definition()->configSchema->validateConfig(['speed' => 'fastest', 'urls_per_run' => '0'])]);
    $run = runSitemap($context);
    // Shaped like a run recorded before the count existed: no current issues, eight carried rows.
    $evidence = $run->evidence;
    unset($evidence['carried_count']);
    $run->forceFill(['evidence' => $evidence])->save();
    expect($run->refresh()->evidence)->not->toHaveKey('carried_count')->and($run->evidence['issues'])->toBe([]);
    $owner = User::factory()->create();
    $owner->assignRole('Owner');

    $this->actingAs($owner)->get('/sites/'.$context->siteId.'/checks/'.$context->checkId)->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->where('detail.carried_count', 8)->where('detail.issues_pagination.total', 8)
        ->where('detail.issues', array_map(static fn (string $url): array => ['kind' => 'http_status', 'status' => 404, 'type' => 'sitemap.issue.unreachable', 'url' => $url, 'carried_forward' => true], $broken)));
});

it('restarts the rotation at the first URL when the sitemap shrinks below the cursor', function (): void {
    $count = 250;
    $fake = (new FakeOutboundHttp)->respondUsing(static function (FetchRequest $request) use (&$count): FetchResult {
        return $request->url === 'http://fixtures.test/sitemap.xml' ? new FetchResult(200, sitemapXml(sitemapPages($count))) : new FetchResult(200);
    });
    app()->instance(OutboundHttp::class, $fake);
    $context = sitemapContext(['speed' => 'fastest', 'urls_per_run' => '100']);
    runSitemap($context);
    runSitemap($context);
    $fake->requests = [];
    $count = 150;

    expect(runSitemap($context)->result)->toBe(RunResult::Succeeded);
    expect(probedSitemapPages($fake))->toBe(array_slice(sitemapPages(150), 0, 100));
    expect(runSitemap($context)->result)->toBe(RunResult::Succeeded);
    expect(probedSitemapPages($fake))->toBe(array_slice(sitemapPages(150), 100));
});

it('probes as many URLs as fit the remaining budget and restarts at the batch that overran the deadline', function (): void {
    $slow = 'http://fixtures.test/page-1';
    $expire = null;
    $fake = (new FakeOutboundHttp)->respondUsing(function (FetchRequest $request, CheckContext $active) use (&$slow, &$expire): FetchResult {
        if ($request->url === 'http://fixtures.test/sitemap.xml') {
            return new FetchResult(200, sitemapXml(sitemapPages(250)));
        }
        if ($request->url === $slow) {
            // A slow first batch leaves less than twice its duration plus the reserve.
            $this->travel(150)->seconds();
        }
        if ($request->url === $expire) {
            $this->travelTo($active->deadline);
        }

        return new FetchResult(200);
    });
    app()->instance(OutboundHttp::class, $fake);
    $context = sitemapContext(['speed' => 'fastest', 'urls_per_run' => 'max']);

    $planned = runSitemap($context);
    expect($planned->result)->toBe(RunResult::Succeeded)
        ->and($planned->evidence['time_limit'])->toEqual(['phase' => 'probing', 'done' => 100, 'total' => 250]);
    expect(probedSitemapPages($fake))->toBe(array_slice(sitemapPages(250), 0, 100));
    expect(json_decode(DB::table('sitemap_snapshots')->where('run_id', $planned->id)->value('snapshot'), true)['rotation_next'])->toBe(100);

    $slow = null;
    $expire = 'http://fixtures.test/page-150';
    $overrun = runSitemap($context);
    $this->travelBack();
    $this->travelTo(CarbonImmutable::parse('2026-10-06T12:00:00Z'));
    // The overrun is a coverage note on an OK run; the URLs it did not reach stay in the rotation.
    expect($overrun->result)->toBe(RunResult::Succeeded)->and($overrun->summary)->toBe('sitemap.succeeded')
        ->and($overrun->evidence['time_limit'])->toMatchArray(['phase' => 'probing', 'total' => 250]);
    expect(probedSitemapPages($fake)[0])->toBe('http://fixtures.test/page-101');

    $expire = null;
    $finished = runSitemap($context);
    // Finishing the rest of the list with time left is a complete run without a time note.
    expect($finished->result)->toBe(RunResult::Succeeded)->and($finished->evidence['time_limit'])->toBeNull();
    // A window ends at the end of the list; the next run starts again at the first URL.
    expect(probedSitemapPages($fake))->toBe(array_slice(sitemapPages(250), 100));
    expect(runSitemap($context)->result)->toBe(RunResult::Succeeded);
    expect(probedSitemapPages($fake))->toBe(sitemapPages(250));
});

it('bounds unique documents and depth without fetching cyclic or over-budget references', function (int $maxSitemaps, int $maxDepth, string $reason): void {
    $fake = fakeSitemap(sitemapXml(['http://fixtures.test/sitemap.xml', 'http://fixtures.test/child.xml'], true))
        ->respondWith(sitemapRequest('/child.xml', operator: false), new FetchResult(200, sitemapXml(['http://fixtures.test/grandchild.xml'], true)));
    config(['sitemap.max_sitemaps' => $maxSitemaps, 'sitemap.max_depth' => $maxDepth]);
    $context = sitemapContext(['speed' => 'fastest']);
    acceptSitemap($context);
    expect(app(CheckRegistry::class)->get(CheckKey::Sitemap)->persistence()->baseline($context->checkId)['issues'])->toBe([]);
    expect(CheckRun::query()->sole()->evidence['reading_limit']['limits'][0]['reason'])->toBe($reason);
    expect($fake->requests)->toHaveCount($maxSitemaps === 1 ? 1 : 2);
})->with([[1, 5, 'sitemap_limit'], [100, 1, 'depth_limit']]);

it('adds legacy delay to the fixed host spacing while preserving every speed enum', function (string $speed, int $milliseconds): void {
    $this->freezeTime();
    Sleep::fake(syncWithCarbon: true);
    fakeSitemap(sitemapXml(['http://fixtures.test/page']))->respondWith(sitemapRequest('/page', 'HEAD', false), new FetchResult(200));
    $context = sitemapContext(['speed' => $speed]);
    acceptSitemap($context);
    expect(Check::findOrFail($context->checkId)->executionConfig()['speed'])->toBe($speed);
    Sleep::assertSequence([Sleep::for(110 + $milliseconds)->milliseconds()]);
})->with([['default', 25], ['fast', 10], ['slow', 50], ['slowest', 100], ['fastest', 0]]);

it('publishes new and resolved issues once from retained accepted baselines at unchanged severity', function (): void {
    $fake = fakeSitemap(sitemapXml(['http://fixtures.test/a?page=2', 'http://fixtures.test/b']))
        ->respondWith(sitemapRequest('/a?page=2', 'HEAD', false), new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)))
        ->respondWith(sitemapRequest('/a?page=2', operator: false), new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)));
    $fake->respondWith(sitemapRequest('/b', 'HEAD', false), new FetchResult(200));
    $first = sitemapContext(['speed' => 'fastest']);
    acceptSitemap($first);
    expect(Event::query()->where('type', 'sitemap.issues_changed')->count())->toBe(0);
    $fake->respondWith(sitemapRequest(), new FetchResult(200, sitemapXml(['http://fixtures.test/a?page=2', 'http://fixtures.test/b'])))
        ->respondWith(sitemapRequest('/a?page=2', 'HEAD', false), new FetchResult(200))
        ->respondWith(sitemapRequest('/b', 'HEAD', false), new FetchResult(500, failure: new FetchFailure(FetchFailureKind::HttpStatus, 500)))
        ->respondWith(sitemapRequest('/b', operator: false), new FetchResult(500, failure: new FetchFailure(FetchFailureKind::HttpStatus, 500)));
    acceptSitemap(sitemapContext(['speed' => 'fastest'], $first));
    $event = Event::query()->where('type', 'sitemap.issues_changed')->sole();
    expect($event->from_result)->toBe(CheckResult::Failed);
    expect($event->to_result)->toBe(CheckResult::Failed);
    expect(Arr::only($event->payload, ['new', 'resolved']))->toEqual([
        'new' => [['url' => 'http://fixtures.test/b', 'type' => 'sitemap.issue.unreachable', 'kind' => 'http_status', 'status' => 500]],
        'resolved' => [['url' => 'http://fixtures.test/a?page=2', 'type' => 'sitemap.issue.unreachable', 'kind' => 'http_status', 'status' => 404]],
    ]);
    app(AddonHistoryRetention::class)->prune(CarbonImmutable::now()->addDays(61));
    expect(DB::table('sitemap_snapshots')->count())->toBe(1);
    acceptSitemap(sitemapContext(['speed' => 'fastest'], $first));
    expect(Event::query()->where('type', 'sitemap.issues_changed')->count())->toBe(1);
});

it('rejects credential-bearing URLs without exposing userinfo', function (): void {
    $fake = fakeSitemap(sitemapXml(['http://user:secret@fixtures.test/page#fragment']));
    acceptSitemap(sitemapContext(['speed' => 'fastest']));
    expect(DB::table('sitemap_snapshots')->value('snapshot'))->not->toContain('user:', 'secret', '#fragment');
    expect(CheckRun::query()->sole()->result)->toBe(RunResult::Failed);
    expect($fake->requests)->toHaveCount(1);
});

it('accepts a known 200 when GET fallback exceeds the body cap', function (): void {
    fakeSitemap(sitemapXml(['http://fixtures.test/page']))
        ->respondWith(sitemapRequest('/page', 'HEAD', false), new FetchResult(405, failure: new FetchFailure(FetchFailureKind::HttpStatus, 405)))
        ->respondWith(sitemapRequest('/page', operator: false), new FetchResult(200, failure: new FetchFailure(FetchFailureKind::TooLarge, 200)));
    expect(runSitemap(sitemapContext(['speed' => 'fastest']))->result)->toBe(RunResult::Succeeded);
});

it('fails loudly on unexpected seam requests without staging', function (): void {
    app()->instance(OutboundHttp::class, new FakeOutboundHttp);
    $context = sitemapContext();
    expect(fn () => app(CheckRegistry::class)->get(CheckKey::Sitemap)->execute($context))->toThrow(LogicException::class, 'No configured');
    expect(DB::table('sitemap_snapshots')->count())->toBe(0);
});

it('carries an open failure through a run that runs out of time while reading and keeps its incident open', function (): void {
    $context = sitemapContext(['speed' => 'fastest']);
    $mode = 'broken';
    $fake = (new FakeOutboundHttp)->respondUsing(function (FetchRequest $request, CheckContext $active) use (&$mode): FetchResult {
        if ($request->url === 'http://fixtures.test/sitemap.xml') {
            if ($mode === 'deadline') {
                $this->travelTo($active->deadline);
            }

            return new FetchResult(200, sitemapXml($mode === 'deadline' ? ['http://fixtures.test/one', 'http://fixtures.test/broken'] : ['http://fixtures.test/broken']));
        }

        return $mode === 'broken' ? new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)) : new FetchResult(200);
    });
    app()->instance(OutboundHttp::class, $fake);
    runSitemap($context);
    $store = app(CheckRegistry::class)->get(CheckKey::Sitemap)->persistence();
    $baseline = $store->baseline($context->checkId);
    expect($baseline['issues'])->toHaveCount(1);
    $mode = 'deadline';
    $partial = runSitemap($context);
    $this->travelBack();
    // The unread sitemap is no issue of the site: the run keeps the earlier finding and names the time budget in a note.
    expect($partial->result)->toBe(RunResult::Failed)
        ->and($partial->summary)->toBe('sitemap.not_checked.time_limit')
        ->and($partial->evidence['time_limit'])->toEqual(['phase' => 'reading', 'done' => 0, 'total' => 1])
        ->and($partial->evidence['issues'])->toBe([])
        ->and($partial->evidence['carried_count'])->toBe(1);
    expect(app(CheckRunPresentations::class)->forRun(Check::findOrFail($context->checkId), $partial)?->details)
        ->toEqual([new CheckRunPresentationPartData('sitemap.coverage.time_limit_reading', ['done' => 0, 'count' => 1])]);
    expect(DB::table('events')->where('type', 'sitemap.issues_changed')->count())->toBe(0);
    expect($store->baseline($context->checkId)['issues'])->toBe($baseline['issues']);
    $user = User::factory()->create();
    $user->assignRole('Owner');
    config(['heptapod.features.ui_wiring' => true]);
    $this->actingAs($user)->get('/sites/'.$context->siteId.'/checks/'.$context->checkId)->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->where('check.result', 'failed')->where('site.state', 'failed')
        ->where('detail.check_type', 'sitemap')->where('detail.issues.0.url', 'http://fixtures.test/broken')->where('detail.issues.0.carried_forward', true)->has('detail.sitemaps', 0));
    $incident = Incident::where('check_id', $context->checkId)->sole();
    expect($incident->resolved_at)->toBeNull();
    $this->get('/sites', ['X-Inertia-Partial-Component' => 'sites/index', 'X-Inertia-Partial-Data' => 'sites'])->assertInertia(fn (Assert $page): Assert => $page
        ->where('sites.0.id', $context->siteId)->where('sites.0.state', 'failed')
        ->where('sites.0.checks.0.result', 'failed')->where('sites.0.checks.0.open_incident_id', $incident->id));
    $this->flushHeaders();
    $this->get('/sites/'.$context->siteId)->assertInertia(fn (Assert $page): Assert => $page
        ->where('site.state', 'failed')->where('site.checks.0.open_incident_id', $incident->id));
    $this->get('/sites')->assertInertia(fn (Assert $page): Assert => $page
        ->where('tiles.check_errors', 0)->where('tiles.failed', 1)->where('tiles.open_incidents', 1));
    $this->get('/status')->assertInertia(fn (Assert $page): Assert => $page
        ->where('attention_total', 1)->where('sites.0.id', $context->siteId)->where('sites.0.state', 'failed')
        ->where('sites.0.checks.0.open_incident_id', $incident->id));
    $this->getIncidentPage($incident)->assertInertia(fn (Assert $page): Assert => $page
        ->where('incident_block.incident.resolved_at', null)->where('incident_block.incident.cause', 'failed')->where('site.state', 'failed')
        ->where('site.checks.0.result', 'failed')->where('site.checks.0.open_incident_id', $incident->id));
    expect($partial->evidence['sitemaps'])->toBe([]);
    $mode = 'healthy';
    runSitemap($context);
    $payload = json_decode(DB::table('events')->where('type', 'sitemap.issues_changed')->sole()->payload, true);
    expect($payload['new'])->toBe([]);
    expect($payload['resolved'])->toEqual($baseline['issues']);
    expect($incident->refresh()->resolved_at)->not->toBeNull();
    $this->get('/sites/'.$context->siteId)->assertInertia(fn (Assert $page): Assert => $page
        ->where('site.state', 'ok')->where('site.checks.0.open_incident_id', null));
    $this->get('/sites')->assertInertia(fn (Assert $page): Assert => $page
        ->where('tiles.check_errors', 0)->where('tiles.failed', 0)->where('tiles.open_incidents', 0));
    $this->get('/status')->assertInertia(fn (Assert $page): Assert => $page->where('attention_total', 0)->has('sites', 0));
});

it('carries the open finding when the final fetch exhausts the execution budget but reports ordinary request timeouts', function (string $target, bool $expires): void {
    $context = sitemapContext(['speed' => 'fastest']);
    $timingOut = false;
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(function (FetchRequest $request, CheckContext $active) use (&$timingOut, $target, $expires): FetchResult {
        $document = $request->url === 'http://fixtures.test/sitemap.xml';
        if ($timingOut && (($target === 'document' && $document) || ($target === 'page' && ! $document) || ($target === 'fallback' && ! $document && $request->method === 'GET'))) {
            if ($expires) {
                $this->travelTo($active->deadline);
            }

            return new FetchResult(failure: new FetchFailure(FetchFailureKind::Timeout));
        }
        if ($document) {
            return new FetchResult(200, sitemapXml(['http://fixtures.test/a']));
        }

        return new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404));
    }));
    runSitemap($context);
    $store = app(CheckRegistry::class)->get(CheckKey::Sitemap)->persistence();
    $baseline = $store->baseline($context->checkId);
    $incident = Incident::where('check_id', $context->checkId)->sole();
    $events = Event::count();
    $timingOut = true;
    $run = runSitemap($context);
    $this->travelBack();
    $snapshot = $run->evidence;
    if ($expires) {
        expect($run->result)->toBe(RunResult::Failed)
            ->and($run->summary)->toBe($target === 'document' ? 'sitemap.not_checked.time_limit' : 'sitemap.summary.retained_issues')
            ->and($snapshot['time_limit']['phase'])->toBe($target === 'document' ? 'reading' : 'probing')
            ->and($snapshot['issues'])->toBe([])
            ->and($snapshot['carried_count'])->toBe(1);
        expect($incident->refresh()->resolved_at)->toBeNull();
        expect(Event::count())->toBe($events);
        expect($store->baseline($context->checkId)['issues'])->toBe($baseline['issues']);
        if ($target !== 'document') {
            expect($snapshot['sitemaps'][0]['checkedReachabilityOfAllUrls'])->toBeFalse();
        }
    } else {
        expect(DB::table('sitemap_snapshots')->where('run_id', $run->id)->value('comparison_issues'))->not->toBeNull();
        expect(array_column($snapshot['issues'], 'type'))->not->toContain('sitemap.issue.time_limit');
        expect($snapshot['issues'][0]['kind'])->toBe('timeout');
        if ($target === 'document') {
            $history = app(CheckRunPresentations::class)->forRun(Check::findOrFail($run->check_id), $run)->history_label;
            expect(__($history->key, $history->params, 'en'))->toBe('Timeout');
        }
        expect($store->baseline($context->checkId)['run_id'])->toBe($run->id);
        expect(Event::where('type', 'sitemap.issues_changed')->count())->toBe(1);
    }
})->with([['document', true], ['page', true], ['fallback', true], ['document', false], ['page', false], ['fallback', false]]);

it('retains prior page findings through empty well-formed sitemap roots without a false new issue on return', function (string $empty): void {
    $context = sitemapContext(['speed' => 'fastest']);
    $body = sitemapXml(['http://fixtures.test/a']);
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(static fn (FetchRequest $request): FetchResult => $request->url === 'http://fixtures.test/sitemap.xml'
        ? new FetchResult(200, $body) : new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404))));
    runSitemap($context);
    $store = app(CheckRegistry::class)->get(CheckKey::Sitemap)->persistence();
    $firstIssues = $store->baseline($context->checkId)['issues'];
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(static fn (FetchRequest $request): FetchResult => new FetchResult(200, $empty)));
    runSitemap($context);
    expect($store->baseline($context->checkId)['issues'])->toContain($firstIssues[0]);
    expect(Event::where('type', 'sitemap.issues_changed')->sole()->payload['resolved'])->toBe([]);
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(static fn (FetchRequest $request): FetchResult => $request->url === 'http://fixtures.test/sitemap.xml'
        ? new FetchResult(200, $body) : new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404))));
    runSitemap($context);
    expect($store->baseline($context->checkId)['issues'])->toBe($firstIssues);
    expect(Event::where('type', 'sitemap.issues_changed')->latest('id')->firstOrFail()->payload['new'])->toBe([]);
})->with(['<urlset/>', '<sitemapindex/>']);

it('drops out-of-scope URLs silently and bounds rotating complete observations', function (): void {
    $pages = ['http://fixtures.test/a'];
    $healthy = false;
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(static function (FetchRequest $request) use (&$pages, &$healthy): FetchResult {
        return $request->url === 'http://fixtures.test/sitemap.xml' ? new FetchResult(200, sitemapXml($pages))
            : ($healthy ? new FetchResult(200) : new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)));
    }));
    $context = sitemapContext(['speed' => 'fastest']);
    runSitemap($context);
    $pages = ['http://fixtures.test/b'];
    $healthy = true;
    runSitemap($context);
    $store = app(CheckRegistry::class)->get(CheckKey::Sitemap)->persistence();
    expect(DB::table('events')->where('type', 'sitemap.issues_changed')->count())->toBe(0);
    expect($store->baseline($context->checkId)['issues'])->toBe([]);
    $healthy = false;
    foreach (['c', 'd', 'e'] as $page) {
        $pages = ['http://fixtures.test/'.$page];
        runSitemap($context);
        expect(array_column($store->baseline($context->checkId)['issues'], 'url'))->toBe($pages);
        $event = Event::query()->where('type', 'sitemap.issues_changed')->latest('id')->first();
        expect($event->payload['resolved'])->toBe([]);
        expect(array_column($event->payload['new'], 'url'))->toBe($pages);
    }
});

it('carries undiscovered URLs without dropping them when discovery is limited', function (): void {
    config(['sitemap.max_urls' => 2, 'sitemap.max_sitemaps' => 2]);
    $pages = ['http://fixtures.test/a'];
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(static fn (FetchRequest $request): FetchResult => $request->url === 'http://fixtures.test/sitemap.xml'
        ? new FetchResult(200, sitemapXml($pages)) : new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404))));
    $context = sitemapContext(['speed' => 'fastest']);
    runSitemap($context);
    $pages = ['http://fixtures.test/b', 'http://fixtures.test/c', 'http://fixtures.test/d'];
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(static fn (FetchRequest $request): FetchResult => $request->url === 'http://fixtures.test/sitemap.xml'
        ? new FetchResult(200, sitemapXml($pages)) : new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404))));
    runSitemap($context);
    $issues = app(CheckRegistry::class)->get(CheckKey::Sitemap)->persistence()->baseline($context->checkId)['issues'];
    expect(array_column($issues, 'url'))->toContain('http://fixtures.test/a', 'http://fixtures.test/b');
    expect(Event::query()->where('type', 'sitemap.issues_changed')->sole()->payload['resolved'])->toBe([]);
});

it('freezes comparison at its ceiling without events or incidents and retains current evidence', function (): void {
    config(['sitemap.max_urls' => 2, 'sitemap.max_sitemaps' => 1]);
    $pages = ['http://fixtures.test/a', 'http://fixtures.test/a2', 'http://fixtures.test/spare'];
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(function (FetchRequest $request) use (&$pages): FetchResult {
        return $request->url === 'http://fixtures.test/sitemap.xml' ? new FetchResult(200, sitemapXml($pages))
            : new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404));
    }));
    $context = sitemapContext(['speed' => 'fastest']);
    runSitemap($context);
    $store = app(CheckRegistry::class)->get(CheckKey::Sitemap)->persistence();
    $baseline = $store->baseline($context->checkId);
    expect($baseline['issues'])->toHaveCount(2);
    $events = Event::query()->count();
    $incident = Incident::where('check_id', $context->checkId)->sole();
    $pages = ['http://fixtures.test/b', 'http://fixtures.test/b2', 'http://fixtures.test/spare'];
    $run = runSitemap($context);
    expect($run->result)->toBe(RunResult::Failed);
    expect($incident->refresh()->resolved_at)->toBeNull();
    expect(Event::query()->count())->toBe($events);
    expect($store->baseline($context->checkId))->toBe($baseline);
    $row = DB::table('sitemap_snapshots')->where('run_id', $run->id)->sole();
    expect($row->comparison_issues)->toBeNull();
    $snapshot = json_decode($row->snapshot, true, flags: JSON_THROW_ON_ERROR);
    expect($snapshot['notes'])->toBe(['sitemap.note.comparison_limit']);
    $user = User::factory()->create();
    $user->assignRole('Owner');
    config(['heptapod.features.ui_wiring' => true]);
    $this->actingAs($user)->get('/sites/'.$context->siteId.'/checks/'.$context->checkId)->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->where('detail.notes.0', 'sitemap.note.comparison_limit')->where('detail.check_type', 'sitemap')
        ->where('detail.issues', fn (Collection $issues): bool => $issues->pluck('url')->contains('http://fixtures.test/b') && ! $issues->pluck('url')->contains('http://fixtures.test/a')));
    expect(json_encode($run->evidence, JSON_THROW_ON_ERROR))->not->toContain('comparisonIssues', 'comparison_issues');
    expect(array_column($snapshot['issues'], 'url'))->toContain('http://fixtures.test/b');
    expect(DB::table('sitemap_snapshots')->whereNotNull('comparison_issues')->get()->every(static fn (object $row): bool => count(json_decode($row->comparison_issues, true)) <= 2))->toBeTrue();
});

it('rejects oversized locations per entry without fetching or storing unbounded URLs', function (bool $index): void {
    $secret = 'ReflectedToken42';
    // Over the URL length limit, under the reader's bound: the URL is kept, hashed and redacted.
    $long = 'http://fixtures.test/'.strtolower($secret).'/'.str_repeat('x', 5000);
    $context = sitemapContext(['speed' => 'fastest']);
    Site::findOrFail($context->siteId)->update(['crawler_headers' => [['name' => 'X-Crawler-Key', 'value' => $secret]]]);
    $fake = (new FakeOutboundHttp)->respondUsing(static function (FetchRequest $request) use ($long, $index): FetchResult {
        if ($request->url === 'http://fixtures.test/sitemap.xml') {
            return new FetchResult(200, sitemapXml([$long, 'http://fixtures.test/normal'], $index));
        }

        return $request->method === 'HEAD' ? new FetchResult(200) : new FetchResult(200, sitemapXml(['http://fixtures.test/page']));
    });
    app()->instance(OutboundHttp::class, $fake);
    $run = runSitemap($context);
    expect(array_map(static fn (array $entry): string => $entry['request']->url, $fake->requests))->not->toContain($long);
    expect($fake->requests)->toHaveCount($index ? 3 : 2);
    expect($run->result)->toBe(RunResult::Failed);
    $row = DB::table('sitemap_snapshots')->where('run_id', $run->id)->sole();
    expect(strlen($row->snapshot) + strlen($row->comparison_issues))->toBeLessThan(12000);
    expect(strtolower($row->snapshot.$row->comparison_issues))->not->toContain(strtolower($secret));
    $snapshot = json_decode($row->snapshot, true, flags: JSON_THROW_ON_ERROR);
    expect($snapshot['issues'][0]['type'])->toBe('sitemap.issue.url_length');
    expect(strlen($snapshot['issues'][0]['url']))->toBeLessThanOrEqual(2124);
    expect($snapshot['issues'][0]['url'])->toContain('#sha256=');
})->with([false, true]);

it('bounds rejected index references by the URL processing limit', function (): void {
    config(['sitemap.max_urls' => 1, 'sitemap.max_sitemaps' => 1]);
    $urls = array_map(static fn (int $index): string => 'http://fixtures.test/'.str_repeat('x', 2048).$index, range(1, 3));
    $fake = fakeSitemap(sitemapXml($urls, true));
    $run = runSitemap(sitemapContext(['speed' => 'fastest']));
    $snapshot = json_decode(DB::table('sitemap_snapshots')->where('run_id', $run->id)->value('snapshot'), true);
    expect(array_column($snapshot['issues'], 'type'))->toBe(['sitemap.issue.url_length'])
        ->and($snapshot['reading_limit']['limits'][0]['reason'])->toBe('url_limit');
    expect($fake->requests)->toHaveCount(1);
});

it('preserves unknown page findings when child sitemap credentials prevent discovery', function (): void {
    $restricted = false;
    $fake = (new FakeOutboundHttp)->respondUsing(static function (FetchRequest $request) use (&$restricted): FetchResult {
        if ($request->url === 'http://fixtures.test/sitemap.xml') {
            return new FetchResult(200, sitemapXml([$restricted ? 'http://user:password@fixtures.test/child' : 'http://fixtures.test/child'], true));
        }
        if ($request->url === 'http://fixtures.test/child') {
            return new FetchResult(200, sitemapXml(['http://fixtures.test/page']));
        }

        return new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404));
    });
    app()->instance(OutboundHttp::class, $fake);
    $context = sitemapContext(['speed' => 'fastest']);
    runSitemap($context);
    $restricted = true;
    $run = runSitemap($context);
    $comparison = json_decode(DB::table('sitemap_snapshots')->where('run_id', $run->id)->value('comparison_issues'), true);
    expect(array_column($comparison, 'url'))->toContain('http://fixtures.test/page');
    expect(Event::where('type', 'sitemap.issues_changed')->sole()->payload['resolved'])->toBe([]);
});

it('bounds current run evidence without replacing the stored observation', function (): void {
    $urls = array_map(static fn (int $index): string => 'http://fixtures.test/'.str_repeat('x', 2000).$index, range(1, 60));
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(static fn (FetchRequest $request): FetchResult => $request->url === 'http://fixtures.test/sitemap.xml'
        ? new FetchResult(200, sitemapXml($urls)) : new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404))));
    $run = runSitemap(sitemapContext(['speed' => 'fastest']));
    expect($run->evidence['totalIssuesCount'])->toBe(60);
    expect($run->evidence['issues'])->toHaveCount(50);
    expect($run->evidence['sitemaps'][0]['issues'])->toHaveCount(5);
    expect(max(array_map(strlen(...), array_column($run->evidence['issues'], 'url'))))->toBeLessThanOrEqual(2048);
    expect(json_decode(DB::table('sitemap_snapshots')->where('run_id', $run->id)->value('snapshot'), true)['issues'])->toHaveCount(60);
});

it('preserves fenced staging, rollback, absent staging and idempotent publication', function (): void {
    fakeSitemap(sitemapXml(['http://fixtures.test/page']))->respondWith(sitemapRequest('/page', 'HEAD', false), new FetchResult(200));
    $type = app(CheckRegistry::class)->get(CheckKey::Sitemap);
    $context = sitemapContext();
    $other = new CheckContext($context->siteId, $context->checkId, $context->runId, (string) Str::uuid(), $context->url, $context->startedAt, $context->deadline, [], [], null);
    $run = new RunReference($context->runId, CarbonImmutable::parse('2026-10-01T12:00:00.123456Z'));
    $store = $type->persistence();
    $store->finalize($run, $context->claimToken);
    $store->discard($run->id, $context->claimToken);
    $type->execute($context);
    $type->execute($other);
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
    expect(fn () => $type->execute($other))->toThrow(LogicException::class, 'Cannot stage an accepted');
    expect(fn () => $store->stage($context, 'other', [[]]))->toThrow(InvalidArgumentException::class);
});

it('parses real bare and HTTP encoded gzip sitemaps with bounded file-format decoding', function (string $path, string $summary): void {
    // Native cURL compares its deadline to the wall clock.
    $this->travelBack();
    $context = sitemapContext(['path' => $path, 'speed' => 'fastest']);
    $run = runSitemap($context);
    expect($run->result)->toBe(RunResult::Succeeded)
        ->and($run->summary)->toBe($summary)
        ->and($run->evidence['issues'])->toBe([]);
})->with([
    ['/sitemap/file.xml.gz', 'sitemap.succeeded'], ['/sitemap/encoded.xml.gz', 'sitemap.succeeded'],
    // Unpacks past the size read per file: not read, not a defect.
    ['/sitemap/bomb.xml.gz', 'sitemap.not_checked.too_large'],
]);

it('blocks real private targets discovered in an otherwise trusted operator sitemap', function (): void {
    // Native cURL compares its deadline to the wall clock.
    $this->travelBack();
    $context = sitemapContext(['path' => '/sitemap/security.xml', 'speed' => 'fastest']);
    acceptSitemap($context);
    $issues = app(CheckRegistry::class)->get(CheckKey::Sitemap)->persistence()->baseline($context->checkId)['issues'];
    expect($issues)->toHaveCount(2);
    expect(array_column($issues, 'type'))->toBe(['sitemap.issue.blocked', 'sitemap.issue.blocked']);
    expect(array_column($issues, 'kind'))->each->toBeIn(['private_target', 'redirect_blocked']);
});

it('redacts reflected crawler secrets from accepted snapshots and new and resolved events', function (): void {
    $secret = 'ReflectedToken42';
    $reflected = strtolower($secret);
    $context = sitemapContext(['path' => '/sitemap-'.$reflected.'.xml', 'speed' => 'fastest']);
    Site::findOrFail($context->siteId)->update(['crawler_headers' => [['name' => 'X-Crawler-Key', 'value' => $secret]]]);
    $observation = 0;
    $fake = (new FakeOutboundHttp)->respondUsing(function (FetchRequest $request) use (&$observation, $reflected): FetchResult {
        if (str_contains($request->url, '/sitemap-')) {
            $observation++;

            return new FetchResult(200, sitemapXml(['http://fixtures.test/child.xml?token='.$reflected.'&keep=child-visible'], true));
        }
        if (str_contains($request->url, '/child.xml?')) {
            return new FetchResult(200, sitemapXml(['http://fixtures.test/page-a?token='.$reflected.'&keep=page-visible', 'http://fixtures.test/page-b?token='.$reflected.'&keep=page-visible']));
        }

        return (($observation === 1 && str_contains($request->url, '/page-a?')) || ($observation === 2 && str_contains($request->url, '/page-b?')))
            ? new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)) : new FetchResult(200);
    });
    app()->instance(OutboundHttp::class, $fake);
    runSitemap($context);
    runSitemap($context);

    $snapshots = DB::table('sitemap_snapshots')->pluck('snapshot');
    $event = Event::query()->where('type', 'sitemap.issues_changed')->sole();
    expect(strtolower(json_encode($event->payload, JSON_THROW_ON_ERROR)))->not->toContain($reflected);
    expect(strtolower($snapshots->implode('')))->not->toContain($reflected);
    expect(strtolower(DB::table('sitemap_snapshots')->pluck('comparison_issues')->implode('')))->not->toContain($reflected);
    expect(array_keys($event->payload))->toEqualCanonicalizing(['new', 'resolved', 'run_id', 'run_ended_at', 'summary', 'summary_params']);
    $snapshot = json_decode($snapshots->last(), true, flags: JSON_THROW_ON_ERROR);
    expect($snapshot)->not->toHaveKeys(['comparisonIssues', 'comparison_issues']);
    expect($snapshot['checkUrl'])->toBe('http://fixtures.test/sitemap-[redacted].xml');
    expect($snapshot['sitemapIndexes'][0]['url'])->toBe($snapshot['checkUrl']);
    expect($snapshot['sitemaps'][0]['url'])->toBe('http://fixtures.test/child.xml?token=[redacted]&keep=child-visible');
    expect($event->payload['new'][0]['url'])->toBe('http://fixtures.test/page-b?token=[redacted]&keep=page-visible');
    expect($event->payload['resolved'][0]['url'])->toBe('http://fixtures.test/page-a?token=[redacted]&keep=page-visible');
    expect($fake->requests[0]['request']->headers)->toBe([...sitemapPublicProfile(), 'Host' => ['fixtures.test'], 'x-crawler-key' => [$secret]]);
});

it('extracts declarationless CDATA and prefixed XML as sitemap URLs', function (string $body): void {
    $fake = fakeSitemap($body)->respondWith(sitemapRequest('/page', 'HEAD', false), new FetchResult(200));
    $context = sitemapContext(['speed' => 'fastest']);
    $run = runSitemap($context);

    expect($run->metrics['totalUrlCount'])->toBe(1);
    expect($run->result)->toBe(RunResult::Succeeded);
    expect($fake->requests)->toHaveCount(2);
})->with([
    'CDATA' => ['<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc><![CDATA[http://fixtures.test/page]]></loc></url></urlset>'],
    'no namespace' => ['<urlset><url><loc><![CDATA[http://fixtures.test/page]]></loc></url></urlset>'],
    'prefix' => ['<sm:urlset xmlns:sm="http://www.sitemaps.org/schemas/sitemap/0.9"><sm:url><sm:loc><![CDATA[http://fixtures.test/page]]></sm:loc></sm:url></sm:urlset>'],
]);

it('fails empty sitemaps instead of publishing an empty success', function (string $body): void {
    fakeSitemap($body);
    expect(runSitemap(sitemapContext())->result)->toBe(RunResult::Failed);
})->with(['<urlset/>', '<sitemapindex/>', '']);

it('fails a run that the deadline cuts off for the defect it confirmed before', function (): void {
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(function (FetchRequest $request, CheckContext $context): FetchResult {
        if ($request->url === 'http://fixtures.test/sitemap.xml') {
            return new FetchResult(200, sitemapXml(['http://fixtures.test/broken', 'http://fixtures.test/pending']));
        }
        if ($request->method === 'HEAD') {
            return new FetchResult(405, failure: new FetchFailure(FetchFailureKind::HttpStatus, 405));
        }
        if ($request->url === 'http://fixtures.test/pending') {
            $this->travelTo($context->deadline);

            return new FetchResult(200);
        }

        return new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404));
    }));
    $run = runSitemap(sitemapContext(['speed' => 'fastest']));
    expect($run->result)->toBe(RunResult::Failed)
        ->and($run->summary)->toBe('sitemap.summary.url_404')
        ->and(array_column($run->evidence['issues'], 'url'))->toBe(['http://fixtures.test/broken'])
        ->and($run->evidence['time_limit'])->toEqual(['phase' => 'probing', 'done' => 1, 'total' => 2]);
    // A real defect is a finding whether or not the run time ran out afterwards.
    expect(Incident::sole()->cause->value)->toBe('failed');
});

it('keeps a Check error incident and the shown result through an OK run that its time budget cut short', function (): void {
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(static fn (): FetchResult => throw new RuntimeException('Transport broke.')));
    $context = sitemapContext(['speed' => 'fastest']);
    expect(runSitemap($context)->result)->toBe(RunResult::Errored);
    $incident = Incident::where('check_id', $context->checkId)->sole();
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(function (FetchRequest $request, CheckContext $active): FetchResult {
        if ($request->url === 'http://fixtures.test/sitemap.xml') {
            return new FetchResult(200, sitemapXml(['http://fixtures.test/one', 'http://fixtures.test/two']));
        }
        if ($request->url === 'http://fixtures.test/two') {
            $this->travelTo($active->deadline);
        }

        return new FetchResult(200);
    }));

    $run = runSitemap($context);
    $this->travelBack();

    expect($run->result)->toBe(RunResult::Succeeded)->and($run->evidence['time_limit']['phase'])->toBe('probing');
    // Half a sitemap is no proof that the check works again.
    expect($incident->refresh()->resolved_at)->toBeNull();
    expect(Check::findOrFail($context->checkId)->latest_run_result)->toBe(CheckResult::Errored);
});

it('keeps a root sitemap finding when the time budget runs out during the robots.txt fallback', function (): void {
    $root = 500;
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(function (FetchRequest $request, CheckContext $active) use (&$root): FetchResult {
        if ($request->url === 'http://fixtures.test/robots.txt') {
            $this->travelTo($active->deadline);

            return new FetchResult(200, 'Sitemap: http://fixtures.test/other.xml');
        }

        return new FetchResult($root, failure: new FetchFailure(FetchFailureKind::HttpStatus, $root));
    }));
    $context = sitemapContext(['speed' => 'fastest']);
    expect(runSitemap($context)->result)->toBe(RunResult::Failed);
    $root = 404;

    $run = runSitemap($context);
    $this->travelBack();

    expect($run->result)->toBe(RunResult::Failed)->and($run->evidence['carried_count'])->toBe(1)
        ->and($run->evidence['time_limit']['phase'])->toBe('reading');
    expect(Incident::where('check_id', $context->checkId)->sole()->resolved_at)->toBeNull();
});

it('keeps the rotation cursor when the time budget runs out while the sitemap is read', function (): void {
    $cut = false;
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(function (FetchRequest $request, CheckContext $active) use (&$cut): FetchResult {
        if ($request->url === 'http://fixtures.test/sitemap.xml') {
            if ($cut) {
                $this->travelTo($active->deadline);
            }

            return new FetchResult(200, sitemapXml(sitemapPages(250)));
        }

        return new FetchResult(200);
    }));
    $context = sitemapContext(['speed' => 'fastest', 'urls_per_run' => '100']);
    runSitemap($context);
    $cut = true;

    $run = runSitemap($context);
    $this->travelBack();

    expect($run->evidence['time_limit']['phase'])->toBe('reading');
    expect(json_decode(DB::table('sitemap_snapshots')->where('run_id', $run->id)->value('snapshot'), true)['rotation_next'])->toBe(100);
});

it('records a reading cut without a run progress reporter', function (): void {
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(function (FetchRequest $request, CheckContext $active): FetchResult {
        $this->travelTo($active->deadline);

        return new FetchResult(200, sitemapXml(['http://fixtures.test/one']));
    }));
    $context = sitemapContext(['speed' => 'fastest']);

    acceptSitemap($context);
    $this->travelBack();

    expect(CheckRun::query()->sole()->evidence['time_limit'])->toEqual(['phase' => 'reading', 'done' => 0, 'total' => 1]);
});

it('stops sitemap traversal and pacing at the execution deadline with partial coverage', function (string $expiresAt): void {
    $this->freezeTime();
    Sleep::fake(syncWithCarbon: true);
    $fake = (new FakeOutboundHttp)->respondUsing(function (FetchRequest $request, CheckContext $context) use ($expiresAt): FetchResult {
        if ($request->url === 'http://fixtures.test/sitemap.xml') {
            if ($expiresAt === 'document') {
                $this->travelTo($context->deadline);
            }

            return new FetchResult(200, sitemapXml(['http://fixtures.test/one', 'http://fixtures.test/two', 'http://fixtures.test/three']));
        }
        $this->travelTo($context->deadline);

        return $expiresAt === 'fallback' ? new FetchResult(405, failure: new FetchFailure(FetchFailureKind::HttpStatus, 405)) : new FetchResult(200);
    });
    app()->instance(OutboundHttp::class, $fake);
    $context = sitemapContext();
    $run = runSitemap($context);
    $snapshot = $run->evidence;

    if ($expiresAt === 'document') {
        expect($snapshot['sitemaps'])->toBe([]);
    } else {
        expect($snapshot['sitemaps'][0]['checkedReachabilityOfAllUrls'])->toBeFalse();
    }
    // The run's own time budget is a coverage note, never a Check error.
    expect($run->result)->toBe(RunResult::Succeeded)
        ->and($run->summary)->toBe($expiresAt === 'document' ? 'sitemap.not_checked.time_limit' : 'sitemap.succeeded')
        ->and($run->error)->toBeNull()
        ->and($snapshot['issues'])->toBe([])
        ->and($snapshot['time_limit'])->toEqual($expiresAt === 'document' ? ['phase' => 'reading', 'done' => 0, 'total' => 1] : ['phase' => 'probing', 'done' => 0, 'total' => 3]);
    expect(Incident::count())->toBe(0);
    expect(Event::count())->toBe(0);
    expect(Check::findOrFail($context->checkId)->consecutive_failures)->toBe(0);
    expect($fake->requests)->toHaveCount($expiresAt === 'document' ? 1 : 2);
    Sleep::assertSequence($expiresAt === 'document' ? [] : [Sleep::for(135)->milliseconds()]);
})->with(['document', 'page', 'fallback']);

it('ignores sitemap extension locations while checking only the direct sitemap location', function (): void {
    $body = '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1" xmlns:video="http://www.google.com/schemas/sitemap-video/1.1" xmlns:ext="https://extension.example/sitemap">'
        .'<url><loc>http://fixtures.test/page</loc><image:image><image:loc>http://fixtures.test/photo.jpg</image:loc></image:image>'
        .'<video:video><video:content_loc>http://fixtures.test/movie.mp4</video:content_loc></video:video>'
        .'<ext:loc>http://fixtures.test/extension</ext:loc><ext:url><ext:loc>http://fixtures.test/extra</ext:loc></ext:url></url></urlset>';
    $fake = fakeSitemap($body)->respondWith(sitemapRequest('/page', 'HEAD', false), new FetchResult(200));
    $run = runSitemap(sitemapContext(['speed' => 'fastest']));

    expect($run->result)->toBe(RunResult::Succeeded);
    expect($run->metrics['totalUrlCount'])->toBe(1);
    expect($fake->requests)->toHaveCount(2);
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

it('explains each XML rejection through accepted runs in English and German', function (string $body, string $reason, int $line, ?string $element, string $en, string $de): void {
    $fake = fakeSitemap($body);

    $run = runSitemap(sitemapContext());

    expect($run->result)->toBe(RunResult::Failed)
        ->and($run->summary)->toBe('sitemap.summary.invalid_xml')
        ->and($run->summary_params['xml_reason'])->toBe($reason)
        ->and($run->summary_params['xml_line'])->toBe($line);
    $snapshot = json_decode(DB::table('sitemap_snapshots')->where('run_id', $run->id)->sole()->snapshot, true, flags: JSON_THROW_ON_ERROR);
    expect(json_encode([$run->evidence, $run->summary_params, $snapshot], JSON_THROW_ON_ERROR))->not->toContain('username', 'password', 'private-token');
    expect($snapshot['issue_counts'])->toBe(['invalid' => 1])
        ->and($snapshot['issues'][0]['xml_reason'])->toBe($reason)
        ->and($snapshot['issues'][0]['xml_element'] ?? null)->toBe($element);
    $type = app(CheckRegistry::class)->get(CheckKey::Sitemap);
    $input = new CheckRunPresentationInput($run->result, $run->evidence, $run->metrics, $run->summary, $run->summary_params);
    $presentation = app(CheckRunPresentations::class)->forRun(Check::findOrFail($run->check_id), $run);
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
    expect($fake->requests)->toHaveCount(1);
})->with([
    'empty' => ['', 'empty_body', 1, null, 'The sitemap response is empty.', 'Die Sitemap-Antwort ist leer.'],
    'blank' => [" \n ", 'empty_body', 1, null, 'The sitemap response is empty.', 'Die Sitemap-Antwort ist leer.'],
    'bot protection HTML' => ['<!DOCTYPE html><html><title>Just a moment...</title><div id="cf-chl">Challenge</div></html>', 'html', 1, null, 'The server returned an HTML page instead of the sitemap (bot protection or an error page?).', 'Der Server hat statt der Sitemap eine HTML-Seite geliefert (Bot-Schutz oder eine Fehlerseite?).'],
    'HTML after an XML declaration and a comment' => ["<?xml version=\"1.0\"?>\n<!-- cache: miss -->\n<!DOCTYPE html><html><body>Error</body></html>", 'html', 1, null, 'The server returned an HTML page instead of the sitemap (bot protection or an error page?).', 'Der Server hat statt der Sitemap eine HTML-Seite geliefert (Bot-Schutz oder eine Fehlerseite?).'],
    'HTML without DOCTYPE' => ['<html><body>Error', 'html', 1, null, 'The server returned an HTML page instead of the sitemap (bot protection or an error page?).', 'Der Server hat statt der Sitemap eine HTML-Seite geliefert (Bot-Schutz oder eine Fehlerseite?).'],
    'not XML' => ['not xml', 'syntax', 1, null, 'The sitemap is not valid XML: syntax error on line 1.', 'Die Sitemap ist kein gültiges XML: Syntaxfehler in Zeile 1.'],
    'unclosed tag' => ["<urlset>\n<url>", 'unclosed_tag', 2, null, 'The sitemap is not valid XML: unclosed tag on line 2.', 'Die Sitemap ist kein gültiges XML: nicht geschlossenes Tag in Zeile 2.'],
    'mismatched tags' => ["<urlset>\n<url></urlset>", 'mismatched_tag', 2, null, 'The sitemap is not valid XML: mismatched tags on line 2.', 'Die Sitemap ist kein gültiges XML: nicht übereinstimmende Tags in Zeile 2.'],
    'Latin-1 byte in a UTF-8 document' => ["<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\"><url><loc>https://fixtures.test/caf\xE9</loc></url></urlset>", 'invalid_encoding', 2, null, 'The sitemap is not valid XML: invalid encoding on line 2.', 'Die Sitemap ist kein gültiges XML: ungültige Zeichenkodierung in Zeile 2.'],
    'encoding' => ['<?xml version="1.0" encoding="unknown"?><urlset/>', 'invalid_encoding', 1, null, 'The sitemap is not valid XML: invalid encoding on line 1.', 'Die Sitemap ist kein gültiges XML: ungültige Zeichenkodierung in Zeile 1.'],
    'DOCTYPE' => ['<!DOCTYPE urlset [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><urlset><url><loc>&xxe;</loc></url></urlset>', 'doctype', 1, null, 'The sitemap contains a forbidden DOCTYPE declaration.', 'Die Sitemap enthält eine unzulässige DOCTYPE-Deklaration.'],
    'wrong root' => ['<feed/>', 'root', 1, 'feed', 'The sitemap has the wrong root element: feed (line 1).', 'Die Sitemap hat ein falsches Wurzelelement: feed (Zeile 1).'],
    'bounded root' => ['<'.str_repeat('a', 60).'/>', 'root', 1, str_repeat('a', 40), 'The sitemap has the wrong root element: '.str_repeat('a', 40).' (line 1).', 'Die Sitemap hat ein falsches Wurzelelement: '.str_repeat('a', 40).' (Zeile 1).'],
    'namespace' => ['<urlset xmlns="https://wrong.example"/>', 'namespace', 1, null, 'The sitemap root has the wrong XML namespace (line 1).', 'Das Wurzelelement der Sitemap hat einen falschen XML-Namensraum (Zeile 1).'],
    'child' => ["<urlset>\n<image/></urlset>", 'child', 2, 'image', 'The sitemap contains an unexpected element: image (line 2).', 'Die Sitemap enthält ein unerwartetes Element: image (Zeile 2).'],
    'missing loc' => ["<urlset>\n<url/></urlset>", 'missing_loc', 2, null, 'A sitemap entry is missing a direct <loc> element (line 2).', 'Einem Sitemap-Eintrag fehlt ein direktes <loc>-Element (Zeile 2).'],
    'nested loc' => ['<urlset><url><x><loc>https://example.test/</loc></x></url></urlset>', 'missing_loc', 1, null, 'A sitemap entry is missing a direct <loc> element (line 1).', 'Einem Sitemap-Eintrag fehlt ein direktes <loc>-Element (Zeile 1).'],
    'duplicate loc' => ['<urlset><url><loc>https://example.test/a</loc><loc>https://example.test/b</loc></url></urlset>', 'duplicate_loc', 1, null, 'A sitemap entry contains more than one <loc> element (line 1).', 'Ein Sitemap-Eintrag enthält mehr als ein <loc>-Element (Zeile 1).'],
    'invalid loc with credentials' => ["<urlset><url>\n<loc>ftp://username:password@files.example.test/private?token=private-token</loc></url></urlset>", 'invalid_loc', 2, null, 'A sitemap <loc> is not a valid HTTP(S) URL (line 2).', 'Ein <loc>-Element der Sitemap enthält keine gültige HTTP(S)-URL (Zeile 2).'],
    'no entries' => ['<urlset/>', 'no_entries', 1, null, 'The sitemap contains no URL entries.', 'Die Sitemap enthält keine URL-Einträge.'],
    'gzip truncated' => [substr(gzencode('<urlset/>'), 0, -4), 'gzip', 1, null, 'The sitemap gzip file could not be decompressed or is truncated.', 'Die Gzip-Datei der Sitemap konnte nicht entpackt werden oder ist abgeschnitten.'],
    'gzip corrupt' => ["\x1f\x8bnot-gzip", 'gzip', 1, null, 'The sitemap gzip file could not be decompressed or is truncated.', 'Die Gzip-Datei der Sitemap konnte nicht entpackt werden oder ist abgeschnitten.'],
    'more entries than the protocol allows' => [fn (): string => sitemapXml(array_map(static fn (int $page): string => 'https://fixtures.test/'.$page, range(1, SitemapDocumentReader::MaxEntries + 1))), 'too_many_entries', 1, null, 'The sitemap lists more than 50,000 entries, the maximum of the sitemap protocol (line 1).', 'Die Sitemap enthält mehr als 50.000 Einträge, das Maximum des Sitemap-Protokolls (Zeile 1).'],
]);

it('keeps the same open XML finding and emits no change event when only its reason changes', function (): void {
    fakeSitemap('<urlset><url/> </urlset>');
    $context = sitemapContext();
    $first = runSitemap($context);
    $eventsBefore = Event::query()->where('check_id', $context->checkId)->count();
    $incident = Incident::query()->where('check_id', $context->checkId)->sole();
    $firstFinding = DB::table('sitemap_findings')->where('status', 'broken')->sole();
    $this->travelTo(CarbonImmutable::parse('2026-10-05T12:01:00Z'));
    fakeSitemap('<html><body>Error</body></html>');

    $second = runSitemap($context);

    expect($first->summary_params['xml_reason'])->toBe('missing_loc')
        ->and($second->summary_params['xml_reason'])->toBe('html');
    expect(Incident::query()->where('check_id', $context->checkId)->whereNull('resolved_at')->sole()->id)->toBe($incident->id);
    expect(Event::query()->where('check_id', $context->checkId)->count())->toBe($eventsBefore);
    $secondSnapshot = DB::table('sitemap_snapshots')->where('run_id', $second->id)->sole();
    $secondFindings = DB::table('sitemap_findings')->where('snapshot_id', $secondSnapshot->id)->where('status', 'broken')->get();
    expect($secondFindings)->toHaveCount(1)
        ->and($secondFindings[0]->identity_hash)->toBe($firstFinding->identity_hash)
        ->and($secondFindings[0]->identity)->not->toContain('xml_reason');
    expect(json_encode($second->evidence, JSON_THROW_ON_ERROR))->not->toContain('username', 'password', 'private-token');
});

it('redacts reflected crawler secrets in XML element hints before staging', function (): void {
    $secret = 'PrivateCrawlerToken42';
    $context = sitemapContext();
    Site::findOrFail($context->siteId)->update(['crawler_headers' => [['name' => 'X-Crawler-Key', 'value' => $secret]]]);
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(static fn (FetchRequest $request): FetchResult => new FetchResult(200, '<'.$secret.'/>')));

    $run = runSitemap($context);

    expect($run->summary_params['xml_reason'])->toBe('root');
    $snapshot = DB::table('sitemap_snapshots')->where('run_id', $run->id)->sole();
    expect($snapshot->snapshot)->not->toContain($secret, strtolower($secret));
    expect(json_encode([$run->evidence, $run->summary_params], JSON_THROW_ON_ERROR))->not->toContain($secret, strtolower($secret));
});

it('pages the check tab\'s sitemap issues from the retained snapshot, past the bounded run evidence', function (): void {
    $context = sitemapContext(['speed' => 'fastest']);
    $urls = array_map(static fn (int $index): string => 'http://fixtures.test/gone-'.$index, range(1, 55));
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(static fn (FetchRequest $request): FetchResult => $request->url === 'http://fixtures.test/sitemap.xml'
        ? new FetchResult(200, sitemapXml($urls)) : new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404))));
    runSitemap($context);
    $user = User::factory()->create();
    $user->assignRole('Owner');
    $path = '/sites/'.$context->siteId.'/checks/'.$context->checkId;

    $urls = static fn (string $query): array => array_column(test()->get($path.$query)->assertOk()->inertiaProps()['detail']['issues'], 'url');
    $this->actingAs($user)->get($path)->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->has('detail.issues', 50)->where('detail.issues_pagination.total', 55)->where('detail.issues_pagination.page_name', 'findings_page'));
    // The run evidence keeps 50 issues; the second page reads the snapshot's 51st to 55th, in the snapshot's order.
    $all = [...$urls(''), ...$urls('?findings_page=2')];
    expect($all)->toHaveCount(55)->and(array_unique($all))->toHaveCount(55)
        ->and($urls('?findings_per_page=20&findings_page=3'))->toBe(array_slice($all, 40));
});

it('exports every sitemap not-verifiable row from sitemap_findings past the 50-row snapshot projection cap and matches This page', function (): void {
    $context = sitemapContext(['speed' => 'fastest']);
    $brokenUrls = array_map(static fn (int $index): string => 'http://fixtures.test/gone-'.$index, range(1, 15));
    $blockedUrls = array_map(static fn (int $index): string => 'http://fixtures.test/blocked-'.$index, range(1, 55));
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(static function (FetchRequest $request) use ($brokenUrls, $blockedUrls): FetchResult {
        if ($request->url === 'http://fixtures.test/sitemap.xml') {
            return new FetchResult(200, sitemapXml([...$brokenUrls, ...$blockedUrls]));
        }
        if (str_contains($request->url, '/blocked-')) {
            return new FetchResult(403, headers: ['cf-mitigated' => ['challenge']]);
        }

        return new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404));
    }));
    $run = runSitemap($context);
    $user = User::factory()->owner()->create();
    // All scope: 15 broken + all 55 not-verifiable rows (past the 50-row snapshot projection cap).
    $detail = $this->actingAs($user)->get('/sites/'.$context->siteId.'/checks/'.$context->checkId.'?findings_per_page=10&findings_page=2&not_verifiable_per_page=10&not_verifiable_page=6')
        ->assertOk()->inertiaProps()['detail'];
    $exportUrl = static fn (array $query = []): string => route('sites.checks.findings', [
        'site' => $context->siteId, 'check' => $context->checkId, 'format' => 'csv',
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

it('refuses query strings in sitemap paths while keeping legacy paths running, masked and flagged for attention', function (): void {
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

    // Keeps running with the full legacy query URL and redacts it from stored failure evidence.
    $fetched = [];
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(static function (FetchRequest $request) use (&$fetched): FetchResult {
        $fetched[] = $request->url;

        return new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404));
    }));
    $check->site->update(['url' => 'http://fixtures.test']);
    $run = runSitemap(new CheckContext(
        $check->site_id, $check->id, 1, '00000000-0000-4000-8000-000000000099',
        'http://fixtures.test', CarbonImmutable::now(), CarbonImmutable::now()->addSeconds(30),
        $check->executionConfig(), [], null,
    ));
    expect($fetched)->toBe(['http://fixtures.test/sitemap.xml?custom_auth=legacy-secret-123'])
        ->and(json_encode($run->evidence, JSON_THROW_ON_ERROR))->not->toContain('legacy-secret-123');

    // Saving a clean path clears the attention flag.
    $this->actingAs($owner)->patchJson($url, ['path' => '/custom-sitemap.xml'])->assertRedirect();
    $cleanProps = $this->actingAs($owner)->get($url)->assertOk()->inertiaProps();
    expect($cleanProps['check_settings']['settings']['path'])->toBe('/custom-sitemap.xml')
        ->and($cleanProps['check_settings']['attention_reason'])->toBeNull();
});

it('strips legacy sitemap queries on exact complete URLs at write time without changing the outbound request or unrelated URLs', function (): void {
    $site = Site::factory()->create(['url' => 'http://fixtures.test']);
    $schema = app(CheckRegistry::class)->get(CheckKey::Sitemap)->definition()->configSchema;
    $check = Check::factory()->for($site)->create([
        'type' => CheckKey::Sitemap,
        'config' => $schema->validateConfig(['path' => '/sitemap.xml']),
    ]);
    DB::table('checks')->where('id', $check->id)->update([
        'config' => json_encode(['path' => '/sitemap.xml?k=1'], JSON_THROW_ON_ERROR),
    ]);
    $check->refresh();

    // New run: request keeps ?k=1; complete legacy URL strips its query, while an unrelated nested URL with the same suffix stays intact.
    $fetched = [];
    $nestedUrl = 'http://fixtures.test/nested/sitemap.xml?k=1';
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(static function (FetchRequest $request) use (&$fetched, $nestedUrl): FetchResult {
        $fetched[] = $request->url;
        if ($request->url === 'http://fixtures.test/sitemap.xml?k=1') {
            return new FetchResult(200, sitemapXml([$nestedUrl]));
        }

        return new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404));
    }));
    $run = runSitemap(new CheckContext(
        $site->id, $check->id, 1, '00000000-0000-4000-8000-000000000088',
        'http://fixtures.test', CarbonImmutable::now(), CarbonImmutable::now()->addSeconds(30),
        $check->executionConfig(), [], null,
    ));
    expect($fetched)->toContain('http://fixtures.test/sitemap.xml?k=1')
        ->and($run->evidence['checkUrl'])->toBe('http://fixtures.test/sitemap.xml')
        ->and($run->evidence['sitemaps'][0]['url'])->toBe('http://fixtures.test/sitemap.xml')
        ->and($run->evidence['issues'][0]['url'])->toBe($nestedUrl);
});

it('enforces cumulative sitemap URL byte limits across child sitemaps as a coverage note', function (): void {
    config(['sitemap.max_total_url_bytes' => 4 * 1024 * 1024]);
    $context = sitemapContext(['speed' => 'fastest', 'urls_per_run' => '0']);
    $longPath = str_repeat('a', 1900);
    $childUrls = array_map(static fn (int $child): string => 'http://fixtures.test/child-'.$child.'.xml', range(1, 20));
    $indexXml = '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
        .implode('', array_map(static fn (string $url): string => '<sitemap><loc>'.$url.'</loc></sitemap>', $childUrls))
        .'</sitemapindex>';
    $childBodies = [];
    foreach ($childUrls as $index => $childUrl) {
        $entries = array_map(static fn (int $n): string => 'http://fixtures.test/'.$longPath.'/'.$index.'-'.$n, range(1, 150));
        $childBodies[$childUrl] = sitemapXml($entries);
    }
    $fake = (new FakeOutboundHttp)->respondUsing(static function (FetchRequest $request) use ($indexXml, $childBodies): FetchResult {
        if ($request->url === 'http://fixtures.test/sitemap.xml') {
            return new FetchResult(200, $indexXml);
        }

        return new FetchResult(200, $childBodies[$request->url] ?? sitemapXml([]));
    });
    app()->instance(OutboundHttp::class, $fake);

    $limitedRun = runSitemap($context);

    expect($limitedRun->result)->toBe(RunResult::Succeeded)
        ->and($limitedRun->evidence['issues'])->toBe([])
        ->and($limitedRun->evidence['reading_limit']['limits'][0]['reason'])->toBe('url_bytes_limit')
        ->and(count($fake->requests))->toBeLessThan(count($childUrls) + 1);
});

it('enforces cumulative sitemap XML byte limits across child sitemaps as a coverage note', function (): void {
    // 12 child sitemaps of ~1.6 MiB XML each (~19.2 MiB total) exceed a 16 MiB cumulative XML budget before all 12 are parsed.
    config(['sitemap.max_total_xml_bytes' => 16 * 1024 * 1024]);
    $context = sitemapContext(['speed' => 'fastest', 'urls_per_run' => '0']);
    $childUrls = array_map(static fn (int $child): string => 'http://fixtures.test/xml-'.$child.'.xml', range(1, 12));
    $indexXml = '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
        .implode('', array_map(static fn (string $url): string => '<sitemap><loc>'.$url.'</loc></sitemap>', $childUrls))
        .'</sitemapindex>';
    $padding = '<!-- '.str_repeat('x', 1_600_000).' -->';
    $fake = (new FakeOutboundHttp)->respondUsing(static function (FetchRequest $request) use ($indexXml, $padding): FetchResult {
        if ($request->url === 'http://fixtures.test/sitemap.xml') {
            return new FetchResult(200, $indexXml);
        }

        return new FetchResult(200, '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'.$padding.'<url><loc>http://fixtures.test/ok</loc></url></urlset>');
    });
    app()->instance(OutboundHttp::class, $fake);

    $xmlLimitedRun = runSitemap($context);

    expect($xmlLimitedRun->result)->toBe(RunResult::Succeeded)
        ->and($xmlLimitedRun->evidence['issues'])->toBe([])
        ->and($xmlLimitedRun->evidence['reading_limit']['limits'][0]['reason'])->toBe('xml_bytes_limit')
        ->and(count($fake->requests))->toBeLessThan(count($childUrls) + 1);
});

it('bounds reachability HEAD and fallback GET probe byte requests separately from XML', function (): void {
    $probeContext = sitemapContext(['speed' => 'fastest', 'urls_per_run' => '100']);
    $probeFake = (new FakeOutboundHttp)->respondUsing(static function (FetchRequest $request): FetchResult {
        if (str_ends_with($request->url, '/sitemap.xml')) {
            return new FetchResult(200, sitemapXml(['http://fixtures.test/large-page']));
        }
        if ($request->method === 'HEAD') {
            return new FetchResult(405, failure: new FetchFailure(FetchFailureKind::HttpStatus, 405));
        }

        return new FetchResult(200, str_repeat('a', 200_000));
    });
    app()->instance(OutboundHttp::class, $probeFake);

    $probeRun = runSitemap($probeContext);

    expect($probeRun->result)->toBe(RunResult::Succeeded);
    $probeRequests = array_values(array_filter($probeFake->requests, static fn (array $entry): bool => str_ends_with($entry['request']->url, '/large-page')));
    expect($probeRequests)->toHaveCount(2);
    foreach ($probeRequests as $entry) {
        expect($entry['request']->maxWireBytes)->toBe(SitemapCheck::MaxReachabilityProbeBytes)
            ->and($entry['request']->maxDecodedBytes)->toBe(SitemapCheck::MaxReachabilityProbeBytes);
    }
});

it('treats a capped fallback GET that ends as TooLarge as unverified through real outbound transport', function (): void {
    $this->travelBack();
    $realHttp = app(OutboundHttp::class);
    // Serve a synthetic sitemap listing real oversized 503 and 200 endpoints, while forwarding all probes through real Guzzle/cURL transport.
    app()->instance(OutboundHttp::class, new readonly class($realHttp) implements OutboundHttp
    {
        public function __construct(private OutboundHttp $real) {}

        public function fetch(FetchRequest $request, CheckContext $context): FetchResult
        {
            return $this->real->fetch($request, $context);
        }

        public function pacedClient(CheckContext $context, int $additionalDelayMilliseconds = 0): PacedHttpClient
        {
            $realClient = $this->real->pacedClient($context, $additionalDelayMilliseconds);

            return new readonly class($realClient) implements PacedHttpClient
            {
                public function __construct(private PacedHttpClient $realClient) {}

                public function fetch(FetchRequest $request): ?FetchResult
                {
                    if (str_ends_with($request->url, '/sitemap.xml')) {
                        return new FetchResult(200, sitemapXml([
                            'http://fixtures.test/http-seam/large/503',
                            'http://fixtures.test/http-seam/large/200',
                        ]));
                    }

                    return $this->realClient->fetch($request);
                }

                public function fetchMany(array $requests): array
                {
                    return $this->realClient->fetchMany($requests);
                }
            };
        }

        public function clientConfig(FetchRequest $request, CheckContext $context, ?float $selectTimeoutSeconds = null): array
        {
            return $this->real->clientConfig($request, $context, $selectTimeoutSeconds);
        }
    });

    $context = sitemapContext(['speed' => 'fastest', 'urls_per_run' => '100']);
    $run = runSitemap($context);

    // 2 MiB 503 triggers HEAD 503 -> capped fallback GET TooLarge(503) -> treated as unverified (unchecked), never size_limit.
    expect($run->result)->toBe(RunResult::Succeeded)
        ->and($run->evidence['issues'])->toBe([])
        ->and($run->evidence['sitemaps'][0]['checkedReachabilityOfAllUrls'])->toBeFalse();
    $snapshotId = DB::table('sitemap_snapshots')->where('run_id', $run->id)->value('id');
    expect(DB::table('sitemap_findings')->where('snapshot_id', $snapshotId)->where('url', 'http://fixtures.test/http-seam/large/503')->value('status'))
        ->toBe('unchecked');
});

it('bounds sitemap change event diffs when many issues appear at once', function (): void {
    $diffContext = sitemapContext(['speed' => 'fastest']);
    $urls = array_map(static fn (int $i): string => 'http://fixtures.test/page-'.$i, range(1, 130));
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(static fn (FetchRequest $request): FetchResult => $request->url === 'http://fixtures.test/sitemap.xml'
        ? new FetchResult(200, sitemapXml($urls)) : new FetchResult(200)));
    expect(runSitemap($diffContext)->result)->toBe(RunResult::Succeeded);

    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(static fn (FetchRequest $request): FetchResult => $request->url === 'http://fixtures.test/sitemap.xml'
        ? new FetchResult(200, sitemapXml($urls)) : new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404))));
    expect(runSitemap($diffContext)->result)->toBe(RunResult::Failed);

    $event = Event::query()->where('type', 'sitemap.issues_changed')->sole();
    expect($event->payload['truncated'] ?? false)->toBeTrue()
        ->and(count($event->payload['new']))->toBeLessThanOrEqual(100)
        ->and($event->payload['new_count'])->toBe(130);
});

it('exports carried-forward broken issues, unchecked URLs and all not-verifiable rows from sitemap_findings', function (): void {
    $context = sitemapContext(['speed' => 'fastest', 'urls_per_run' => '100']);
    $blockedUrls = array_map(static fn (int $index): string => 'http://fixtures.test/blocked-'.$index, range(1, 55));
    $okUrls = array_map(static fn (int $index): string => 'http://fixtures.test/ok-'.$index, range(1, 45));
    $uncheckedUrls = ['http://fixtures.test/unchecked-1', 'http://fixtures.test/unchecked-2'];
    $phase = 'baseline';
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(static function (FetchRequest $request) use (&$phase, $blockedUrls, $okUrls, $uncheckedUrls): FetchResult {
        if ($request->url === 'http://fixtures.test/sitemap.xml') {
            return new FetchResult(200, sitemapXml($phase === 'baseline'
                ? ['http://fixtures.test/carried-broken']
                : [...$blockedUrls, ...$okUrls, ...$uncheckedUrls, 'http://fixtures.test/carried-broken']));
        }
        if ($request->url === 'http://fixtures.test/carried-broken') {
            return new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404));
        }
        if (str_contains($request->url, '/blocked-')) {
            return new FetchResult(403, headers: ['cf-mitigated' => ['challenge']]);
        }

        return new FetchResult(200);
    }));

    runSitemap($context);
    $phase = 'rotated';
    $partial = runSitemap($context);

    $user = User::factory()->owner()->create();
    $csv = $this->actingAs($user)->get(route('sites.checks.findings', [
        'site' => $context->siteId, 'check' => $context->checkId, 'format' => 'csv',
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
    $context = sitemapContext(['speed' => 'fastest', 'urls_per_run' => '100']);
    $pages = array_map(static fn (int $index): string => 'http://fixtures.test/page-'.$index, range(1, 300));
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(static fn (FetchRequest $request): FetchResult => match ($request->url) {
        'http://fixtures.test/sitemap.xml' => new FetchResult(200, sitemapXml(['http://fixtures.test/broken', ...$pages])),
        'http://fixtures.test/broken' => new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)),
        default => new FetchResult(200),
    }));
    $runs = [runSitemap($context), runSitemap($context), runSitemap($context)];
    $snapshots = array_map(static fn (CheckRun $run): int => DB::table('sitemap_snapshots')->where('run_id', $run->id)->value('id'), $runs);
    $counts = static fn (string $status): array => array_map(static fn (int $snapshot): int => DB::table('sitemap_findings')->where('snapshot_id', $snapshot)->where('status', $status)->count(), $snapshots);
    $uncheckedAvailable = static fn (): array => array_map(static fn (int $snapshot): bool => json_decode(DB::table('sitemap_snapshots')->where('id', $snapshot)->value('findings_coverage'), true)['unchecked_rows_available'], $snapshots);
    $user = User::factory()->owner()->create();
    // URL|Result of each exported row.
    $export = function (CheckRun $run) use ($context, $user): array {
        $csv = $this->actingAs($user)->get(route('sites.checks.findings', [
            'site' => $context->siteId, 'check' => $context->checkId, 'format' => 'csv', 'run' => $run->id, 'observed_at' => $run->ended_at->format('Y-m-d\TH:i:s.uP'),
        ]))->assertOk()->streamedContent();

        return array_map(static fn (string $line): string => implode('|', array_slice(str_getcsv($line, escape: '\\'), 0, 2)),
            array_slice(explode("\r\n", rtrim(substr($csv, 3), "\r\n")), 1));
    };
    // 301 listed URLs, 100 checked per run before the rotation wraps: every run leaves 201 unchecked.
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

/** A sitemap index of valid sitemap files with ten URLs each, the shape of a large real site; `$respond` overrides single URLs. */
function sitemapIndexSite(int $files = 14, ?Closure $respond = null): FakeOutboundHttp
{
    $children = array_map(static fn (int $file): string => 'http://fixtures.test/sitemap-'.$file.'.xml', range(1, $files));

    return (new FakeOutboundHttp)->respondUsing(static function (FetchRequest $request) use ($children, $respond): FetchResult {
        $override = $respond instanceof Closure ? $respond($request) : null;
        if ($override instanceof FetchResult) {
            return $override;
        }
        if ($request->url === 'http://fixtures.test/sitemap.xml') {
            return new FetchResult(200, sitemapXml($children, true));
        }
        $file = array_search($request->url, $children, true);

        return $file === false ? new FetchResult(200)
            : new FetchResult(200, sitemapXml(array_map(static fn (int $page): string => 'http://fixtures.test/file-'.($file + 1).'/page-'.$page, range(1, 10))));
    });
}

it('reads a valid sitemap index past its own URL limit as OK with a coverage note, not as issues', function (string $urlsPerRun): void {
    config(['sitemap.max_urls' => 100]);
    app()->instance(OutboundHttp::class, sitemapIndexSite());

    $run = runSitemap(sitemapContext(['speed' => 'fastest', 'urls_per_run' => $urlsPerRun]));

    expect($run->result)->toBe(RunResult::Succeeded)
        // A structure-only run requested no URL, so it never says the URLs are reachable.
        ->and($run->summary)->toBe($urlsPerRun === '0' ? 'sitemap.succeeded_structure_only' : 'sitemap.succeeded')
        ->and($run->evidence['issues'])->toBe([]);
    $presentation = app(CheckRunPresentations::class)->forRun(Check::findOrFail($run->check_id), $run);
    expect($presentation?->details)->toEqual([new CheckRunPresentationPartData('sitemap.coverage.read', ['urls' => 100, 'read' => 11, 'count' => 15]),
        new CheckRunPresentationPartData('sitemap.coverage.url_limit', ['limit' => 100])]);
})->with(['structure only' => '0', 'default window' => '500']);

it('fails a valid sitemap index past its own URL limit only for the real defects', function (): void {
    config(['sitemap.max_urls' => 50]);
    app()->instance(OutboundHttp::class, sitemapIndexSite(respond: static fn (FetchRequest $request): ?FetchResult => match ($request->url) {
        'http://fixtures.test/sitemap-2.xml' => new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)),
        // Too large to read, as a download or as a bare gzip file: unread, no defect.
        'http://fixtures.test/sitemap-3.xml' => new FetchResult(200, gzencode(str_repeat(' ', SitemapDocumentReader::MaxBytes + 1))),
        'http://fixtures.test/sitemap-4.xml' => new FetchResult(200, failure: new FetchFailure(FetchFailureKind::TooLarge, 200)),
        // An error page too large to read is still the error status.
        'http://fixtures.test/sitemap-5.xml' => new FetchResult(503, failure: new FetchFailure(FetchFailureKind::TooLarge, 503)),
        default => null,
    }));

    $run = runSitemap(sitemapContext(['speed' => 'fastest', 'urls_per_run' => '0']));

    expect($run->result)->toBe(RunResult::Failed)
        ->and($run->evidence['issues'])->toEqualCanonicalizing([
            ['url' => 'http://fixtures.test/sitemap-2.xml', 'type' => 'sitemap.issue.unreachable', 'kind' => 'http_status', 'status' => 404],
            ['url' => 'http://fixtures.test/sitemap-5.xml', 'type' => 'sitemap.issue.unreachable', 'kind' => 'http_status', 'status' => 503],
        ]);
    $presentation = app(CheckRunPresentations::class)->forRun(Check::findOrFail($run->check_id), $run);
    expect(array_column($presentation->parts, 'key'))->toEqualCanonicalizing(['sitemap.presentation.http_status', 'sitemap.presentation.http_status'])
        ->and($presentation->details)->toEqual([new CheckRunPresentationPartData('sitemap.coverage.read', ['urls' => 50, 'read' => 6, 'count' => 15]),
            new CheckRunPresentationPartData('sitemap.coverage.file_bytes_limit', ['limit' => 50]), new CheckRunPresentationPartData('sitemap.coverage.url_limit', ['limit' => 50])]);
});

it('keeps a finding open on a URL its capped run did not read', function (): void {
    $broken = 'http://fixtures.test/file-14/page-1';
    app()->instance(OutboundHttp::class, sitemapIndexSite(respond: static fn (FetchRequest $request): ?FetchResult => $request->url === $broken
        ? new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)) : null));
    $context = sitemapContext(['speed' => 'fastest', 'urls_per_run' => 'max']);
    expect(runSitemap($context)->result)->toBe(RunResult::Failed);
    $incident = Incident::where('check_id', $context->checkId)->sole();

    config(['sitemap.max_urls' => 100]);
    $capped = runSitemap($context);

    expect($capped->result)->toBe(RunResult::Failed)
        ->and($capped->summary)->toBe('sitemap.summary.retained_issues')
        ->and($capped->evidence['reading_limit']['limits'][0]['reason'])->toBe('url_limit')
        ->and(array_column(app(SitemapPersistence::class)->baseline($context->checkId)['issues'], 'url'))->toBe([$broken])
        ->and($incident->refresh()->resolved_at)->toBeNull()
        ->and(Event::query()->where('type', 'sitemap.issues_changed')->exists())->toBeFalse();
});

it('recovers a check whose only retained issues were its own reading limits', function (): void {
    $broken = true;
    app()->instance(OutboundHttp::class, sitemapIndexSite(respond: static function (FetchRequest $request) use (&$broken): ?FetchResult {
        return $broken && $request->url === 'http://fixtures.test/sitemap-1.xml' ? new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)) : null;
    }));
    config(['sitemap.max_urls' => 100]);
    $context = sitemapContext(['speed' => 'fastest', 'urls_per_run' => '0']);
    expect(runSitemap($context)->result)->toBe(RunResult::Failed);
    $incident = Incident::where('check_id', $context->checkId)->sole();
    // Runs before the coverage note stored the check's caps as the comparison issues of an index like this one.
    DB::table('sitemap_snapshots')->update(['comparison_issues' => json_encode(array_map(static fn (int $file): array => ['url' => 'http://fixtures.test/sitemap-'.$file.'.xml', 'type' => 'sitemap.issue.url_limit'], range(10, 14)))]);
    $broken = false;

    $run = runSitemap($context);

    expect($run->result)->toBe(RunResult::Succeeded)
        ->and($incident->refresh()->resolved_at)->not->toBeNull()
        ->and(Event::query()->where('type', 'sitemap.issues_changed')->exists())->toBeFalse();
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

it('keeps the finding of a sitemap file the byte budget left unread', function (): void {
    // A broken file padded past the later run's XML budget: the budget skips it unread.
    $broken = '<urlset><url><loc>http://fixtures.test/a</loc></url>'.str_repeat(' ', 6000);
    app()->instance(OutboundHttp::class, sitemapIndexSite(respond: static fn (FetchRequest $request): ?FetchResult => $request->url === 'http://fixtures.test/sitemap-2.xml'
        ? new FetchResult(200, $broken) : null));
    $context = sitemapContext(['speed' => 'fastest', 'urls_per_run' => '0']);
    expect(runSitemap($context)->result)->toBe(RunResult::Failed);
    $incident = Incident::where('check_id', $context->checkId)->sole();

    config(['sitemap.max_total_xml_bytes' => 5000]);
    $limited = runSitemap($context);

    expect($limited->result)->toBe(RunResult::Failed)
        ->and($limited->evidence['reading_limit']['limits'][0]['reason'])->toBe('xml_bytes_limit')
        ->and(app(SitemapPersistence::class)->baseline($context->checkId)['issues'])->toEqual([['url' => 'http://fixtures.test/sitemap-2.xml', 'type' => 'sitemap.issue.invalid']])
        ->and($incident->refresh()->resolved_at)->toBeNull()
        ->and(Event::query()->where('type', 'sitemap.issues_changed')->exists())->toBeFalse();
});

it('does not fail a site whose sitemap or robots.txt download the check stopped', function (string $stopped, string $summary): void {
    $tooLarge = new FetchResult(200, failure: new FetchFailure(FetchFailureKind::TooLarge, 200));
    $fake = $stopped === 'sitemap'
        ? (new FakeOutboundHttp)->respondWith(sitemapRequest(), $tooLarge)
        : (new FakeOutboundHttp)->respondWith(sitemapRequest(), new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)))
            ->respondWith(sitemapRequest('/robots.txt'), $tooLarge);
    app()->instance(OutboundHttp::class, $fake);

    $run = runSitemap(sitemapContext());

    expect($run->result)->toBe(RunResult::Succeeded)
        ->and($run->summary)->toBe($summary)
        ->and($run->evidence['issues'])->toBe([])
        ->and($run->evidence['verified_nothing'])->toBeTrue()
        ->and(Incident::query()->exists())->toBeFalse();
})->with([
    'sitemap past 50 MB' => ['sitemap', 'sitemap.not_checked.too_large'],
    'robots.txt past 2 MiB' => ['robots', 'sitemap.not_checked.robots_too_large'],
]);

it('counts files an index lists beyond the file cap in the coverage total', function (): void {
    config(['sitemap.max_sitemaps' => 3]);
    app()->instance(OutboundHttp::class, sitemapIndexSite());

    $run = runSitemap(sitemapContext(['speed' => 'fastest', 'urls_per_run' => '0']));

    expect($run->result)->toBe(RunResult::Succeeded)
        ->and($run->evidence['reading_limit'])->toEqual(['urls_read' => 20, 'documents_read' => 3, 'documents_total' => 15, 'documents_total_is_minimum' => false, 'limits' => [['reason' => 'sitemap_limit', 'limit' => 3]]]);
});

it('says the total is unknown when robots.txt lists more files than the cap', function (): void {
    config(['sitemap.max_sitemaps' => 2]);
    $children = ['http://fixtures.test/a.xml', 'http://fixtures.test/b.xml', 'http://fixtures.test/c.xml'];
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(static fn (FetchRequest $request): FetchResult => match ($request->url) {
        'http://fixtures.test/sitemap.xml' => new FetchResult(404, failure: new FetchFailure(FetchFailureKind::HttpStatus, 404)),
        'http://fixtures.test/robots.txt' => new FetchResult(200, implode("\n", array_map(static fn (string $url): string => 'Sitemap: '.$url, $children))),
        default => new FetchResult(200, sitemapXml([str_replace('.xml', '/page', $request->url)])),
    }));

    $run = runSitemap(sitemapContext(['speed' => 'fastest', 'urls_per_run' => '0']));
    $presentation = app(CheckRunPresentations::class)->forRun(Check::findOrFail($run->check_id), $run);

    expect($run->result)->toBe(RunResult::Succeeded)
        ->and($presentation->details)->toEqual([new CheckRunPresentationPartData('sitemap.coverage.read_at_least', ['urls' => 2, 'read' => 2, 'count' => 3]),
            new CheckRunPresentationPartData('sitemap.coverage.sitemap_limit', ['limit' => 2])]);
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

it('keeps the XML finding of a sitemap file that is also a listed page when its download is cut off', function (): void {
    $file = 'http://fixtures.test/sitemap-2.xml';
    $cutOff = false;
    app()->instance(OutboundHttp::class, sitemapIndexSite(respond: static function (FetchRequest $request) use ($file, &$cutOff): ?FetchResult {
        return match (true) {
            $request->url === 'http://fixtures.test/sitemap-1.xml' => new FetchResult(200, sitemapXml([$file])),
            $request->url === $file && $request->method === 'HEAD' => new FetchResult(200),
            $request->url === $file => $cutOff ? new FetchResult(200, failure: new FetchFailure(FetchFailureKind::TooLarge, 200)) : new FetchResult(200, '<urlset><url>'),
            default => null,
        };
    }));
    $context = sitemapContext(['speed' => 'fastest']);
    expect(runSitemap($context)->result)->toBe(RunResult::Failed);
    $incident = Incident::where('check_id', $context->checkId)->sole();
    $cutOff = true;

    $run = runSitemap($context);

    expect($run->result)->toBe(RunResult::Failed)
        ->and(array_column(app(SitemapPersistence::class)->baseline($context->checkId)['issues'], 'type', 'url'))->toBe([$file => 'sitemap.issue.invalid'])
        ->and($incident->refresh()->resolved_at)->toBeNull()
        ->and(Event::query()->where('type', 'sitemap.issues_changed')->exists())->toBeFalse();
});

it('reads a location node by node, joining its text pieces and bounding a huge one', function (): void {
    $huge = 'http://fixtures.test/'.str_repeat('<b>'.str_repeat('h', 4000).'</b>', 1000);
    $fake = (new FakeOutboundHttp)->respondUsing(static fn (FetchRequest $request): FetchResult => $request->url === 'http://fixtures.test/sitemap.xml'
        ? new FetchResult(200, '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc> http://fixtures.test/<![CDATA[a]]><b>b</b>c </loc></url><url><loc>'.$huge.'</loc></url></urlset>')
        : new FetchResult(200));
    app()->instance(OutboundHttp::class, $fake);

    $run = runSitemap(sitemapContext(['speed' => 'fastest']));

    expect(array_map(static fn (array $entry): string => $entry['request']->method.' '.$entry['request']->url, $fake->requests))->toBe(['GET http://fixtures.test/sitemap.xml', 'HEAD http://fixtures.test/abc'])
        ->and($run->evidence['issues'])->toEqual([['url' => 'http://fixtures.test/sitemap.xml', 'type' => 'sitemap.issue.long_location']]);
});

it('says the total is unknown when the URL data limit stops an index before all its files were counted', function (): void {
    config(['sitemap.max_total_url_bytes' => 200]);
    app()->instance(OutboundHttp::class, sitemapIndexSite());

    $run = runSitemap(sitemapContext(['speed' => 'fastest', 'urls_per_run' => '0']));

    expect($run->result)->toBe(RunResult::Succeeded)
        ->and($run->evidence['reading_limit']['documents_total_is_minimum'])->toBeTrue()
        ->and($run->evidence['reading_limit']['limits'])->toEqual([['reason' => 'url_bytes_limit', 'limit' => 200]]);
});

it('reports locations longer than the reader keeps once per sitemap file, without storing their text', function (bool $index): void {
    $marker = 'cutmarker';
    $locations = ['https://[bad'.$marker.str_repeat('x', 9000), 'http://fixtures.test/a'.str_repeat(' ', 9000).$marker, 'http://fixtures.test/ok'];
    $fake = (new FakeOutboundHttp)->respondUsing(static fn (FetchRequest $request): FetchResult => $request->url === 'http://fixtures.test/sitemap.xml'
        ? new FetchResult(200, sitemapXml($locations, $index))
        : new FetchResult(200, $index ? sitemapXml(['http://fixtures.test/page']) : ''));
    app()->instance(OutboundHttp::class, $fake);
    $context = sitemapContext(['speed' => 'fastest']);

    // The second run compares against the first run's stored issue.
    foreach ([runSitemap($context), runSitemap($context)] as $run) {
        expect($run->result)->toBe(RunResult::Failed)
            ->and($run->evidence['issues'])->toEqual([['url' => 'http://fixtures.test/sitemap.xml', 'type' => 'sitemap.issue.long_location']]);
    }
    expect(array_map(static fn (array $entry): string => $entry['request']->url, $fake->requests))->not->toContain('http://fixtures.test/a')
        ->and(json_encode([CheckRun::query()->pluck('evidence'), DB::table('sitemap_snapshots')->get(), DB::table('sitemap_findings')->get()], JSON_THROW_ON_ERROR))
        ->not->toContain($marker)->not->toContain('[bad');
    $presentation = app(CheckRunPresentations::class)->forRun(Check::findOrFail($context->checkId), CheckRun::query()->latest('id')->firstOrFail());
    expect(CheckHeadline::format($presentation, 'en'))->toBe('1 sitemap contains a URL longer than 8 KB.')
        ->and(CheckHeadline::format($presentation, 'de'))->toBe('1 Sitemap enthält eine URL, die länger als 8 KB ist.');
})->with(['page list' => false, 'index' => true]);

it('counts a location longer than the reader keeps against the URL limit', function (): void {
    config(['sitemap.max_urls' => 1]);
    $fake = (new FakeOutboundHttp)->respondUsing(static fn (FetchRequest $request): FetchResult => $request->url === 'http://fixtures.test/sitemap.xml'
        ? new FetchResult(200, sitemapXml(['http://fixtures.test/'.str_repeat('x', 9000), 'http://fixtures.test/a']))
        : new FetchResult(200));
    app()->instance(OutboundHttp::class, $fake);

    $run = runSitemap(sitemapContext(['speed' => 'fastest']));

    expect($run->evidence['reading_limit']['urls_read'])->toBe(1)
        ->and($run->evidence['reading_limit']['limits'])->toEqual([['reason' => 'url_limit', 'limit' => 1]])
        ->and($fake->requests)->toHaveCount(1);
});

it('keeps the long-location finding of a file the run stopped inside', function (): void {
    app()->instance(OutboundHttp::class, (new FakeOutboundHttp)->respondUsing(static fn (FetchRequest $request): FetchResult => $request->url === 'http://fixtures.test/sitemap.xml'
        ? new FetchResult(200, sitemapXml(['http://fixtures.test/a', 'http://fixtures.test/'.str_repeat('x', 9000), 'http://fixtures.test/b']))
        : new FetchResult(200)));
    $context = sitemapContext(['speed' => 'fastest', 'urls_per_run' => '0']);
    expect(runSitemap($context)->result)->toBe(RunResult::Failed);
    $incident = Incident::where('check_id', $context->checkId)->sole();

    // The URL limit stops before the long location: this run did not read it.
    config(['sitemap.max_urls' => 1]);
    $capped = runSitemap($context);

    expect($capped->result)->toBe(RunResult::Failed)
        ->and(app(SitemapPersistence::class)->baseline($context->checkId)['issues'])->toEqual([['url' => 'http://fixtures.test/sitemap.xml', 'type' => 'sitemap.issue.long_location']])
        ->and($incident->refresh()->resolved_at)->toBeNull()
        ->and(Event::query()->where('type', 'sitemap.issues_changed')->exists())->toBeFalse();
});
