<?php

declare(strict_types=1);

namespace Heptapod\Data\Ui;

use Spatie\LaravelData\Data;
use Spatie\LaravelData\Support\Lazy\ClosureLazy;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Settings › Alerts: the viewer's own channels, the team's (only for those who manage them) and the team's alert
 * sensitivity. Every prop is a closure, so a section's partial reload reads only that section.
 */
#[TypeScript]
final class AlertsSettingsPageData extends Data
{
    public function __construct(
        public readonly ClosureLazy|NotificationSettingsPageData $own,
        /** Null for a viewer without the manage capability: they never receive team channel names or addresses. */
        public readonly ClosureLazy|NotificationSettingsPageData|null $team,
        public readonly ClosureLazy|AlertSensitivitySettingsPageData $sensitivity,
    ) {}
}
