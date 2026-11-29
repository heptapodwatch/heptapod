<?php

declare(strict_types=1);

namespace Heptapod\Actions;

use Heptapod\Settings\CanaryMailRelaySettings;
use Illuminate\Support\Str;

/** A new bearer secret for the mail relay; the old one stops working at once. Returns the only plain-text copy. */
final readonly class RotateCanaryMailSecret
{
    public function __construct(private CanaryMailRelaySettings $settings) {}

    public function __invoke(): string
    {
        $secret = 'hpm_'.Str::random(43);
        $this->settings->secret = $secret;
        $this->settings->save();

        return $secret;
    }
}
