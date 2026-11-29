<?php

declare(strict_types=1);

namespace Heptapod\Contracts;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/** The mail delivery check's inbox: each check has a mail token, and a canary the relay received for it is recorded here. */
interface MailCanaryInbox
{
    /**
     * @param  array{received_at: string, sent_at: string|null, from: string|null, message_id: string|null, delay_seconds: int|null, spf: string|null, dkim: string|null, dmarc: string|null, spf_domain: string|null, dkim_domains: list<array{domain: string|null, verdict: string}>|null, from_domain: string|null, dmarc_policy: string|null}  $mail
     *
     * @throws ModelNotFoundException for an unknown token or a site marked for deletion
     */
    public function record(string $token, array $mail): void;

    /** A new mail token: the old canary address stops working. The caller authorizes the check. */
    public function rotate(int $checkId): void;

    /** Mail can arrive again (the feature or the relay is back): every check starts watching at $at, so no mail counts as missing before. */
    public function restartWatching(CarbonImmutable $at): void;
}
