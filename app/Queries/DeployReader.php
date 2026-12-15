<?php

declare(strict_types=1);

namespace Heptapod\Queries;

use Carbon\CarbonImmutable;
use Heptapod\Actions\StartDeploy;
use Heptapod\Contracts\DeployAttributionData;
use Heptapod\Contracts\DeployMarkerData;
use Heptapod\Contracts\DeployStatus;
use Heptapod\Contracts\InstanceFeature;
use Heptapod\Models\Deploy;
use Illuminate\Support\Facades\DB;

/** The deploy facts beside charts (SiteDeployMarkers): a site's last deploy, the 30-day cadence and incident attribution. */
final readonly class DeployReader
{
    /** An incident that starts up to this long after the end of a deploy is attributed to it. */
    public const int AttributionMinutes = 15;

    public const int CadenceDays = 30;

    public static function marker(Deploy $deploy, string $siteName, CarbonImmutable $now): DeployMarkerData
    {
        return new DeployMarkerData($deploy->id, $deploy->site_id, $siteName, $deploy->started_at->utc()->toIso8601String(),
            $deploy->finished_at?->utc()->toIso8601String(), $deploy->ref, $deploy->message, $deploy->outcome($now), $deploy->end_source);
    }

    /**
     * The deploy that decides a site's deploy attention: its newest deploy whose outcome is known, so one still within its
     * grace without an end is not yet. A failed one needs attention (Failed tone); so does one that expected a finish and
     * passed its grace without one (Warning tone, "not finished"). A later succeeded deploy, an end the checks found, or
     * a start-only deploy whose grace passed clears it. SQL over the site id column $site at the bound instant; one
     * backward (site_id, started_at) index scan that stops at the first decided deploy.
     *
     * @param  literal-string  $site
     * @return array{0: literal-string, 1: list<string>} the attention of the deciding deploy: 'failed', 'not_finished' or NULL, and its bindings
     */
    public static function attentionSql(string $site, CarbonImmutable $now): array
    {
        return [<<<SQL
            (SELECT CASE WHEN d.status = 'failed' THEN 'failed' WHEN d.expects_finish AND d.finished_at IS NULL THEN 'not_finished' END
                FROM deploys d WHERE d.site_id = {$site} AND (d.finished_at IS NOT NULL OR d.grace_until <= ?::timestamptz)
                ORDER BY d.started_at DESC, d.id DESC LIMIT 1)
            SQL, [$now->utc()->format('Y-m-d H:i:s.uP')]];
    }

    /**
     * The deploy each site needs attention for (attentionSql), by site id; a site whose deciding deploy is fine is absent,
     * and so is every site while deploys are off.
     *
     * @param  list<int>  $siteIds
     * @return array<int, Deploy>
     */
    public function attention(array $siteIds, CarbonImmutable $now): array
    {
        return array_filter($this->deciding($siteIds, $now), static fn (Deploy $deploy): bool => self::needsAttention($deploy, $now));
    }

    public static function needsAttention(Deploy $deploy, CarbonImmutable $now): bool
    {
        return in_array($deploy->outcome($now), [DeployStatus::Failed, DeployStatus::NotFinished], true);
    }

    /**
     * Each site's deciding deploy (attentionSql), by site id; a site without a decided deploy is absent, and so is every
     * site while deploys are off.
     *
     * @param  list<int>  $siteIds
     * @return array<int, Deploy>
     */
    public function deciding(array $siteIds, CarbonImmutable $now): array
    {
        if ($siteIds === [] || ! InstanceFeature::Deploys->enabled()) {
            return [];
        }
        $rows = DB::select('SELECT d.* FROM unnest(?::bigint[]) AS s(id) CROSS JOIN LATERAL (SELECT * FROM deploys WHERE deploys.site_id = s.id '
            .'AND (finished_at IS NOT NULL OR grace_until <= ?::timestamptz) ORDER BY started_at DESC, id DESC LIMIT 1) d',
            [$this->idArray($siteIds), $now->utc()->format('Y-m-d H:i:s.uP')]);
        $deciding = [];
        foreach (Deploy::hydrate($rows) as $deploy) {
            $deciding[$deploy->site_id] = $deploy;
        }

        return $deciding;
    }

    /**
     * The newest deploy of each site that has one, by site id; none while deploys are off. One (site_id, started_at) index
     * probe per site.
     *
     * @param  list<int>  $siteIds
     * @return array<int, Deploy>
     */
    public function latest(array $siteIds): array
    {
        if ($siteIds === [] || ! InstanceFeature::Deploys->enabled()) {
            return [];
        }
        $rows = DB::select('SELECT d.* FROM unnest(?::bigint[]) AS s(id) CROSS JOIN LATERAL (SELECT * FROM deploys WHERE deploys.site_id = s.id ORDER BY started_at DESC, id DESC LIMIT 1) d',
            [$this->idArray($siteIds)]);

        $latest = [];
        foreach (Deploy::hydrate($rows) as $deploy) {
            $latest[$deploy->site_id] = $deploy;
        }

        return $latest;
    }

    /**
     * How many deploys each site started in the last CadenceDays, by site id; a site without any is absent, and so is every
     * site while deploys are off. An index-only range of (site_id, started_at) per site.
     *
     * @param  list<int>  $siteIds
     * @return array<int, int>
     */
    public function recentCounts(array $siteIds, CarbonImmutable $now): array
    {
        if ($siteIds === [] || ! InstanceFeature::Deploys->enabled()) {
            return [];
        }

        $rows = DB::select('SELECT s.id AS site_id, c.deploys FROM unnest(?::bigint[]) AS s(id) CROSS JOIN LATERAL '
            .'(SELECT count(*)::int AS deploys FROM deploys WHERE deploys.site_id = s.id AND deploys.started_at > ?) c WHERE c.deploys > 0',
            [$this->idArray($siteIds), $now->subDays(self::CadenceDays)->format('Y-m-d H:i:s.uP')]);
        $counts = [];
        foreach ($rows as $row) {
            /** @var \stdClass&object{site_id: int, deploys: int} $row */
            $counts[$row->site_id] = $row->deploys;
        }

        return $counts;
    }

    /** @param list<int> $siteIds as a Postgres bigint[] literal */
    private function idArray(array $siteIds): string
    {
        return '{'.implode(',', $siteIds).'}';
    }

    /**
     * The deploy a problem that started at $startedAt falls in: started at or before it, and ended (or, without a known end,
     * its grace maximum passed) at most AttributionMinutes before it. The latest such deploy; null without one or while off.
     */
    public function attribution(int $siteId, CarbonImmutable $startedAt): ?DeployAttributionData
    {
        if (! InstanceFeature::Deploys->enabled()) {
            return null;
        }
        $candidates = Deploy::query();
        $candidates->getQuery()->where('site_id', $siteId)->where('started_at', '<=', $startedAt->format('Y-m-d H:i:s.uP'))
            ->where('started_at', '>=', $startedAt->subMinutes(StartDeploy::MaxGraceMinutes + self::AttributionMinutes)->format('Y-m-d H:i:s.uP'))
            ->orderByDesc('started_at')->orderByDesc('id')->limit(20);
        foreach ($candidates->get() as $deploy) {
            if ($startedAt <= ($deploy->finished_at ?? $deploy->grace_until)->addMinutes(self::AttributionMinutes)) {
                return new DeployAttributionData($deploy->id, $deploy->ref, max(1, (int) round($deploy->started_at->diffInSeconds($startedAt) / 60)));
            }
        }

        return null;
    }
}
