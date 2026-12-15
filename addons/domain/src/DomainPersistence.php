<?php

declare(strict_types=1);

namespace Heptapod\Addons\Domain;

use Heptapod\Contracts\HistoryPrune;
use Heptapod\Contracts\RunPersistence;
use Heptapod\Contracts\StagedSnapshots;
use Illuminate\Support\Facades\DB;

final class DomainPersistence implements RunPersistence
{
    /** @return array{run_id: int, snapshot: array<string, mixed>}|null */
    public function latest(int $checkId): ?array
    {
        $row = DB::table('domain_snapshots')->where('check_id', $checkId)->whereNotNull('run_ended_at')
            ->orderByDesc('run_ended_at')->orderByDesc('run_id')->first(['run_id', 'snapshot']);
        if ($row === null) {
            return null;
        }
        /** @var \stdClass&object{run_id: int, snapshot: string} $row */
        /** @var array<string, mixed> $snapshot */
        $snapshot = json_decode($row->snapshot, true, flags: JSON_THROW_ON_ERROR);

        return ['run_id' => $row->run_id, 'snapshot' => $snapshot];
    }

    public function purgeCheck(int $checkId, int $limit): int
    {
        return StagedSnapshots::purge('domain_snapshots', $checkId, $limit);
    }

    public function prunedTables(): array
    {
        return ['domain_snapshots'];
    }

    public function historyPrunes(): array
    {
        // The last accepted observation survives errors and raw-run retention.
        return [new HistoryPrune('domain_snapshots', baselinePer: 'check_id')];
    }

    public function discard(int $runId, string $claimToken): void
    {
        StagedSnapshots::discard('domain_snapshots', $runId, $claimToken);
    }
}
