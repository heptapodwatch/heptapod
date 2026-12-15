<?php

declare(strict_types=1);

namespace Database\Seeders\Support;

use Carbon\CarbonImmutable;
use Heptapod\Addons\ApplicationHealth\ApplicationHealthComponent;
use Heptapod\Addons\ApplicationHealth\ApplicationHealthEvidence;
use Heptapod\Addons\ApplicationHealth\ApplicationHealthMetrics;
use Heptapod\Addons\ApplicationHealth\ApplicationHealthPersistence;
use Heptapod\Addons\ApplicationHealth\SecurityAdvisoryData;
use Heptapod\Addons\CertificateHealth\CertificateMetrics;
use Heptapod\Addons\CertificateHealth\CertificateSnapshot;
use Heptapod\Addons\Crawl\CrawlEvidence;
use Heptapod\Addons\Crawl\CrawlMetrics;
use Heptapod\Addons\Crawl\LinkClassificationPolicy;
use Heptapod\Addons\Cron\CronCheck;
use Heptapod\Addons\Cron\CronMetrics;
use Heptapod\Addons\Dns\DnsCheck;
use Heptapod\Addons\Dns\DnsMetrics;
use Heptapod\Addons\Dns\DnsPersistence;
use Heptapod\Addons\Dns\DnsRecordKey;
use Heptapod\Addons\Dns\DnsSnapshot;
use Heptapod\Addons\Domain\DomainMetrics;
use Heptapod\Addons\Domain\DomainSnapshot;
use Heptapod\Addons\Lighthouse\LighthouseEvidence;
use Heptapod\Addons\Lighthouse\LighthouseMetrics;
use Heptapod\Addons\Lighthouse\LighthousePersistence;
use Heptapod\Addons\Performance\PerformanceMetrics;
use Heptapod\Addons\Sitemap\SitemapMetrics;
use Heptapod\Addons\Sitemap\SitemapSnapshot;
use Heptapod\Addons\Uptime\UptimeEvidence;
use Heptapod\Addons\Uptime\UptimeMetrics;
use Heptapod\Addons\Uptime\UptimeSummary;
use Heptapod\Contracts\AddonEvent;
use Heptapod\Contracts\AvailabilityFailure;
use Heptapod\Contracts\CheckContext;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckOutcome;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\CheckResult;
use Heptapod\Contracts\CheckRunPresentationData;
use Heptapod\Contracts\Findings\FindingsCoverage;
use Heptapod\Contracts\NoResultReason;
use Heptapod\Contracts\RunResult;
use Heptapod\Contracts\SuppressionComponent;
use Heptapod\Contracts\SuppressionSubject;
use Heptapod\Models\Check;
use Tests\Support\Recording\Staging\RunStaging;

/**
 * Synthetic results for the review fixtures, shaped as the engine records them: each builder stages the addon datasets
 * its check page reads for the claimed run, then returns the outcome the recorder accepts with them.
 */
final class ReviewOutcomes
{
    private const array CurlKeys = ['namelookup_time', 'connect_time', 'appconnect_time', 'starttransfer_time', 'pretransfer_time', 'redirect_time', 'total_time', 'header_size', 'size_download', 'speed_download'];

    public static function uptime(CheckContext $context, float $seconds, int $status = 200): CheckOutcome
    {
        $metrics = new UptimeMetrics(null, null, null, null, null, $seconds, [...array_fill_keys(self::CurlKeys, null), 'total_time' => $seconds],
            $context->startedAt->toIso8601String());
        if ($status < 400) {
            return new CheckOutcome(RunResult::Succeeded, 'uptime.succeeded', [], $metrics, new UptimeEvidence($status, [], null, 30, $context->url));
        }
        $summary = UptimeSummary::present('causes.http', ['status' => $status]);

        return new CheckOutcome(RunResult::Failed, $summary->key, $summary->params, $metrics,
            new UptimeEvidence($status, ['status'], null, 30, $context->url), availabilityFailure: AvailabilityFailure::fromStatus($status));
    }

