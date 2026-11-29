<?php

declare(strict_types=1);

namespace Heptapod\Settings;

use Spatie\LaravelSettings\Settings;

/**
 * The mail relay's bearer secret, in its own group: spatie saves every property of a loaded group, so a General settings
 * save that overlaps a rotation would otherwise write the revoked secret back. Only RotateCanaryMailSecret writes it.
 */
final class CanaryMailRelaySettings extends Settings
{
    public ?string $secret = null;

    public static function group(): string
    {
        return 'canary_mail_relay';
    }

    /** @return list<string> */
    public static function encrypted(): array
    {
        return ['secret'];
    }
}
