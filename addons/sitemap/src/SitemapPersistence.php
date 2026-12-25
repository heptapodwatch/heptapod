<?php

declare(strict_types=1);

namespace Heptapod\Addons\Sitemap;

use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckRunPresentationPartData;
use Heptapod\Contracts\Findings\AvailableFindingsSnapshot;
use Heptapod\Contracts\Findings\FindingsFilter;
use Heptapod\Contracts\Findings\FindingsPage;
use Heptapod\Contracts\Findings\FindingsPosition;
use Heptapod\Contracts\Findings\FindingStatus;
use Heptapod\Contracts\Findings\FindingsView;
use Heptapod\Contracts\Findings\UnavailableFindingsSnapshot;
use Heptapod\Contracts\FindingsExportProvider;
use Heptapod\Contracts\FindingsQueryProvider;
use Heptapod\Contracts\HistoryCompaction;
use Heptapod\Contracts\HistoryPrune;
use Heptapod\Contracts\ListPaging;
use Heptapod\Contracts\PaginationData;
use Heptapod\Contracts\RunPersistence;
use Heptapod\Contracts\RunReference;
use Heptapod\Contracts\StagedSnapshots;
use Heptapod\Contracts\StoredValue;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;

final readonly class SitemapPersistence implements FindingsExportProvider, FindingsQueryProvider, HistoryCompaction, RunPersistence
{
    /** Issues that describe how far the check got, not a broken URL. */
    public const array CoverageLimitTypes = ['sitemap.issue.time_limit', 'sitemap.issue.url_limit', 'sitemap.issue.recursion_limit'];

    public function __construct(private SitemapFindingsQuery $findings, private ListPaging $paging) {}

    /**
     * One page of the run's findings (list `findings`: its issues, then the open findings it carried forward) and
     * not-verifiable rows (list `not_verifiable`), in their recorded order; null for a run without a retained snapshot
     * (older runs keep their bounded evidence).
     *
     * @return array{issues: list<array{url: string, type: string, kind?: string, status?: int|null, xml_reason?: string, xml_line?: int, xml_element?: string, carried_forward: bool}>, issues_pagination: PaginationData, not_verifiable: list<array{url: string, reason: string, status: int|null}>, not_verifiable_pagination: PaginationData}|null
     */
    public function detailPages(int $checkId, RunReference $run): ?array
    {
        $snapshot = DB::table('sitemap_snapshots')->where('check_id', $checkId)->where('run_id', $run->id)
            ->where('run_ended_at', $run->endedAt->format('Y-m-d H:i:s.uP'))->value('id');
        if (! is_int($snapshot)) {
            return null;
        }
        $issues = $this->paging->paginate(DB::table('sitemap_findings')->where('snapshot_id', $snapshot)
            ->whereIn('status', [FindingStatus::Broken->value, FindingStatus::CoverageLimit->value])->orderBy('id')->select(['identity', 'issue_code', 'carried_forward']), 'findings');
        $notVerifiable = $this->paging->paginate(DB::table('sitemap_findings')->where('snapshot_id', $snapshot)
            ->where('status', 'not_verifiable')->orderBy('id')->select('identity'), 'not_verifiable');
        $issueRows = [];
        $invalidUrls = [];
        foreach ($issues->items() as $row) {
            /** @var \stdClass&object{identity: string, issue_code: string, carried_forward: bool|null} $row */
            /** @var array{url: string, type: string, kind?: string, status?: int|null} $issue */
            $issue = json_decode($row->identity, true, flags: JSON_THROW_ON_ERROR);
            if ($row->issue_code === 'sitemap.issue.invalid') {
                $invalidUrls[] = $issue['url'];
            }
            $issueRows[] = [...$issue, 'carried_forward' => $row->carried_forward === true];
        }
        if ($invalidUrls !== []) {
            $xmlDiagnostics = $this->xmlDiagnostics($snapshot, $invalidUrls);
            foreach ($issueRows as &$issueRow) {
                if ($issueRow['type'] === 'sitemap.issue.invalid') {
                    $issueRow = [...$issueRow, ...($xmlDiagnostics[$issueRow['url']] ?? [])];
                }
            }
            unset($issueRow);
        }
        $notVerifiableRows = [];
        foreach ($notVerifiable->items() as $row) {
            /** @var \stdClass&object{identity: string} $row */
            /** @var array{url: string, reason: string, status?: int|null} $finding */
            $finding = json_decode($row->identity, true, flags: JSON_THROW_ON_ERROR);
            $notVerifiableRows[] = ['url' => $finding['url'], 'reason' => $finding['reason'], 'status' => $finding['status'] ?? null];
        }

        return ['issues' => $issueRows, 'issues_pagination' => PaginationData::fromPaginator($issues),
            'not_verifiable' => $notVerifiableRows, 'not_verifiable_pagination' => PaginationData::fromPaginator($notVerifiable)];
    }

    public function latest(CheckKey $type, int $checkId): ?RunReference
    {
        return $this->findings->latest($type, $checkId);
    }

    public function snapshot(CheckKey $type, int $checkId, RunReference $run): AvailableFindingsSnapshot|UnavailableFindingsSnapshot
    {
        return $this->findings->snapshot($type, $checkId, $run);
    }

    public function page(AvailableFindingsSnapshot $snapshot, FindingsFilter $filter, ?AvailableFindingsSnapshot $baseline, ?FindingsPosition $after, int $limit): FindingsPage|UnavailableFindingsSnapshot
    {
        return $this->findings->page($snapshot, $filter, $baseline, $after, $limit);
    }

    /** @return array{run_id: int, issues: list<array{url: string, type: string, kind?: string, status?: int|null, xml_reason?: string, xml_line?: int, xml_element?: string}>}|null */
    public function baseline(int $checkId): ?array
    {
        $row = DB::table('sitemap_snapshots')->where('check_id', $checkId)->whereNotNull('run_ended_at')
            ->whereNotNull('comparison_issues')
            ->whereJsonDoesntContain('snapshot->issues', [['type' => 'sitemap.issue.time_limit']])
            ->orderByDesc('run_ended_at')->orderByDesc('run_id')->first(['run_id', 'comparison_issues']);
        if ($row === null) {
            return null;
        }
        /** @var \stdClass&object{run_id: int, comparison_issues: string} $row */
        /** @var list<array{url: string, type: string, kind?: string, status?: int|null, xml_reason?: string, xml_line?: int, xml_element?: string}> $issues */
        $issues = json_decode($row->comparison_issues, true, flags: JSON_THROW_ON_ERROR);

        return ['run_id' => $row->run_id, 'issues' => $issues];
    }

    public function exportFindings(CheckKey $type, int $checkId, RunReference $run, FindingsView $view = FindingsView::Raw): ?iterable
    {
        if ($type !== CheckKey::Sitemap) {
            throw new \InvalidArgumentException('Sitemap export requires a sitemap check.');
        }
        $snapshot = DB::table('sitemap_snapshots')->where('check_id', $checkId)->where('run_id', $run->id)
            ->where('run_ended_at', $run->endedAt->format('Y-m-d H:i:s.uP'))->sharedLock()->first(['id']);
        if ($snapshot === null) {
            return null;
        }
        /** @var \stdClass&object{id: int} $snapshot */

        return (function () use ($snapshot): \Generator {
            $xmlDiagnostics = null;
            $lastId = 0;
            $streamed = false;
            do {
                $rows = DB::table('sitemap_findings')
                    ->where('snapshot_id', $snapshot->id)
                    ->where('id', '>', $lastId)
                    ->orderBy('id')
                    ->limit(250)
                    ->get(['id', 'status', 'issue_code', 'identity', 'carried_forward']);
                foreach ($rows as $row) {
                    /** @var \stdClass&object{id: int, status: string, issue_code: string|null, identity: string, carried_forward: bool|null} $row */
                    $lastId = $row->id;
                    $streamed = true;
                    // A status only a newer release writes (no CHECK constraint) leaves its row out of the export.
                    $findingStatus = FindingStatus::tryFrom($row->status);
                    if ($findingStatus === null) {
                        StoredValue::unknown('sitemap_findings.status', $row->status);

                        continue;
                    }
                    if ($findingStatus === FindingStatus::NotVerifiable) {
                        /** @var array{url: string, reason: string} $finding */
                        $finding = json_decode($row->identity, true, flags: JSON_THROW_ON_ERROR);
                        yield ['url' => $finding['url'], 'result' => (string) __('sitemap.not_verifiable.'.$finding['reason']), 'status' => FindingStatus::NotVerifiable,
                            'found_on' => null, 'link_text' => null, 'first_seen_at' => null, 'after_first_complete_crawl' => false];

                        continue;
                    }
                    if ($findingStatus === FindingStatus::Unchecked) {
                        /** @var array{url: string, reason?: string} $finding */
                        $finding = json_decode($row->identity, true, flags: JSON_THROW_ON_ERROR);
                        yield ['url' => $finding['url'], 'result' => (string) __('Not checked'), 'status' => FindingStatus::Unchecked,
                            'found_on' => null, 'link_text' => null, 'first_seen_at' => null, 'after_first_complete_crawl' => false];

                        continue;
                    }
                    /** @var array{url: string, type?: string, kind?: string, status?: int|null, xml_reason?: string, xml_line?: int, xml_element?: string} $issue */
                    $issue = json_decode($row->identity, true, flags: JSON_THROW_ON_ERROR);
                    if ($row->issue_code === 'sitemap.issue.invalid') {
                        $xmlDiagnostics ??= $this->xmlDiagnostics($snapshot->id);
                        if (isset($xmlDiagnostics[$issue['url']])) {
                            $issue = [...$issue, ...$xmlDiagnostics[$issue['url']]];
                        }
                    }
                    yield $this->exportIssueRow($issue, $findingStatus, $row->carried_forward === true);
                }
            } while ($rows->count() === 250);

            if ($streamed) {
                return;
            }

            // Legacy snapshots predating sitemap_findings keep their issues and up to 50 not-verifiable rows in snapshot JSON.
            $offset = 0;
            do {
                $rows = DB::select("SELECT finding.issue::text AS issue FROM sitemap_snapshots AS snapshot
                    CROSS JOIN LATERAL jsonb_array_elements(COALESCE(snapshot.snapshot->'issues', '[]'::jsonb)) WITH ORDINALITY AS finding(issue, position)
                    WHERE snapshot.id = ? ORDER BY finding.position LIMIT 250 OFFSET ?", [$snapshot->id, $offset]);
                foreach ($rows as $row) {
                    /** @var \stdClass&object{issue: string} $row */
                    /** @var array{url: string, type?: string, kind?: string, status?: int|null, xml_reason?: string, xml_line?: int, xml_element?: string} $issue */
                    $issue = json_decode($row->issue, true, flags: JSON_THROW_ON_ERROR);
                    if (! isset($issue['type'])) {
                        throw new \LogicException('Sitemap finding requires a type.');
                    }
                    yield $this->exportIssueRow($issue, in_array($issue['type'], self::CoverageLimitTypes, true) ? FindingStatus::CoverageLimit : FindingStatus::Broken);
                }
                $offset += count($rows);
            } while (count($rows) === 250);

            $legacyRows = DB::select("SELECT finding.row::text AS row FROM sitemap_snapshots AS snapshot
                CROSS JOIN LATERAL jsonb_array_elements(COALESCE(snapshot.snapshot->'not_verifiable', '[]'::jsonb)) WITH ORDINALITY AS finding(row, position)
                WHERE snapshot.id = ? ORDER BY finding.position", [$snapshot->id]);
            foreach ($legacyRows as $row) {
                /** @var \stdClass&object{row: string} $row */
                /** @var array{url: string, reason: string} $finding */
                $finding = json_decode($row->row, true, flags: JSON_THROW_ON_ERROR);
                yield ['url' => $finding['url'], 'result' => (string) __('sitemap.not_verifiable.'.$finding['reason']), 'status' => FindingStatus::NotVerifiable,
                    'found_on' => null, 'link_text' => null, 'first_seen_at' => null, 'after_first_complete_crawl' => false];
            }
        })();
    }

    /**
     * @param  array{url: string, type?: string, kind?: string, status?: int|null, xml_reason?: string, xml_line?: int, xml_element?: string}  $issue
     * @return array{url: string, result: string, status: FindingStatus, found_on: null, link_text: null, first_seen_at: null, after_first_complete_crawl: false}
     */
    private function exportIssueRow(array $issue, FindingStatus $findingStatus, bool $carried = false): array
    {
        if (! isset($issue['type'])) {
            throw new \LogicException('Sitemap finding requires a type.');
        }
        $status = isset($issue['kind']) && $issue['kind'] !== 'http_status'
            ? __('sitemap.status.'.$issue['kind']) : ($issue['status'] ?? __($issue['type']));
        $xmlProblem = SitemapXmlProblem::presentation($issue);
        $problem = $xmlProblem instanceof CheckRunPresentationPartData ? __($xmlProblem->key, $xmlProblem->localizedParams(Lang::locale())) : (($issue['kind'] ?? null) === 'tls' && ! str_starts_with($issue['type'], 'causes.tls.')
            ? __('TLS certificate verification failed') : __($issue['type']));
        if ($xmlProblem instanceof CheckRunPresentationPartData) {
            $status = $problem;
        }
        if ((! is_string($status) && ! is_int($status)) || ! is_string($problem)) {
            throw new \LogicException('Sitemap finding translations must be text.');
        }

        $result = (string) $status === $problem ? (string) $status : $status.' · '.$problem;

        return ['url' => $issue['url'], 'result' => $carried ? $result.' · '.__('sitemap.not_rechecked') : $result,
            'status' => $findingStatus, 'found_on' => null, 'link_text' => null, 'first_seen_at' => null, 'after_first_complete_crawl' => false];
    }

    /**
     * @param  list<string>|null  $urls  Only these documents; null reads every invalid document of the snapshot.
     * @return array<string, array{xml_reason?: string, xml_line?: int, xml_element?: string}>
     */
    private function xmlDiagnostics(int $snapshotId, ?array $urls = null): array
    {
        $rows = DB::select("SELECT finding.issue::text AS issue FROM sitemap_snapshots AS snapshot
            CROSS JOIN LATERAL jsonb_array_elements(COALESCE(snapshot.snapshot->'issues', '[]'::jsonb)) AS finding(issue)
            WHERE snapshot.id = ? AND finding.issue->>'type' = 'sitemap.issue.invalid'"
            .($urls === null ? '' : " AND finding.issue->>'url' IN (".implode(', ', array_fill(0, count($urls), '?')).')'), [$snapshotId, ...($urls ?? [])]);
        $diagnostics = [];
        foreach ($rows as $row) {
            /** @var \stdClass&object{issue: string} $row */
            /** @var array{url?: string, xml_reason?: string, xml_line?: int, xml_element?: string} $issue */
            $issue = json_decode($row->issue, true, flags: JSON_THROW_ON_ERROR);
            if (isset($issue['url'], $issue['xml_reason'])) {
                $diagnostics[$issue['url']] = array_intersect_key($issue, array_flip(['xml_reason', 'xml_line', 'xml_element']));
            }
        }

        return $diagnostics;
    }

    public function purgeCheck(int $checkId, int $limit): int
    {
        // Findings before their snapshots, finished ones only.
        $findings = DB::delete('DELETE FROM sitemap_findings WHERE ctid = ANY(ARRAY(SELECT ctid FROM sitemap_findings
            WHERE snapshot_id IN (SELECT id FROM sitemap_snapshots WHERE check_id = ? AND run_ended_at IS NOT NULL) LIMIT ?))', [$checkId, $limit]);

        return $findings > 0 ? $findings : StagedSnapshots::purge('sitemap_snapshots', $checkId, $limit);
    }

    public function prunedTables(): array
    {
        return ['sitemap_snapshots', 'sitemap_findings'];
    }

    public function historyPrunes(): array
    {
        return [new HistoryPrune('sitemap_snapshots', baselinePer: 'check_id', baselineFilters: [
            static fn (Builder $accepted): Builder => $accepted,
            static fn (Builder $accepted): Builder => $accepted->whereNotNull('comparison_issues')->whereJsonDoesntContain('snapshot->issues', [['type' => 'sitemap.issue.time_limit']])])];
    }

    /**
     * The unchecked URLs of a rotating check (one row per listed URL the run did not reach) only stay with the check's two
     * latest finished snapshots; an older snapshot keeps its other findings and says that its unchecked rows are gone.
     */
    public function compactHistory(): int
    {
        return DB::transaction(static function (): int {
            // A snapshot an export or findings page still share-locks is skipped until a later run; it is never waited for.
            $id = DB::scalar(<<<'SQL'
                SELECT snapshot.id FROM sitemap_snapshots AS snapshot
                WHERE snapshot.run_ended_at IS NOT NULL AND (snapshot.findings_coverage->>'unchecked_rows_available')::boolean
                    AND EXISTS (SELECT 1 FROM sitemap_findings AS finding WHERE finding.snapshot_id = snapshot.id AND finding.status = 'unchecked')
                    AND (SELECT count(*) FROM (SELECT 1 FROM sitemap_snapshots AS newer WHERE newer.check_id = snapshot.check_id
                        AND (newer.run_ended_at, newer.run_id) > (snapshot.run_ended_at, snapshot.run_id) LIMIT 2) AS newer) = 2
                ORDER BY snapshot.id LIMIT 1 FOR UPDATE OF snapshot SKIP LOCKED
                SQL);
            if (! is_int($id)) {
                return 0;
            }
            DB::update("UPDATE sitemap_snapshots SET findings_coverage = jsonb_set(findings_coverage, '{unchecked_rows_available}', 'false') WHERE id = ?", [$id]);

            return DB::delete("DELETE FROM sitemap_findings WHERE snapshot_id = ? AND status = 'unchecked'", [$id]);
        });
    }

    public function discard(int $runId, string $claimToken): void
    {
        StagedSnapshots::discard('sitemap_snapshots', $runId, $claimToken);
    }
}
