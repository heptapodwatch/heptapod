<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Each batch commits on its own, so an interrupted run keeps its finished batches and the next run continues. */
    public $withinTransaction = false;

    private const int BATCH = 1000;

    /**
     * Findings stored before the classification policy kept a 429 without a label, which counts as broken. Carry-forward
     * then kept them for good: every later crawl saw the link rate limited, and that never confirms a fix. Policy 1
     * labels every 429 rate limited (not verifiable); give the old rows the same label.
     *
     * A check whose latest accepted snapshot held such a row may still show a result or an incident that rested on it.
     * Its next evaluation is moved to now: the regular evaluation compares the relabeled snapshot with a crawl (reusing a
     * recent one), resolves what only the relabeled rows explained and keeps every other unconfirmed finding.
     */
    public function up(): void
    {
        $after = 0;
        do {
            $ids = DB::table('crawl_findings')->where('id', '>', $after)->where('status_code', 429)
                ->where(static fn (Builder $query): Builder => $query->whereNull('error_message')->orWhere('error_message', 'request_failed'))
                ->orderBy('id')->limit(self::BATCH)->pluck('id')->map(static fn (mixed $id): int => is_int($id) ? $id : throw new LogicException('Finding id must be an integer.'))->all();
            if ($ids === []) {
                return;
            }
            DB::transaction(static function () use ($ids): void {
                $snapshots = DB::table('crawl_findings')->whereIn('id', $ids)->distinct()->pluck('snapshot_id')->all();
                DB::table('crawl_findings')->whereIn('id', $ids)->update(['error_message' => 'rate_limited']);
                foreach (DB::table('crawl_snapshots')->whereIn('id', $snapshots)->distinct()->pluck('check_id') as $checkId) {
                    $latest = DB::table('crawl_snapshots')->where('check_id', $checkId)->whereNotNull('run_ended_at')
                        ->orderByDesc('run_ended_at')->orderByDesc('run_id')->value('id');
                    if (in_array($latest, $snapshots, true)) {
                        DB::table('checks')->where('id', $checkId)->where('next_run_at', '>', now())->update(['next_run_at' => now()]);
                    }
                }
            });
            $after = $ids[array_key_last($ids)];
        } while (count($ids) === self::BATCH);
    }

    public function down(): void
    {
        // The broken label was the defect; it is not restored.
    }
};
