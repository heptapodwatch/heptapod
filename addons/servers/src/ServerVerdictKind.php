<?php

declare(strict_types=1);

namespace Heptapod\Addons\Servers;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What 14 days of a resource say (ServerMetrics::verdicts); a resource that is fine has none. Over and FullIn are for
 * disk space only: a disk is never "short".
 */
#[TypeScript]
enum ServerVerdictKind: string
{
    case Unused = 'unused';
    case Tight = 'tight';
    case Short = 'short';
    case Over = 'over';
    case FullIn = 'full_in';
}
