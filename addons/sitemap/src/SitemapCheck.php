<?php

declare(strict_types=1);

namespace Heptapod\Addons\Sitemap;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\CheckConfigAttention;
use Heptapod\Contracts\CheckDefinition;
use Heptapod\Contracts\CheckDetailProvider;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckRunPresentationData;
use Heptapod\Contracts\CheckRunPresentationInput;
use Heptapod\Contracts\CheckRunPresentationPartData;
use Heptapod\Contracts\CheckRunPresenter;
use Heptapod\Contracts\CheckType;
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
use Heptapod\Contracts\StoredValue;

final readonly class SitemapCheck implements CheckConfigAttention, CheckDetailProvider, CheckRunPresenter, CheckType, MailEvidenceProvider
{
    public function __construct(private SitemapPersistence $store) {}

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
}
