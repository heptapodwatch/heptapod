<?php

declare(strict_types=1);

namespace Heptapod\Addons\Servers\Data;

use Heptapod\Addons\Servers\ServerServiceState;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One systemd service of the server page's Services section: one with a problem, an open issue or ignored (ServerReader::services). */
#[TypeScript]
final class ServerServiceData extends Data
{
    public function __construct(
        public readonly string $unit,
        /** Null while services are unknown and it has no open issue. */
        public readonly ?ServerServiceState $state,
        /** When it failed, or since when it restarts. */
        public readonly ?string $since,
        /** Automatic restarts within EvaluateServerIssues::RestartLoopMinutes up to the newest report. */
        public readonly int $restarts,
        /** Whether a timer starts it; false while it is not reported. */
        public readonly bool $timer,
        public readonly bool $ignored,
        /** Since when its issue is open; null without one. */
        public readonly ?string $issue_opened_at,
    ) {}
}
