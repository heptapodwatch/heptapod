<?php

declare(strict_types=1);

namespace Heptapod\Contracts;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A deploy of a site as a chart marker, timeline entry or "Last deploy" line shows it: a band from start to end, a line while
 * its end is unknown. A start-only deploy has no status; its end, when known, came from the site's uptime checks.
 */
#[TypeScript]
final class DeployMarkerData extends Data
{
    public function __construct(
        public readonly int $id,
        public readonly int $site_id,
        public readonly string $site_name,
        public readonly string $started_at,
        /** The finish, or the end the checks showed (end_source). */
        public readonly ?string $finished_at,
        /** As the deploy script sent it: untrusted text. */
        public readonly ?string $ref,
        public readonly ?string $message,
        public readonly ?DeployStatus $status = null,
        public readonly ?DeployEndSource $end_source = null,
    ) {}
}