    /** The performance evaluation of the uptime responses before it: their average, within every threshold. */
    public static function performance(float $averageMs, int $samples = 1): CheckOutcome
    {
        return new CheckOutcome(RunResult::Succeeded, 'performance.succeeded', ['average' => round($averageMs, 2)],
            new PerformanceMetrics($averageMs, null, null, $samples, 0, consecutive_good_samples: 1));
    }

    /** A trusted certificate for $host that expires at $expiresAt; the check warns 14 days before. */
    public static function certificate(CheckContext $context, string $host, CarbonImmutable $expiresAt): CheckOutcome
    {
        $fingerprint = hash('sha256', $host.'|'.$expiresAt->toIso8601String());
        $snapshot = new CertificateSnapshot([
            'fingerprint' => $fingerprint, 'issuer' => $host, 'issuer_organization' => null, 'domain' => $host, 'additional_domains' => [],
            'valid_from' => $expiresAt->subDays(90)->toIso8601String(), 'valid_until' => $expiresAt->toIso8601String(),
            'signature_algorithm' => 'RSA-SHA256', 'is_valid' => true,
        ], [['type' => 'native_verification', 'passed' => true, 'label' => 'certificate_health.check.native_verification']], [$host]);
        self::stage($context, 'snapshot', [$snapshot->toArray()]);
        $days = (int) $context->startedAt->diffInDays($expiresAt);
        [$result, $summary, $params] = $days <= 14
            ? [RunResult::Warning, 'causes.certificate_expiry', ['days' => $days, 'presentation' => 'direct']]
            : [RunResult::Succeeded, 'certificate_health.valid', []];

        return new CheckOutcome($result, $summary, $params, new CertificateMetrics($host, $fingerprint, true), $snapshot);
    }

    /** An active registration of $domain in RDAP that expires at $expiresAt; the check warns 30 days before. */
    public static function domain(CheckContext $context, string $domain, CarbonImmutable $expiresAt): CheckOutcome
    {
        $expires = $expiresAt->utc()->toIso8601String();
        $snapshot = new DomainSnapshot($domain, null, $expires, null, null, null, $context->startedAt->toIso8601String(), [], ['active' => true],
            ['objectClassName' => 'domain', 'ldhName' => $domain, 'status' => ['active'], 'events' => [['eventAction' => 'expiration', 'eventDate' => $expires]]],
            'exact', 'rdap', 'https://rdap.example/', null);
        self::stage($context, 'snapshot', [$snapshot->toArray()]);
        [$result, $summary] = $expiresAt->lte($context->startedAt->addDays(30)) ? [RunResult::Warning, 'domain.expires_soon'] : [RunResult::Succeeded, 'domain.valid'];

        return new CheckOutcome($result, $summary, [], new DomainMetrics($expires, null), $snapshot);
    }

