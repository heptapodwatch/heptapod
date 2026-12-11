<?php

declare(strict_types=1);

namespace Heptapod\Data\Ui;

use Heptapod\Enums\HealthStatus;
use Heptapod\Enums\SiteStatus;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the Heptapod mark shows: the rows on Status that are broken now (SiteStatus::broken()), by kind and state, in
 * the shapes of the Status rings. A server whose only open issue is "No report" and every system issue are Check errors.
 * It also counts the Status notices that monitoring is not running normally and that no alert can go out, in the ink:
 * the mark covers everything Status covers.
 */
#[TypeScript]
final class ShellMarkData extends Data
{
    /** The mark's digit. */
    public readonly int $count;

    /** The worst of them, Ok without any: Down or Failed light the digit red; Check error and the notices leave it neutral. */
    public readonly SiteStatus $state;

    public function __construct(
        public readonly int $sites_down,
        public readonly int $sites_failed,
        public readonly int $sites_check_error,
        public readonly int $servers_failed,
        public readonly int $servers_check_error,
        public readonly int $system_issues,
        /** The check dispatcher and scheduled checks (ShellHealthData::$status). */
        public readonly HealthStatus $monitoring,
        /** Checks run, yet no channel hears about their outages or failures; it waits while monitoring is stopped. */
        public readonly bool $no_alert_route,
    ) {
        $this->count = $sites_down + $sites_failed + $sites_check_error + $servers_failed + $servers_check_error + $system_issues
            + ($monitoring === HealthStatus::Ok ? 0 : 1) + ($no_alert_route ? 1 : 0);
        $this->state = match (true) {
            $sites_down > 0 => SiteStatus::Down,
            $sites_failed + $servers_failed > 0 => SiteStatus::Failed,
            $this->count > 0 => SiteStatus::CheckError,
            default => SiteStatus::Ok,
        };
    }
}
