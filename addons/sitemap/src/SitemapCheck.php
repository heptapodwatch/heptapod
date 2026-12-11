<?php

declare(strict_types=1);

namespace Heptapod\Addons\Sitemap;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\AddonEvent;
use Heptapod\Contracts\AvailabilityFailure;
use Heptapod\Contracts\CheckConfigAttention;
use Heptapod\Contracts\CheckContext;
use Heptapod\Contracts\CheckDefinition;
use Heptapod\Contracts\CheckDetailProvider;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckOutcome;
use Heptapod\Contracts\CheckRunPresentationData;
use Heptapod\Contracts\CheckRunPresentationInput;
use Heptapod\Contracts\CheckRunPresentationPartData;
use Heptapod\Contracts\CheckRunPresenter;
use Heptapod\Contracts\CheckType;
use Heptapod\Contracts\Findings\FindingsCoverage;
use Heptapod\Contracts\Http\AutomatedCheckBlock;
use Heptapod\Contracts\Http\AutomatedCheckBlockReason;
use Heptapod\Contracts\Http\FetchException;
use Heptapod\Contracts\Http\FetchFailure;
use Heptapod\Contracts\Http\FetchFailureKind;
use Heptapod\Contracts\Http\FetchRequest;
use Heptapod\Contracts\Http\FetchResult;
use Heptapod\Contracts\Http\OutboundHttp;
use Heptapod\Contracts\Http\PacedHttpClient;
use Heptapod\Contracts\Http\RedirectPolicy;
use Heptapod\Contracts\Http\SitemapLocations;
use Heptapod\Contracts\Http\TargetHost;
use Heptapod\Contracts\LatestRunEvidence;
use Heptapod\Contracts\Mail\Cell;
use Heptapod\Contracts\Mail\MailEventFacts;
use Heptapod\Contracts\Mail\MailEvidenceProvider;
use Heptapod\Contracts\Mail\MailTone;
use Heptapod\Contracts\Mail\NoteBlock;
use Heptapod\Contracts\Mail\TableBlock;
use Heptapod\Contracts\RunPersistence;
use Heptapod\Contracts\RunResult;
use Heptapod\Contracts\Schema\Field;
use Heptapod\Contracts\Schema\FieldPresentation;
use Heptapod\Contracts\Schema\FieldType;
use Heptapod\Contracts\Schema\Schema;
use Heptapod\Contracts\SecretRedactor;
use Heptapod\Contracts\StoredValue;
use Illuminate\Support\Facades\Config;
use League\Uri\Uri;

