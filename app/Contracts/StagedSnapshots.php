<?php

declare(strict_types=1);

namespace Heptapod\Contracts;

use Illuminate\Support\Facades\DB;

/**
 * The RunPersistence protocol for an addon table the engine stages one snapshot row per attempt in: rows are keyed by
 * run_id and claim_token, carry check_id, and are accepted once the engine sets run_ended_at. Table names are addon constants.
 */
final class StagedSnapshots
{
    public static function discard(string $table, int $runId, string $claimToken): void
    {
        DB::table($table)->where('run_id', $runId)->where('claim_token', $claimToken)->whereNull('run_ended_at')->delete();
    }

    /** Deletes one batch of the check's accepted rows, oldest first through the (check_id, run_ended_at, run_id) index, for purgeCheck(). */
    public static function purge(string $table, int $checkId, int $limit): int
    {
        return DB::delete("DELETE FROM {$table} WHERE ctid = ANY(ARRAY(SELECT ctid FROM {$table}
            WHERE check_id = ? AND run_ended_at IS NOT NULL ORDER BY run_ended_at, run_id LIMIT ?))", [$checkId, $limit]);
    }
}
