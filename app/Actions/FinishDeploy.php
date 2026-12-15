<?php

declare(strict_types=1);

namespace Heptapod\Actions;

use Carbon\CarbonImmutable;
use Heptapod\Models\Deploy;

/**
 * Records the end of a deploy: its grace now ends a minute after the finish, never later than the maximum fixed at the
 * start and never before the start (a clock that stepped back). It touches no delivery: the send-time hold (DeployGrace)
 * releases what it held at its next look, within a minute. A repeated finish changes nothing.
 */
final readonly class FinishDeploy
{
    public function __invoke(Deploy $deploy): Deploy
    {
        $at = CarbonImmutable::now('UTC');
        $finishedAt = $at->max($deploy->started_at);
        // Only the first finish writes; a concurrent or repeated one finds finished_at set and returns it unchanged.
        $open = Deploy::query()->whereKey($deploy->id);
        $open->getQuery()->whereNull('finished_at');
        $open->update(['finished_at' => $finishedAt,
            'grace_until' => $deploy->grace_until->min($finishedAt->addMinute())->format('Y-m-d H:i:s.uP')]);

        return $deploy->refresh();
    }
}
