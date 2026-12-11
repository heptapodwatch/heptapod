<?php

declare(strict_types=1);

namespace Heptapod\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** What an entry of the Incidents list is about: a check of a site, a server, or Heptapod itself (a system issue). */
#[TypeScript]
enum IncidentType: string
{
    case Site = 'site';
    case Server = 'server';
    case System = 'system';
}
