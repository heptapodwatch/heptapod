<?php

declare(strict_types=1);

namespace Heptapod\Queries;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\DeployMarkerData;
use Heptapod\Contracts\InstanceFeature;
use Heptapod\Contracts\SiteDeploys;
use Heptapod\Models\Site;
use Illuminate\Support\Facades\DB;

final readonly class SiteDeployMarkers implements SiteDeploys
{
    public function markers(array $siteIds, CarbonImmutable $from, CarbonImmutable $until): array
    {
        if ($siteIds === [] || ! InstanceFeature::Deploys->enabled()) {
            return [];
        }
        // The newest Limit of the range from the (site_id, started_at) index, then oldest first.
        $rows = DB::table('deploys')->join('sites', 'sites.id', '=', 'deploys.site_id')->whereIntegerInRaw('deploys.site_id', $siteIds)
            ->where('deploys.started_at', '>=', $from->format('Y-m-d H:i:s.uP'))->where('deploys.started_at', '<=', $until->format('Y-m-d H:i:s.uP'))
            ->orderByDesc('deploys.started_at')->orderByDesc('deploys.id')->limit(self::Limit)
            ->select(['deploys.id', 'deploys.site_id', 'deploys.started_at', 'deploys.finished_at', 'deploys.ref', 'deploys.message'])
            ->selectRaw(Site::displayNameSql().' AS site_name')->get();

        $markers = [];
        foreach ($rows->reverse() as $row) {
            /** @var \stdClass&object{id: int, site_id: int, site_name: string, started_at: string, finished_at: string|null, ref: string|null, message: string|null} $row */
            $markers[] = new DeployMarkerData($row->id, $row->site_id, $row->site_name, CarbonImmutable::parse($row->started_at)->toIso8601String(),
                $row->finished_at === null ? null : CarbonImmutable::parse($row->finished_at)->toIso8601String(), $row->ref, $row->message);
        }

        return $markers;
    }
}
