<?php

declare(strict_types=1);

namespace Heptapod\Contracts;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** A deploy of a site as a chart marker or timeline entry shows it: a band from start to finish, a line while unfinished. */
#[TypeScript]
final class DeployMarkerData extends Data
{
    public function __construct(
        public readonly int $id,
        public readonly int $site_id,
        public readonly string $site_name,
        public readonly string $started_at,
        public readonly ?string $finished_at,
        /** As the deploy script sent it: untrusted text. */
        public readonly ?string $ref,
        public readonly ?string $message,
    ) {}
}