final readonly class SitemapCheck implements CheckConfigAttention, CheckDetailProvider, CheckRunPresenter, CheckType, MailEvidenceProvider
{
    /** robots.txt is read only for its Sitemap directives. */
    public const int MaxRobotsBytes = 2 * 1024 * 1024;

    /** Issue types that earlier runs used for the check's own reading caps; new runs record those caps as a coverage note. */
    private const array LegacyReadingLimitTypes = ['sitemap.issue.url_limit', 'sitemap.issue.recursion_limit', 'sitemap.issue.size_limit'];

    /** Maximum new and resolved issues embedded in one sitemap.issues_changed event payload. */
    public const int MaxEventDiffIssues = 100;

    /** Per-document issue preview kept inside sitemapIndexes/sitemaps entries; full issues stay in the top-level list. */
    private const int MaxPerDocumentIssues = 5;

    /** Reachability probes only need status, headers and bot-block prefix (16 KiB); 64 KiB bounds transfer memory separately from XML. */
    public const int MaxReachabilityProbeBytes = 64 * 1024;

    /** Maximum concurrent reachability probes accumulated in one batch before discarding bodies. */
    private const int MaxReachabilityBatchSize = 100;

    public function __construct(private OutboundHttp $http, private SitemapPersistence $store, private SitemapDocumentReader $documents) {}

    public function configAttentionReason(#[\SensitiveParameter] array $config): ?string
    {
        return is_string($config['path'] ?? null) && str_contains($config['path'], '?')
            ? 'sitemap.path_no_query'
            : null;
    }

    public function mailEventPhrases(): array
    {
        return [
            'check.failing' => 'sitemap.mail_event.check.failing',
            'check.warning' => 'sitemap.mail_event.check.warning',
            'check.recovered' => 'sitemap.mail_event.check.recovered',
            'sitemap.issues_changed' => 'sitemap.mail_event.sitemap.issues_changed',
        ];
    }

    public function mailEventTones(): array
    {
        return [
            'sitemap.issues_changed' => ['failed' => MailTone::Failed, 'errored-or-timed-out' => MailTone::CheckError, 'warning' => MailTone::Warning, 'succeeded' => MailTone::Changed],
        ];
    }

    public function mailEvidence(CheckRunPresentationInput $run, CarbonImmutable $observedAt, string $locale, string $timezone, MailEventFacts $event): array
    {
        $evidence = $run->observationEvidence();
        if ($evidence === []) {
            return [];
        }
        $snapshot = SitemapSnapshot::from($evidence);
        $carried = $snapshot->carried_count === 0 ? [] : [new NoteBlock(trans_choice('sitemap.mail_carried', $snapshot->carried_count, ['count' => $snapshot->carried_count], $locale))];
        if ($snapshot->totalIssuesCount === 0) {
            return [new NoteBlock(__($run->summary, $run->summaryParams, $locale)), ...$carried];
        }
        $rows = [];
        foreach (array_slice($snapshot->issues, 0, 5) as $issue) {
            $status = $issue['status'] ?? null;
            $xmlProblem = SitemapXmlProblem::presentation($issue);
            $reason = $xmlProblem instanceof CheckRunPresentationPartData ? __($xmlProblem->key, $xmlProblem->localizedParams($locale), $locale) : ($status === null ? __(isset($issue['kind']) ? 'sitemap.status.'.$issue['kind'] : $issue['type'], locale: $locale) : (string) $status);
            $rows[] = [new Cell($issue['url'], mono: true), new Cell($reason, mono: true, tone: MailTone::Failed)];
        }
        if ($rows === []) {
            return [NoteBlock::detailsNotRetained($locale)];
        }

        $more = $snapshot->totalIssuesCount > count($rows) ? __('sitemap.mail_more', ['count' => $snapshot->totalIssuesCount - count($rows)], $locale) : null;
        if ($more !== null && ! is_string($more)) {
            throw new \LogicException('Sitemap more label must be text.');
        }

        return [new TableBlock(__('sitemap.mail_issues', locale: $locale), [__('sitemap.mail_url', locale: $locale), __('sitemap.mail_result', locale: $locale)], $rows, $more), ...$carried,
            new NoteBlock(trans_choice('sitemap.mail_total', $snapshot->totalUrlCount, ['count' => $snapshot->totalUrlCount], $locale))];
    }

    public function definition(): CheckDefinition
    {
        // PHP turns numeric-string keys into integers; the stored wire values remain the strings 0, 100, 500, 1000 and max.
        /** @var array<string, string> $urlsPerRunChoices */
        $urlsPerRunChoices = ['0' => 'sitemap.urls_per_run.0', '100' => 'sitemap.urls_per_run.100', '500' => 'sitemap.urls_per_run.500', '1000' => 'sitemap.urls_per_run.1000', 'max' => 'sitemap.urls_per_run.max'];

        return new CheckDefinition(
            CheckKey::Sitemap, 'checks.sitemap.label', 'map', 'checks-crawl', 300, 86400, 1,
            new Schema([
                'path' => new Field(
                    FieldType::String,
                    ['sometimes', 'max:2048', 'not_regex:/\?/', 'regex:~^/(?!/)[^#\r\n]*$~'],
                    presentation: new FieldPresentation('sitemap.path'),
                    default: '/sitemap.xml',
                    ruleMessages: ['not_regex' => 'sitemap.path_no_query'],
                ),
                'speed' => new Field(FieldType::String, ['sometimes', 'in:default,fast,slow,slowest,fastest'], presentation: new FieldPresentation('sitemap.speed', options: [
                    'default' => 'sitemap.speed.default', 'fast' => 'sitemap.speed.fast', 'slow' => 'sitemap.speed.slow', 'slowest' => 'sitemap.speed.slowest', 'fastest' => 'sitemap.speed.fastest',
                ]), default: 'default'),
                'urls_per_run' => new Field(FieldType::String, ['sometimes', 'in:'.implode(',', array_keys($urlsPerRunChoices))], presentation: new FieldPresentation('sitemap.urls_per_run', options: $urlsPerRunChoices), default: '500'),
            ]),
            new Schema([
                'totalIssuesCount' => new Field(FieldType::Integer, ['required', 'min:0']),
                'totalUrlCount' => new Field(FieldType::Integer, ['required', 'min:0']),
                'hasIssues' => new Field(FieldType::Boolean, ['required']),
            ]),
            emittedEvents: ['sitemap.issues_changed'], detailDataClass: SitemapSnapshot::class,
            intervalPresetsMinutes: [360, 720, 1440, 10080],
        );
    }

    public function detail(int $checkId, ?LatestRunEvidence $latestRun = null): ?SitemapSnapshot
    {
        if (! $latestRun instanceof LatestRunEvidence || $latestRun->observationEvidence() === []) {
            return null;
        }
        $evidence = $latestRun->observationEvidence();
        $pages = $this->store->detailPages($checkId, $latestRun->run);
        // Runs recorded before carried_count listed only their own issues in the evidence; the rest of their rows were carried.
        if ($pages !== null && ! array_key_exists('carried_count', $evidence) && is_int($evidence['totalIssuesCount'] ?? null)) {
            $evidence['carried_count'] = max(0, $pages['issues_pagination']->total - $evidence['totalIssuesCount']);
        }

        return SitemapSnapshot::from([...$evidence, 'export_run' => $latestRun->run])->bounded($pages);
    }

    public function presentRun(CheckRunPresentationInput $run): ?CheckRunPresentationData
    {
        return CheckRunPresentationData::withMappedHistory($this->presentSnapshot($run), $run, static fn (CheckRunPresentationPartData $first): ?string => match ($first->key) {
            'sitemap.presentation.http_status', 'sitemap.presentation.http_status_nonstandard' => 'checks.history.http_status',
            'sitemap.presentation.timeout' => 'checks.history.timeout',
            'sitemap.presentation.tls' => 'checks.history.tls',
            'sitemap.presentation.size_limit' => 'checks.history.size_limit',
            default => null,
        });
    }

    private function presentSnapshot(CheckRunPresentationInput $run): ?CheckRunPresentationData
    {
        $evidence = $run->observationEvidence();
        if ($evidence === []) {
            return null;
        }
        $snapshot = SitemapSnapshot::from($evidence);
        $coverage = $snapshot->reading_limit;
        // The check's own reading caps are facts beside the result, never one of its reasons.
        $details = $coverage === null ? [] : [
            new CheckRunPresentationPartData($coverage['documents_total_is_minimum'] ? 'sitemap.coverage.read_at_least' : 'sitemap.coverage.read',
                ['urls' => $coverage['urls_read'], 'read' => $coverage['documents_read'], 'count' => $coverage['documents_total']]),
            ...array_map(static fn (array $limit): CheckRunPresentationPartData => new CheckRunPresentationPartData('sitemap.coverage.'.$limit['reason'], [
                'limit' => in_array($limit['reason'], ['xml_bytes_limit', 'url_bytes_limit', 'file_bytes_limit'], true) ? intdiv($limit['limit'], 1024 * 1024) : $limit['limit'],
            ]), $coverage['limits']),
        ];
        if ($snapshot->time_limit !== null) {
            array_unshift($details, new CheckRunPresentationPartData('sitemap.coverage.time_limit_'.$snapshot->time_limit['phase'], ['done' => $snapshot->time_limit['done'], 'count' => $snapshot->time_limit['total']]));
        }
        if (in_array($run->summary, ['sitemap.no_verified_issues_one', 'sitemap.no_verified_issues_other'], true)) {
            $part = new CheckRunPresentationPartData($run->summary, $run->summaryParams);

            return new CheckRunPresentationData([$part], history_label: $part, details: $details);
        }
        if ($snapshot->issue_counts === null) {
            return new CheckRunPresentationData([new CheckRunPresentationPartData('sitemap.presentation.legacy_capped',
                ['total' => $snapshot->totalIssuesCount, 'shown' => count($snapshot->issues)])]);
        }
        $reasons = [];
        foreach ($snapshot->issue_counts as $key => $count) {
            $http = str_starts_with($key, 'http_') && $key !== 'http_status';
            $label = $http ? 'http_status' : match ($key) {
                'timeout' => 'timeout',
                'tls' => 'tls',
                'dns' => 'dns',
                'connect' => 'connect',
                'http_status', 'unreachable' => 'unreachable',
                'too_large', 'size_limit' => 'size_limit',
                'private_target' => 'private_target',
                // Retained counts before the split keep the generic wording.
                'redirect_blocked', 'blocked' => 'blocked',
                'too_many_redirects' => 'redirect_limit',
                'invalid_request', 'invalid_url' => 'invalid_url',
                'invalid' => 'invalid_xml',
                'credentials' => 'credentials',
                'url_length' => 'url_length',
                'long_location' => 'long_location',
                'recursion_limit' => 'recursion_limit',
                'url_limit' => 'url_limit',
                'time_limit' => 'time_limit',
                // A reason only a newer release counts has no wording here; the other reasons still present the run.
                default => null,
            };
            if ($label === null) {
                StoredValue::unknown('sitemap.retained_reason', $key);

                continue;
            }
            if ($key === 'invalid') {
                foreach ($snapshot->issues as $index => $issue) {
                    $part = $issue['type'] === 'sitemap.issue.invalid' ? SitemapXmlProblem::presentation($issue) : null;
                    if ($part instanceof CheckRunPresentationPartData) {
                        $reasons[] = ['key' => 'invalid_'.$index, 'severity' => RunResult::Failed, 'occurrences' => 1, 'part' => $part];
                        $count--;
                    }
                }
                if ($count === 0) {
                    continue;
                }
            }
            $params = ['count' => $count];
            if ($http) {
                $params['status'] = (int) substr($key, strlen('http_'));
                if ($params['status'] > 599) {
                    $label = 'http_status_nonstandard';
                }
            }
            $subject = match ($label) {
                'invalid_xml', 'long_location', 'recursion_limit', 'url_limit' => 'sitemap.presentation.document_subject',
                'time_limit' => 'sitemap.presentation.check_subject',
                default => 'sitemap.presentation.url_subject',
            };
            $reasons[] = ['key' => $key, 'severity' => $key === 'time_limit' ? RunResult::Errored : RunResult::Failed,
                'occurrences' => $count, 'part' => new CheckRunPresentationPartData('sitemap.presentation.'.$label, $params, ['subject' => $subject])];
        }

        if ($snapshot->carried_count > 0) {
            // Ranked after this run's own findings, ahead of informational counts.
            $reasons[] = ['key' => 'carried', 'severity' => RunResult::Warning, 'occurrences' => $snapshot->carried_count,
                'part' => new CheckRunPresentationPartData('sitemap.presentation.carried', ['count' => $snapshot->carried_count])];
        }
        if ($snapshot->not_verifiable !== []) {
            $reasons[] = ['key' => 'not_verifiable', 'severity' => RunResult::Succeeded, 'occurrences' => count($snapshot->not_verifiable),
                'part' => new CheckRunPresentationPartData('sitemap.presentation.not_verifiable', ['count' => count($snapshot->not_verifiable)])];
        }

        if ($reasons === []) {
            return $details === [] ? null : new CheckRunPresentationData([new CheckRunPresentationPartData($run->summary, $run->summaryParams)], details: $details);
        }
        $parts = CheckRunPresentationData::forReasons($reasons)->parts;
        $first = $parts[0];
        // Operational errors retain their existing history reason ahead of informational counts.
        $label = match (true) {
            $snapshot->not_verifiable !== [] && $run->result !== RunResult::Errored => new CheckRunPresentationPartData($snapshot->totalIssuesCount + $snapshot->carried_count === 0 ? 'sitemap.presentation.not_verifiable' : 'sitemap.history.with_not_verifiable', ['count' => count($snapshot->not_verifiable), 'issues' => $snapshot->totalIssuesCount + $snapshot->carried_count]),
            str_starts_with($first->key, 'sitemap.xml.') => $first,
            default => null,
        };

        return new CheckRunPresentationData($parts, history_label: $label, details: $details);
    }

    public function namesCheck(string $key): bool
    {
        return $key !== 'sitemap.presentation.not_verifiable';
    }

    public function persistence(): RunPersistence
    {
        return $this->store;
    }

    public function execute(CheckContext $context): CheckOutcome
    {
        $limits = [];
        foreach (['max_urls', 'max_sitemaps', 'max_depth', 'max_total_xml_bytes', 'max_total_url_bytes'] as $key) {
            $value = Config::get('sitemap.'.$key);
            if (! is_int($value) || $value < 1) {
                throw new \InvalidArgumentException('Sitemap limits must be positive integers.');
            }
            $limits[$key] = $value;
        }
        /** @var array{path?: string, speed?: string, urls_per_run?: string} $config */
        $config = $context->config;
        $delay = match ($config['speed'] ?? 'default') {
            'default' => 25, 'fast' => 10, 'slow' => 50, 'slowest' => 100, 'fastest' => 0,
            default => throw new \InvalidArgumentException('Invalid sitemap speed.'),
        };
        $urlsPerRun = $config['urls_per_run'] ?? '500';
        $probeLimit = match ($urlsPerRun) {
            '0' => 0, '100' => 100, '500' => 500, '1000' => 1000, 'max' => $limits['max_urls'],
            default => throw new \InvalidArgumentException('Invalid sitemap URLs per run.'),
        };
        // The effective probe limit keeps its earlier name and position so retained comparison keys stay stable at the default.
        $limits = ['max_reachability_urls' => $probeLimit, ...$limits];
        $client = $this->http->pacedClient($context, $delay);
        $secrets = array_column($context->crawlerHeaders, 'value');
        $checkUrl = Uri::new($context->url)->resolve($config['path'] ?? '/sitemap.xml')->toString();
        // Legacy sitemap paths with query strings keep running until cleaned up, while stripping the query from the complete public target URL.
        $legacyCheckUrl = is_string($config['path'] ?? null) && str_contains($config['path'], '?')
            ? Uri::new($checkUrl)->withUserInfo(null)->withFragment(null)->toString()
            : null;
        // Only the conventional default may be absent; a configured path that 404s is a real failure.
        $checksDefaultPath = $checkUrl === Uri::new($context->url)->resolve('/sitemap.xml')->toString();
        /** @var list<array{string, int}> $queue */
        $queue = [[$checkUrl, 0]];
        $scheduled = [$checkUrl => true];
        $urlIssues = [];
        // Two observations clear different findings: an answer at a URL (document fetch or reachability probe) and an XML verdict on a document.
        /** @var array<string, true> $checkedUrls */
        $checkedUrls = [];
        /** @var array<string, true> $validatedDocuments */
        $validatedDocuments = [];
        /** @var array<string, true> $fullyReadDocuments Documents whose every entry this run read; only these can clear a finding about their entries. */
        $fullyReadDocuments = [];
        $listedUrls = [$this->publicUrl($checkUrl, $secrets, $legacyCheckUrl) => true];
        $discoveryComplete = true;
        $processedUrls = 0;
        $totalXmlBytes = 0;
        $totalUrlBytes = strlen($this->publicUrl($checkUrl, $secrets, $legacyCheckUrl));
        $issues = [];
        $indexes = [];
        $sitemaps = [];
        /** @var 'complete'|'planned_stop'|'budget_cut_reading'|'budget_cut_probing' $stop Why the run stopped; set once where its loop exits. */
        $stop = 'complete';
        $availabilityFailure = null;
        $notVerifiable = [];
        $rateLimitedUrls = [];
        $blockedRootReason = null;
        /** @var array<string, true> $probeable Distinct probeable listed URLs in discovery order. */
        $probeable = [];
        /** @var list<array{url: string, urlCount: int, keys: list<array{string, string}>, allChecked: bool, issues: list<array{url: string, type: string, kind?: string, status?: int|null}>}> $documents */
        $documents = [];
        // The check's own reading cap that left part of the sitemap unread; a coverage note, never an issue of the site.
        /** @var array<'url_limit'|'sitemap_limit'|'depth_limit'|'xml_bytes_limit'|'url_bytes_limit'|'file_bytes_limit', true> $readingLimits In the order they were reached. */
        $readingLimits = [];
        /** @var array<string, true> $unscheduled Distinct files that indexes list beyond the file cap: known, never read. */
        $unscheduled = [];
        // robots.txt listed more files than the cap allows, so the total is unknown.
        $totalUnknown = false;
        /** @var 'too_large'|'robots_too_large'|null $unreadRoot The sitemap or robots.txt was larger than the check reads. */
        $unreadRoot = null;
        // Files taken from the queue so far; the run page shows them while the files are read.
        $filesRead = 0;
        while ($queue !== []) {
            [$url, $depth] = array_shift($queue);
            $context->runProgress?->report($filesRead, count($scheduled), 'sitemap_files');
            if ($this->remainingMilliseconds($context) <= 0) {
                $discoveryComplete = false;
                $stop = 'budget_cut_reading';
                break;
            }
            if ($processedUrls >= $limits['max_urls']) {
                $readingLimits['url_limit'] = true;
            }
            // A URL or byte cap ends discovery; the remaining documents stay unread.
            if (array_intersect_key($readingLimits, ['url_limit' => true, 'xml_bytes_limit' => true, 'url_bytes_limit' => true]) !== []) {
                $discoveryComplete = false;
                break;
            }
            if ($depth > $limits['max_depth']) {
                $discoveryComplete = false;
                $readingLimits['depth_limit'] = true;

                continue;
            }
            $checkedUrls[$this->publicUrl($url, $secrets, $legacyCheckUrl)] = true;
            $localIssues = [];
            if (Uri::new($url)->getUserInfo() !== null) {
                $discoveryComplete = false;
                $localIssues[] = $this->issue($url, 'sitemap.issue.credentials', $secrets, $legacyCheckUrl);
            } else {
                $response = $this->fetch($client, $context, 'GET', $url, SitemapDocumentReader::MaxBytes, $url === $checkUrl);
                if (! $response instanceof FetchResult || $this->remainingMilliseconds($context) <= 0) {
                    // The run time ran out before this file was read: its earlier findings stay open.
                    unset($checkedUrls[$this->publicUrl($url, $secrets, $legacyCheckUrl)]);
                    $discoveryComplete = false;
                    $stop = 'budget_cut_reading';
                } elseif (($block = AutomatedCheckBlock::reason($response->status, $response->headers, substr($response->body, 0, AutomatedCheckBlock::BODY_PREFIX_BYTES))) instanceof AutomatedCheckBlockReason) {
                    $notVerifiable[$this->publicUrl($url, $secrets, $legacyCheckUrl)] = ['url' => $this->publicUrl($url, $secrets, $legacyCheckUrl), 'reason' => $block->value, 'status' => $response->status];
                    $discoveryComplete = false;
                    if ($url === $checkUrl) {
                        $blockedRootReason = $block;
                    }
                } elseif ($checksDefaultPath && $url === $checkUrl && $response->failure?->kind === FetchFailureKind::HttpStatus && $response->status === 404) {
                    $robotsUrl = Uri::new($context->url)->resolve('/robots.txt')->toString();
                    $robots = $this->fetch($client, $context, 'GET', $robotsUrl, self::MaxRobotsBytes, true);
                    if (! $robots instanceof FetchResult) {
                        // Without the fallback's verdict the root's 404 proves nothing: its earlier findings stay open.
                        unset($checkedUrls[$this->publicUrl($url, $secrets, $legacyCheckUrl)]);
                        $discoveryComplete = false;
                        $stop = 'budget_cut_reading';
                    } elseif (($block = AutomatedCheckBlock::reason($robots->status, $robots->headers, substr($robots->body, 0, AutomatedCheckBlock::BODY_PREFIX_BYTES))) instanceof AutomatedCheckBlockReason) {
                        $notVerifiable[$this->publicUrl($robotsUrl, $secrets, $legacyCheckUrl)] = ['url' => $this->publicUrl($robotsUrl, $secrets, $legacyCheckUrl), 'reason' => $block->value, 'status' => $robots->status];
                        $discoveryComplete = false;
                        $blockedRootReason = $block;
                    } elseif ($robots->failure?->kind === FetchFailureKind::TooLarge) {
                        // Reading stopped at the robots.txt cutoff: nothing about the site is proven.
                        $discoveryComplete = false;
                        $unreadRoot = 'robots_too_large';
                    } elseif ($robots->failure instanceof FetchFailure && ($robots->failure->kind !== FetchFailureKind::HttpStatus || $robots->status !== 404)) {
                        $discoveryComplete = false;
                        $localIssues[] = $this->failureIssue($robotsUrl, $robots->failure, $secrets, $legacyCheckUrl);
                    } else {
                        // Reading one directive past the cap shows whether discovery omitted a sitemap.
                        $locations = SitemapLocations::fromRobots($robots->body, $limits['max_sitemaps'] + 1);
                        if (count($locations) > $limits['max_sitemaps']) {
                            $discoveryComplete = false;
                            $readingLimits['sitemap_limit'] = true;
                            $totalUnknown = true;
                            $locations = array_slice($locations, 0, $limits['max_sitemaps']);
                        }
                        if ($locations === []) {
                            $snapshot = new SitemapSnapshot($this->publicUrl($checkUrl, $secrets, $legacyCheckUrl), 0, 0, false, [], [], [], notes: ['sitemap.not_published']);
                            /** @var array<string, mixed> $row */
                            $row = $snapshot->toArray();
                            $this->store->stage($context, 'snapshot', [[...$row, 'comparisonIssues' => [], 'unchecked' => [],
                                'comparison_key' => hash('sha256', json_encode([$context->url, $context->config, $context->crawlerHeaders, $limits], JSON_THROW_ON_ERROR)),
                                'findings_coverage' => new FindingsCoverage(true, false, false, false, false, false, true, true, true, false,
                                    ['documents' => 0, 'discovered_urls' => 0, 'reachability_checked' => 0], $limits)->toArray()]]);

                            return new CheckOutcome(RunResult::Succeeded, 'sitemap.not_published', [], new SitemapMetrics(0, 0, false), evidence: $snapshot);
                        }
                        foreach ($locations as $location) {
                            if (filter_var($location, FILTER_VALIDATE_URL) === false || ! in_array(parse_url($location, PHP_URL_SCHEME), ['http', 'https'], true)) {
                                $discoveryComplete = false;
                                $localIssues[] = $this->issue($robotsUrl, 'sitemap.issue.invalid_url', $secrets, $legacyCheckUrl);

                                continue;
                            }
                            if (! isset($scheduled[$location])) {
                                $scheduled[$location] = true;
                                $listedUrls[$this->publicUrl($location, $secrets, $legacyCheckUrl)] = true;
                                $queue[] = [$location, 0];
                            } elseif ($location === $checkUrl) {
                                $localIssues[] = $this->failureIssue($url, $response->failure, $secrets, $legacyCheckUrl);
                            }
                        }
                    }
                } elseif ($response->failure instanceof FetchFailure && $response->failure->kind !== FetchFailureKind::TooLarge) {
                    if ($url === $checkUrl && Uri::new($url)->getOrigin() === Uri::new($context->url)->getOrigin()) {
                        $availabilityFailure = AvailabilityFailure::fromFetchFailure($response->failure);
                    }
                    $discoveryComplete = false;
                    $localIssues[] = $this->failureIssue($url, $response->failure, $secrets, $legacyCheckUrl);
                } elseif ($response->failure instanceof FetchFailure || ($xml = $this->documents->decode($response->body)) === null) {
                    // Larger than the check reads per file, compressed or not: the file was not read, which proves nothing about it.
                    unset($checkedUrls[$this->publicUrl($url, $secrets, $legacyCheckUrl)]);
                    $discoveryComplete = false;
                    $readingLimits['file_bytes_limit'] = true;
                    if ($url === $checkUrl) {
                        $unreadRoot = 'too_large';
                    }
                } elseif (is_string($xml) && $totalXmlBytes + strlen($xml) > $limits['max_total_xml_bytes']) {
                    // Skipped unread: its earlier findings stay open.
                    unset($checkedUrls[$this->publicUrl($url, $secrets, $legacyCheckUrl)]);
                    $discoveryComplete = false;
                    $readingLimits['xml_bytes_limit'] = true;
                } else {
                    $validatedDocuments[$this->publicUrl($url, $secrets, $legacyCheckUrl)] = true;
                    $document = is_string($xml) ? $this->documents->parse($xml) : $xml;
                    $totalXmlBytes += is_string($xml) ? strlen($xml) : 0;
                    unset($xml);
                    if ($document instanceof SitemapXmlProblem) {
                        $discoveryComplete = false;
                        $localIssues[] = [...$this->issue($url, 'sitemap.issue.invalid', $secrets, $legacyCheckUrl), ...$document->params($secrets)];
                    } else {
                        $entries = $document->locations;
                        // Locations longer than the reader keeps: one issue on this file, never anything from their text.
                        $longLocations = false;
                        $readAll = true;
                        if ($entries === []) {
                            $discoveryComplete = false;
                            $localIssues[] = [...$this->issue($url, 'sitemap.issue.invalid', $secrets, $legacyCheckUrl), ...new SitemapXmlProblem(SitemapXmlReason::NoEntries)->params()];
                        } elseif ($document->index) {
                            foreach ($entries as $entry) {
                                if ($entry === null || strlen($entry) > 2048) {
                                    if ($processedUrls >= $limits['max_urls']) {
                                        $discoveryComplete = false;
                                        $readingLimits['url_limit'] = true;
                                        // The rest of this index was not counted.
                                        $totalUnknown = true;
                                        $readAll = false;
                                        break;
                                    }
                                    $processedUrls++;
                                    if ($entry === null) {
                                        $longLocations = true;
                                    } else {
                                        $localIssues[] = $this->issue($entry, 'sitemap.issue.url_length', $secrets, $legacyCheckUrl);
                                    }
                                    $discoveryComplete = false;

                                    continue;
                                }
                                if (isset($scheduled[$entry])) {
                                    continue;
                                }
                                // Bound queued documents too; shared or cyclic indexes are visited only once.
                                if (count($scheduled) >= $limits['max_sitemaps']) {
                                    $discoveryComplete = false;
                                    $readingLimits['sitemap_limit'] = true;
                                    $unscheduled[$entry] = true;

                                    continue;
                                }
                                $publicEntryUrl = $this->publicUrl($entry, $secrets, $legacyCheckUrl);
                                if (! isset($listedUrls[$publicEntryUrl])) {
                                    if ($totalUrlBytes + strlen($publicEntryUrl) > $limits['max_total_url_bytes']) {
                                        $discoveryComplete = false;
                                        $readingLimits['url_bytes_limit'] = true;
                                        // The rest of this index was not counted.
                                        $totalUnknown = true;
                                        $readAll = false;
                                        break;
                                    }
                                    $totalUrlBytes += strlen($publicEntryUrl);
                                    $listedUrls[$publicEntryUrl] = true;
                                }
                                $scheduled[$entry] = true;
                                $queue[] = [$entry, $depth + 1];
                            }
                            if ($longLocations) {
                                $localIssues[] = $this->issue($url, 'sitemap.issue.long_location', $secrets, $legacyCheckUrl);
                            }
                            if ($readAll) {
                                $fullyReadDocuments[$this->publicUrl($url, $secrets, $legacyCheckUrl)] = true;
                            }
                            $indexes[] = ['url' => $this->publicUrl($url, $secrets, $legacyCheckUrl), 'issues' => array_slice($localIssues, 0, self::MaxPerDocumentIssues)];
                        } else {
                            $allChecked = true;
                            /** @var list<array{string, string}> $keys */
                            $keys = [];
                            foreach ($entries as $entry) {
                                if ($this->remainingMilliseconds($context) <= 0) {
                                    $discoveryComplete = false;
                                    $allChecked = false;
                                    $stop = 'budget_cut_reading';
                                    $readAll = false;
                                    break;
                                }
                                if ($processedUrls >= $limits['max_urls']) {
                                    $discoveryComplete = false;
                                    $readingLimits['url_limit'] = true;
                                    $allChecked = false;
                                    $readAll = false;
                                    break;
                                }
                                if ($entry === null) {
                                    $processedUrls++;
                                    $longLocations = true;

                                    continue;
                                }
                                $publicEntryUrl = $this->publicUrl($entry, $secrets, $legacyCheckUrl);
                                if (! isset($listedUrls[$publicEntryUrl])) {
                                    if ($totalUrlBytes + strlen($publicEntryUrl) > $limits['max_total_url_bytes']) {
                                        $discoveryComplete = false;
                                        $readingLimits['url_bytes_limit'] = true;
                                        $allChecked = false;
                                        $readAll = false;
                                        break;
                                    }
                                    $totalUrlBytes += strlen($publicEntryUrl);
                                    $listedUrls[$publicEntryUrl] = true;
                                }
                                $processedUrls++;
                                $oversized = strlen($entry) > 2048;
                                $urlKey = $oversized ? $publicEntryUrl : $entry;
                                $keys[] = [$urlKey, $publicEntryUrl];
                                if (! array_key_exists($urlKey, $urlIssues)) {
                                    // Oversized and credential-bearing locations are structure issues; they never take a probe slot.
                                    if ($oversized) {
                                        $urlIssues[$urlKey] = [$this->issue($entry, 'sitemap.issue.url_length', $secrets, $legacyCheckUrl)];
                                    } elseif (Uri::new($entry)->getUserInfo() !== null) {
                                        $urlIssues[$urlKey] = [$this->issue($entry, 'sitemap.issue.credentials', $secrets, $legacyCheckUrl)];
                                    } else {
                                        $urlIssues[$urlKey] = null;
                                        $probeable[$urlKey] = true;
                                    }
                                }
                            }
                            if ($longLocations) {
                                $localIssues[] = $this->issue($url, 'sitemap.issue.long_location', $secrets, $legacyCheckUrl);
                            }
                            if ($readAll) {
                                $fullyReadDocuments[$this->publicUrl($url, $secrets, $legacyCheckUrl)] = true;
                            }
                            $documents[] = ['url' => $url, 'urlCount' => count($entries), 'keys' => $keys, 'allChecked' => $allChecked, 'issues' => $localIssues];
                        }
                    }
                }
            }
            array_push($issues, ...$localIssues);
            if ($stop === 'budget_cut_reading') {
                break;
            }
            $filesRead++;
        }
        $baseline = $this->store->baseline($context->checkId);
        if ($baseline !== null) {
            // Earlier runs stored the check's own reading caps as issues; they never were findings of the site.
            $baseline['issues'] = array_values(array_filter($baseline['issues'], static fn (array $issue): bool => ! in_array($issue['type'], self::LegacyReadingLimitTypes, true)));
            foreach ($baseline['issues'] as &$issue) {
                $issue['url'] = $this->publicUrl($issue['url'], $secrets, $legacyCheckUrl);
            }
            unset($issue);
        }
        // Listed URLs with an open finding are probed first, so a fixed URL clears in the next run; they take at most half of each batch.
        $openUrls = array_flip(array_column($baseline['issues'] ?? [], 'url'));
        $recheck = [];
        foreach ($documents as $document) {
            foreach ($document['keys'] as [$urlKey, $publicEntryUrl]) {
                if (isset($probeable[$urlKey], $openUrls[$publicEntryUrl])) {
                    $recheck[$urlKey] = true;
                }
            }
        }
        $recheck = array_keys($recheck);
        // Rotation: the rest continues through the probeable list where the last accepted run stopped.
        $probeOrder = array_keys($probeable);
        $priorRotation = $this->store->rotationStart($context->checkId);
        $rotationStart = $priorRotation >= count($probeOrder) ? 0 : $priorRotation;
        // Each batch gives open findings at most half its slots; the next rotation URLs not probed yet fill the rest, so the cursor always advances.
        $batchSize = $urlsPerRun === 'max' ? 100 : $limits['max_reachability_urls'];
        $recheckShare = intdiv($batchSize, 2);
        $recheckNext = 0;
        $rotationNext = $rotationStart;
        // URLs with a final answer; a HEAD that needs a fallback GET counts once that GET answers.
        $checked = 0;
        /** @var array<string, true> $probedUrls */
        $probedUrls = [];
        if ($stop === 'complete' && $batchSize > 0) {
            $total = count(array_flip([...($urlsPerRun === 'max' ? $recheck : array_slice($recheck, 0, $recheckShare)), ...array_slice($probeOrder, $rotationStart)]));
            $total = $urlsPerRun === 'max' ? $total : min($batchSize, $total);
            // As many as fit: paced batches of 100 continue only while twice the last batch's duration plus a reserve remains.
            $batchMilliseconds = 100 * (110 + $delay);
            // Progress needs at least one URL to count.
            $progress = $total === 0 ? null : $context->runProgress;
            $progress?->report(0, $total, 'sitemap');
            while (true) {
                $batch = [];
                $this->fillBatch($recheck, $recheckNext, $recheckShare, $batch, $probedUrls);
                $batchRotationStart = $rotationNext;
                $this->fillBatch($probeOrder, $rotationNext, $batchSize, $batch, $probedUrls);
                if ($batch === []) {
                    break;
                }
                $remaining = $this->remainingMilliseconds($context);
                if ($remaining <= 0 || ($urlsPerRun === 'max' && $remaining < 2 * $batchMilliseconds + 10000)) {
                    // Unprobed: the next run starts at this batch.
                    $stop = $remaining <= 0 ? 'budget_cut_probing' : 'planned_stop';
                    $rotationNext = $batchRotationStart;
                    break;
                }
                $batch = array_keys($batch);
                $batchStarted = CarbonImmutable::now();
                $pending = [];
                foreach ($batch as $target) {
                    $pending[$target] = $this->request($context, 'HEAD', $target, self::MaxReachabilityProbeBytes);
                }
                // A window of up to 1,000 URLs is one batch; its progress moves with each chunk, not only when the batch ends.
                $results = $this->fetchBatches($client, $pending, static fn (array $settled) => $progress?->report($checked + self::answered($settled, headOnly: true), $total, 'sitemap'));
                $fallback = [];
                foreach ($results as $target => $result) {
                    if ($result?->failure?->kind === FetchFailureKind::HttpStatus) {
                        $fallback[$target] = $this->request($context, 'GET', $target, self::MaxReachabilityProbeBytes);
                    }
                }
                $headAnswered = self::answered($results, headOnly: true);
                $results = array_replace($results, $this->fetchBatches($client, $fallback, static fn (array $settled) => $progress?->report($checked + $headAnswered + self::answered($settled), $total, 'sitemap')));
                foreach ($results as $target => $result) {
                    if ($result === null) {
                        // The run time ran out before this URL answered; the next run starts again at this batch.
                        $stop = 'budget_cut_probing';
                        $rotationNext = $batchRotationStart;
                    } else {
                        $block = AutomatedCheckBlock::reason($result->status, $result->headers, substr($result->body, 0, AutomatedCheckBlock::BODY_PREFIX_BYTES));
                        if ($block instanceof AutomatedCheckBlockReason) {
                            $notVerifiable[$this->publicUrl($target, $secrets, $legacyCheckUrl)] = ['url' => $this->publicUrl($target, $secrets, $legacyCheckUrl), 'reason' => $block->value, 'status' => $result->status];
                        }
                        if ($block === AutomatedCheckBlockReason::RateLimited) {
                            // A rate limit supplies no recovery evidence for an earlier broken URL.
                            $rateLimitedUrls[$this->publicUrl($target, $secrets, $legacyCheckUrl)] = true;
                            $discoveryComplete = false;
                            $urlIssues[$target] = null;
                        } elseif (isset($fallback[$target]) && $result->failure?->kind === FetchFailureKind::TooLarge && $result->failure->status !== 200) {
                            // A capped fallback GET could not read the error response; treat as unverified, never as a size-limit finding.
                            $discoveryComplete = false;
                            $urlIssues[$target] = null;
                        } else {
                            $urlIssues[$target] = $this->reachabilityIssues($target, $result, $secrets, $legacyCheckUrl);
                        }
                    }
                }
                $checked += self::answered($results);
                $probedUrls += array_fill_keys($batch, true);
                $progress?->report($checked, $total, 'sitemap');
                $batchMilliseconds = (int) $batchStarted->diffInMilliseconds(CarbonImmutable::now());
                if ($stop !== 'complete' || $urlsPerRun !== 'max') {
                    break;
                }
            }
        }
        $reachabilityCapReached = count($probedUrls) < count($probeOrder);
        if ($stop === 'budget_cut_reading') {
            // The partly read list says nothing about the stored position.
            $rotationNext = $priorRotation;
        } elseif ($rotationNext >= count($probeOrder)) {
            $rotationNext = 0;
        }
        foreach ($documents as $document) {
            $documentIssues = $document['issues'];
            $allChecked = $document['allChecked'];
            foreach ($document['keys'] as [$urlKey, $publicEntryUrl]) {
                if ($urlIssues[$urlKey] === null) {
                    $allChecked = false;
                } else {
                    // A bot-protected URL was not verified; it cannot clear an earlier finding.
                    if (! isset($notVerifiable[$publicEntryUrl])) {
                        $checkedUrls[$publicEntryUrl] = true;
                    }
                    array_push($documentIssues, ...$urlIssues[$urlKey]);
                    array_push($issues, ...$urlIssues[$urlKey]);
                }
            }
            $sitemaps[] = ['url' => $this->publicUrl($document['url'], $secrets, $legacyCheckUrl), 'urlCount' => $document['urlCount'], 'checkedReachabilityOfAllUrls' => $allChecked, 'issuesCount' => count($documentIssues), 'issues' => array_slice($documentIssues, 0, self::MaxPerDocumentIssues)];
        }
        $issues = $this->canonicalIssues($issues);
        $limited = in_array(false, array_column($sitemaps, 'checkedReachabilityOfAllUrls'), true) || $readingLimits !== [];
        if ($baseline !== null && $discoveryComplete) {
            $baseline['issues'] = array_values(array_filter($baseline['issues'], static fn (array $issue): bool => isset($listedUrls[$issue['url']])));
        }
        $comparisonIssues = $issues;
        $observedFailure = $issues !== [];
        if (($limited || ! $discoveryComplete || $notVerifiable !== []) && $baseline !== null) {
            // A configured cap is comparable, but cannot clear findings on unobserved URLs.
            foreach ($baseline['issues'] as $issue) {
                $observed = match ($issue['type']) {
                    'sitemap.issue.invalid' => $validatedDocuments,
                    'sitemap.issue.long_location' => $fullyReadDocuments,
                    default => $checkedUrls,
                };
                if (! isset($observed[$issue['url']]) && ($limited || ! $discoveryComplete || isset($notVerifiable[$issue['url']]))) {
                    $comparisonIssues[] = $issue;
                }
            }
        }
        $issues = $this->canonicalIssues($issues);
        $comparisonIssues = $this->canonicalIssues($comparisonIssues, diagnostics: false);
        $overflow = count($comparisonIssues) > $limits['max_urls'] + $limits['max_sitemaps'];
        $comparable = ! $overflow;
        $checked = count(array_filter($urlIssues, static fn (?array $findings): bool => $findings !== null));
        // The run's own time budget, like its other limits, is a coverage note: the file being read, or the URLs it did not reach, stay unchecked.
        $budgetCut = $stop === 'budget_cut_reading' || $stop === 'budget_cut_probing';
        $timeLimit = match ($stop) {
            'budget_cut_reading' => ['phase' => 'reading', 'done' => $filesRead, 'total' => count($scheduled)],
            'budget_cut_probing', 'planned_stop' => ['phase' => 'probing', 'done' => $checked, 'total' => count($urlIssues)],
            'complete' => null,
        };
        // Open findings this run did not observe again; they are stored as carried rows only when the comparison is kept.
        $currentIdentities = array_flip(array_map(static fn (array $issue): string => json_encode(SitemapIssueCounts::identity($issue), JSON_THROW_ON_ERROR), $issues));
        $carriedCount = $comparable ? count(array_filter($comparisonIssues, static fn (array $issue): bool => ! isset($currentIdentities[json_encode($issue, JSON_THROW_ON_ERROR)]))) : 0;
        $snapshot = new SitemapSnapshot($this->publicUrl($checkUrl, $secrets, $legacyCheckUrl), count($issues), count($urlIssues), $issues !== [], $issues, $indexes, $sitemaps,
            notes: $overflow ? ['sitemap.note.comparison_limit'] : [], not_verifiable: array_values($notVerifiable),
            reading_limit: $readingLimits === [] ? null : ['urls_read' => $processedUrls, 'documents_read' => count($sitemaps) + count($indexes),
                'documents_total' => count($scheduled) + count(array_diff_key($unscheduled, $scheduled)), 'documents_total_is_minimum' => $totalUnknown,
                'limits' => array_map(static fn (string $reason): array => ['reason' => $reason, 'limit' => match ($reason) {
                    'url_limit' => $limits['max_urls'], 'sitemap_limit' => $limits['max_sitemaps'], 'depth_limit' => $limits['max_depth'],
                    'xml_bytes_limit' => $limits['max_total_xml_bytes'], 'url_bytes_limit' => $limits['max_total_url_bytes'], 'file_bytes_limit' => SitemapDocumentReader::MaxBytes,
                }], array_keys($readingLimits))], carried_count: $carriedCount, time_limit: $timeLimit);
        /** @var array<string, mixed> $row */
        $row = $snapshot->toArray();
        $unchecked = array_keys(array_diff_key($listedUrls, $checkedUrls, $notVerifiable));
        $coverage = new FindingsCoverage($discoveryComplete && ! $budgetCut, $limited || $budgetCut || ! $discoveryComplete,
            array_intersect_key($readingLimits, ['sitemap_limit' => true, 'depth_limit' => true]) !== [],
            $reachabilityCapReached || array_intersect_key($readingLimits, ['url_limit' => true, 'xml_bytes_limit' => true, 'url_bytes_limit' => true, 'file_bytes_limit' => true]) !== [],
            $budgetCut, $overflow, true, true, true, false,
            ['documents' => count($sitemaps) + count($indexes), 'discovered_urls' => count($listedUrls),
                'reachability_checked' => $checked,
                'not_verifiable' => count($notVerifiable), 'unchecked' => count($unchecked)], $limits);
        $this->store->stage($context, 'snapshot', [[...$row, 'comparisonIssues' => $comparable ? $comparisonIssues : null, 'rotation_next' => $rotationNext,
            'unchecked' => $unchecked, 'findings_coverage' => $coverage->toArray(),
            'comparison_key' => hash('sha256', json_encode([$context->url, $context->config, $context->crawlerHeaders, $limits], JSON_THROW_ON_ERROR))]]);
        $events = [];
        if ($comparable && $baseline !== null && $this->canonicalIssues($baseline['issues']) !== $comparisonIssues) {
            $new = array_column(array_map(static fn (array $issue): array => [...$issue, 'identity' => json_encode($issue, JSON_THROW_ON_ERROR)], $comparisonIssues), null, 'identity');
            $old = array_column(array_map(static fn (array $issue): array => [...$issue, 'identity' => json_encode($issue, JSON_THROW_ON_ERROR)], $this->canonicalIssues($baseline['issues'])), null, 'identity');
            $withoutIdentity = static function (array $issue): array {
                unset($issue['identity']);

                return $issue;
            };
            $newIssues = array_values(array_map($withoutIdentity, array_diff_key($new, $old)));
            $resolvedIssues = array_values(array_map($withoutIdentity, array_filter(array_diff_key($old, $new), static fn (array $issue): bool => ($notVerifiable[$issue['url']]['reason'] ?? null) !== AutomatedCheckBlockReason::BotProtection->value)));
            $diffTruncated = count($newIssues) > self::MaxEventDiffIssues || count($resolvedIssues) > self::MaxEventDiffIssues;
            $eventPayload = [
                'new' => array_slice($newIssues, 0, self::MaxEventDiffIssues),
                'resolved' => array_slice($resolvedIssues, 0, self::MaxEventDiffIssues),
            ];
            if ($diffTruncated) {
                $eventPayload['truncated'] = true;
                $eventPayload['new_count'] = count($newIssues);
                $eventPayload['resolved_count'] = count($resolvedIssues);
            }
            $events[] = new AddonEvent('sitemap.issues_changed', 'sitemap:'.$context->checkId.':'.$baseline['run_id'].':'.hash('sha256', json_encode($comparisonIssues, JSON_THROW_ON_ERROR)), 1, $eventPayload);
        }

        $hasFailures = $comparisonIssues !== [];
        $result = $hasFailures ? RunResult::Failed : RunResult::Succeeded;
        [$summary, $summaryParams] = $hasFailures
            ? ($issues === [] ? ['sitemap.summary.retained_issues', []] : SitemapIssueSummary::forSnapshot($snapshot, array_map(fn (string $url): string => $this->publicUrl($url, $secrets, $legacyCheckUrl), array_keys($scheduled))))
            : [$urlsPerRun === '0' ? 'sitemap.succeeded_structure_only' : 'sitemap.succeeded', []];

        $botProtectionCount = count(array_filter($notVerifiable, static fn (array $finding): bool => $finding['reason'] === AutomatedCheckBlockReason::BotProtection->value));
        if ($result === RunResult::Succeeded && $botProtectionCount > 0 && ! $blockedRootReason instanceof AutomatedCheckBlockReason && $rateLimitedUrls === []) {
            $summary = 'sitemap.no_verified_issues_'.($botProtectionCount === 1 ? 'one' : 'other');
            $summaryParams = ['count' => $botProtectionCount, 'presentation' => 'direct'];
        }

        $notChecked = $blockedRootReason->value ?? $unreadRoot ?? ($budgetCut ? 'time_limit' : null);
        $verifiedNothing = $notChecked !== null && $sitemaps === [] && $indexes === [] && ! $observedFailure;
        // A run cut by its time budget keeps the result of what it saw, but never resolves an incident.
        $incomplete = $notChecked !== null || $rateLimitedUrls !== [] || $budgetCut;
        if ($verifiedNothing) {
            $summary = 'sitemap.not_checked.'.$notChecked;
            $summaryParams = [];
        }

        return new CheckOutcome($result, $summary, $summaryParams, new SitemapMetrics(count($issues), count($urlIssues), $issues !== []), evidence: $snapshot->bounded(), events: $events, incomplete: $incomplete, confirmedIncompleteFailure: $incomplete && $observedFailure, availabilityFailure: $availabilityFailure, verifiedNothing: $verifiedNothing, timeBudgetReached: $budgetCut);
    }

    /**
     * Adds the next URLs of the list that this run has not probed yet until the batch holds the given number.
     *
     * @param  list<string>  $urls
     * @param  array<string, true>  $batch
     * @param  array<string, true>  $probed
     */
    private function fillBatch(array $urls, int &$next, int $size, array &$batch, array $probed): void
    {
        while (count($batch) < $size && $next < count($urls)) {
            $url = $urls[$next++];
            if (! isset($probed[$url])) {
                $batch[$url] = true;
            }
        }
    }

    /**
     * Dispatch and pacing advance the clock between budget checks.
     *
     * @phpstan-impure
     */
    private function remainingMilliseconds(CheckContext $context): int
    {
        return (int) CarbonImmutable::now()->diffInMilliseconds($context->deadline, absolute: false);
    }

    private function fetch(PacedHttpClient $client, CheckContext $context, string $method, string $url, int $maxBytes, bool $operator = false): ?FetchResult
    {
        $result = $client->fetch($this->request($context, $method, $url, $maxBytes, $operator));
        if ($result?->failure?->kind === FetchFailureKind::InvalidRequest && ($operator || $result->failure->headerName !== null || $result->failure->headerPosition !== null)) {
            throw new FetchException($result->failure);
        }

        if ($result?->failure?->kind === FetchFailureKind::TooLarge && $result->failure->status !== null && ($result->failure->status < 200 || $result->failure->status > 299)) {
            // An error status stays the answer even when its body was too large to read.
            $result = new FetchResult($result->failure->status, failure: new FetchFailure(FetchFailureKind::HttpStatus, $result->failure->status));
        }

        return $result instanceof FetchResult ? $this->classifyResponse($result) : null;
    }

    /**
     * Bounds concurrent probe batch size and trims each retained probe body to the bot-block inspection prefix
     * so fallback GETs never accumulate full HTML documents in memory.
     *
     * @param  array<string, FetchRequest>  $requests
     * @param  (\Closure(array<string, FetchResult|null>): void)|null  $afterChunk  Called between chunks with the results so far.
     * @return array<string, FetchResult|null>
     */
    private function fetchBatches(PacedHttpClient $client, array $requests, ?\Closure $afterChunk = null): array
    {
        $results = [];
        foreach (array_chunk($requests, self::MaxReachabilityBatchSize, true) as $batch) {
            if ($afterChunk instanceof \Closure && $results !== []) {
                $afterChunk($results);
            }
            foreach ($client->fetchMany($batch) as $target => $response) {
                if (! $response instanceof FetchResult) {
                    $results[(string) $target] = null;

                    continue;
                }
                $classified = $this->classifyResponse($response);
                $body = strlen($classified->body) > AutomatedCheckBlock::BODY_PREFIX_BYTES
                    ? substr($classified->body, 0, AutomatedCheckBlock::BODY_PREFIX_BYTES)
                    : $classified->body;
                $results[(string) $target] = $body === $classified->body
                    ? $classified
                    : new FetchResult(
                        status: $classified->status,
                        body: $body,
                        headers: $classified->headers,
                        failure: $classified->failure,
                        transfers: $classified->transfers,
                        effectiveUrl: $classified->effectiveUrl,
                        certificate: $classified->certificate,
                        certificateUnavailableReason: $classified->certificateUnavailableReason,
                    );
            }
        }

        return $results;
    }

    /**
     * Probes that answered; null marks one the run's deadline cut off. With $headOnly, an HTTP status failure does not
     * count yet: its fallback GET answers for that URL.
     *
     * @param  array<string, FetchResult|null>  $results
     */
    private static function answered(array $results, bool $headOnly = false): int
    {
        return count(array_filter($results, static fn (?FetchResult $result): bool => $result instanceof FetchResult
            && (! $headOnly || $result->failure?->kind !== FetchFailureKind::HttpStatus)));
    }

    /** Preserve explicit block evidence; ordinary rejected statuses keep the existing failure path. */
    private function classifyResponse(FetchResult $response): FetchResult
    {
        if ($response->failure instanceof FetchFailure || $response->status === 200 || AutomatedCheckBlock::reason($response->status, $response->headers, substr($response->body, 0, AutomatedCheckBlock::BODY_PREFIX_BYTES)) instanceof AutomatedCheckBlockReason) {
            return $response;
        }

        return new FetchResult($response->status, failure: new FetchFailure(FetchFailureKind::HttpStatus, $response->status));
    }

    private function request(CheckContext $context, string $method, string $url, int $maxBytes, bool $operator = false): FetchRequest
    {
        $site = Uri::new($context->url);
        $siteHost = TargetHost::normalize($site->getHost() ?? throw new \InvalidArgumentException('Sitemap site URL needs a host.'));
        $target = Uri::new($url);
        $targetHost = TargetHost::normalize($target->getHost() ?? throw new \InvalidArgumentException('Sitemap target URL needs a host.'));
        $headers = [];
        if ($target->withHost($targetHost)->isSameOrigin($site->withHost($siteHost))) {
            foreach ($context->crawlerHeaders as $header) {
                $headers[strtolower($header['name'])][] = $header['value'];
            }
        }

        return new FetchRequest($url, $method, $headers, maxWireBytes: $maxBytes, maxDecodedBytes: $maxBytes,
            redirects: $operator ? RedirectPolicy::Operator : RedirectPolicy::Untrusted, siteHost: $siteHost, timeoutSeconds: 10.0, acceptedStatuses: range(200, 599),
            // A listed URL or child sitemap that the guard refuses is a per-item issue; the configured sitemap URL still errors the run.
            refusalIsFinding: ! $operator);
    }

    /**
     * @param  list<string>  $secrets
     * @return list<array{url: string, type: string, kind?: string, status?: int|null, xml_reason?: string, xml_line?: int, xml_element?: string}>
     */
    private function reachabilityIssues(string $url, FetchResult $response, array $secrets, ?string $legacyCheckUrl = null): array
    {
        if ($response->failure?->kind === FetchFailureKind::InvalidRequest && ($response->failure->headerName !== null || $response->failure->headerPosition !== null)) {
            throw new FetchException($response->failure);
        }

        return ! $response->failure instanceof FetchFailure || ($response->failure->kind === FetchFailureKind::TooLarge && $response->failure->status === 200)
            ? [] : [$this->failureIssue($url, $response->failure, $secrets, $legacyCheckUrl)];
    }

    /** @param list<string> $secrets
     * @return array{url: string, type: string, kind?: string, status?: int|null, xml_reason?: string, xml_line?: int, xml_element?: string}
     */
    private function failureIssue(string $url, FetchFailure $failure, array $secrets, ?string $legacyCheckUrl = null): array
    {
        $type = match ($failure->kind) {
            FetchFailureKind::PrivateTarget, FetchFailureKind::RedirectBlocked => 'sitemap.issue.blocked',
            FetchFailureKind::InvalidRequest => 'sitemap.issue.invalid_url',
            default => 'sitemap.issue.unreachable',
        };

        return [...$this->issue($url, $type, $secrets, $legacyCheckUrl), 'kind' => $failure->kind->value, 'status' => $failure->status];
    }

    /** @param list<string> $secrets
     * @return array{url: string, type: string}
     */
    private function issue(string $url, string $type, array $secrets, ?string $legacyCheckUrl = null): array
    {
        return ['url' => $this->publicUrl($url, $secrets, $legacyCheckUrl), 'type' => $type];
    }

    /** @param list<string> $secrets */
    private function publicUrl(string $url, array $secrets, ?string $legacyCheckUrl = null): string
    {
        $uri = Uri::new($url)->withUserInfo(null)->withFragment(null);
        if ($legacyCheckUrl !== null && strcasecmp($uri->toString(), $legacyCheckUrl) === 0) {
            $uri = $uri->withQuery(null);
        }
        $public = SecretRedactor::redact($uri->toString(), $secrets);

        return strlen($public) <= 2048 ? $public : mb_strcut($public, 0, 2048, 'UTF-8').'…#sha256='.hash('sha256', $public);
    }

    /** @param list<array{url: string, type: string, kind?: string, status?: int|null, xml_reason?: string, xml_line?: int, xml_element?: string}> $issues
     * @return list<array{url: string, type: string, kind?: string, status?: int|null, xml_reason?: string, xml_line?: int, xml_element?: string}>
     */
    private function canonicalIssues(array $issues, bool $diagnostics = true): array
    {
        $unique = [];
        foreach ($issues as $issue) {
            ksort($issue);
            $identity = SitemapIssueCounts::identity($issue);
            ksort($identity);
            $key = json_encode($identity, JSON_THROW_ON_ERROR);
            $unique[$key] ??= $diagnostics ? $issue : $identity;
        }
        ksort($unique);

        return array_values($unique);
    }
}
