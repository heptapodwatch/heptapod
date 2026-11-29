<?php

declare(strict_types=1);

namespace Heptapod\Addons\Crawl;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\CheckContext;
use Heptapod\Contracts\RunCancelled;
use Illuminate\Support\Sleep;
use League\Uri\Uri;
use Psr\Http\Message\ResponseInterface;
use Spatie\Crawler\Throttlers\Throttle;

/**
 * Per-host pacing of one crawl, shared by the page crawler, the status checks and the retries: a Retry-After cools the
 * whole host down, and retries per host are budgeted. As the crawler's throttle it holds back same-site pages too.
 */
final class CrawlHostPacing implements Throttle
{
    /** A longer Retry-After is not waited for: the URL is not asked again, and its host cools down this long. */
    public const int MAX_RETRY_AFTER_SECONDS = 60;

    /** Retries per host and crawl, so a slow host with many links cannot use up the crawl's run time. */
    public const int RETRIES_PER_HOST = 10;

    private const int WAIT_SLICE_MILLISECONDS = 1000;

    /** @var array<string, float> Host => time from which it may be asked again. */
    private array $coolUntil = [];

    /** @var array<string, int> URL => Retry-After seconds of its latest response. */
    private array $retryAfter = [];

    /** @var array<string, int> */
    private array $retriesUsed = [];

    private readonly float $start;

    private float $waited = 0.0;

    public function __construct(private readonly string $siteUrl, private readonly CheckContext $context)
    {
        $this->start = CarbonImmutable::now()->getTimestampMs() / 1000;
    }

    /** The app clock, never behind the time this crawl has waited. */
    public function now(): float
    {
        return max(CarbonImmutable::now()->getTimestampMs() / 1000, $this->start + $this->waited);
    }

    public function deadline(): float
    {
        return $this->context->deadline->getTimestampMs() / 1000;
    }

    /**
     * Records the answer to a request for $url. A valid Retry-After on a 429 or 503 cools down the requested host and the
     * host that answered after redirects, for at most MAX_RETRY_AFTER_SECONDS; the latest answer of a URL decides.
     */
    public function observe(string $url, ResponseInterface $response): void
    {
        $seconds = in_array($response->getStatusCode(), [429, 503], true) ? $this->retryAfterSeconds($response->getHeaderLine('Retry-After')) : null;
        if ($seconds === null) {
            unset($this->retryAfter[$url]);

            return;
        }
        $this->retryAfter[$url] = $seconds;
        $until = $this->now() + min($seconds, self::MAX_RETRY_AFTER_SECONDS);
        foreach ([$url, array_last($response->getHeader('X-Guzzle-Redirect-History')) ?? $url] as $asked) {
            $host = $this->host($asked);
            $this->coolUntil[$host] = max($this->coolUntil[$host] ?? 0.0, $until);
        }
    }

    /** The latest answer named a wait we accept (a rate limit is retried only then). */
    public function waitNamed(string $url): bool
    {
        return isset($this->retryAfter[$url]);
    }

    /** False when the latest answer asked for a longer wait than we accept: the URL is not asked again. */
    public function mayRetry(string $url): bool
    {
        return ($this->retryAfter[$url] ?? 0) <= self::MAX_RETRY_AFTER_SECONDS;
    }

    public function cooling(string $url): bool
    {
        return ($this->coolUntil[$this->host($url)] ?? 0.0) > $this->now();
    }

    public function coolUntil(string $url): float
    {
        return $this->coolUntil[$this->host($url)] ?? 0.0;
    }

    public function retryLeft(string $url): bool
    {
        return ($this->retriesUsed[$this->host($url)] ?? 0) < self::RETRIES_PER_HOST;
    }

    public function spendRetry(string $url): void
    {
        $host = $this->host($url);
        $this->retriesUsed[$host] = ($this->retriesUsed[$host] ?? 0) + 1;
    }

    /**
     * Waits until $at, never past the crawl deadline, in short slices that check for cancellation.
     *
     * @throws RunCancelled
     */
    public function waitUntil(float $at): void
    {
        $remaining = min($at, $this->deadline()) - $this->now();
        while ($remaining > 0) {
            $this->context->runControl?->assertActive();
            $slice = min($remaining, self::WAIT_SLICE_MILLISECONDS / 1000);
            Sleep::for((int) ceil($slice * 1000))->milliseconds();
            $this->waited += $slice;
            $remaining -= $slice;
        }
        $this->context->runControl?->assertActive();
    }

    /** Spatie calls this after every page response: no next page while the site's host cools down. */
    public function sleep(): void
    {
        $until = 0.0;
        foreach ($this->coolUntil as $host => $at) {
            if (BrowserUrl::isSameSite('http://'.$host.'/', $this->siteUrl) || BrowserUrl::isSameSite('https://'.$host.'/', $this->siteUrl)) {
                $until = max($until, $at);
            }
        }
        $this->waitUntil($until);
    }

    public function recordResponseTime(float $seconds): void {}

    /** Retry-After is delay seconds or an HTTP date (RFC 9110); anything else is no hint. */
    private function retryAfterSeconds(string $value): ?int
    {
        $value = trim($value);
        if ($value !== '' && ctype_digit($value)) {
            return (int) $value;
        }
        $at = $value === '' ? false : strtotime($value);

        return $at === false ? null : max(0, (int) ceil($at - $this->now()));
    }

    private function host(string $url): string
    {
        $uri = Uri::new($url);

        return ($uri->getHost() ?? '').':'.($uri->getPort() ?? ($uri->getScheme() === 'https' ? 443 : 80));
    }
}
