<?php

declare(strict_types=1);

namespace Heptapod\Actions;

use Heptapod\Settings\CanaryMailRelaySecret;
use Illuminate\Support\Str;

/** A new bearer secret for the mail relay; the old one stops working at once. Returns the only plain-text copy. */
final readonly class RotateCanaryMailSecret
{
    public function __construct(private CanaryMailRelaySecret $relay, private ResumeMailCanaryWatching $resume) {}

    public function __invoke(): string
    {
        $secret = 'hpm_'.Str::random(43);
        ($this->resume)(fn () => $this->relay->replace($secret));

        return $secret;
    }
}
