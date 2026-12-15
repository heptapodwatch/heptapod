<?php

declare(strict_types=1);

namespace Heptapod\Checks\Execution;

use Carbon\CarbonImmutable;
use Heptapod\Checks\CheckSchedule;
use Heptapod\Checks\DatabaseClock;
use Heptapod\Checks\Recording\RecordableRun;
use Heptapod\Checks\Recording\ResultRecorder;
use Heptapod\Contracts\CheckDefinition;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\RunPhase;
use Heptapod\Events\LiveSignal;
use Heptapod\Models\Check;
use Heptapod\Models\CheckRunAttempt;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Manual and system run requests and claim revocation. The Rust engine claims due checks and runs every claim; a claim
 * made here wakes it through pg_notify.
 */
final readonly class ClaimService
{
    /** Outstanding manual attempts per heavy queue, so manual work cannot crowd out scheduled monitoring. */
    private const array ManualHeavyOutstanding = ['checks-crawl' => 2, 'checks-browser' => 1];

    public function __construct(private CheckRegistry $registry, private ResultRecorder $recorder, private DatabaseClock $clock) {}

    /**
     * The attempt of this check's queued or running run, read under the check's row lock (callers hold a transaction): a
     * concurrent request for the same check waits here until the first one commits, then finds the run it started.
     */
    public function inFlightAttempt(int $checkId): ?CheckRunAttempt
    {
        $query = Check::query()->whereKey($checkId);
        $query->getQuery()->lockForUpdate();
        $check = $query->first();
        if (! $check instanceof Check || $check->claim_token === null) {
            return null;
        }
        if ($check->lease_expires_at === null || $check->lease_expires_at < $this->clock->now()) {
            return null;
        }

        $attempt = CheckRunAttempt::query()->where('claim_token', $check->claim_token);
        $attempt->getQuery()->whereIn('phase', [RunPhase::Queued->value, RunPhase::Running->value]);

        return $attempt->first();
    }

    /** Manual requests share scheduled ownership, enablement and pause rules.
     * @param  list<array{name: string, value: string}>  $headers
     *
     * @throws ManualRunRefused
     */
    public function runNow(int $checkId, RunOrigin $origin, array $headers = [], ?int $actorUserId = null, ?int $actorTokenId = null): ?CheckRunAttempt
    {
        return DB::transaction(function () use ($checkId, $origin, $headers, $actorUserId, $actorTokenId): ?CheckRunAttempt {
            $queue = $origin === RunOrigin::Manual ? $this->queueOf($checkId) : null;
            if ($queue !== null && $queue !== 'checks-fast') {
                // Serializes manual heavy admission per queue; the scheduler never takes this lock.
                DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['manual-admission:'.$queue]);
                $outstanding = CheckRunAttempt::query()->getQuery()->where('queue', $queue)->where('origin', RunOrigin::Manual->value)
                    ->whereIn('phase', [RunPhase::Queued->value, RunPhase::Running->value])->count();
                if ($outstanding >= (self::ManualHeavyOutstanding[$queue] ?? throw new \LogicException('Unknown heavy queue.'))) {
                    throw new ManualRunRefused('queue_admission_limited', 60);
                }
            }
            $at = $this->clock->now();
            $atText = $at->format('Y-m-d H:i:s.uP');
            $query = $this->eligible();
            $query->getQuery()->where('checks.id', $checkId)
                ->where(fn (Builder $query) => $query->whereNull('checks.lease_expires_at')->orWhere('checks.lease_expires_at', '<', $atText))
                ->lock('FOR UPDATE OF checks SKIP LOCKED');
            $check = $query->first();
            if (! $check instanceof Check) {
                return null;
            }

            return $this->claim($check, $at, $headers, $actorUserId, true, $origin, $actorTokenId);
        });
    }

    private function queueOf(int $checkId): string
    {
        $type = Check::query()->findOrFail($checkId)->type;

        return in_array($type, $this->registry->keys(), true) ? $this->registry->get($type)->definition()->queue : 'checks-fast';
    }

    public function revoke(Check $check): void
    {
        DB::transaction(function () use ($check): void {
            $query = Check::query()->whereKey($check->id);
            $query->getQuery()->lockForUpdate();
            $current = $query->firstOrFail();
            if ($current->active_run_id !== null && $current->claim_token !== null && in_array($current->type, $this->registry->keys(), true)) {
                $this->registry->get($current->type)->persistence()?->discard($current->active_run_id, $current->claim_token);
            }
            $attempt = CheckRunAttempt::query()->with('actor')->where('claim_token', $current->claim_token)->first();
            if ($attempt instanceof CheckRunAttempt && in_array($attempt->phase, [RunPhase::Queued, RunPhase::Running], true)) {
                $attempt->update(['phase' => RunPhase::Skipped, 'finished_at' => now(), 'note' => 'revoked']);
                LiveSignal::forRun('run.finished', $current->site()->getQuery()->firstOrFail(), $current->id, $attempt->origin,
                    $attempt->started_at, $attempt->actor?->name, outcome: RunPhase::Skipped, attemptId: $attempt->id);
            }
            $current->releaseClaim(attributes: ['next_run_at' => now()]);
        });
    }

    /** @return EloquentBuilder<Check> */
    private function eligible(): EloquentBuilder
    {
        return Check::active();
    }

    /** @param list<array{name: string, value: string}> $headers */
    private function claim(Check $check, CarbonImmutable $at, array $headers = [], ?int $actorUserId = null, bool $manual = false,
        RunOrigin $origin = RunOrigin::Scheduled, ?int $actorTokenId = null): CheckRunAttempt
    {
        $checkId = $check->id;
        $type = in_array($check->type, $this->registry->keys(), true) ? $this->registry->get($check->type) : null;
        if ($check->active_run_id !== null && $check->claim_token !== null) {
            $type?->persistence()?->discard($check->active_run_id, $check->claim_token);
        }
        $lost = 0;
        $lastLossStartedAt = $check->last_loss_started_at;
        if ($check->claim_token !== null) {
            $replaced = CheckRunAttempt::query()->with('actor')->where('claim_token', $check->claim_token)->first();
            if ($replaced instanceof CheckRunAttempt && in_array($replaced->phase, [RunPhase::Queued, RunPhase::Running], true)) {
                $lost = 1;
                $lastLossStartedAt = $replaced->started_at;
                $replaced->update(['phase' => RunPhase::Skipped, 'finished_at' => now(), 'note' => 'lease_replaced']);
                LiveSignal::forRun('run.finished', $check->site()->getQuery()->firstOrFail(), $check->id, $replaced->origin,
                    $replaced->started_at, $replaced->actor?->name, outcome: RunPhase::Skipped, attemptId: $replaced->id);
            }
        }
        $definition = $type?->definition();
        $lease = ExecutionBudget::queuedLease($definition->timeout ?? ExecutionBudget::MaximumTimeout, $definition->queue ?? 'checks-fast');
        $token = (string) Str::uuid();
        $nextRunAt = $check->next_run_at <= $at
            ? CheckSchedule::nextSlot($checkId, $check->interval_seconds, $at)
            : $check->next_run_at;
        // Freshness follows app-clock results; schedule slots and leases retain PostgreSQL's shared clock.
        DB::update(<<<'SQL'
            UPDATE checks SET awaiting_result_since = COALESCE(awaiting_result_since, ?),
                lost_attempts = lost_attempts + ?, last_loss_started_at = ?, claim_token = ?, dispatched_at = ?,
                lease_expires_at = ?, manual_run = ?,
                run_started_at = NULL, active_run_id = NULL,
                next_run_at = ?,
                updated_at = ?
            WHERE id = ?
            SQL, [CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.uP'), $lost, $lastLossStartedAt?->format('Y-m-d H:i:s.uP'), $token,
            $at->format('Y-m-d H:i:s.uP'), $at->addSeconds($lease)->format('Y-m-d H:i:s.uP'), $manual,
            $nextRunAt->format('Y-m-d H:i:s.uP'), CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.uP'), $checkId]);

        $check->update(['run_headers' => $headers === [] ? null : $headers]);
        $attempt = CheckRunAttempt::query()->create(['check_id' => $checkId, 'claim_token' => $token, 'phase' => RunPhase::Queued,
            'queue' => $definition->queue ?? 'checks-fast', 'actor_user_id' => $actorUserId, 'actor_token_id' => $actorTokenId, 'origin' => $origin->value, 'requested_at' => now(),
            'due_at' => $actorUserId === null ? min($check->next_run_at, now()) : now()]);
        $site = $check->site()->getQuery()->firstOrFail();
        LiveSignal::forRun('run.queued', $site, $checkId, $origin, actor: $attempt->actor?->name,
            queuePosition: CheckRunAttempt::query()->where('queue', $attempt->queue)->where('phase', RunPhase::Queued)->where('id', '<=', $attempt->id)->getQuery()->count(),
            attemptId: $attempt->id);

        if (! $definition instanceof CheckDefinition) {
            $at = CarbonImmutable::now('UTC');
            $this->recorder->record(new RecordableRun($checkId, $token, $at, $at, null));

            return $attempt;
        }

        // The engine also picks the claim up on its next tick, so a lost notification only delays the run.
        DB::afterCommit(static function () use ($checkId): void {
            DB::selectOne("SELECT pg_notify('heptapod_engine_wake', ?)", [(string) $checkId]);
        });

        return $attempt;
    }
}
