<?php

declare(strict_types=1);

namespace Heptapod\Contracts;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** How the end of a deploy was found: its finish call, or for a start-only deploy the first passing uptime run after a failed one. */
#[TypeScript]
enum DeployEndSource: string
{
    case Finish = 'finish';
    case Heuristic = 'heuristic';
}
