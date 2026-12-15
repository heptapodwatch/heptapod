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
use Heptapod\Addons\Sitemap\SitemapSnapshot;
use Heptapod\Contracts\AddonEvent;
use Heptapod\Contracts\CheckContext;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckOutcome;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\Findings\FindingsCoverage;
use Heptapod\Contracts\RunResult;
use Heptapod\Models\Check;
use Heptapod\Testing\ClaimedRun;
use Tests\Support\Recording\RecordableRun;
use Tests\Support\Recording\RecordedRun;
use Tests\Support\Recording\ResultRecorder;
use Tests\Support\Recording\Staging\CrawlStaging;
use Tests\Support\Recording\Staging\SitemapStaging;

/** Finishes the run of the claim an uptime check holds as the engine does: one response with $status, accepted by the recorder. */
function finishUptimeClaim(Check $check, int $status = 200): RecordedRun
{
    $context = ClaimedRun::begin($check, CarbonImmutable::now('UTC'));

    return app(ResultRecorder::class)->record(new RecordableRun($check->id, $context->claimToken, $context->startedAt, CarbonImmutable::now('UTC'),
        ReviewOutcomes::uptime($context, 0.2, $status)));
}

/**
 * One complete crawl as the engine reports it: the start page links to each of $links (url => [status, label, extra
 * finding fields]; a null status did not answer) and, for Mixed content, embeds each of $mixed over HTTP. Ignored links
 * leave every count, and a broken link the accepted baseline does not hold yet is a new finding. $evidence overrides
 * CrawlEvidence fields the engine sets for limits and notes.
 *
 * @param  array<string, array{0: int|null, 1?: string|null, 2?: array<string, mixed>}>  $links
 * @param  list<string>  $mixed
 * @param  array<string, mixed>  $evidence
 */
function crawlOutcome(CheckContext $context, array $links = [], array $mixed = [], CheckKey $type = CheckKey::BrokenLinks, array $evidence = []): CheckOutcome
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
            'internal' => $internal, 'current_error_message' => null, ...$answer[2] ?? []];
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
    app(CrawlStaging::class)->stage($context, 'artifact', [[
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
        new CrawlEvidence(...[
            'finding_ids' => array_slice($ids, 0, 10), 'truncated' => count($ids) > 10, 'unchecked_count' => $unchecked, 'discovery_complete' => true,
            'crawl_truncated' => false, 'page_cap' => $maxPages, 'observed_pages' => 1, 'observed_urls' => count($observed), 'discovered_urls' => count($observed),
            'not_verifiable_count' => $notVerifiable, ...$evidence,
        ]), $events);
}

/**
 * One sitemap run as the engine records it: sitemap.xml lists $listed URLs; each of $issues (url => status) answered with
 * that HTTP error, $rawIssues are further issue rows as the engine words them (XML problems, timeouts, long locations),
 * each of $notVerifiable (url => [reason, status]) refused the automated check, $unchecked were not reached this run and
 * $carried (url => status) are open findings of earlier runs it did not recheck. $snapshot overrides SitemapSnapshot
 * fields (notes, time_limit, reading_limit, sitemaps); a comparison_limit note withholds the comparison.
 *
 * @param  array<string, int>  $issues
 * @param  array<string, array{0: string, 1: int|null}>  $notVerifiable
 * @param  list<string>  $unchecked
 * @param  list<array<string, int|string>>  $rawIssues
 * @param  array<string, int>  $carried
 * @param  array<string, mixed>  $snapshot
 * @param  array{0: string, 1: array<string, int|string>}|null  $summary
 */
function sitemapOutcome(CheckContext $context, array $issues = [], array $notVerifiable = [], array $unchecked = [], int $listed = 1, array $rawIssues = [],
    array $carried = [], array $snapshot = [], ?array $summary = null): CheckOutcome
{
    $url = rtrim($context->url, '/').'/sitemap.xml';
    $unreachable = static fn (array $statuses): array => array_map(static fn (string $page, int $status): array => ['url' => $page, 'type' => 'sitemap.issue.unreachable',
        'kind' => 'http_status', 'status' => $status], array_keys($statuses), $statuses);
    $issueRows = [...$rawIssues, ...$unreachable($issues)];
    $refused = array_map(static fn (string $page, array $answer): array => ['url' => $page, 'reason' => $answer[0], 'status' => $answer[1]], array_keys($notVerifiable), $notVerifiable);
    $total = count($issueRows);
    $sitemap = new SitemapSnapshot(...[
        'checkUrl' => $url, 'totalIssuesCount' => $total, 'totalUrlCount' => $listed, 'hasIssues' => $total > 0, 'issues' => $issueRows, 'sitemapIndexes' => [],
        'sitemaps' => [['url' => $url, 'urlCount' => $listed, 'checkedReachabilityOfAllUrls' => $unchecked === [], 'issuesCount' => $total, 'issues' => $issueRows]],
        'issue_counts' => SitemapIssueCounts::fromIssues($issueRows), 'not_verifiable' => $refused, 'carried_count' => count($carried), ...$snapshot,
    ]);
    $comparisonIssues = in_array('sitemap.note.comparison_limit', $sitemap->notes, true) ? null : [...$issueRows, ...$unreachable($carried)];
    $coverage = new FindingsCoverage(true, $unchecked !== [], false, false, false, $comparisonIssues === null, true, true, true, false,
        ['documents' => 1, 'discovered_urls' => $listed, 'reachability_checked' => $listed - count($unchecked), 'not_verifiable' => count($refused), 'unchecked' => count($unchecked)]);
    app(SitemapStaging::class)->stage($context, 'snapshot', [[...$sitemap->toArray(), 'comparisonIssues' => $comparisonIssues, 'rotation_next' => 0,
        'unchecked' => $unchecked, 'findings_coverage' => $coverage->toArray(), 'comparison_key' => hash('sha256', $url)]]);
    $failed = ($comparisonIssues ?? $issueRows) !== [];
    [$key, $params] = $summary ?? ($failed && $issueRows === [] ? ['sitemap.summary.retained_issues', []] : SitemapIssueSummary::forSnapshot($sitemap));

    return new CheckOutcome($failed ? RunResult::Failed : RunResult::Succeeded, $key, $params, new SitemapMetrics($total, $total - count($rawIssues), $total > 0),
        evidence: $sitemap->bounded());
}
