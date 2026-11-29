<?php

declare(strict_types=1);

namespace Heptapod\Contracts;

/** A deployment capability, not an observation of the monitored site. */
final readonly class CheckAvailability
{
    /** @param  bool  $hidden  An experimental check switched off on this instance: not offered, not listed as a system issue and not advertised by the API. */
    public function __construct(public ?string $reason = null, public bool $hidden = false) {}
}
