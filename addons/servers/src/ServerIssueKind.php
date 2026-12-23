<?php

declare(strict_types=1);

namespace Heptapod\Addons\Servers;

use Illuminate\Support\Str;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What a server issue is about, in display order: the first open one names the server's state. Never "Down": "No report"
 * means we could not hear from the server.
 */
#[TypeScript]
enum ServerIssueKind: string
{
    case NoReport = 'no_report';
    case DiskFull = 'disk_full';
    case MemoryLow = 'memory_low';
    case LoadHigh = 'load_high';
    /** A systemd service that failed or keeps restarting; `cause` in its opened values says which. */
    case ServiceFailing = 'service_failing';

    /** An issue's scope as people read it: a service without its `.service`. */
    public function scopeName(string $scope): string
    {
        return $this === self::ServiceFailing ? Str::chopEnd($scope, '.service') : $scope;
    }
}
