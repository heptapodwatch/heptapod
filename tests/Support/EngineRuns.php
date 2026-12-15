<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Database\Seeders\Support\ReviewOutcomes;
use Heptapod\Addons\Crawl\BrowserUrl;
use Heptapod\Addons\Crawl\CrawlEvidence;
use Heptapod\Addons\Crawl\CrawlMetrics;
use Heptapod\Addons\Crawl\CrawlPersistence;
use Heptapod\Addons\Crawl\CrawlWhitelist;
use Heptapod\Addons\Crawl\LinkClassificationPolicy;
use Heptapod\Addons\Crawl\MixedContentFinding;
use Heptapod\Addons\Sitemap\SitemapIssueCounts;
use Heptapod\Addons\Sitemap\SitemapIssueSummary;
use Heptapod\Addons\Sitemap\SitemapMetrics;
use Heptapod\Addons\Sitemap\SitemapPersistence;
use Heptapod\Addons\Sitemap\SitemapSnapshot;
use Heptapod\Checks\Recording\RecordableRun;
use Heptapod\Checks\Recording\RecordedRun;
use Heptapod\Checks\Recording\ResultRecorder;
use Heptapod\Contracts\AddonEvent;
use Heptapod\Contracts\CheckContext;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckOutcome;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\Findings\FindingsCoverage;
use Heptapod\Contracts\RunResult;
use Heptapod\Models\Check;
use Heptapod\Testing\ClaimedRun;

/** Finishes the run of the claim an uptime check holds as the engine does: one response with $status, accepted by the recorder. */
function finishUptimeClaim(Check $check, int $status = 200): RecordedRun
{
    $context = ClaimedRun::begin($check, CarbonImmutable::now('UTC'));

    return app(ResultRecorder::class)->record(new RecordableRun($check->id, $context->claimToken, $context->startedAt, CarbonImmutable::now('UTC'),
        ReviewOutcomes::uptime($context, 0.2, $status)));
}

/**
 * One complete crawl as the engine reports it: the start page links to each of $links (url => [status, label]; a null
 * status did not answer) and, for Mixed content, embeds each of $mixed over HTTP. Ignored links leave every count, and a
 * broken link the accepted baseline does not hold yet is a new finding.
 *
 * @param  array<string, array{0: int|null, 1?: string}>  $links
 * @param  list<string>  $mixed
 */
function crawlOutcome(CheckContext $context, array $links = [], array $mixed = [], CheckKey $type = CheckKey::BrokenLinks): CheckOutcome
{
    $isMixed = $type === CheckKey::MixedContent;
    $root = $context->url;
    // Both checks share one crawl, collected with the Broken links settings.
    $settings = array_replace(app(CheckRegistry::class)->get(CheckKey::BrokenLinks)->definition()->configSchema->defaults(), $isMixed ? [] : $context->config);
    /** @var list<string> $ignored */
    $ignored = $settings['whitelisted_urls'] ?? [];
    $whitelist = new CrawlWhitelist($ignored);
    $host = parse_url($root, PHP_URL_HOST);
    $urls = [];
    foreach ($links as $url => $answer) {
        $internal = parse_url($url, PHP_URL_HOST) === $host;
        $urls[] = ['crawled_url' => $url, 'relative_crawled_url' => $internal ? (string) parse_url($url, PHP_URL_PATH) : $url, 'status_code' => $answer[0],
            'found_on_url' => $root, 'relative_found_on_url' => '/', 'link_text' => basename($url), 'type' => 'link', 'error_message' => $answer[1] ?? null,
            'internal' => $internal, 'current_error_message' => null];
    }
    $reported = array_values(array_filter($urls, static fn (array $url): bool => ! $whitelist->matches(BrowserUrl::comparableRedacted($url['crawled_url']))));
    $broken = array_values(array_filter($reported, static fn (array $url): bool => LinkClassificationPolicy::broken($url['status_code'], $url['error_message'], $url['internal'])
        && ($url['internal'] || ($settings['check_include_external_links'] ?? false) === true)));
    $brokenInternal = count(array_filter($broken, static fn (array $url): bool => $url['internal']));
    $unchecked = count(array_filter($reported, static fn (array $url): bool => LinkClassificationPolicy::unchecked($url['error_message'])));
    $notVerifiable = count(array_filter($reported, static fn (array $url): bool => LinkClassificationPolicy::notVerifiable($url['error_message'], $url['internal'])));
    $mixedRows = array_map(static fn (string $url): array => ['element_name' => 'img', 'mixed_content_url' => $url, 'found_on_url' => $root, 'source_url' => $root], $mixed);
    $ids = $isMixed
        ? array_map(static fn (string $url): string => new MixedContentFinding('img', $url, $root, $root)->identity(), $mixed)
        : array_map(static fn (array $url): string => hash('sha256', $url['crawled_url']), $broken);
    $ids = array_values(array_unique($ids));
    sort($ids);
    $previous = app(CrawlPersistence::class)->baseline($context->checkId);
    $new = $previous === null ? [] : array_values(array_diff($ids, $previous['finding_ids']));
    $event = $isMixed ? 'mixed_content.new_finding' : 'broken_links.new_broken_found';
    $events = $new === [] ? [] : [new AddonEvent($event, $event.':'.$context->checkId.':'.$previous['run_id'].':'.hash('sha256', implode('|', $ids)), 1,
        ['count' => count($new), 'finding_ids' => array_slice($new, 0, 10), 'truncated' => count($new) > 10], presentationParams: $isMixed ? null : ['count' => count($new)])];
    $observed = [$root, ...array_keys($links)];
    $maxPages = is_int($settings['max_pages'] ?? null) ? $settings['max_pages'] : 2000;
    app(CrawlPersistence::class)->stage($context, 'artifact', [[
        'site_url' => $root, 'target_fingerprint' => hash('sha256', $root), 'config_fingerprint' => hash('sha256', json_encode($settings, JSON_THROW_ON_ERROR)),
        'classification_policy_version' => LinkClassificationPolicy::VERSION, 'collected_at' => $context->startedAt->toIso8601String(),
        'settings' => $settings, 'truncated' => false, 'observed_urls' => $observed, 'observed_pages' => [$root], 'discovered_urls' => $observed,
        'discovery_complete' => true, 'evaluated_finding_ids' => $ids, 'notes' => [], 'urls' => $urls, 'mixed_content' => $mixedRows,
    ]]);
    $result = match (true) {
        $isMixed => $mixed === [] ? RunResult::Succeeded : RunResult::Failed,
        $brokenInternal > 0 => RunResult::Failed,
        $broken !== [] || $unchecked > 0 => RunResult::Warning,
        default => RunResult::Succeeded,
    };
    $internal = count(array_filter($urls, static fn (array $url): bool => $url['internal']));

    return new CheckOutcome($result, ($isMixed ? 'mixed_content.' : 'broken_links.').$result->value, [],
        new CrawlMetrics(count($urls), $internal, count($urls) - $internal, $brokenInternal, count($broken) - $brokenInternal, count($mixed)),
        new CrawlEvidence(array_slice($ids, 0, 10), count($ids) > 10, $unchecked, true, false, $maxPages, 1, count($observed), count($observed),
            not_verifiable_count: $notVerifiable), $events);
}

