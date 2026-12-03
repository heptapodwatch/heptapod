<?php

declare(strict_types=1);

namespace Heptapod\Checks\Execution;

use Heptapod\Contracts\RunCancelled;
use Heptapod\Contracts\RunControl;
use Heptapod\Contracts\RunProgress;
use Heptapod\Events\LiveSignal;
use Heptapod\Models\CheckRunAttempt;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class AttemptControl implements RunControl, RunProgress
{
    private int $lastReport = 0;

    private ?string $lastPhase = null;

    private ?int $lastActiveCheck = null;

    public function __construct(private readonly int $checkId, private readonly string $claimToken, private readonly MonotonicClock $clock) {}

    public function assertActive(): void
    {
        $this->checkActive(false);
    }

    private function checkActive(bool $force): void
    {
        $now = $this->clock->nanoseconds();
        if (! $force && $this->lastActiveCheck !== null && $now - $this->lastActiveCheck < 1_000_000_000) {
            return;
        }
        $active = DB::table('check_run_attempts as attempt')
            ->join('checks as check_row', 'check_row.id', '=', 'attempt.check_id')
            ->where('attempt.check_id', $this->checkId)
            ->where('attempt.claim_token', $this->claimToken)
            ->where('attempt.phase', 'running')
            ->whereNull('attempt.cancel_requested_at')
            ->where('check_row.claim_token', $this->claimToken)
            ->exists();
        $this->lastActiveCheck = $now;
        if (! $active) {
            throw new RunCancelled('Check run cancelled.');
        }
    }

    public function report(int $done, int $total, string $phase): void
    {
        if ($done < 0 || $total < 1 || $done > $total || strlen($phase) > 64) {
            throw new \InvalidArgumentException('Invalid run progress.');
        }
        $this->assertActive();
        $now = $this->clock->nanoseconds();
        // A new phase shows at once; counters within a phase stay throttled.
        if ($phase === $this->lastPhase && $now - $this->lastReport < 1_000_000_000) {
            return;
        }
        $updated = DB::table('check_run_attempts')
            ->where('check_id', $this->checkId)
            ->where('claim_token', $this->claimToken)
            ->where('phase', 'running')
            ->whereNull('cancel_requested_at')
            ->whereExists(fn (Builder $query): Builder => $query->from('checks')
                ->where('id', $this->checkId)
                ->where('claim_token', $this->claimToken))
            ->update(['progress_done' => $done, 'progress_total' => $total, 'phase_label' => $phase]);
        if ($updated === 0) {
            $this->checkActive(true);

            return;
        }
        $this->lastReport = $now;
        $this->lastPhase = $phase;
        $attempt = CheckRunAttempt::query()->with('check.site', 'actor')->where('check_id', $this->checkId)->where('claim_token', $this->claimToken)->firstOrFail();
        LiveSignal::forRun('run.progress', $attempt->check()->getQuery()->firstOrFail()->site()->getQuery()->firstOrFail(), $this->checkId, $attempt->origin, $attempt->started_at, $attempt->actor?->name, progressN: $done, progressTotal: $total, phaseLabel: $phase, attemptId: $attempt->id);
    }
}
