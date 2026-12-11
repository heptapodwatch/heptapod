<?php

declare(strict_types=1);

namespace Heptapod\Data\Ui;

use Heptapod\Enums\SiteStatus;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the Heptapod mark shows: the rows on Status that are broken now (SiteStatus::broken()), by kind and state, in
 * the shapes of the Status rings. A server whose only open issue is "No report" and every system issue are Check errors.
 */
#[TypeScript]
final class ShellMarkData extends Data
{
    /** The mark's digit. */
    public readonly int $count;

    /** The worst of them, Ok without any: Down or Failed light the digit red, Check error leaves it neutral. */
    public readonly SiteStatus $state;

    public function __construct(
        public readonly int $sites_down,
        public readonly int $sites_failed,
        public readonly int $sites_check_error,
        public readonly int $servers_failed,
        public readonly int $servers_check_error,
        public readonly int $system_issues,
    ) {
        $this->count = $sites_down + $sites_failed + $sites_check_error + $servers_failed + $servers_check_error + $system_issues;
        $this->state = match (true) {
            $sites_down > 0 => SiteStatus::Down,
            $sites_failed + $servers_failed > 0 => SiteStatus::Failed,
            $this->count > 0 => SiteStatus::CheckError,
            default => SiteStatus::Ok,
        };
    }
}
