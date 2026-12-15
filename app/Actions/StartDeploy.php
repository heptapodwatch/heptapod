<?php

declare(strict_types=1);

namespace Heptapod\Actions;

use Carbon\CarbonImmutable;
use Heptapod\Models\Deploy;
use Heptapod\Models\Site;
use Illuminate\Support\Facades\DB;

/**
 * Records the start of a site's deploy and fixes its grace: the alerts of the site wait at most this long (DeployGrace).
 * The grace is, in this order, the one the caller sent, the p90 of the site's measured deploys, or the site's "Deploy grace".
 */
final readonly class StartDeploy
{
    /** The measured grace uses the latest finished deploys of the site, and only once there are this many. */
    public const int MeasuredWindow = 20;

    public const int MeasuredMinimum = 2;

    /** The longest grace a deploy call or a site's "Deploy grace" may set, in minutes. */
    public const int MaxGraceMinutes = 240;

    /** Called inside the caller's site write (AuthorizeSiteWrite). */
    public function __invoke(Site $site, ?string $ref, ?string $message, ?int $graceMinutes, ?int $tokenId, bool $expectsFinish = false): Deploy
    {
        $at = CarbonImmutable::now('UTC');

        return Deploy::query()->create(['site_id' => $site->id, 'started_at' => $at, 'ref' => $ref, 'message' => $message, 'expects_finish' => $expectsFinish,
            'grace_until' => $at->addMinutes($graceMinutes ?? $this->measuredMinutes($site->id) ?? $site->deploy_grace_minutes),
            'created_by_token_id' => $tokenId]);
    }

    /**
     * The 90th percentile (nearest rank) of the latest measured durations, whole minutes rounded up and at most
     * MaxGraceMinutes, so one deploy finished hours late cannot hold the site's alerts for hours; null with too few. The end
     * the checks found for a start-only deploy counts like a finish.
     */
    public function measuredMinutes(int $siteId): ?int
    {
        $latest = DB::table('deploys')->where('site_id', $siteId)->whereNotNull('finished_at')
            ->orderByDesc('started_at')->orderByDesc('id')->limit(self::MeasuredWindow)
            ->selectRaw('extract(epoch from finished_at - started_at) AS seconds');
        $row = DB::query()->fromSub($latest, 'latest')
            ->selectRaw('count(*) AS measured, percentile_disc(0.9) WITHIN GROUP (ORDER BY seconds) AS p90')->first();
        /** @var (\stdClass&object{measured: int, p90: string|float|null})|null $row */
        if ($row === null || $row->measured < self::MeasuredMinimum || $row->p90 === null) {
            return null;
        }

        return min(self::MaxGraceMinutes, max(1, (int) ceil((float) $row->p90 / 60)));
    }
}
