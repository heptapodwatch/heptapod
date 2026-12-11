<?php

declare(strict_types=1);

namespace Heptapod\Contracts;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
enum FilterSlot: string
{
    case Bar = 'bar';
    /** Behind the bar's Filters button; shown in the bar as a chip while active. */
    case Menu = 'menu';
    case HistoryRange = 'history-range';
    case History = 'history';
}