    /**
     * $host's answers from its authoritative nameservers, compared with the accepted baseline as the engine compares them:
     * an expected type without records fails (as do disagreeing nameservers when the check compares them), a record change
     * warns and opens one change event per warning episode.
     *
     * @param  list<array<string, int|string>>  $records
     * @param  list<string>  $nameservers
     */
    public static function dns(CheckContext $context, string $host, array $records, array $nameservers, bool $nameserversOutOfSync = false): CheckOutcome
    {
        $config = [...app(CheckRegistry::class)->get(CheckKey::Dns)->definition()->configSchema->defaults(), ...$context->config];
        /** @var list<string> $ignored */
        $ignored = $config['ignored_record_types'];
        $types = array_values(array_diff(DnsCheck::Types, $ignored));
        $state = app(DnsPersistence::class)->baselineState($context->checkId);
        $issues = $nameserversOutOfSync && $config['check_nameservers_in_sync'] === true ? [['type' => 'dns.issue.nameservers_out_of_sync', 'host' => $host, 'record_type' => null]] : [];
        $groups = [];
        $expected = [];
        $observed = [];
        foreach ($types as $type) {
            $answer = array_values(array_filter($records, static fn (array $record): bool => $record['type'] === $type));
            $key = DnsRecordKey::of($host, $type);
            $groups[$key] = DnsSnapshot::normalize($answer);
            $observed = [...$observed, ...$answer];
            if ($answer !== [] || in_array($key, $state['baseline']['expected'] ?? [], true)) {
                $expected[] = $key;
                if ($answer === []) {
                    $issues[] = ['type' => 'dns.issue.records_missing', 'host' => $host, 'record_type' => $type];
                }
            }
        }
        if (array_filter($records, static fn (array $record): bool => in_array($record['type'], ['A', 'AAAA', 'CNAME'], true)) === []) {
            $issues[] = ['type' => 'dns.issue.resolves_to_nothing', 'host' => $host, 'record_type' => null];
        }
        ksort($groups);
        sort($expected);
        $snapshot = new DnsSnapshot($observed, array_fill_keys($types, []), $groups, $issues, $nameservers);
        self::stage($context, 'snapshot', [[...$snapshot->toArray(), 'expected' => $expected, 'baseline_generation' => $state['generation'],
            'auto_accept_changes' => $config['accept_changes_automatically'] === true]]);
        $changes = $state['baseline'] === null ? [] : $snapshot->changes($state['baseline']['snapshot']['normalized_records']);
        $headlineChanges = array_diff_key($changes, array_flip(array_filter(array_column($issues, 'record_type'))));
        $events = $changes !== [] && $state['warning_episode_run_id'] === null
            ? [new AddonEvent('dns.records_changed', 'dns:'.$context->checkId.':'.$context->runId, 1, ['changes' => $changes], presentationParams: [
                'types' => implode(', ', array_keys($headlineChanges)),
                'added' => array_sum(array_map(static fn (array $change): int => count($change['added']), $headlineChanges)),
                'removed' => array_sum(array_map(static fn (array $change): int => count($change['removed']), $headlineChanges)),
            ])]
            : [];
        [$result, $summary] = match (true) {
            $issues !== [] => [RunResult::Failed, 'dns.failed'],
            $changes !== [] => [RunResult::Warning, 'dns.changed'],
            default => [RunResult::Succeeded, 'dns.succeeded'],
        };

        return new CheckOutcome($result, $summary, [], new DnsMetrics(count($observed), count($issues), $changes !== []), $snapshot->bounded(), $events);
    }

    /**
     * A mobile audit with fixed scores besides $performanceScore; thresholds come from the check's notification settings and
     * drops from the accepted baseline. A load timeout warns even with healthy scores.
     */
    public static function lighthouse(CheckContext $context, int $performanceScore, bool $loadTimedOut = false): CheckOutcome
    {
        $scores = ['performance' => $performanceScore, 'accessibility' => 96, 'best_practices' => 100, 'seo' => 80];
        $metrics = new LighthouseMetrics($performanceScore, 96, 100, 80, null, 787.2195, 787.2195, 787.2195, 787.2195, 0.0, 0.0051);
        /** @var array<string, int|null> $thresholds */
        $thresholds = $context->config['notification_settings'] ?? [];
        $baseline = app(LighthousePersistence::class)->baseline($context->checkId);
        $issues = [];
        $drops = [];
        foreach ($scores as $category => $score) {
            $threshold = $thresholds[$category] ?? null;
            if ($threshold !== null && $score < $threshold) {
                $issues[] = ['category' => $category, 'actualScore' => $score, 'notificationThreshold' => $threshold];
            }
            if ($baseline !== null && $baseline['scores'][$category] - $score >= 10) {
                $drops[] = ['category' => $category, 'previousScore' => $baseline['scores'][$category], 'actualScore' => $score];
            }
        }
        $evidence = new LighthouseEvidence($issues, $drops, device_emulation: 'mobile', load_timed_out: $loadTimedOut);
        self::stage($context, 'report', [['metrics' => $metrics->toArray(), 'evidence' => $evidence->toArray()]]);
        $thresholdWarning = $issues !== [] || $drops !== [];
        $summary = $thresholdWarning ? 'lighthouse.warning' : ($loadTimedOut ? 'lighthouse.load_timed_out' : 'lighthouse.succeeded');

        return new CheckOutcome($thresholdWarning || $loadTimedOut ? RunResult::Warning : RunResult::Succeeded, $summary, [], $metrics, $evidence);
    }

