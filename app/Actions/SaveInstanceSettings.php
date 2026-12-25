<?php

declare(strict_types=1);

namespace Heptapod\Actions;

use Heptapod\Contracts\InstanceFeature;
use Heptapod\Contracts\Mail\MailDesign;
use Heptapod\Exceptions\ExpectedRefusal;
use Heptapod\Settings\InstanceSettings;

final readonly class SaveInstanceSettings
{
    public function __construct(private InstanceSettings $settings, private ResumeMailCanaryWatching $resume) {}

    /**
     * A null design, zone or AI connections choice keeps the saved one, and only the named feature toggles change: a PATCH that names only the
     * instance changes only the name. The toggles live in their own settings group, so this save never writes them back.
     * The canary mail address is kept by false and cleared by null.
     *
     * @param  array<value-of<InstanceFeature>, bool>  $featureToggles
     */
    public function __invoke(string $name, ?MailDesign $mailDesign, ?string $timezone = null, array $featureToggles = [], string|false|null $canaryMailAddress = false, ?bool $aiConnections = null): void
    {
        foreach (array_keys($featureToggles) as $value) {
            $feature = InstanceFeature::from($value);
            if (! $feature->available() || ! $feature->hasOwnerToggle()) {
                throw new ExpectedRefusal(status: 422, messageKey: 'errors.features.disabled_by_server', errorCode: $feature->value.'_disabled_by_server');
            }
        }
        ($this->resume)(function () use ($name, $mailDesign, $timezone, $featureToggles, $canaryMailAddress, $aiConnections): void {
            $this->settings->name = $name;
            if ($mailDesign instanceof MailDesign) {
                $this->settings->mail_design = $mailDesign;
            }
            if ($timezone !== null) {
                $this->settings->timezone = $timezone;
            }
            if ($aiConnections !== null) {
                $this->settings->ai_connections = $aiConnections;
            }
            if ($canaryMailAddress !== false) {
                $this->settings->canary_mail_address = $canaryMailAddress === null ? null : strtolower($canaryMailAddress);
            }
            $this->settings->save();
            foreach ($featureToggles as $value => $on) {
                InstanceFeature::from($value)->turn($on);
            }
        });
    }
}