/**
 * One sitemap run as the engine records it: sitemap.xml lists $listed URLs; each of $issues (url => status) answered with
 * that HTTP error, each of $notVerifiable (url => [reason, status]) refused the automated check, and $unchecked were not
 * reached this run. An XML problem of sitemap.xml itself is an issue of type sitemap.issue.invalid.
 *
 * @param  array<string, int>  $issues
 * @param  array<string, array{0: string, 1: int|null}>  $notVerifiable
 * @param  list<string>  $unchecked
 * @param  list<array<string, int|string>>  $xmlIssues
 */
function sitemapOutcome(CheckContext $context, array $issues = [], array $notVerifiable = [], array $unchecked = [], int $listed = 1, array $xmlIssues = []): CheckOutcome
{
    $url = rtrim($context->url, '/').'/sitemap.xml';
    $issueRows = [...$xmlIssues, ...array_map(static fn (string $page, int $status): array => ['url' => $page, 'type' => 'sitemap.issue.unreachable', 'kind' => 'http_status', 'status' => $status],
        array_keys($issues), $issues)];
    $refused = array_map(static fn (string $page, array $answer): array => ['url' => $page, 'reason' => $answer[0], 'status' => $answer[1]], array_keys($notVerifiable), $notVerifiable);
    $total = count($issueRows);
    $snapshot = new SitemapSnapshot($url, $total, $listed, $total > 0, $issueRows, [], [['url' => $url, 'urlCount' => $listed, 'checkedReachabilityOfAllUrls' => $unchecked === [],
        'issuesCount' => $total, 'issues' => $issueRows]], issue_counts: SitemapIssueCounts::fromIssues($issueRows), not_verifiable: $refused);
    $coverage = new FindingsCoverage(true, $unchecked !== [], false, false, false, false, true, true, true, false,
        ['documents' => 1, 'discovered_urls' => $listed, 'reachability_checked' => $listed - count($unchecked), 'not_verifiable' => count($refused), 'unchecked' => count($unchecked)]);
    app(SitemapPersistence::class)->stage($context, 'snapshot', [[...$snapshot->toArray(), 'comparisonIssues' => $issueRows, 'rotation_next' => 0, 'unchecked' => $unchecked,
        'findings_coverage' => $coverage->toArray(), 'comparison_key' => hash('sha256', $url)]]);
    [$summary, $params] = SitemapIssueSummary::forSnapshot($snapshot);

    return new CheckOutcome($total > 0 ? RunResult::Failed : RunResult::Succeeded, $summary, $params, new SitemapMetrics($total, $total - count($xmlIssues), $total > 0),
        evidence: $snapshot->bounded());
}
