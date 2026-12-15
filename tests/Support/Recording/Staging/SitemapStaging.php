<?php

declare(strict_types=1);

namespace Tests\Support\Recording\Staging;

use Heptapod\Addons\Sitemap\SitemapIssueCounts;
use Heptapod\Addons\Sitemap\SitemapPersistence;
use Heptapod\Addons\Sitemap\SitemapXmlReason;
use Heptapod\Contracts\CheckContext;
use Heptapod\Contracts\Http\AutomatedCheckBlockReason;
use Heptapod\Contracts\Http\FetchFailureKind;
use Heptapod\Contracts\RunReference;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** What the engine stages and accepts for SitemapPersistence's tables in production (engine/crates/checks/src/sitemap/persistence.rs), for tests and the review seeders. */
final readonly class SitemapStaging implements RunStaging
{
    public function stage(CheckContext $context, string $dataset, array $rows): void
    {
        if ($dataset !== 'snapshot' || count($rows) !== 1) {
            throw new \InvalidArgumentException('Sitemap persistence requires one snapshot row.');
        }
        $issueRules = ['array:url,type,kind,status,xml_reason,xml_line,xml_element', 'required_array_keys:url,type'];
        $rules = [
            'checkUrl' => ['required', 'string'],
            'totalIssuesCount' => ['required', 'integer:strict', 'min:0'],
            'totalUrlCount' => ['required', 'integer:strict', 'min:0'],
            'hasIssues' => ['required', 'boolean:strict'],
            'issue_counts' => ['sometimes', 'nullable', 'array'],
            'issue_counts.*' => ['integer:strict', 'min:1'],
            'not_verifiable' => ['sometimes', 'array', 'list'],
            'unchecked' => ['sometimes', 'array', 'list'],
            'unchecked.*' => ['required', 'string'],
            'findings_coverage' => ['sometimes', 'array'],
            'comparison_key' => ['sometimes', 'string', 'size:64'],
            'rotation_next' => ['sometimes', 'integer:strict', 'min:0'],
            'carried_count' => ['sometimes', 'integer:strict', 'min:0'],
            'not_verifiable.*' => ['array:url,reason,status', 'required_array_keys:url,reason,status'],
            'not_verifiable.*.url' => ['required', 'string'],
            'not_verifiable.*.reason' => ['required', Rule::enum(AutomatedCheckBlockReason::class)],
            'not_verifiable.*.status' => ['present', 'nullable', 'integer:strict', 'min:100', 'max:999'],
            'issues' => ['present', 'array', 'list'],
            'issues.*' => $issueRules,
            'issues.*.url' => ['required', 'string'],
            'issues.*.type' => ['required', 'string', Rule::in(SitemapIssueCounts::Types)],
            'comparisonIssues' => ['present', 'nullable', 'array', 'list'],
            'notes' => ['present', 'array', 'list'],
            'notes.*' => [Rule::in(['sitemap.note.comparison_limit', 'sitemap.not_published'])],
            'reading_limit' => ['sometimes', 'nullable', 'array:urls_read,documents_read,documents_total,documents_total_is_minimum,limits', 'required_array_keys:urls_read,documents_read,documents_total,documents_total_is_minimum,limits'],
            'reading_limit.urls_read' => ['integer:strict', 'min:0'],
            'reading_limit.documents_read' => ['integer:strict', 'min:0'],
            'reading_limit.documents_total' => ['integer:strict', 'min:1'],
            'reading_limit.documents_total_is_minimum' => ['boolean:strict'],
            'reading_limit.limits' => ['array', 'list'],
            'reading_limit.limits.*' => ['array:reason,limit', 'required_array_keys:reason,limit'],
            'reading_limit.limits.*.reason' => [Rule::in(['url_limit', 'sitemap_limit', 'depth_limit', 'xml_bytes_limit', 'url_bytes_limit', 'file_bytes_limit'])],
            'reading_limit.limits.*.limit' => ['integer:strict', 'min:1'],
            'time_limit' => ['sometimes', 'nullable', 'array:phase,done,total', 'required_array_keys:phase,done,total'],
            'time_limit.phase' => [Rule::in(['reading', 'probing'])],
            'time_limit.done' => ['integer:strict', 'min:0', 'lte:time_limit.total'],
            'time_limit.total' => ['integer:strict', 'min:0'],
            'comparisonIssues.*' => $issueRules,
            'comparisonIssues.*.url' => ['required', 'string'],
            'comparisonIssues.*.type' => ['required', 'string'],
            'sitemapIndexes' => ['present', 'array', 'list'],
            'sitemapIndexes.*' => ['array:url,issues'],
            'sitemapIndexes.*.url' => ['required', 'string'],
            'sitemapIndexes.*.issues' => ['present', 'array', 'list'],
            'sitemapIndexes.*.issues.*' => $issueRules,
            'sitemapIndexes.*.issues.*.url' => ['required', 'string'],
            'sitemapIndexes.*.issues.*.type' => ['required', 'string', Rule::in(SitemapIssueCounts::Types)],
            'sitemaps' => ['present', 'array', 'list'],
            'sitemaps.*' => ['array:url,urlCount,checkedReachabilityOfAllUrls,issuesCount,issues'],
            'sitemaps.*.url' => ['required', 'string'],
            'sitemaps.*.urlCount' => ['required', 'integer:strict', 'min:0'],
            'sitemaps.*.checkedReachabilityOfAllUrls' => ['required', 'boolean:strict'],
            'sitemaps.*.issuesCount' => ['required', 'integer:strict', 'min:0'],
            'sitemaps.*.issues' => ['present', 'array', 'list'],
            'sitemaps.*.issues.*' => $issueRules,
            'sitemaps.*.issues.*.url' => ['required', 'string'],
            'sitemaps.*.issues.*.type' => ['required', 'string', Rule::in(SitemapIssueCounts::Types)],
        ];
        foreach (['issues.*', 'comparisonIssues.*', 'sitemapIndexes.*.issues.*', 'sitemaps.*.issues.*'] as $prefix) {
            $rules[$prefix.'.xml_reason'] = ['required_with:'.$prefix.'.xml_line,'.$prefix.'.xml_element', 'prohibited_unless:'.$prefix.'.type,sitemap.issue.invalid', Rule::enum(SitemapXmlReason::class)];
            $rules[$prefix.'.xml_line'] = ['required_with:'.$prefix.'.xml_reason', 'integer:strict', 'min:1'];
            $rules[$prefix.'.xml_element'] = ['required_if:'.$prefix.'.xml_reason,root,child', 'prohibited_unless:'.$prefix.'.xml_reason,root,child', 'string', 'max:40', 'regex:/^[a-zA-Z0-9:_-]+$/D'];
            // Comparison issues come from the stored baseline, which a newer release may have written; this run's own are strict.
            $rules[$prefix.'.kind'] = ['sometimes', $prefix === 'comparisonIssues.*' ? 'string' : Rule::enum(FetchFailureKind::class)];
            $rules[$prefix.'.status'] = ['sometimes', 'nullable', 'integer:strict', 'min:100', 'max:999'];
        }
        /** @var array{checkUrl: string, rotation_next?: int, totalIssuesCount: int, totalUrlCount: int, hasIssues: bool, issues: list<array{url: string, type: string, kind?: string, status?: int|null, xml_reason?: string, xml_line?: int, xml_element?: string}>, comparisonIssues: list<array{url: string, type: string, kind?: string, status?: int|null, xml_reason?: string, xml_line?: int, xml_element?: string}>|null, not_verifiable?: list<array{url: string, reason: string, status: int|null}>, unchecked?: list<string>, findings_coverage?: array<string, mixed>, comparison_key?: string, issue_counts?: array<string, int>|null} $snapshot */
        $snapshot = Validator::make($rows[0], $rules)->validate();
        $counts = $snapshot['issue_counts'] ?? null;
        $totalIssuesCount = $snapshot['totalIssuesCount'];
        if ($counts !== null) {
            SitemapIssueCounts::validate($counts, $totalIssuesCount);
        }
        $comparisonIssues = $snapshot['comparisonIssues'];
        unset($snapshot['comparisonIssues']);
        $coverage = $snapshot['findings_coverage'] ?? null;
        $comparisonKey = $snapshot['comparison_key'] ?? null;
        $findingRows = [];
        $seen = [];
        foreach ([...$snapshot['issues'], ...($comparisonIssues ?? [])] as $index => $issue) {
            $issue = SitemapIssueCounts::identity($issue);
            ksort($issue);
            $identity = json_encode($issue, JSON_THROW_ON_ERROR);
            if (isset($seen[$identity])) {
                continue;
            }
            $seen[$identity] = true;
            $status = in_array($issue['type'], SitemapPersistence::CoverageLimitTypes, true) ? 'coverage_limit' : 'broken';
            // One classification for the rows, the headline and the mail: an issue of this run is current; an open finding it did not observe again is carried.
            $findingRows[] = ['identity' => $issue, 'status' => $status, 'carried_forward' => $index >= count($snapshot['issues'])];
        }
        foreach ($snapshot['not_verifiable'] ?? [] as $finding) {
            $findingRows[] = ['identity' => $finding, 'status' => 'not_verifiable', 'carried_forward' => false];
        }
        foreach ($snapshot['unchecked'] ?? [] as $url) {
            $findingRows[] = ['identity' => ['url' => $url, 'reason' => 'not_checked'], 'status' => 'unchecked', 'carried_forward' => false];
        }
        unset($snapshot['unchecked'], $snapshot['findings_coverage'], $snapshot['comparison_key']);
        // The compatibility projection remains capped; the complete rows were assembled before this slice.
        $snapshot['not_verifiable'] = array_slice($snapshot['not_verifiable'] ?? [], 0, 50);
        DB::transaction(function () use ($context, $snapshot, $comparisonIssues, $coverage, $comparisonKey, $findingRows): void {
            SnapshotStaging::stage('sitemap_snapshots', $context, [
                'site_id' => $context->siteId, 'check_id' => $context->checkId,
                'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                'comparison_issues' => $comparisonIssues === null ? null : json_encode($comparisonIssues, JSON_THROW_ON_ERROR),
                'created_at' => now()->format('Y-m-d H:i:s.uP'),
                'findings_coverage' => $coverage === null ? null : json_encode($coverage, JSON_THROW_ON_ERROR),
                'comparison_key' => $comparisonKey,
            ]);
            $id = DB::table('sitemap_snapshots')->where('run_id', $context->runId)->where('claim_token', $context->claimToken)->value('id');
            DB::table('sitemap_findings')->where('snapshot_id', $id)->delete();
            foreach (array_chunk($findingRows, 1000) as $batchIndex => $batch) {
                DB::statement("INSERT INTO sitemap_findings (snapshot_id, position, identity, identity_hash, status, issue_code, http_status, kind, url, reason, carried_forward)
                    SELECT ?, ? + finding.position, finding.row->'identity', encode(sha256(convert_to((finding.row->'identity')::text, 'UTF8')), 'hex'),
                        finding.row->>'status', finding.row->'identity'->>'type', (finding.row->'identity'->>'status')::smallint,
                        finding.row->'identity'->>'kind', finding.row->'identity'->>'url', finding.row->'identity'->>'reason', (finding.row->>'carried_forward')::boolean
                    FROM jsonb_array_elements(?::jsonb) WITH ORDINALITY finding(row, position)", [$id, $batchIndex * 1000, json_encode($batch, JSON_THROW_ON_ERROR)]);
            }
        });
    }

    public function finalize(RunReference $run, string $claimToken): void
    {
        // Accepted transport errors can have no staged snapshot.
        SnapshotStaging::finalize('sitemap_snapshots', $run, $claimToken);
    }
}
