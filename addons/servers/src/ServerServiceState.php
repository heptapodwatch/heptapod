<?php

declare(strict_types=1);

namespace Heptapod\Addons\Servers;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** How a systemd service on the server page is doing. */
#[TypeScript]
enum ServerServiceState: string
{
    case Failed = 'failed';
    case Restarting = 'restarting';
    /** A timer's job whose last run failed and the one before did not: no issue until its next run fails too. */
    case FailedOnce = 'failed_once';
    /** Nothing reported: only an ignored service is listed without a problem. */
    case Fine = 'fine';
}
