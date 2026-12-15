<?php

declare(strict_types=1);

namespace Heptapod\Actions;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\DeployEndSource;
use Heptapod\Contracts\InstanceFeature;
use Illuminate\Support\Facades\DB;

/**
 * The end of a start-only deploy (expects_finish false) from the site's uptime checks: the first passing uptime run after a
 * failed one, both within the grace maximum of the deploy. It shortens the grace like a finish (end + 1 minute). A deploy whose
 * site never failed in that window keeps an unknown end. Called by the result recorder inside its site lock.
 */
final readonly class EndDeploysFromChecks
{
    public function __invoke(int $siteId, int $uptimeCheckId, CarbonImmutable $passedAt): void
    {
        if (! InstanceFeature::Deploys->enabled()) {
            return;
        }
        $at = $passedAt->utc()->format('Y-m-d H:i:s.uP');
        // The (site_id, grace_until) index: only deploys whose grace maximum has not passed.
        $open = DB::table('deploys')->where('site_id', $siteId)->where('grace_until', '>=', $at)->where('started_at', '<=', $at)
            ->where('expects_finish', false)->whereNull('finished_at')->get(['id', 'started_at']);
        foreach ($open as $deploy) {
            /** @var \stdClass&object{id: int, started_at: string} $deploy */
            $failed = DB::table('check_runs')->where('check_id', $uptimeCheckId)->where('result', 'failed')
                ->where('ended_at', '>=', $deploy->started_at)->where('ended_at', '<', $at)->exists();
            if ($failed) {
                // LEAST against the row as it is now, so a finish committed meanwhile is never lengthened.
                DB::update('UPDATE deploys SET finished_at = ?, end_source = ?, grace_until = LEAST(grace_until, ?::timestamptz) WHERE id = ? AND finished_at IS NULL',
                    [$at, DeployEndSource::Heuristic->value, $passedAt->addMinute()->utc()->format('Y-m-d H:i:s.uP'), $deploy->id]);
            }
        }
    }
}
