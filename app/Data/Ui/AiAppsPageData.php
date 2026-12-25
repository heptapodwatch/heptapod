<?php

declare(strict_types=1);

namespace Heptapod\Data\Ui;

use Heptapod\Contracts\PaginationData;
use Heptapod\Models\OAuthConnection;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
final class AiAppsPageData extends Data
{
    /**
     * @param  list<AiConnectionData>  $connections
     */
    public function __construct(
        /** Whether AI apps may connect to this instance. */
        public readonly bool $enabled,
        /** The address an AI app connects to; null while they may not. */
        public readonly ?string $mcp_url,
        /** Whether everyone's connections are listed (Owners only) instead of the viewer's own. */
        public readonly bool $everyone,
        public readonly array $connections,
        public readonly PaginationData $connections_pagination,
        /** After how many days without use a connection ends. */
        public readonly int $unused_days = OAuthConnection::UnusedDays,
    ) {}
}
