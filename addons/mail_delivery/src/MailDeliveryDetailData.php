<?php

declare(strict_types=1);

namespace Heptapod\Addons\MailDelivery;

use Heptapod\Contracts\CheckHistoryData;
use Heptapod\Contracts\CheckKey;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
final class MailDeliveryDetailData extends CheckHistoryData
{
    /**
     * @param  string|null  $address  The check's canary address; `********` without the right to see capabilities, null while the instance has no canary mail address.
     * @param  array{received_at: string, sent_at: string|null, from: string|null, message_id: string|null, delay_seconds: int|null, spf: string|null, dkim: string|null, dmarc: string|null, spf_domain?: string|null, dkim_domains?: list<array{domain: string, verdict: string}>|null, from_domain?: string|null, dmarc_policy?: string|null}|null  $last_mail
     * @param  string|null  $expected_by  When the next mail is due, grace included; after it the check fails. Null before the check first ran.
     * @param  list<array{key: string, params: array<string, string>}>  $explanation  Why SPF, DKIM or DMARC failed on the last mail and what to do, as translated sentences; empty when nothing failed.
     */
    public function __construct(
        public readonly ?string $address,
        public readonly string $expected_interval,
        public readonly int $grace_minutes,
        public readonly ?array $last_mail,
        public readonly ?string $last_mail_at,
        public readonly ?string $expected_by,
        public readonly array $explanation,
    ) {
        parent::__construct(CheckKey::MailDelivery);
    }
}
