<?php

declare(strict_types=1);

namespace Heptapod\Actions;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\DeployEndSource;
use Heptapod\Contracts\DeployStatus;
use Heptapod\Events\Notifications\NotificationLocks;
use Heptapod\Models\Deploy;
use Illuminate\Support\Facades\DB;

/**
 * Records the end of a deploy: its grace now ends a minute after the finish, never later than the maximum fixed at the
 * start and never before the start (a clock that stepped back). It touches no delivery: the send-time hold (DeployGrace)
 * releases what it held at its next look, within a minute. A repeated finish changes nothing. A finish replaces an end the
 * checks found (heptapod_end_start_only_deploys), but never extends the grace that end already shortened.
 */
final readonly class FinishDeploy
{
    public function __construct(private RecordDeployAlerts $alerts) {}

    public function __invoke(Deploy $deploy, DeployStatus $status = DeployStatus::Succeeded): Deploy
    {
        if ($status === DeployStatus::NotFinished) {
            throw new \InvalidArgumentException('A finish is succeeded or failed.');
        }
        $at = CarbonImmutable::now('UTC');
        $finishedAt = $at->max($deploy->started_at);
        // Only the first finish writes; a concurrent or repeated one finds it set and returns the deploy unchanged. The
        // grace is shortened against the row as it is now: an end the checks found meanwhile may already have shortened it.
        // The site first, as RecordDeployAlerts::sweep() takes it before the deploys it clears.
        NotificationLocks::sites([$deploy->site_id]);
        $written = DB::update('UPDATE deploys SET finished_at = ?, status = ?, end_source = ?, grace_until = LEAST(grace_until, ?::timestamptz) '
            ."WHERE id = ? AND (finished_at IS NULL OR end_source = 'heuristic')", [$finishedAt->format('Y-m-d H:i:s.uP'), $status->value,
                DeployEndSource::Finish->value, $finishedAt->addMinute()->format('Y-m-d H:i:s.uP'), $deploy->id]);
        if ($written === 1) {
            ($this->alerts)($deploy->site_id, $status === DeployStatus::Failed ? $deploy->id : null);
        }

        return $deploy->refresh();
    }
}