    /**
     * A crawl of the home page whose internal links in $broken answer 404.
     *
     * @param  array<string, string>  $broken  path => link text
     */
    public static function brokenLinks(CheckContext $context, array $broken = []): CheckOutcome
    {
        $home = rtrim($context->url, '/').'/';
        $urls = [];
        foreach ($broken as $path => $text) {
            $urls[] = ['crawled_url' => rtrim($context->url, '/').$path, 'relative_crawled_url' => $path, 'status_code' => 404, 'found_on_url' => $home,
                'relative_found_on_url' => '/', 'link_text' => $text, 'type' => 'link', 'error_message' => null, 'internal' => true, 'current_error_message' => null];
        }
        $observed = [$home, ...array_column($urls, 'crawled_url')];
        $ids = array_map(static fn (string $url): string => hash('sha256', $url), array_column($urls, 'crawled_url'));
        $settings = array_replace(app(CheckRegistry::class)->get(CheckKey::BrokenLinks)->definition()->configSchema->defaults(), $context->config);
        $maxPages = is_int($settings['max_pages'] ?? null) ? $settings['max_pages'] : 2000;
        self::stage($context, 'artifact', [[
            'site_url' => $home, 'target_fingerprint' => hash('sha256', $home), 'config_fingerprint' => hash('sha256', json_encode($settings, JSON_THROW_ON_ERROR)),
            'classification_policy_version' => LinkClassificationPolicy::VERSION, 'collected_at' => $context->startedAt->toIso8601String(),
            'settings' => $settings, 'truncated' => false, 'page_cap_reached' => false, 'time_limit_reached' => false, 'resource_cap_reached' => false,
            'observed_urls' => $observed, 'observed_pages' => [$home], 'discovered_urls' => $observed, 'discovery_complete' => true,
            'evaluated_finding_ids' => $ids, 'notes' => [], 'urls' => $urls, 'mixed_content' => [],
        ]]);

        return new CheckOutcome($urls === [] ? RunResult::Succeeded : RunResult::Failed, $urls === [] ? 'broken_links.succeeded' : 'broken_links.failed', [],
            new CrawlMetrics(count($observed), count($observed), 0, count($urls), 0, 0),
            new CrawlEvidence($ids, false, 0, true, false, $maxPages, 1, count($observed), count($observed)));
    }

    /** A sitemap.xml that lists only the reachable home page. */
    public static function sitemap(CheckContext $context): CheckOutcome
    {
        $url = rtrim($context->url, '/').'/sitemap.xml';
        $snapshot = new SitemapSnapshot($url, 0, 1, false, [], [], [['url' => $url, 'urlCount' => 1, 'checkedReachabilityOfAllUrls' => true, 'issuesCount' => 0, 'issues' => []]], issue_counts: []);
        $coverage = new FindingsCoverage(true, false, false, false, false, false, true, true, true, false,
            ['documents' => 1, 'discovered_urls' => 1, 'reachability_checked' => 1, 'not_verifiable' => 0, 'unchecked' => 0]);
        self::stage($context, 'snapshot', [[...$snapshot->toArray(), 'comparisonIssues' => [], 'rotation_next' => 0, 'unchecked' => [],
            'findings_coverage' => $coverage->toArray(), 'comparison_key' => hash('sha256', $url)]]);

        return new CheckOutcome(RunResult::Succeeded, 'sitemap.succeeded', [], new SitemapMetrics(0, 1, false), $snapshot);
    }

