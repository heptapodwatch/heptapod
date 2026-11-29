<?php

declare(strict_types=1);

namespace Heptapod\Addons\MailDelivery;

use Carbon\CarbonImmutable;

final readonly class MailDeliveryInbox
{
    /** @param array{received_at: string, sent_at: string|null, from: string|null, message_id: string|null, delay_seconds: int|null, spf: string|null, dkim: string|null, dmarc: string|null, spf_domain?: string|null, dkim_domains?: list<array{domain: string|null, verdict: string}>|null, from_domain?: string|null, dmarc_policy?: string|null}|null $lastMail */
    public function __construct(
        public string $token,
        public ?array $lastMail,
        public ?CarbonImmutable $lastMailAt,
        public ?CarbonImmutable $watchingSince,
    ) {}

    /** @return list<string> The SPF, DKIM and DMARC checks of the latest mail that reported `fail`, such as ['DKIM']; unreported ones never do. */
    public function failedChecks(): array
    {
        return array_values(array_map(strtoupper(...), array_filter(['spf', 'dkim', 'dmarc'],
            fn (string $method): bool => ($this->lastMail[$method] ?? null) === 'fail')));
    }
}
