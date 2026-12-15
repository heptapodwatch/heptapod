<?php

declare(strict_types=1);

namespace Heptapod\Contracts;

use Carbon\CarbonImmutable;

/** The deploys of sites (InstanceFeature::Deploys), for charts outside a site's own pages; none while deploys are off. */
interface SiteDeploys
{
    /** The most markers one read returns: the newest of a range. */
    public const int Limit = 200;

    /**
     * The deploys of the sites that started in [$from, $until], oldest first. Callers pass only sites the viewer may see.
     *
     * @param  list<int>  $siteIds
     * @return list<DeployMarkerData>
     */
    public function markers(array $siteIds, CarbonImmutable $from, CarbonImmutable $until): array;
}