    /**
     * The health endpoint's report of these components, as the engine evaluates it: failed or crashed fails the run and a
     * warning warns; a skipped component keeps its last unresolved severity, so the run cannot recover past it.
     *
     * @param  list<array{name: string, label: string, status: string, shortSummary: string, notificationMessage?: string, meta?: array<int|string, mixed>}>  $reported
     */
    public static function applicationHealth(CheckContext $context, array $reported): CheckOutcome
    {
        $baselines = app(ApplicationHealthPersistence::class)->components($context->checkId, array_column($reported, 'name'));
        $counts = ['succeeded' => 0, 'warning' => 0, 'failed' => 0];
        $skipped = 0;
        $retained = false;
        $rows = $components = [];
        foreach ($reported as $source) {
            $baseline = $baselines[hash('sha256', $source['name'])];
            $result = match ($source['status']) {
                'ok' => CheckResult::Succeeded, 'warning' => CheckResult::Warning, 'skipped' => CheckResult::Pending, default => CheckResult::Failed,
            };
            if ($result === CheckResult::Pending) {
                $skipped++;
                $previous = $baseline['snapshot']['latest_result'] ?? null;
                $unresolved = in_array($previous, ['failed', 'warning'], true) ? $previous : ($baseline['snapshot']['unresolved_result'] ?? null);
                $retained = $retained || $unresolved !== null;
            } else {
                $counts[$result->value]++;
                $unresolved = $result === CheckResult::Succeeded ? null : $result->value;
            }
            $message = $source['notificationMessage'] ?? '';
            $component = new ApplicationHealthComponent($baseline['id'], $source['name'], $source['label'], $source['status'],
                $message, $source['shortSummary'], $source['meta'] ?? [], $result->value);
            $rows[] = ['snapshot' => [...$component->toArray(), 'unresolved_result' => $unresolved],
                'change_identity' => hash('sha256', json_encode([$source['status'], $message, $source['shortSummary']], JSON_THROW_ON_ERROR))];
            // Run evidence keeps only the meta of failed security advisories, which the alert mail names.
            $components[] = $component->name === SecurityAdvisoryData::Component && $result === CheckResult::Failed ? $component
                : new ApplicationHealthComponent($component->id, $component->name, $component->label, $component->status, $message, $component->shortSummary, [], $component->latest_result);
        }
        self::stage($context, 'components', [['components' => $rows]]);
        $result = $counts['failed'] > 0 ? RunResult::Failed : ($counts['warning'] > 0 ? RunResult::Warning : RunResult::Succeeded);
        [$summary, $params] = match (true) {
            $components === [] => ['application_health.no_checks', []],
            $skipped > 0 => ['application_health.summary_skipped', [...$counts, 'skipped' => $skipped]],
            default => ['application_health.summary', $counts],
        };
        $incomplete = ($skipped > 0 && array_sum($counts) === 0) || ($retained && $result !== RunResult::Failed);
        $verifiedNothing = $incomplete && $result === RunResult::Succeeded;

        return new CheckOutcome($result, $summary, $params,
            new ApplicationHealthMetrics($counts['succeeded'], $counts['warning'], $counts['failed'], $context->startedAt->getTimestamp(), 0.4),
            new ApplicationHealthEvidence(null, 200, null, $components), incomplete: $incomplete,
            confirmedIncompleteFailure: $incomplete && ! $verifiedNothing && $result === RunResult::Warning, verifiedNothing: $verifiedNothing);
    }

