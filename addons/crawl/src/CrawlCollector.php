<?php

declare(strict_types=1);

namespace Heptapod\Addons\Crawl;

use Carbon\CarbonImmutable;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Pool;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
use GuzzleHttp\Psr7\Request;
use Heptapod\Contracts\CheckContext;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckRunPresentationPartData;
use Heptapod\Contracts\Http\AutomatedCheckBlock;
use Heptapod\Contracts\Http\AutomatedCheckBlockReason;
use Heptapod\Contracts\Http\FetchException;
use Heptapod\Contracts\Http\FetchFailure;
use Heptapod\Contracts\Http\FetchFailureKind;
use Heptapod\Contracts\Http\FetchRequest;
use Heptapod\Contracts\Http\FetchResult;
use Heptapod\Contracts\Http\OutboundHttp;
use Heptapod\Contracts\Http\RedirectPolicy;
use Heptapod\Contracts\Http\TargetHost;
use Heptapod\Contracts\SiteCheckSettingsReader;
use Heptapod\Contracts\StoredValue;
use Illuminate\Cache\RedisStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use League\Uri\Uri;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Spatie\Crawler\Crawler;
use Spatie\Crawler\Enums\FinishReason;
use Spatie\Crawler\Enums\ResourceType;
use Spatie\Crawler\UrlParsers\LinkUrlParser;
use Uri\WhatWg\Url;

