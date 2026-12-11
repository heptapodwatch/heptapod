<?php

declare(strict_types=1);

namespace Heptapod\Contracts;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One open server issue as the Status page lists it: its server, what is wrong in the alert's words, and since when. */
#[TypeScript]
final class ServerIssueRowData extends Data
{
    public function __construct(
        public readonly int $id,
        public readonly int $server_id,
        public readonly string $server_name,
        /** A ServerIssueKind value of the servers addon; core cannot use addon enums. */
        #[LiteralTypeScriptType('Heptapod.Addons.Servers.ServerIssueKind')]
        public readonly string $kind,
        /** The issue's name with its scope, e.g. "Disk full (/data)". */
        public readonly string $name,
        public readonly string $summary,
        public readonly string $opened_at,
    ) {}
}
