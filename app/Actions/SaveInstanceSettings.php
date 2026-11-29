<?php

declare(strict_types=1);

namespace Heptapod\Actions;

use Heptapod\Contracts\InstanceFeature;
use Heptapod\Contracts\Mail\MailDesign;
use Heptapod\Exceptions\ExpectedRefusal;
use Heptapod\Settings\InstanceSettings;

final readonly class SaveInstanceSettings
{
    public function __construct(private InstanceSettings $settings) {}

    /**
     * A null design or zone keeps the saved one, and only the named feature toggles change: a PATCH that names only the
     * instance changes only the name. The toggles live in their own settings group, so this save never writes them back.
     *
     * @param  array<value-of<InstanceFeature>, bool>  $featureToggles
     */
    public function __invoke(string $name, ?MailDesign $mailDesign, ?string $timezone = null, array $featureToggles = []): void
    {
        foreach (array_keys($featureToggles) as $value) {
            $feature = InstanceFeature::from($value);
            if (! $feature->enabledByServer() || ! $feature->hasOwnerToggle()) {
                throw new ExpectedRefusal(status: 422, messageKey: 'errors.features.disabled_by_server', errorCode: $feature->value.'_disabled_by_server');
            }
        }
        $this->settings->name = $name;
        if ($mailDesign instanceof MailDesign) {
            $this->settings->mail_design = $mailDesign;
        }
        if ($timezone !== null) {
            $this->settings->timezone = $timezone;
        }
        $this->settings->save();
        foreach ($featureToggles as $value => $on) {
            InstanceFeature::from($value)->turn($on);
        }
    }
}
