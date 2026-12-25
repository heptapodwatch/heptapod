<?php

declare(strict_types=1);

namespace Heptapod\Data\Ui;

use Heptapod\Contracts\PaginationData;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
final class InstancePageData extends Data
{
    /** @param  list<AiConnectionData>  $connections  the team's AI connections */
    public function __construct(
        public readonly InstanceSettingsData $instancePage,
        public readonly array $connections,
        public readonly PaginationData $connections_pagination,
    ) {}
}
