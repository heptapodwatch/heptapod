<?php

declare(strict_types=1);

namespace Heptapod\Addons\Sitemap;

final readonly class SitemapDocument
{
    /**
     * @param  list<string>  $locations  Distinct entry locations in document order.
     * @param  list<string>  $cutLocations  Locations cut at the reading bound: over-long text, never a URL to parse or request.
     */
    public function __construct(public bool $index, public array $locations, public array $cutLocations = []) {}
}
