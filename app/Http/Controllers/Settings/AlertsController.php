<?php

declare(strict_types=1);

namespace Heptapod\Http\Controllers\Settings;

use Heptapod\Actions\UpdateAlertSensitivity;
use Heptapod\Data\Ui\AlertSensitivityData;
use Heptapod\Data\Ui\AlertSensitivitySettingsPageData;
use Heptapod\Data\Ui\AlertsSettingsPageData;
use Heptapod\Enums\AlertReminders;
use Heptapod\Enums\AlertSensitivity;
use Heptapod\Enums\Capability;
use Heptapod\Events\Notifications\EffectiveAlertSensitivity;
use Heptapod\Http\Controllers\Controller;
use Heptapod\Http\Requests\Settings\UpdateAlertSensitivityRequest;
use Heptapod\Models\User;
use Heptapod\Queries\NotificationSettingsReader;
use Heptapod\Settings\InstanceSettings;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/** Settings › Alerts: who hears about problems, where, and how soon. Every role sees the page; the team parts need manage. */
final class AlertsController extends Controller
{
    public function edit(#[CurrentUser] User $user, NotificationSettingsReader $reader, InstanceSettings $settings): Response
    {
        return Inertia::render('settings/alerts', new AlertsSettingsPageData(
            own: $reader->user($user),
            team: Capability::Manage->allows($user) ? $reader->team($user) : null,
            sensitivity: new AlertSensitivitySettingsPageData(
                AlertSensitivityData::fromEffective(EffectiveAlertSensitivity::team($settings)),
                AlertSensitivityData::presets(),
                AlertSensitivity::bounds(),
            ),
        ));
    }

    public function update(UpdateAlertSensitivityRequest $request, UpdateAlertSensitivity $update): RedirectResponse
    {
        $update(new EffectiveAlertSensitivity($request->integer('alert_after_minutes'), $request->integer('alert_recovery_checks'),
            $request->boolean('alert_confirms_other_checks'), $request->enum('alert_reminders', AlertReminders::class) ?? throw new \LogicException('Validated reminders are missing.'), false));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('alert_sensitivity.saved')]);

        return back();
    }
}
