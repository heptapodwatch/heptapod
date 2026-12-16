<?php

declare(strict_types=1);

namespace Heptapod\Addons\MailDelivery;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\MailCanaryReport;

final readonly class MailDeliveryInbox
{
    public function __construct(
        public string $token,
        public ?MailCanaryReport $lastMail,
        public ?CarbonImmutable $lastMailAt,
        public ?CarbonImmutable $watchingSince,
    ) {}

    /** @return list<string> The SPF, DKIM and DMARC checks of the latest mail that reported `fail`, such as ['DKIM']; unreported ones never do. */
    public function failedChecks(): array
    {
        return array_values(array_map(strtoupper(...), array_filter(['spf', 'dkim', 'dmarc'],
            fn (string $method): bool => $this->lastMail?->{$method} === 'fail')));
    }
}
