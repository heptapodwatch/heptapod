<?php

declare(strict_types=1);

namespace Heptapod\Addons\Dns;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\HistoryPrune;
use Heptapod\Contracts\RunPersistence;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class DnsPersistence implements RunPersistence
{
    public function comparison(int $checkId): DnsComparisonData
    {
        $baseline = DB::table('dns_baselines')->where('check_id', $checkId)->first(['run_id', 'snapshot', 'expected', 'accepted_at', 'accepted_by_name']);
        /** @phpstan-var (\stdClass&object{run_id: int, snapshot: string, expected: string, accepted_at: string|null, accepted_by_name: string|null})|null $baseline */
        $current = DB::table('dns_observations')->where('check_id', $checkId)->whereNotNull('run_ended_at')
            ->orderByDesc('run_ended_at')->orderByDesc('run_id')->first(['run_id', 'snapshot']);
        /** @var (\stdClass&object{run_id: int, snapshot: string})|null $current */
        /** @var array{normalized_records: array<string, list<array<string, int|string>>>, dns_records: list<array<string, int|string>>, raw_dns_records: array<string, list<string>>, issues: list<array<string, mixed>>, authoritative_nameservers: list<string>}|null $previousSnapshot */
        $previousSnapshot = $baseline === null ? null : json_decode($baseline->snapshot, true, flags: JSON_THROW_ON_ERROR);
        /** @var array{normalized_records: array<string, list<array<string, int|string>>>, dns_records: list<array<string, int|string>>, raw_dns_records: array<string, list<string>>, issues: list<array{type: string, host: string, record_type: string|null}>, authoritative_nameservers: list<string>}|null $currentSnapshot */
        $currentSnapshot = $current === null ? null : json_decode($current->snapshot, true, flags: JSON_THROW_ON_ERROR);
        $diff = $currentSnapshot === null || $previousSnapshot === null ? [] : DnsSnapshot::from($currentSnapshot)->changes($previousSnapshot['normalized_records']);
        $wouldChange = false;
        if ($currentSnapshot !== null && $previousSnapshot !== null && $baseline !== null) {
            $present = array_filter($currentSnapshot['normalized_records'], static fn (array $records): bool => $records !== []);
            /** @var list<string> $previousExpected */
            $previousExpected = json_decode($baseline->expected, true, flags: JSON_THROW_ON_ERROR);
            $expected = array_keys($present);
            sort($expected);
            sort($previousExpected);
            // Empty inherited types can still be cleared by accept after automatic acceptance stored identical records.
            $wouldChange = $diff !== []
                || $expected !== $previousExpected;
        }
        $truncated = false;
        $accepted = $this->boundedRecords($previousSnapshot['normalized_records'] ?? [], $truncated);
        $observed = $this->boundedRecords($currentSnapshot['normalized_records'] ?? [], $truncated);
        $remaining = 200;
        foreach ($diff as &$change) {
            foreach (['added', 'removed'] as $direction) {
                if (count($change[$direction]) > $remaining) {
                    $truncated = true;
                    $change[$direction] = array_slice($change[$direction], 0, $remaining);
                }
                $remaining -= count($change[$direction]);
            }
        }
        unset($change);
        $timeline = DB::table('dns_history_items')->where('check_id', $checkId)->orderByDesc('run_ended_at')->orderByDesc('run_id')
            ->limit(20)->get(['run_id', 'run_ended_at', 'diff_summary', 'initial']);
        $items = [];
        foreach ($timeline as $item) {
            /** @var \stdClass&object{run_id: int, run_ended_at: string, diff_summary: string, initial: bool} $item */
            $items[] = ['run_id' => $item->run_id, 'observed_at' => CarbonImmutable::parse($item->run_ended_at)->utc()->toIso8601String(),
                'diff_summary' => $item->diff_summary, 'initial' => $item->initial];
        }

        return new DnsComparisonData($baseline?->run_id, $baseline?->accepted_at === null ? null : CarbonImmutable::parse($baseline->accepted_at)->utc()->toIso8601String(), $baseline?->accepted_by_name,
            $wouldChange, $currentSnapshot['issues'] ?? [], $accepted, $current?->run_id, $observed, $diff, $truncated, $items);
    }

    /** @param array<string, list<array<string, int|string>>> $groups
     * @return array<string, list<array<string, int|string>>>
     */
    private function boundedRecords(array $groups, bool &$truncated): array
    {
        $bounded = [];
        $remaining = 200;
        foreach ($groups as $name => $records) {
            if ($remaining === 0) {
                $truncated = true;
                break;
            }
            foreach ($records as $record) {
                if ($remaining === 0) {
                    $truncated = true;
                    break 2;
                }
                foreach ($record as $field => $value) {
                    if (is_string($value) && mb_strlen($value) > 255) {
                        $record[$field] = mb_substr($value, 0, 255);
                        $truncated = true;
                    }
                }
                $bounded[$name][] = $record;
                $remaining--;
            }
        }

        return $bounded;
    }

    public function accept(int $checkId, int $actorId, string $actorName, int $expectedRunId): int
    {
        return DB::transaction(function () use ($checkId, $actorId, $actorName, $expectedRunId): int {
            $state = $this->baselineState($checkId);
            $latest = DB::table('dns_observations')->where('check_id', $checkId)
                ->where('baseline_generation', $state['generation'])->whereNotNull('run_ended_at')
                ->orderByDesc('run_ended_at')->orderByDesc('run_id')->first(['run_id', 'snapshot', 'expected']);
            if ($latest === null) {
                throw ValidationException::withMessages(['check' => __('No accepted DNS observation is available.')]);
            }
            /** @var \stdClass&object{run_id: int, snapshot: string, expected: string} $latest */
            if ($latest->run_id !== $expectedRunId) {
                throw ValidationException::withMessages(['accepted_run_id' => __('There are newer DNS results — please review again.')]);
            }
            /** @var array{normalized_records: array<string, list<array<string, int|string>>>, issues: list<array{type: string, host: string, record_type: string|null}>} $snapshot */
            $snapshot = json_decode($latest->snapshot, true, flags: JSON_THROW_ON_ERROR);
            /** @var list<string> $observedExpected */
            $observedExpected = json_decode($latest->expected, true, flags: JSON_THROW_ON_ERROR);
            $expected = [];
            foreach ($observedExpected as $key) {
                if (! array_key_exists($key, $snapshot['normalized_records'])) {
                    throw new \LogicException('Expected DNS key is missing from the observation: '.$key);
                }
                if ($snapshot['normalized_records'][$key] !== []) {
                    $expected[] = $key;
                }
            }
            $snapshot['issues'] = array_values(array_filter($snapshot['issues'], static fn (array $issue): bool => $issue['type'] !== 'dns.issue.records_missing'));
            DB::table('dns_baselines')->updateOrInsert(['check_id' => $checkId], [
                'run_id' => $latest->run_id, 'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR), 'expected' => json_encode($expected, JSON_THROW_ON_ERROR),
                'accepted_by' => $actorId, 'accepted_by_name' => mb_substr($actorName, 0, 255),
                'accepted_at' => now('UTC')->format('Y-m-d H:i:s.uP'), 'accepted_pending_recheck' => true,
                'warning_episode_run_id' => null,
            ]);
            DB::table('dns_baseline_generations')->where('check_id', $checkId)->increment('generation');

            return $latest->run_id;
        });
    }

    /** @return array{run_id: int, expected: list<string>, snapshot: array{normalized_records: array<string, list<array<string, int|string>>>, issues: list<array{type: string, host: string, record_type: string|null}>, authoritative_nameservers: list<string>}}|null */
    public function baseline(int $checkId): ?array
    {
        $row = DB::table('dns_baselines')->where('check_id', $checkId)->first();
        if ($row === null) {
            return null;
        }
        /** @var \stdClass&object{run_id: int, snapshot: string, expected: string} $row */
        /** @var array{normalized_records: array<string, list<array<string, int|string>>>, issues: list<array{type: string, host: string, record_type: string|null}>, authoritative_nameservers: list<string>} $snapshot */
        $snapshot = json_decode($row->snapshot, true, flags: JSON_THROW_ON_ERROR);
        /** @var list<string> $expected */
        $expected = json_decode($row->expected, true, flags: JSON_THROW_ON_ERROR);

        return ['run_id' => $row->run_id, 'snapshot' => $snapshot, 'expected' => $expected];
    }

    /** @return array{generation: int, warning_episode_run_id: int|null, baseline: array{run_id: int, expected: list<string>, snapshot: array{normalized_records: array<string, list<array<string, int|string>>>, issues: list<array{type: string, host: string, record_type: string|null}>, authoritative_nameservers: list<string>}}|null} */
    public function baselineState(int $checkId): array
    {
        return DB::transaction(function () use ($checkId): array {
            DB::table('dns_baseline_generations')->insertOrIgnore(['check_id' => $checkId, 'generation' => 0]);
            // Reset and accepted finalization serialize on this retained row, even with no baseline.
            /** @var int $generation */
            $generation = DB::table('dns_baseline_generations')->where('check_id', $checkId)->lockForUpdate()->soleValue('generation');

            /** @var int|null $warningEpisodeRunId */
            $warningEpisodeRunId = DB::table('dns_baselines')->where('check_id', $checkId)->value('warning_episode_run_id');

            return ['generation' => $generation, 'warning_episode_run_id' => $warningEpisodeRunId, 'baseline' => $this->baseline($checkId)];
        });
    }

    public function discard(int $runId, string $claimToken): void
    {
        DB::table('dns_observations')->where('run_id', $runId)->where('claim_token', $claimToken)->whereNull('run_ended_at')->delete();
    }

    public function purgeCheck(int $checkId, int $limit): int
    {
        $statements = [
            'DELETE FROM dns_observations WHERE ctid = ANY(ARRAY(SELECT ctid FROM dns_observations WHERE check_id = ? AND run_ended_at IS NOT NULL LIMIT ?))',
            'DELETE FROM dns_history_items WHERE ctid = ANY(ARRAY(SELECT ctid FROM dns_history_items WHERE check_id = ? AND run_ended_at IS NOT NULL ORDER BY run_id LIMIT ?))',
        ];
        foreach ($statements as $statement) {
            $deleted = DB::delete($statement, [$checkId, $limit]);
            if ($deleted > 0) {
                return $deleted;
            }
        }

        return 0;
    }

    public function prunedTables(): array
    {
        return ['dns_observations', 'dns_history_items'];
    }

    public function historyPrunes(): array
    {
        // Baselines and reset generations outlive raw retention so old attempts cannot become current again.
        return [new HistoryPrune('dns_observations'), new HistoryPrune('dns_history_items')];
    }
}
