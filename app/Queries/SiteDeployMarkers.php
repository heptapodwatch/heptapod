<?php

declare(strict_types=1);

namespace Heptapod\Queries;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\DeployMarkerData;
use Heptapod\Contracts\InstanceFeature;
use Heptapod\Contracts\SiteDeploys;
use Heptapod\Models\Deploy;
use Heptapod\Models\Site;

final readonly class SiteDeployMarkers implements SiteDeploys
{
    public function markers(array $siteIds, CarbonImmutable $from, CarbonImmutable $until): array
    {
        if ($siteIds === [] || ! InstanceFeature::Deploys->enabled()) {
            return [];
        }
        // The newest Limit of the range from the (site_id, started_at) index, then oldest first.
        $query = Deploy::query();
        $query->getQuery()->join('sites', 'sites.id', '=', 'deploys.site_id')->select('deploys.*')->selectRaw(Site::displayNameSql().' AS site_name')
            ->whereIntegerInRaw('deploys.site_id', $siteIds)
            ->where('deploys.started_at', '>=', $from->format('Y-m-d H:i:s.uP'))->where('deploys.started_at', '<=', $until->format('Y-m-d H:i:s.uP'))
            ->orderByDesc('deploys.started_at')->orderByDesc('deploys.id')->limit(self::Limit);
        $now = CarbonImmutable::now('UTC');

        return array_values($query->get()->reverse()->map(static function (Deploy $deploy) use ($now): DeployMarkerData {
            $siteName = $deploy->getAttribute('site_name');

            return DeployReader::marker($deploy, is_string($siteName) ? $siteName : throw new \LogicException('A deploy marker needs its site name.'), $now);
        })->all());
    }
}
