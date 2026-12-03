<?php

declare(strict_types=1);

namespace Heptapod\Addons\Crawl;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\FindingReclassificationPlan;
use Heptapod\Contracts\FindingReclassifier;
use Heptapod\Contracts\RunReference;
use Heptapod\Contracts\RunResult;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Brings the latest crawl snapshot of each check under LinkClassificationPolicy::VERSION: relabels a legacy one and starts its
 * external DNS and TLS handshake failures where their retained history does. Older snapshots keep the read-time fallback.
 */
final class CrawlReclassifier implements FindingReclassifier
{
    private ?bool $versioned = null;

    public function policyVersion(): int
    {
        return LinkClassificationPolicy::VERSION;
    }

    public function pendingChecks(): array
    {
        // Snapshots of deleted checks stay until pruning; they have nothing to reclassify.
        $latest = DB::table('crawl_snapshots')->selectRaw('DISTINCT ON (check_id) check_id, '.($this->versioned() ? 'classification_policy_version' : 'NULL::smallint AS classification_policy_version'))
            ->whereNotNull('run_ended_at')->whereExists(static fn (Builder $check): Builder => $check->from('checks')->whereColumn('checks.id', 'crawl_snapshots.check_id'))
            ->orderBy('check_id')->orderByDesc('run_ended_at')->orderByDesc('run_id');

        /** @var list<int> */
        return DB::query()->fromSub($latest, 'latest')->where(static fn (Builder $version): Builder => $version->whereNull('classification_policy_version')->orWhere('classification_policy_version', '<', LinkClassificationPolicy::VERSION))->orderBy('check_id')->pluck('check_id')->map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : throw new \LogicException('Check id must be numeric.'))->all();
    }

    public function plan(int $checkId): ?FindingReclassificationPlan
    {
        $snapshot = $this->snapshot(DB::table('crawl_snapshots')->where('check_id', $checkId)->whereNotNull('run_ended_at')->orderByDesc('run_ended_at')->orderByDesc('run_id'));
        if ($snapshot === null || $snapshot['policy_version'] === LinkClassificationPolicy::VERSION) {
            return null;
        }
        // Raw retention may have dropped the run of a still retained baseline (e.g. a paused check): relabel the snapshot only.
        $run = DB::table('check_runs')->where('check_id', $checkId)->where('id', $snapshot['run']->id)
            ->where('ended_at', $snapshot['run']->endedAt->format('Y-m-d H:i:s.uP'))->first(['result', 'summary', 'metrics', 'evidence']);
        /** @var (\stdClass&object{result: string, summary: string, metrics: string|null, evidence: string|null})|null $run */
        /** @var array<string, mixed> $metrics */
        $metrics = $run?->metrics === null ? [] : json_decode($run->metrics, true, flags: JSON_THROW_ON_ERROR);
        /** @var array<string, mixed> $evidence */
        $evidence = $run?->evidence === null ? [] : json_decode($run->evidence, true, flags: JSON_THROW_ON_ERROR);
        $evaluated = $snapshot['evaluated'];
        $before = $run === null ? null : RunResult::from($run->result);
        $complete = ($evidence['crawl_truncated'] ?? true) === false && ($evidence['comparison_limit_reached'] ?? false) === false;
        // Version 1 labels hold under version 2, which only adds the persistent labels; apply() starts the failure streaks.
        if ($snapshot['policy_version'] !== null) {
            return new FindingReclassificationPlan($checkId, $snapshot['id'], $snapshot['run'], LinkClassificationPolicy::VERSION, [], $evaluated, [], false, $before, $before, null, $metrics, [], $complete);
        }
        $labels = [];
        $newlyNotVerifiable = [];
        $findings = [];
        foreach (DB::table('crawl_findings')->where('snapshot_id', $snapshot['id'])->orderBy('id')->get(['id', 'crawled_url', 'status_code', 'error_message', 'internal', 'type']) as $row) {
            /** @var \stdClass&object{id: int, crawled_url: string, status_code: int|null, error_message: string|null, internal: bool, type: string} $row */
            $label = LinkClassificationPolicy::legacyLabel($row->status_code, $row->error_message, $row->internal);
            if ($label !== $row->error_message && $label !== null) {
                $labels[$row->id] = $label;
                if (LinkClassificationPolicy::notVerifiable($label, $row->internal)) {
                    $newlyNotVerifiable[hash('sha256', $row->crawled_url)] = true;
                }
            }
            $findings[] = new CrawlFinding($row->crawled_url, $row->crawled_url, $row->status_code, null, null, null, $row->type, $label, $row->internal);
        }
        if (DB::table('checks')->where('id', $checkId)->value('type') !== CheckKey::BrokenLinks->value) {
            return new FindingReclassificationPlan($checkId, $snapshot['id'], $snapshot['run'], LinkClassificationPolicy::VERSION, [], $evaluated, $labels, false, $before, $before, null, $metrics, [], false);
        }
        $counted = array_fill_keys($evaluated, true);
        $stillBroken = [];
        foreach ($findings as $finding) {
            $id = hash('sha256', $finding->crawled_url);
            if (isset($counted[$id]) && $finding->broken()) {
                $stillBroken[$id] = true;
            }
        }
        // Relabeled = counted identities the policy turned Not verifiable; other uncounted rows (e.g. unchanged unchecked ones) are not part of it.
        $relabeled = array_values(array_filter($evaluated, static fn (string $id): bool => ! isset($stillBroken[$id]) && isset($newlyNotVerifiable[$id])));
        $remaining = array_values(array_diff($evaluated, $relabeled));
        $remainingFindings = array_filter($findings, static fn (CrawlFinding $finding): bool => isset($stillBroken[hash('sha256', $finding->crawled_url)]));
        $brokenInternal = count(array_filter($remainingFindings, static fn (CrawlFinding $finding): bool => $finding->internal));
        $unconfirmed = array_any($findings, static fn (CrawlFinding $finding): bool => LinkClassificationPolicy::unchecked($finding->error_message) || $finding->error_message === 'rate_limited');
        $nothingRemains = $stillBroken === [] && ! $unconfirmed;
        // Only an observed Warning that nothing else explains turns into OK; Failed (internal) and incomplete runs keep their result.
        $after = $before === RunResult::Warning && $relabeled !== [] && $complete && $nothingRemains && $brokenInternal === 0 ? RunResult::Succeeded : $before;
        $externalNotVerifiable = array_values(array_filter($findings, static fn (CrawlFinding $finding): bool => ! $finding->internal && LinkClassificationPolicy::notVerifiable($finding->error_message, false)));
        $refused = array_values(array_filter($externalNotVerifiable, static fn (CrawlFinding $finding): bool => in_array($finding->error_message, LinkClassificationPolicy::REFUSALS, true)));
        $unverified = array_values(array_filter($externalNotVerifiable, static fn (CrawlFinding $finding): bool => ! in_array($finding->error_message, LinkClassificationPolicy::REFUSALS, true)));
        $notVerifiable = array_filter($findings, static fn (CrawlFinding $finding): bool => LinkClassificationPolicy::notVerifiable($finding->error_message, $finding->internal));
        $notVerifiableReasons = [];
        foreach ($notVerifiable as $finding) {
            $label = $finding->error_message ?? throw new \LogicException('Not-verifiable finding without a label.');
            $notVerifiableReasons[$label] = ($notVerifiableReasons[$label] ?? 0) + 1;
        }
        $evidencePatch = [
            'finding_ids' => array_slice(array_keys($stillBroken), 0, 10), 'truncated' => count($stillBroken) > 10,
            'not_verifiable_count' => count($notVerifiable),
            'not_verifiable_reasons' => $notVerifiableReasons,
            'external_refused_count' => count($refused), 'external_refused_reason' => $this->sharedReason($refused),
            'external_not_verifiable_count' => count($unverified), 'external_not_verifiable_reason' => $this->sharedReason($unverified),
        ];
        $metrics = [...$metrics, 'broken_internal' => $brokenInternal, 'broken_external' => count($remainingFindings) - $brokenInternal];

        return new FindingReclassificationPlan($checkId, $snapshot['id'], $snapshot['run'], LinkClassificationPolicy::VERSION, $relabeled, $remaining, $labels, $nothingRemains,
            $before, $after, $after !== $before && $run?->summary === 'broken_links.'.$before?->value ? 'broken_links.'.$after?->value : null, $metrics, $evidencePatch, $complete);
    }

    public function apply(FindingReclassificationPlan $plan): void
    {
        // A version 1 snapshot keeps the reclassified identities its evaluations carry.
        $updated = DB::table('crawl_snapshots')
            ->where(static fn (Builder $version): Builder => $version->whereNull('classification_policy_version')->orWhere('classification_policy_version', '<', $plan->policyVersion))
            ->where('id', $plan->snapshotId)->update(['classification_policy_version' => $plan->policyVersion, 'evaluated_finding_ids' => json_encode($plan->remainingFindingIds, JSON_THROW_ON_ERROR),
                ...($plan->relabeledFindingIds === [] ? [] : ['reclassified_finding_ids' => json_encode($plan->relabeledFindingIds, JSON_THROW_ON_ERROR)])]);
        if ($updated !== 1) {
            throw new \LogicException("Crawl snapshot {$plan->snapshotId} was already reclassified.");
        }
        foreach ($plan->labels as $id => $label) {
            DB::table('crawl_findings')->where('id', $id)->where('snapshot_id', $plan->snapshotId)->update(['error_message' => $label]);
        }
        // A failure history already proves persistent is reported by the next regular evaluation, with its usual alerts.
        if ($this->startFailureStreaks($plan->checkId, $plan->snapshotId, $plan->run)) {
            DB::table('checks')->where('id', $plan->checkId)->where('next_run_at', '>', now())->update(['next_run_at' => now()]);
        }
    }

    /**
     * Starts each external DNS or TLS handshake failure of the snapshot at the first crawl of the unbroken run of retained
     * snapshots that hold the same failure for that link. True when one of them has already lasted long enough to be Broken.
     */
    private function startFailureStreaks(int $checkId, int $snapshotId, RunReference $run): bool
    {
        $failures = array_keys(LinkClassificationPolicy::PERSISTENT_FAILURES);
        $rows = DB::table('crawl_findings')->where('snapshot_id', $snapshotId)->where('internal', false)->whereIn('error_message', $failures)
            ->whereNull('failing_since')->orderBy('id')->get(['id', 'crawled_url', 'error_message']);
        if ($rows->isEmpty()) {
            return false;
        }
        /** @var Collection<int, string> $history Snapshot id => collected_at, newest first. */
        $history = DB::table('crawl_snapshots')->where('check_id', $checkId)->whereNotNull('run_ended_at')
            ->whereRaw('(run_ended_at, run_id) <= (?::timestamptz, ?)', [$run->endedAt->format('Y-m-d H:i:s.uP'), $run->id])
            ->orderByDesc('run_ended_at')->orderByDesc('run_id')->pluck('collected_at', 'id');
        $observedAt = $history[$snapshotId] ?? throw new \LogicException('The reclassified snapshot must be in its history.');
        /** @var array<string, string> $active URL => failure of each streak the walk has not yet seen end. */
        $active = [];
        $ids = [];
        foreach ($rows as $row) {
            /** @var \stdClass&object{id: int, crawled_url: string, error_message: string} $row */
            $active[$row->crawled_url] = $row->error_message;
            $ids[$row->crawled_url][] = $row->id;
        }
        $since = array_fill_keys(array_keys($active), $observedAt);
        // One snapshot at a time, asking only for the streaks still unbroken, so memory stays within the latest snapshot's failures.
        foreach ($history as $id => $collectedAt) {
            $continued = [];
            foreach (array_chunk(array_keys($active), 1000) as $urls) {
                foreach (DB::table('crawl_findings')->where('snapshot_id', $id)
                    ->whereIn(DB::raw("encode(sha256(replace(crawled_url, chr(92), chr(92) || chr(92))::bytea), 'hex')"), array_map(static fn (string $url): string => hash('sha256', $url), $urls))
                    ->whereIn('crawled_url', $urls)->where('internal', false)->whereIn('error_message', $failures)->get(['crawled_url', 'error_message']) as $finding) {
                    /** @var \stdClass&object{crawled_url: string, error_message: string} $finding */
                    if ($active[$finding->crawled_url] === $finding->error_message) {
                        $continued[$finding->crawled_url] = true;
                    }
                }
            }
            foreach (array_keys($active) as $url) {
                if (isset($continued[$url])) {
                    $since[$url] = $collectedAt;
                } else {
                    unset($active[$url]);
                }
            }
            if ($active === []) {
                break;
            }
        }
        $persistent = false;
        $byStart = [];
        foreach ($since as $url => $start) {
            $byStart[$start] = [...$byStart[$start] ?? [], ...$ids[$url]];
        }
        foreach ($byStart as $start => $group) {
            foreach (array_chunk($group, 1000) as $chunk) {
                DB::table('crawl_findings')->whereIn('id', $chunk)->update(['failing_since' => $start]);
            }
            $persistent = $persistent || LinkClassificationPolicy::failureStreak(false, $failures[0], ['label' => $failures[0], 'since' => $start], $observedAt)[2] !== null;
        }

        return $persistent;
    }

    public function explainedByRelabeling(int $checkId, int $runId, ?array $findingIds, array $relabeledFindingIds, ?CarbonImmutable $runEndedAt = null): bool
    {
        $query = DB::table('crawl_snapshots')->where('check_id', $checkId)->where('run_id', $runId)->whereNotNull('run_ended_at');
        if ($runEndedAt instanceof CarbonImmutable) {
            $query->where('run_ended_at', $runEndedAt->format('Y-m-d H:i:s.uP'));
        }
        $snapshot = $this->snapshot($query, requireUnique: true);
        if ($snapshot === null) {
            return false;
        }
        $ids = array_fill_keys($findingIds ?? $snapshot['evaluated'], true);
        $relabeled = array_fill_keys($relabeledFindingIds, true);
        if ($ids === [] || array_diff_key($ids, $relabeled) !== []) {
            return false;
        }
        $seen = [];
        foreach (DB::table('crawl_findings')->where('snapshot_id', $snapshot['id'])->orderBy('id')->get(['crawled_url', 'status_code', 'error_message', 'internal']) as $row) {
            [$id, $label, $internal] = $this->labeled($row, $snapshot['policy_version'] === null);
            if (isset($ids[$id])) {
                if (! LinkClassificationPolicy::notVerifiable($label, $internal)) {
                    return false;
                }
                $seen[$id] = true;
            } elseif ($findingIds === null && (LinkClassificationPolicy::unchecked($label) || $label === 'rate_limited')) {
                // An unchecked link also kept that run in Warning.
                return false;
            }
        }

        return count($seen) === count($ids);
    }

    /** @return array{id: int, run: RunReference, evaluated: list<string>, policy_version: int|null}|null */
    private function snapshot(Builder $query, bool $requireUnique = false): ?array
    {
        // Before the upgrade migration the column is missing and every snapshot is legacy (read-only preflight on the old schema).
        $columns = ['id', 'run_id', 'run_ended_at', 'evaluated_finding_ids', ...($this->versioned() ? ['classification_policy_version'] : [])];
        if ($requireUnique) {
            $rows = $query->limit(2)->get($columns);
            if ($rows->count() !== 1) {
                return null;
            }
            $row = $rows->first();
        } else {
            $row = $query->first($columns);
        }
        if ($row === null) {
            return null;
        }
        $version = $this->versioned() ? $row->classification_policy_version : null;
        $evaluated = is_string($row->evaluated_finding_ids) ? json_decode($row->evaluated_finding_ids, true, flags: JSON_THROW_ON_ERROR) : null;
        if (! is_int($row->id) || ! is_int($row->run_id) || ! is_string($row->run_ended_at) || ($version !== null && ! is_int($version)) || ! is_array($evaluated) || ! array_is_list($evaluated) || ! array_all($evaluated, static fn (mixed $id): bool => is_string($id))) {
            throw new \LogicException('Malformed crawl snapshot row.');
        }

        return ['id' => $row->id, 'run' => new RunReference($row->run_id, CarbonImmutable::parse($row->run_ended_at)), 'evaluated' => array_values(array_filter($evaluated, is_string(...))), 'policy_version' => $version];
    }

    /** @return array{string, string|null, bool} Identity, label under the current policy, internal. */
    private function labeled(\stdClass $row, bool $legacy): array
    {
        $url = $row->crawled_url;
        $status = $row->status_code;
        $label = $row->error_message;
        $internal = $row->internal;
        if (! is_string($url) || ($status !== null && ! is_int($status)) || ($label !== null && ! is_string($label)) || ! is_bool($internal)) {
            throw new \LogicException('Malformed crawl finding row.');
        }

        return [hash('sha256', $url), $legacy ? LinkClassificationPolicy::legacyLabel($status, $label, $internal) : $label, $internal];
    }

    private function versioned(): bool
    {
        return $this->versioned ??= Schema::hasColumn('crawl_snapshots', 'classification_policy_version');
    }

    /** @param list<CrawlFinding> $findings */
    private function sharedReason(array $findings): ?string
    {
        $reasons = array_values(array_unique(array_map(static fn (CrawlFinding $finding): string => $finding->error_message ?? throw new \LogicException('Not-verifiable finding without a label.'), $findings)));

        return count($reasons) > 1 ? 'mixed' : ($reasons[0] ?? null);
    }
}
