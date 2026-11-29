<?php

declare(strict_types=1);

namespace Heptapod\Addons\Servers;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** A resource a verdict or the waiting cause is about; Io is disk I/O (pressure only), Disk the space on one mount. */
#[TypeScript]
enum ServerResource: string
{
    case Cpu = 'cpu';
    case Memory = 'memory';
    case Io = 'io';
    case Disk = 'disk';
}
