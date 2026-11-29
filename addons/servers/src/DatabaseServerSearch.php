<?php

declare(strict_types=1);

namespace Heptapod\Addons\Servers;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\InstanceFeature;
use Heptapod\Contracts\ServerSearch;

/** One read, bounded by $limit; nothing is read while servers are off. */
final readonly class DatabaseServerSearch implements ServerSearch
{
    public function __construct(private ServerReader $reader) {}

    public function matching(string $search, int $limit): array
    {
        return InstanceFeature::Servers->enabled() ? $this->reader->matching(CarbonImmutable::now(), $search, $limit) : [];
    }
}