    /** Evaluates the check's cron tasks as their pings left them: a task past its grace time has failed. */
    public static function cron(CheckContext $context): CheckOutcome|NoResultReason
    {
        $counts = ['succeeded' => 0, 'warning' => 0, 'failed' => 0, 'pending' => 0];
        $rows = $events = $failedNames = $lateNames = [];
        $late = 0;
        $nextDueAt = null;
        foreach (CronCheck::query()->where('check_id', $context->checkId)->lazyById() as $task) {
            $result = $context->startedAt->greaterThanOrEqualTo($task->next_due_at->addMinutes($task->graceMinutes())) ? CheckResult::Failed : $task->aggregate_result;
            if ($result === CheckResult::Errored) {
                throw new \LogicException('Cron task results cannot be engine errors.');
            }
            $counts[$result->value]++;
            $failedNames = $result === CheckResult::Failed ? [...$failedNames, $task->name] : $failedNames;
            $lateNames = $result === CheckResult::Warning ? [...$lateNames, $task->name] : $lateNames;
            $late += $result === CheckResult::Succeeded && $task->late_by_seconds > 0 ? 1 : 0;
            $nextDueAt = $nextDueAt === null || $task->next_due_at->lessThan($nextDueAt) ? $task->next_due_at : $nextDueAt;
            if ($result === CheckResult::Pending) {
                continue;
            }
            // A failed ping since the last accepted result is a new failure, even while the task stays failed.
            $newFailure = $result === CheckResult::Failed && $task->failure_revision > $task->evaluated_failure_revision;
            $failureMessage = $newFailure ? ($task->ping_meta['failure_message'] ?? null) : null;
            $failureAt = $result === CheckResult::Failed ? ($task->evaluated_result === CheckResult::Failed ? $task->evaluated_failure_at : $context->startedAt) : null;
            $rows[] = ['cron_check_id' => $task->id, 'result' => $result->value, 'ping_revision' => $task->ping_revision, 'failure_revision' => $task->failure_revision,
                'failure_message' => $failureMessage, 'late_by_seconds' => $task->late_by_seconds, 'failure_started_at' => $failureAt?->toIso8601String()];
            if ($task->evaluated_result !== $result || $newFailure) {
                $events[] = new AddonEvent('cron.task_result_changed', "cron:{$task->id}:{$context->runId}:{$result->value}:{$task->failure_revision}", 3, [
                    'component_name' => $task->name, 'failure_started_at' => ($failureAt ?? $task->evaluated_failure_at)?->toIso8601String(),
                    'recovered_at' => $result === CheckResult::Succeeded && in_array($task->evaluated_result, [CheckResult::Failed, CheckResult::Warning], true) ? $context->startedAt->toIso8601String() : null,
                    'cron_check_id' => $task->id, 'name' => $task->name, 'from_result' => $task->evaluated_result?->value, 'result' => $result->value,
                    'late_by_seconds' => $task->late_by_seconds, 'failure_message' => $failureMessage,
                    'coalesced_count' => $newFailure ? $task->failure_revision - $task->evaluated_failure_revision : 0,
                    'summary' => match ($result) {
                        CheckResult::Succeeded => 'cron.task_succeeded', CheckResult::Failed => 'cron.task_failed', default => 'cron.task_late',
                    },
                    'summary_params' => ['presentation' => 'direct'],
                ], new SuppressionSubject($context->checkId, SuppressionComponent::Cron, $task->id));
            }
        }
        if ($rows !== []) {
            self::stage($context, 'task_results', $rows);
        }
        if ($counts['succeeded'] + $counts['warning'] + $counts['failed'] === 0) {
            return NoResultReason::CronTasksPending;
        }
        $params = [...$counts, 'total' => array_sum($counts)];
        // The headline names at most three failed tasks, else three late ones.
        $named = $failedNames !== [] ? $failedNames : $lateNames;
        $remaining = 0;
        if ($named !== []) {
            $visible = CheckRunPresentationData::headlineCount(count($named), 3);
            $remaining = count($named) - $visible;
            $params += ['names' => implode(', ', array_slice($named, 0, $visible)), 'remaining' => $remaining];
        }
        $summary = match (true) {
            $failedNames !== [] => $remaining >= 2 ? 'cron.tasks_failed_more' : 'cron.tasks_failed',
            $lateNames !== [] => $remaining >= 2 ? 'cron.tasks_late_more' : (count($lateNames) === 1 ? 'cron.tasks_late_named_one' : 'cron.tasks_late_named'),
            $counts['pending'] > 0 => 'cron.tasks_pending',
            $late > 0 => 'cron.tasks_completed_late',
            default => 'cron.tasks_on_time',
        };
        if ($summary === 'cron.tasks_completed_late') {
            $params['late'] = $late;
        }
        if ($summary === 'cron.tasks_on_time' && $nextDueAt !== null) {
            $params['next_due_at_epoch'] = $nextDueAt->timestamp;
        }

        return new CheckOutcome($failedNames !== [] ? RunResult::Failed : ($lateNames !== [] ? RunResult::Warning : RunResult::Succeeded), $summary, $params,
            new CronMetrics(...$counts), events: $events);
    }

    /** @param list<array<mixed>> $rows */
    private static function stage(CheckContext $context, string $dataset, array $rows): void
    {
        $type = Check::query()->findOrFail($context->checkId)->type;
        $staging = app(RunStaging::Types[$type->value] ?? throw new \LogicException('Review check requires addon staging.'));
        /** @var list<array<string, mixed>> $rows Addon dataset rows are keyed by field name. */
        $staging->stage($context, $dataset, $rows);
    }
}
