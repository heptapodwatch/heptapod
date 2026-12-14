<?php

declare(strict_types=1);

namespace Heptapod\Addons\Servers;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\ServerSearch;
use Heptapod\Contracts\TextSearch;

/** One read, bounded by $limit. */
final readonly class DatabaseServerSearch implements ServerSearch
{
    public function __construct(private ServerReader $reader) {}

    public function matching(TextSearch $search, int $limit): array
    {
        return $this->reader->matching(CarbonImmutable::now(), $search, $limit);
    }
}
