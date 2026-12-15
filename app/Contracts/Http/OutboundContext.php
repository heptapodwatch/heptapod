<?php

declare(strict_types=1);

namespace Heptapod\Contracts\Http;

use Carbon\CarbonImmutable;

/** One outbound fetch session: its requests share pinned target addresses and end at one deadline. */
final readonly class OutboundContext
{
    /** @param string $url The address the session is for; an untrusted redirect keeps its origin. */
    public function __construct(public string $url, public CarbonImmutable $deadline) {}
}
