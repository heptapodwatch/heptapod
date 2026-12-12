<?php

declare(strict_types=1);

namespace Heptapod\Data\Ui;

use Heptapod\SystemHealth\DatabaseGrowthData;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Support\Lazy\ClosureLazy;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** Props of GET /system/database: the database's size and its projection. A closure, so the shell's partial reloads skip it. */
#[TypeScript]
final class SystemDatabasePageData extends Data
{
    public function __construct(
        /** Null until the first daily size sample exists. */
        public readonly ClosureLazy|DatabaseGrowthData|null $growth,
    ) {}
}
