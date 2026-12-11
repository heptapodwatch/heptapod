<?php

declare(strict_types=1);

namespace Heptapod\Contracts;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One server issue as Status and Incidents list it: its server, what is wrong in the opening alert's words, and since when. */
#[TypeScript]
final class ServerIssueRowData extends Data
{
    public function __construct(
        public readonly int $id,
        /** Null once the server is removed; the issue stays as history. */
        public readonly ?int $server_id,
        public readonly string $server_name,
        /** A ServerIssueKind value of the servers addon; core cannot use addon enums. */
        #[LiteralTypeScriptType('Heptapod.Addons.Servers.ServerIssueKind')]
        public readonly string $kind,
        /** The issue's name with its scope, e.g. "Disk full (/data)". */
        public readonly string $name,
        public readonly string $summary,
        public readonly string $opened_at,
        public readonly ?string $resolved_at,
        /** Why it ended without recovering (the server was removed, its mount is ignored or no longer reported); null otherwise. */
        public readonly ?string $closed_reason = null,
    ) {}
}
