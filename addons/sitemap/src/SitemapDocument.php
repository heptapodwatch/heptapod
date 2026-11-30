<?php

declare(strict_types=1);

namespace Heptapod\Addons\Sitemap;

final readonly class SitemapDocument
{
    /** @param list<string|null> $locations Distinct entry locations in document order; null for a location longer than the reader keeps, whose text is dropped. */
    public function __construct(public bool $index, public array $locations) {}
}
