<?php

declare(strict_types=1);

namespace Heptapod\Data\Ui;

use Heptapod\Contracts\CheckKey;
use Heptapod\Enums\IncidentCause;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** An incident as the history block of a site or check page lists it: which check, what kind, from when to when. */
#[TypeScript]
final class IncidentBriefData extends Data
{
    public function __construct(
        public readonly int $id,
        public readonly CheckKey $check,
        public readonly int $check_id,
        public readonly IncidentCause $cause,
        public readonly string $started_at,
        public readonly ?string $resolved_at,
        public readonly int $duration_seconds,
    ) {}
}
