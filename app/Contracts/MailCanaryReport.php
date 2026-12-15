<?php

declare(strict_types=1);

namespace Heptapod\Contracts;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** The facts the mail relay reported for one canary mail. A first-version relay reports no domains, so those default to null. */
#[TypeScript]
final class MailCanaryReport extends Data
{
    /** @param list<array{domain: string|null, verdict: string}>|null $dkim_domains */
    public function __construct(
        public readonly string $received_at,
        public readonly ?string $sent_at,
        public readonly ?string $from,
        public readonly ?string $message_id,
        public readonly ?int $delay_seconds,
        public readonly ?string $spf,
        public readonly ?string $dkim,
        public readonly ?string $dmarc,
        public readonly ?string $spf_domain = null,
        public readonly ?array $dkim_domains = null,
        public readonly ?string $from_domain = null,
        public readonly ?string $dmarc_policy = null,
    ) {}
}
