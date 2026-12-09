<?php

declare(strict_types=1);

namespace Heptapod\Checks\Execution;

use Carbon\CarbonImmutable;
use Heptapod\Checks\CheckSchedule;
use Heptapod\Checks\DatabaseClock;
use Heptapod\Checks\Recording\RecordableRun;
use Heptapod\Checks\Recording\ResultRecorder;
use Heptapod\Contracts\CheckDefinition;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\RunPhase;
use Heptapod\Events\LiveSignal;
use Heptapod\Jobs\RunCheck;
use Heptapod\Models\Check;
use Heptapod\Models\CheckRunAttempt;
use Heptapod\Models\DispatcherHeartbeat;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Queue\RedisQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class ClaimService
{
    private const int OverdueGapSeconds = 300;

    private const int MaximumCatchUpWindowSeconds = 900;

    /** Maximum overdue non-uptime checks re-spread in one dispatcher tick so uptime checks and heartbeats stay responsive. */
    public const int MaxReSpreadPerTick = 500;

    private const string GapRecoveryCacheKey = 'heptapod:dispatcher:gap_recovery';

    /**
     * A Rust engine owns a type while its heartbeat for that type is this fresh. A run handed to the engine holds its
     * claim no longer: the engine takes it within one 5 s tick, and if it died just before, PHP takes the check back.
     */
    private const int RustEngineHeartbeatSeconds = 60;

    /** Outstanding manual attempts per heavy queue, so manual work cannot crowd out scheduled monitoring. */
    private const array ManualHeavyOutstanding = ['checks-crawl' => 2, 'checks-browser' => 1];

    public function __construct(private CheckRegistry $registry, private ResultRecorder $recorder, private DatabaseClock $clock) {}

    public function dispatchDue(int $limit = 100): int
    {
        if ($limit < 1 || $limit > 1000) {
            throw new InvalidArgumentException('Dispatcher batch must contain 1..1000 checks.');
        }

        return DB::transaction(function () use ($limit): int {
            $at = $this->clock->now();
            $atText = $at->format('Y-m-d H:i:s.uP');
            $heartbeatQuery = DispatcherHeartbeat::query();
            $heartbeatQuery->getQuery()->where('id', 'not like', 'rust-engine:%')->orderByDesc('last_seen_at');
            $lastHeartbeat = $heartbeatQuery->first()?->last_seen_at;
            $recoveryCutoff = $this->continueGapRecovery($at, $lastHeartbeat, min($limit, self::MaxReSpreadPerTick));

            $rustTypes = $this->rustOwnedTypes($at);
            $query = $this->eligible();
            if ($rustTypes !== []) {
                $query->getQuery()->whereNotIn('checks.type', $rustTypes);
            }
            $query->getQuery()->where(function (Builder $query) use ($atText, $recoveryCutoff): void {
                $query->where(function (Builder $due) use ($atText, $recoveryCutoff): void {
                    $due->where('checks.next_run_at', '<=', $atText)->whereNull('checks.lease_expires_at');
                    // While gap recovery drains overdue non-uptime checks across ticks, keep claiming uptime, manual and recent checks immediately.
                    if ($recoveryCutoff !== null) {
                        $due->where(static fn (Builder $allowed): Builder => $allowed
                            ->where('checks.type', CheckKey::Uptime->value)
                            ->orWhere('checks.manual_run', true)
                            ->orWhere('checks.next_run_at', '>=', $recoveryCutoff));
                    }
                })->orWhere(fn (Builder $expired) => $expired->whereNotNull('checks.claim_token')->where('checks.lease_expires_at', '<', $atText));
            })->orderByRaw('CASE WHEN checks.type = ? THEN 0 ELSE 1 END', [CheckKey::Uptime->value])
                ->orderBy('checks.next_run_at')->orderBy('checks.id')->limit($limit)
                ->lock('FOR UPDATE OF checks SKIP LOCKED');
            $checks = $query->get();

            $claimed = 0;
            foreach ($checks as $check) {
                if ($this->queuedJobStillExists($check, $at)) {
                    $this->extendQueuedLease($check, $at);

                    continue;
                }
                $this->claim($check, $at);
                $claimed++;
            }

            return $claimed;
        });
    }

    /**
     * Re-spreads at most one bounded chunk of overdue non-uptime checks per tick and persists progress across ticks.
     * Returns the active recovery cutoff while more chunks remain, or null once gap recovery is complete.
     */
    private function continueGapRecovery(CarbonImmutable $at, ?CarbonImmutable $lastHeartbeat, int $chunkLimit): ?string
    {
        $cached = Cache::get(self::GapRecoveryCacheKey);
        $state = is_array($cached) && is_int($cached['max_id'] ?? null) && is_int($cached['last_id'] ?? null) && is_string($cached['cutoff'] ?? null)
            ? ['max_id' => $cached['max_id'], 'last_id' => $cached['last_id'], 'cutoff' => $cached['cutoff']]
            : null;

        // A first start has no recorded gap; stale schedules alone can also come from pause/disable.
        if ($lastHeartbeat instanceof CarbonImmutable && $lastHeartbeat < $at->subSeconds(self::OverdueGapSeconds)) {
            /** @var int|null $maxId */
            $maxId = DB::table('checks')->max('id');
            $state = [
                'max_id' => $maxId ?? 0,
                'last_id' => 0,
                'cutoff' => $at->subSeconds(self::OverdueGapSeconds)->format('Y-m-d H:i:s.uP'),
            ];
        }

        if ($state === null) {
            return null;
        }

        $rustTypes = $this->rustOwnedTypes($at);
        $query = $this->eligible();
        if ($rustTypes !== []) {
            $query->getQuery()->whereNotIn('checks.type', $rustTypes);
        }
        // A fixed ID frontier bounds catch-up while other processes add checks; one bounded chunk runs per tick.
        $query->getQuery()->where('checks.id', '>', $state['last_id'])->where('checks.id', '<=', $state['max_id'])
            ->where('checks.type', '!=', CheckKey::Uptime->value)
            ->whereNull('checks.claim_token')->whereNull('checks.lease_expires_at')->where('checks.manual_run', false)
            ->where('checks.next_run_at', '<', $state['cutoff'])
            ->orderBy('checks.id')->limit($chunkLimit)->lock('FOR UPDATE OF checks SKIP LOCKED');
        $checks = $query->get();

        $reSpread = 0;
        $maximumWindow = 0;
        $lastId = $state['last_id'];
        foreach ($checks as $check) {
            $window = min($check->interval_seconds, self::MaximumCatchUpWindowSeconds);
            $next = CheckSchedule::nextSlot($check->id, $window, $at);
            DB::table('checks')->where('id', $check->id)->update(['next_run_at' => $next->format('Y-m-d H:i:s.uP')]);
            $lastId = $check->id;
            $reSpread++;
            $maximumWindow = max($maximumWindow, $window);
        }

        $hasMore = $checks->count() === $chunkLimit;
        if ($hasMore) {
            $nextState = ['max_id' => $state['max_id'], 'last_id' => $lastId, 'cutoff' => $state['cutoff']];
            DB::afterCommit(static fn () => Cache::put(self::GapRecoveryCacheKey, $nextState, 3600));
        } else {
            DB::afterCommit(static fn () => Cache::forget(self::GapRecoveryCacheKey));
        }

        if ($reSpread > 0) {
            DB::afterCommit(static fn () => Log::info('Re-spread overdue checks after a dispatcher gap.', [
                'checks' => $reSpread, 'window_seconds' => $maximumWindow, 'gap_threshold_seconds' => self::OverdueGapSeconds,
                'more_remaining' => $hasMore,
            ]));
        }

        return $hasMore ? $state['cutoff'] : null;
    }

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
        $at = $this->clock->now();
        if ($check->lease_expires_at === null || $check->lease_expires_at < $at) {
            if (! $this->queuedJobStillExists($check, $at)) {
                return null;
            }
            $this->extendQueuedLease($check, $at);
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
            if ($this->queuedJobStillExists($check, $at)) {
                $this->extendQueuedLease($check, $at);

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

    private function extendQueuedLease(Check $check, CarbonImmutable $at): void
    {
        $attempt = CheckRunAttempt::query()->where('claim_token', $check->claim_token)->firstOrFail();
        DB::update('UPDATE checks SET lease_expires_at = ? WHERE id = ?',
            [$at->addSeconds(ExecutionBudget::queuedStaleTimeout($attempt->queue))->format('Y-m-d H:i:s.uP'), $check->id]);
    }

    private function queuedJobStillExists(Check $check, CarbonImmutable $at): bool
    {
        if (in_array($check->type->value, $this->rustOwnedTypes($at), true)) {
            return false;
        }
        if ($check->claim_token === null || $check->run_started_at !== null) {
            return false;
        }
        $attempt = CheckRunAttempt::query()->where('claim_token', $check->claim_token)->first();
        if (! $attempt instanceof CheckRunAttempt || $attempt->phase !== RunPhase::Queued) {
            return false;
        }
        $queue = Queue::connection('redis');
        if (! $queue instanceof RedisQueue) {
            throw new \LogicException('Queued claim reconciliation requires a Redis queue.');
        }
        $key = $queue->getQueue($attempt->queue);
        // Laravel moves a job atomically from pending to reserved; scan all three states before reclaiming its claim.
        foreach ([$key, $key.':reserved', $key.':delayed'] as $index => $redisKey) {
            $jobs = $queue->getConnection()->command($index === 0 ? 'lrange' : 'zrange', [$redisKey, 0, -1]);
            if (! is_array($jobs)) {
                throw new \UnexpectedValueException('Queued job scan returned an invalid Redis response.');
            }
            foreach ($jobs as $payload) {
                if (! is_string($payload)) {
                    throw new \UnexpectedValueException('Queued job payload must be a string.');
                }
                if (str_contains($payload, $check->claim_token)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return list<string> */
    private function rustOwnedTypes(?CarbonImmutable $at = null): array
    {
        $types = config('heptapod.rust_engine_check_types', []);
        if (! is_array($types)) {
            return [];
        }

        $configured = array_values(array_filter($types, static fn (mixed $type): bool => is_string($type) && $type !== ''));
        if ($configured === []) {
            return [];
        }

        $aliveTypes = $this->aliveRustEngineTypes($at ?? $this->clock->now());
        // A listed type that no PHP worker runs stays with the engine while it is away: its checks wait for the engine
        // instead of a queue nobody reads, and System health opens checks_waiting_for_engine.
        $withoutWorkers = WorkerPool::checkTypesWithoutWorkers($this->registry);

        return array_values(array_intersect($configured, [...$aliveTypes, ...$withoutWorkers]));
    }

    /** @return list<string> */
    private function aliveRustEngineTypes(CarbonImmutable $at): array
    {
        $cutoff = $at->subSeconds(self::RustEngineHeartbeatSeconds)->format('Y-m-d H:i:s.uP');
        $query = DispatcherHeartbeat::query();
        $query->getQuery()
            ->where('id', 'like', 'rust-engine:%')
            ->where('last_seen_at', '>=', $cutoff);

        $alive = [];
        foreach ($query->pluck('id') as $heartbeatId) {
            if (! is_string($heartbeatId)) {
                continue;
            }
            $parts = explode(':', $heartbeatId, 3);
            if (count($parts) >= 3 && $parts[1] !== '') {
                $alive[$parts[1]] = true;
            }
        }

        return array_keys($alive);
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
        $toRustEngine = $definition instanceof CheckDefinition && in_array($check->type->value, $this->rustOwnedTypes($at), true);
        $lease = $toRustEngine ? self::RustEngineHeartbeatSeconds
            : ExecutionBudget::queuedLease($definition->timeout ?? ExecutionBudget::MaximumTimeout, $definition->queue ?? 'checks-fast');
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

        if ($toRustEngine) {
            DB::afterCommit(static function () use ($checkId): void {
                DB::selectOne("SELECT pg_notify('heptapod_engine_wake', ?)", [(string) $checkId]);
            });

            return $attempt;
        }

        // The work slot, not this callback, recovers death between commit and Redis enqueue.
        DB::afterCommit(function () use ($checkId, $token, $definition): void {
            RunCheck::dispatch($checkId, $token, $definition->timeout, $definition->queue);
        });

        return $attempt;
    }
}
