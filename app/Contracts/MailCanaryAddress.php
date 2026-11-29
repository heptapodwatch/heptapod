<?php

declare(strict_types=1);

namespace Heptapod\Contracts;

interface MailCanaryAddress
{
    /** Whether the instance has both a canary mail address and a relay secret; without them no canary can arrive. */
    public function relayConfigured(): bool;

    /** The canary address of a mail token, such as canary+<token>@example.com; null while the instance has no canary mail address. */
    public function for(string $token): ?string;
}
