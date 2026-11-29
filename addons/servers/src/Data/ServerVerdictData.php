<?php

declare(strict_types=1);

namespace Heptapod\Addons\Servers\Data;

use Heptapod\Addons\Servers\ServerResource;
use Heptapod\Addons\Servers\ServerVerdictKind;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One resource's verdict over the rolled-up days (ServerMetrics::verdicts); the browser words it. */
#[TypeScript]
final class ServerVerdictData extends Data
{
    public function __construct(
        public readonly ServerResource $resource,
        /** The mount, for disk space only. */
        public readonly ?string $mount,
        public readonly ServerVerdictKind $kind,
        /** The days the rolled-up window holds (at most 14). */
        public readonly int $of_days,
        /** Short: the share of the time over the line. */
        public readonly ?int $percent,
        /** Tight and Over: on how many days; FullIn: in how many days. */
        public readonly ?int $days,
        /** Tight: the newest hour of the hour of day that was tight most often (the browser shows its local time). */
        public readonly ?string $at,
    ) {}
}
