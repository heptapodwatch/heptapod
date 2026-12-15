<?php

declare(strict_types=1);

namespace Heptapod\Actions;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\DeployEndSource;
use Heptapod\Contracts\DeployStatus;
use Heptapod\Models\Deploy;
use Illuminate\Database\Query\Builder;

/**
 * Records the end of a deploy: its grace now ends a minute after the finish, never later than the maximum fixed at the
 * start and never before the start (a clock that stepped back). It touches no delivery: the send-time hold (DeployGrace)
 * releases what it held at its next look, within a minute. A repeated finish changes nothing. A finish replaces an end the
 * checks found (EndDeploysFromChecks), but never extends the grace that end already shortened.
 */
final readonly class FinishDeploy
{
    public function __invoke(Deploy $deploy, DeployStatus $status = DeployStatus::Succeeded): Deploy
    {
        if ($status === DeployStatus::NotFinished) {
            throw new \InvalidArgumentException('A finish is succeeded or failed.');
        }
        $at = CarbonImmutable::now('UTC');
        $finishedAt = $at->max($deploy->started_at);
        // Only the first finish writes; a concurrent or repeated one finds it set and returns the deploy unchanged.
        $open = Deploy::query()->whereKey($deploy->id);
        $open->getQuery()->where(static fn (Builder $query) => $query->whereNull('finished_at')->orWhere('end_source', DeployEndSource::Heuristic->value));
        $open->update(['finished_at' => $finishedAt, 'status' => $status->value, 'end_source' => DeployEndSource::Finish->value,
            'grace_until' => $deploy->grace_until->min($finishedAt->addMinute())->format('Y-m-d H:i:s.uP')]);

        return $deploy->refresh();
    }
}