final readonly class CrawlCollector
{
    // Recollect cached crawls that lack observed-page coverage and declared discovery reasons.
    // 13: match normalized URL patterns using only * as a wildcard.
    // 14: bound nofollow pages like observed pages.
    private const int HTML_SCAN_VERSION = 14;

    /** Least pause before a link's first and second retry; the link's own Retry-After can make it longer. */
    private const array RETRY_DELAYS_SECONDS = [2, 10];

    /** Retries per host and crawl, so a slow host with many links cannot use up the crawl's run time. */
    private const int RETRIES_PER_HOST = 10;

    /** A retry may wait this many times the normal request timeout: slow pages are not broken. */
    private const int RETRY_TIMEOUT_FACTOR = 3;

    public function __construct(private OutboundHttp $http, private SiteCheckSettingsReader $settingsReader) {}

    public function ensureFresh(CheckContext $context): CrawlArtifact
    {
        $settings = $this->settingsReader->read($context->siteId, CheckKey::BrokenLinks);
        $config = array_replace(BrokenLinksCheck::configSchema()->defaults(), $settings?->enabled === true ? $settings->config : []);
        /** @var array{max_depth: int, max_pages: int, exclude_patterns: list<string>, do_not_crawl_urls: list<string>, force_crawl_urls: list<string>, check_include_external_links: bool, types: list<string>, respect_robots: bool} $config */
        $crawlSettings = array_diff_key($config, array_flip(['whitelisted_urls', 'new_links_only']));
        $runtimeSettings = array_diff_key(Config::array('heptapod.crawl'), array_flip(['defaults', 'interval_seconds', 'lock_wait_seconds']));
        $fingerprint = hash_hmac('sha256', json_encode([self::HTML_SCAN_VERSION, $crawlSettings, $context->crawlerHeaders, $runtimeSettings], JSON_THROW_ON_ERROR), Crypt::getKey());
        $cache = Cache::store('redis')->getStore();
        if (! $cache instanceof RedisStore) {
            throw new \LogicException('Crawl coordination requires Redis.');
        }

        /** @var CrawlArtifact */
        return $cache->lock('crawl:site:'.$context->siteId, Config::integer('heptapod.crawl.timeout_seconds') + 30)
            ->block(Config::integer('heptapod.crawl.lock_wait_seconds'), function () use ($context, $config, $fingerprint): CrawlArtifact {
                $cached = DB::table('crawl_collections')->where('site_id', $context->siteId)->value('artifact');
                /** @var array{not_crawlable_reason?: string|null}|null $stored */
                $stored = is_string($cached) ? json_decode($cached, true, flags: JSON_THROW_ON_ERROR) : null;
                // A not-crawlable reason only a newer release knows cannot be decoded here: collect afresh instead of failing.
                $readable = is_array($stored) && (($stored['not_crawlable_reason'] ?? null) === null || NotCrawlableReason::tryFrom($stored['not_crawlable_reason']) !== null);
                if (is_array($stored) && ! $readable) {
                    StoredValue::unknown('crawl_collections.not_crawlable_reason', $stored['not_crawlable_reason'] ?? '');
                }
                if (! $context->manualRun && ! $context->confirmsAlert && $readable) {
                    $artifact = CrawlArtifact::from($stored);
                    if ($this->fresh($artifact, $context, $fingerprint)) {
                        $artifact->notes[] = new CheckRunPresentationPartData('crawl.collection_reused', ['date' => $artifact->collected_at]);

                        return $artifact;
                    }
                }
                $targetUrl = new Url($context->url)->withFragment(null)->toAsciiString();
                $observer = new CrawlObserver($targetUrl, $this->http, $context, $config['max_pages']);
                $headers = [];
                foreach ($context->crawlerHeaders as $header) {
                    $headers[$header['name']][] = $header['value'];
                }
                $statusRequest = static fn (int $timeoutSeconds): FetchRequest => new FetchRequest(
                    $targetUrl,
                    headers: $headers,
                    maxWireBytes: Config::integer('heptapod.crawl.max_response_bytes'),
                    maxDecodedBytes: Config::integer('heptapod.crawl.max_response_bytes'),
                    redirects: RedirectPolicy::Untrusted,
                    siteHost: TargetHost::fromUrl($context->url),
                    timeoutSeconds: $timeoutSeconds,
                    acceptedStatuses: range(200, 599),
                    // A refused start page still errors the run through CrawlTargetUnavailable.
                    refusalIsFinding: true,
                );
                $request = $statusRequest(Config::integer('heptapod.crawl.request_timeout_seconds'));
                $clientConfig = $this->http->clientConfig($request, $context);
                $stack = $clientConfig['handler'];
                if (! $stack instanceof HandlerStack) {
                    throw new \LogicException('Crawl redirect policy requires a handler stack.');
                }
                // Mark only the start request outside Guzzle's redirect loop; judge every hop against the configured site.
                $stack->before('allow_redirects', static fn (callable $next): \Closure => static function (RequestInterface $message, array $options) use ($next, $targetUrl): PromiseInterface {
                    $options['crawl_start_request'] = (string) $message->getUri() === $targetUrl;

                    /** @var callable(RequestInterface, array<array-key, mixed>): PromiseInterface $next */
                    return $next($message, $options);
                }, 'crawl_start_request');
                $stack->after('allow_redirects', static fn (callable $next): \Closure => static function (RequestInterface $message, array $options) use ($next, $targetUrl, $context): PromiseInterface {
                    if (($options['crawl_start_request'] ?? false) === true && ! BrowserUrl::isSameSite((string) $message->getUri(), $targetUrl)) {
                        throw new CrawlStartRedirectOffSite((string) $message->getUri());
                    }
                    if (($options['crawl_start_request'] ?? false) === true && $context->crawlerHeaders !== [] && ! Uri::new($targetUrl)->isSameOrigin((string) $message->getUri())) {
                        throw new CrawlStartRedirectOriginChanged((string) $message->getUri());
                    }

                    /** @var callable(RequestInterface, array<array-key, mixed>): PromiseInterface $next */
                    return $next($message, $options);
                }, 'crawl_start_redirect_policy');
                $crawler = QueueCrawler::create($targetUrl, $clientConfig)
                    ->scopePatterns([...$config['exclude_patterns'], ...$config['do_not_crawl_urls']], $config['force_crawl_urls'])
                    ->depth($config['max_depth'])->limit($config['max_pages'])
                    ->concurrency(Config::integer('heptapod.crawl.concurrency'))
                    ->timeLimit(max(1, (int) floor($context->deadline->getTimestampMs() / 1000 - microtime(true))))
                    ->shouldStopCallback(static function (Crawler $crawler) use ($context): bool {
                        $context->runControl?->assertActive();

                        return CarbonImmutable::now()->greaterThanOrEqualTo($context->deadline);
                    })
                    ->maxResponseSizeInBytes(Config::integer('heptapod.crawl.max_response_bytes'))
                    ->shouldCrawl(static fn (string $url): bool => BrowserUrl::isSameSite($url, $targetUrl))
                    ->addObserver($observer)->fulfilledHandler(CrawlResponseHandler::class)->failedHandler(CrawlFailureHandler::class);
                $parser = new CrawlUrlParser(Uri::new($targetUrl), new LinkUrlParser(resourceTypes: array_map(static fn (string $type): ResourceType => $type === 'og:image' ? ResourceType::OpenGraphImage : ResourceType::from($type), $config['types'])), $config['max_depth'], $config['check_include_external_links'] ? Config::integer('heptapod.crawl.max_status_urls') : 0, Config::integer('heptapod.crawl.max_status_urls'), $observer);
                $parser->discovered[$targetUrl] = true;
                $crawler->urlParser($parser);
                if (! $config['respect_robots']) {
                    $crawler->ignoreRobots();
                }
                $context->runProgress?->report(0, $config['max_pages'], 'crawl');
                $reason = $crawler->start();
                $context->runControl?->assertActive();
                $timeLimitReached = $this->rootOutcome($observer, $crawler, $reason, $targetUrl, $context);
                $checkedUrls = array_fill_keys(array_column($observer->urls, 'crawled_url'), true);
                $candidates = array_values([...$parser->resources, ...$parser->external]);
                $pending = [];
                $results = [];
                $responseLabels = [];
                $retryAfter = [];
                // Addon-owned pool uses OutboundHttp's guarded config; concurrency differs from the paced sitemap client.
                $client = new Client($this->http->clientConfig($request, $context));
                $requests = function () use ($candidates, $crawler, $targetUrl, $headers, $context, $parser, $observer, $client, &$checkedUrls, &$pending): \Generator {
                    foreach ($candidates as $index => $candidate) {
                        $url = $candidate['url'];
                        if (isset($checkedUrls[$url->url])) {
                            continue;
                        }
                        $forced = $crawler->matchesAlwaysCrawl($url->url);
                        if (! $forced && $crawler->matchesNeverCrawl($url->url)) {
                            continue;
                        }
                        $sameSite = BrowserUrl::isSameSite($url->url, $targetUrl);
                        if ($sameSite && ! $forced && $crawler->mustRespectRobots() && ! ($crawler->getRobotsTxt() ?? throw new \LogicException('Missing crawl robots policy.'))->allows($url->url, $crawler->getUserAgent())) {
                            continue;
                        }
                        if (microtime(true) >= $context->deadline->getTimestampMs() / 1000) {
                            $parser->truncated = true;
                            $parser->incomplete(CrawlDiscoveryReason::TimeLimit);
                            break;
                        }
                        if (Uri::new($url->url)->getUserInfo() !== null) {
                            $observer->external($url->url, new FetchResult(failure: new FetchFailure(FetchFailureKind::RedirectBlocked)), $candidate['found_on_url'], $url->linkText, $url->resourceType);

                            continue;
                        }
                        $pending[$index] = $candidate;
                        $checkedUrls[$url->url] = true;
                        // Sharing crawl coverage never grants configured headers to a different origin.
                        $message = new Request('GET', $url->url, Uri::new($targetUrl)->isSameOrigin($url->url) ? $headers : []);
                        // Send from the promise queue, not inside the previous request's settle callback: a request that fails
                        // before any I/O (DNS, refused target) would keep the previous failure as a trace argument, and so on
                        // for every such failure until the pool ends.
                        yield $index => static fn (): PromiseInterface => Utils::task(static fn (): PromiseInterface => $client->sendAsync($message));
                    }
                };
                new Pool($client, $requests(), [
                    'concurrency' => Config::integer('heptapod.crawl.concurrency'),
                    'fulfilled' => static function (ResponseInterface $response, int $index) use (&$results, &$responseLabels, &$pending, &$retryAfter, $targetUrl): void {
                        $responseLabels[$index] = LinkClassificationPolicy::responseLabel(BrowserUrl::isSameSite($pending[$index]['url']->url, $targetUrl), $response->getStatusCode(), $response->getHeaders(), $response->getBody()->read(AutomatedCheckBlock::BODY_PREFIX_BYTES));
                        $retryAfter[$pending[$index]['url']->url] = $response->getHeaderLine('Retry-After');
                        $results[$index] = new FetchResult($response->getStatusCode());
                        $response->getBody()->close();
                    },
                    'rejected' => static function (mixed $reason, int $index) use (&$results): void {
                        if (! $reason instanceof FetchException) {
                            throw $reason instanceof \Throwable ? $reason : new \LogicException('Status request rejected without an exception.');
                        }
                        $results[$index] = new FetchResult(status: $reason->failure->status, failure: $reason->failure);
                    },
                ])->promise()->wait();
                ksort($results);
                foreach ($results as $index => $result) {
                    $context->runControl?->assertActive();
                    $candidate = $pending[$index];
                    $url = $candidate['url'];
                    if ($result->failure?->kind === FetchFailureKind::TooLarge) {
                        $getStatus = $result->status;
                        $result = $this->http->fetch(new FetchRequest($url->url, method: 'HEAD', maxWireBytes: $request->maxWireBytes, maxDecodedBytes: $request->maxDecodedBytes, redirects: RedirectPolicy::Untrusted, siteHost: $request->siteHost, timeoutSeconds: $request->timeoutSeconds, refusalIsFinding: true), $context);
                        if ($getStatus !== null) {
                            $result = new FetchResult($getStatus);
                        }
                        if ($result->status !== null && ! $result->failure instanceof FetchFailure) {
                            $responseLabels[$index] = LinkClassificationPolicy::responseLabel(BrowserUrl::isSameSite($url->url, $targetUrl), $result->status, [], '');
                        }
                    }
                    if ($result->failure?->kind === FetchFailureKind::Timeout && microtime(true) >= $context->deadline->getTimestampMs() / 1000) {
                        $parser->truncated = true;
                        $parser->incomplete(CrawlDiscoveryReason::TimeLimit);

                        continue;
                    }
                    $observer->external($url->url, $result, $candidate['found_on_url'], $url->linkText, $url->resourceType, $responseLabels[$index] ?? null);
                }
                $retryTimeout = self::RETRY_TIMEOUT_FACTOR * Config::integer('heptapod.crawl.request_timeout_seconds');
                // The client sends the configured headers like the crawler; the outbound policy strips them from other origins.
                $this->retryTransient($observer, $parser, new Client($this->http->clientConfig($statusRequest($retryTimeout), $context)), $retryTimeout, $context, $targetUrl, $retryAfter);
                $context->runProgress?->report(min(count($observer->observedPages), $config['max_pages']), $config['max_pages'], 'crawl');
                $pageCapReached = $reason === FinishReason::CrawlLimitReached && $crawler->getCrawlProgress()->urlsPending > 0;
                $timeLimitReached = $timeLimitReached || microtime(true) >= $context->deadline->getTimestampMs() / 1000;
                $rateLimited = array_any($observer->urls, static fn (CrawlFinding $finding): bool => $finding->error_message === AutomatedCheckBlockReason::RateLimited->value);
                $resourceCapReached = $parser->resourceCapReached || $observer->mixedCapReached;
                // A rate-limited URL leaves the run incomplete unless it is ignored; CrawlEvaluation decides that.
                $truncated = $timeLimitReached || $pageCapReached || $parser->truncated || $observer->invalidTruncated || $observer->mixedCapReached || ! in_array($targetUrl, $observer->observedPages, true);
                foreach ([
                    CrawlDiscoveryReason::PageLimit->value => $pageCapReached,
                    CrawlDiscoveryReason::TimeLimit->value => $timeLimitReached,
                    CrawlDiscoveryReason::ResourceLimit->value => $resourceCapReached,
                    CrawlDiscoveryReason::InvalidUrlLimit->value => $observer->invalidTruncated,
                    CrawlDiscoveryReason::RateLimited->value => $rateLimited,
                    CrawlDiscoveryReason::StartPageUnavailable->value => ! in_array($targetUrl, $observer->observedPages, true),
                ] as $cause => $applies) {
                    if ($applies) {
                        $parser->incomplete(CrawlDiscoveryReason::from($cause));
                    }
                }
                $observedUrls = array_values(array_unique([...array_column($observer->urls, 'crawled_url'), ...$observer->observedPages]));
                foreach ($observer->unreadablePages as $unreadable) {
                    $parser->incomplete($unreadable);
                }
                $httpErrorStatuses = array_values(array_unique($parser->httpErrorPages));
                sort($httpErrorStatuses);
                $notes = array_values(array_map(static fn (CrawlDiscoveryReason $reason): CheckRunPresentationPartData => $reason->note(match ($reason) {
                    CrawlDiscoveryReason::HttpErrorPages => ['count' => count($parser->httpErrorPages), 'statuses' => implode(', ', $httpErrorStatuses)],
                    CrawlDiscoveryReason::PageTooLarge => ['count' => count(array_filter($observer->unreadablePages, static fn (CrawlDiscoveryReason $unreadable): bool => $unreadable === CrawlDiscoveryReason::PageTooLarge))],
                    default => [],
                }), $parser->discoveryReasons));
                $depthExcluded = count(array_diff(array_keys($parser->depthExcluded), $observedUrls));
                if ($depthExcluded > 0) {
                    $notes[] = new CheckRunPresentationPartData('crawl.coverage.depth_limit', ['count' => $depthExcluded, 'depth' => $config['max_depth']]);
                }
                $artifact = new CrawlArtifact($targetUrl, CarbonImmutable::now()->toIso8601String(), $config, $observer->urls, $observer->mixed, $this->targetFingerprint($context->url), $truncated, $observedUrls, $observer->observedPages, array_keys($parser->discovered), ! $truncated && $parser->discoveryReasons === [], $pageCapReached, $timeLimitReached, $resourceCapReached, $fingerprint, $observer->notCrawlableReason, $observer->nofollowPages, $notes, LinkClassificationPolicy::VERSION, $observer->startPageFinalUrl, $observer->startPageTooLarge)->redact(array_column($context->crawlerHeaders, 'value'));
                // Hard write limit on the complete encoded payload (including nofollow_pages) before persisting crawl_collections.
                $encoded = json_encode($artifact->privateStorage(), JSON_THROW_ON_ERROR);
                if (strlen($encoded) > CrawlPersistence::MAX_ARTIFACT_BYTES) {
                    throw new CrawlArtifactTooLarge(strlen($encoded), $config['max_pages']);
                }
                DB::transaction(static function () use ($context, $encoded, $artifact): void {
                    // The check's key lock holds off its site's deletion until the cache is stored; the deletion's cascade
                    // then takes it. A collection whose check is already gone is not stored.
                    $check = DB::table('checks')->where('id', $context->checkId)->lock('FOR KEY SHARE')->first(['id']);
                    if ($check !== null) {
                        DB::table('crawl_collections')->updateOrInsert(['site_id' => $context->siteId], ['artifact' => $encoded, 'collected_at' => $artifact->collected_at]);
                    }
                });

                return $artifact;
            });
    }

    /**
     * Retries the transient failures of the main pass (LinkClassificationPolicy::transient()). Each host is one sequential
     * loop: a link is asked again at most twice, at the earliest 2 and then 10 seconds after its last answer, or after its
     * own latest Retry-After when that is longer; a host gets at most RETRIES_PER_HOST retries. Before every retry the run
     * must still be active and the request must be able to end before the crawl deadline. A finding keeps its failure only
     * when every attempt failed. A page that answers only on a retry was never read for links: the crawl is incomplete.
     *
     * @param  array<string, string>  $retryAfter  The Retry-After header of each status check in the main pass.
     */
    private function retryTransient(CrawlObserver $observer, CrawlUrlParser $parser, Client $client, int $timeoutSeconds, CheckContext $context, string $targetUrl, array $retryAfter): void
    {
        // A site that is not crawlable reports no link findings.
        if ($observer->notCrawlableReason instanceof NotCrawlableReason) {
            return;
        }
        $deadline = $context->deadline->getTimestampMs() / 1000;
        $mainPassEnd = $this->now();
        /** @var array<string, array<string, array{findings: list<CrawlFinding>, attempts: int, answeredAt: float, retryAfter: int|null}>> $byHost */
        $byHost = [];
        foreach ($observer->urls as $finding) {
            $url = $finding->crawled_url;
            $wait = $this->retryAfterSeconds($retryAfter[$url] ?? '');
            // A bounded evidence URL ends in a hash fragment and is no longer the requested URL. The start page is
            // never retried: its failure decides the run.
            if ($url === $targetUrl || str_contains($url, '#') || ! LinkClassificationPolicy::transient($finding->status_code, $finding->error_message, $wait)) {
                continue;
            }
            $byHost[(string) Uri::new($url)->getAuthority()][$url] ??= ['findings' => [], 'attempts' => 1, 'answeredAt' => $mainPassEnd, 'retryAfter' => $wait];
            $byHost[(string) Uri::new($url)->getAuthority()][$url]['findings'][] = $finding;
        }
        $recoveredPage = false;
        foreach ($byHost as $links) {
            for ($retries = 0; $links !== [] && $retries < self::RETRIES_PER_HOST; $retries++) {
                $due = array_map(static fn (array $link): float => $link['answeredAt'] + max(self::RETRY_DELAYS_SECONDS[$link['attempts'] - 1], $link['retryAfter'] ?? 0), $links);
                asort($due);
                $url = array_key_first($due);
                // The earliest link cannot end in time, so no other link of this host can.
                if ($deadline < $due[$url] + $timeoutSeconds) {
                    break;
                }
                $this->waitFor($due[$url] - $this->now(), $context);
                $context->runControl?->assertActive();
                if ($this->now() + $timeoutSeconds > $deadline) {
                    break;
                }
                $link = $links[$url];
                $internal = $link['findings'][0]->internal;
                $header = '';
                $failure = null;
                try {
                    $response = $client->send(new Request('GET', $url));
                    $status = $response->getStatusCode();
                    $label = LinkClassificationPolicy::responseLabel($internal, $status, $response->getHeaders(), $response->getBody()->read(AutomatedCheckBlock::BODY_PREFIX_BYTES));
                    $header = $response->getHeaderLine('Retry-After');
                    $response->getBody()->close();
                } catch (FetchException $exception) {
                    $failure = $exception->failure;
                    $status = $failure->status;
                    $label = $failure->kind === FetchFailureKind::HttpStatus
                        ? LinkClassificationPolicy::responseLabel($internal, $status ?? throw new \LogicException('Status failure without a status.', $exception->getCode(), $exception), [], '')
                        : LinkClassificationPolicy::failureLabel($failure);
                }
                if (LinkClassificationPolicy::conclusiveRetry($status, $label, $internal, $failure)) {
                    foreach ($link['findings'] as $finding) {
                        $finding->status_code = $status;
                        $finding->error_message = $label;
                    }
                    if (isset($observer->crawledPages[$url])) {
                        // A page that answers only now was never read: the links on it were not checked.
                        $recoveredPage = $recoveredPage || ! LinkClassificationPolicy::broken($status, $label, $internal);
                        // A missing page is a finding, not lost coverage, as in the main pass.
                        if (in_array($status, [404, 410], true)) {
                            $parser->pageMissing($url);
                        }
                    }
                }
                // Otherwise the main-pass observation stays. Either way, a transient answer may be asked again.
                $link = [...$link, 'attempts' => $link['attempts'] + 1, 'answeredAt' => $this->now(), 'retryAfter' => $this->retryAfterSeconds($header)];
                if ($failure?->kind === FetchFailureKind::TooLarge || $link['attempts'] > count(self::RETRY_DELAYS_SECONDS) || ! LinkClassificationPolicy::transient($status, $label, $link['retryAfter'])) {
                    unset($links[$url]);
                } else {
                    $links[$url] = $link;
                }
            }
        }
        if ($recoveredPage) {
            $parser->truncated = true;
            $parser->incomplete(CrawlDiscoveryReason::RequestFailed);
        }
    }

    private function now(): float
    {
        return CarbonImmutable::now()->getTimestampMs() / 1000;
    }

    /** Waits in 1-second slices that check whether the run is still active. */
    private function waitFor(float $seconds, CheckContext $context): void
    {
        for ($remaining = $seconds; $remaining > 0; $remaining--) {
            $context->runControl?->assertActive();
            Sleep::for((int) ceil(min($remaining, 1) * 1000))->milliseconds();
        }
    }

    /** Retry-After is delay seconds or an HTTP date in the IMF format (`Sun, 06 Nov 1994 08:49:37 GMT`); anything else is no hint. */
    private function retryAfterSeconds(string $value): ?int
    {
        $value = trim($value);
        if (preg_match('/^\d+$/D', $value) === 1) {
            return (int) $value;
        }
        if (preg_match('/^(Mon|Tue|Wed|Thu|Fri|Sat|Sun), \d{2} (Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec) \d{4} \d{2}:\d{2}:\d{2} GMT$/D', $value) !== 1) {
            return null;
        }
        $at = \DateTimeImmutable::createFromFormat('!D, d M Y H:i:s \\G\\M\\T', $value, new \DateTimeZone('UTC'));
        // Formatting it back rejects impossible dates and weekdays the parser tolerated.
        if ($at === false || $at->format('D, d M Y H:i:s \\G\\M\\T') !== $value) {
            return null;
        }

        return max(0, (int) ceil($at->getTimestamp() - $this->now()));
    }

    /**
     * Root fetch failure precedes interruption, robots, explicit exclusion and unexplained emptiness.
     *
     * @return bool Whether the collection reached its time limit.
     */
    private function rootOutcome(CrawlObserver $observer, Crawler $crawler, FinishReason $reason, string $targetUrl, CheckContext $context): bool
    {
        if ($observer->rootFailure instanceof FetchException) {
            throw new CrawlTargetUnavailable($observer->rootFailure);
        }
        $timeLimitReached = $reason === FinishReason::TimeLimitReached || CarbonImmutable::now()->greaterThanOrEqualTo($context->deadline) || microtime(true) >= $context->deadline->getTimestampMs() / 1000;
        if ($reason === FinishReason::Interrupted && ! $timeLimitReached) {
            throw new \RuntimeException('Crawl was interrupted.');
        }
        $nothingObserved = $observer->urls === [] && $observer->observedPages === [];
        if ($nothingObserved && ! $observer->notCrawlableReason instanceof NotCrawlableReason && $crawler->mustRespectRobots() && ! ($crawler->getRobotsTxt() ?? throw new \LogicException('Missing crawl robots policy.'))->allows($targetUrl, $crawler->getUserAgent())) {
            $observer->notCrawlableReason = NotCrawlableReason::RobotsDisallowed;
        }
        // Robots is reported first: removing the exclusion would not unblock a root that robots.txt also disallows.
        if ($nothingObserved && ! $observer->notCrawlableReason instanceof NotCrawlableReason && ! $crawler->matchesAlwaysCrawl($targetUrl) && $crawler->matchesNeverCrawl($targetUrl)) {
            $observer->notCrawlableReason = NotCrawlableReason::StartUrlExcluded;
        }
        if (! $timeLimitReached && ! $observer->notCrawlableReason instanceof NotCrawlableReason && ($nothingObserved || (isset($observer->urls[0]) && $observer->urls[0]->status_code === null && $observer->urls[0]->error_message !== 'private_target' && $observer->urls[0]->crawled_url === $targetUrl))) {
            throw new \RuntimeException('Crawl target could not be collected.');
        }

        return $timeLimitReached;
    }

    private function fresh(CrawlArtifact $artifact, CheckContext $context, string $fingerprint): bool
    {
        // Recollect cached informational outcomes that the former root policy misclassified, and collections labeled under an
        // older classification policy: their findings are older than the upgrade that may have scheduled this run.
        return $artifact->classification_policy_version === LinkClassificationPolicy::VERSION
            && $artifact->not_crawlable_reason !== NotCrawlableReason::NoIndex
            && ($artifact->not_crawlable_reason !== NotCrawlableReason::AuthenticationRequired || $context->crawlerHeaders === [])
            && $artifact->config_fingerprint !== null && hash_equals($artifact->config_fingerprint, $fingerprint) && hash_equals($artifact->target_fingerprint, $this->targetFingerprint($context->url)) && CarbonImmutable::parse($artifact->collected_at)->addSeconds(Config::integer('heptapod.crawl.interval_seconds'))->gt($context->startedAt);
    }

    private function targetFingerprint(#[\SensitiveParameter] string $url): string
    {
        return hash_hmac('sha256', new Url($url)->toAsciiString(), Crypt::getKey());
    }
}
