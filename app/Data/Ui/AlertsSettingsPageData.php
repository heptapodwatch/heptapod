<?php

declare(strict_types=1);

namespace Heptapod\Data\Ui;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** Settings › Alerts: the viewer's own channels, the team's (only for those who manage them) and the team's alert sensitivity. */
#[TypeScript]
final class AlertsSettingsPageData extends Data
{
    public function __construct(
        public readonly NotificationSettingsPageData $own,
        /** Null for a viewer without the manage capability: they never receive team channel names or addresses. */
        public readonly ?NotificationSettingsPageData $team,
        public readonly AlertSensitivitySettingsPageData $sensitivity,
    ) {}
}
