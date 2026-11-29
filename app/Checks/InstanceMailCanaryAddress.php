<?php

declare(strict_types=1);

namespace Heptapod\Checks;

use Heptapod\Contracts\MailCanaryAddress;
use Heptapod\Settings\CanaryMailRelaySettings;
use Heptapod\Settings\InstanceSettings;

final readonly class InstanceMailCanaryAddress implements MailCanaryAddress
{
    public function __construct(private InstanceSettings $settings) {}

    public function relayConfigured(): bool
    {
        return $this->settings->canary_mail_address !== null && app(CanaryMailRelaySettings::class)->secret !== null;
    }

    public function for(string $token): ?string
    {
        $address = $this->settings->canary_mail_address;
        if ($address === null) {
            return null;
        }
        [$local, $domain] = explode('@', $address, 2);

        return $local.'+'.$token.'@'.$domain;
    }
}
