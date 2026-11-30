<?php

declare(strict_types=1);

namespace Heptapod\Addons\Sitemap;

final readonly class SitemapDocument
{
    /** @param list<string> $locations Distinct entry locations in document order. */
    public function __construct(public bool $index, public array $locations) {}
}
