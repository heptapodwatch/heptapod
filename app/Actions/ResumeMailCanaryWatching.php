<?php

declare(strict_types=1);

namespace Heptapod\Actions;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\InstanceFeature;
use Heptapod\Contracts\MailCanaryAddress;
use Heptapod\Contracts\MailCanaryInbox;
use Illuminate\Support\Facades\DB;

/**
 * Wraps a write that can make canary mail arrive again: the mail delivery feature switched on, or the relay's address or
 * secret set. When the write turns the canary from off to ready, every mail delivery check starts watching now in the same
 * transaction, so the time without a relay never counts as missing mail.
 */
final readonly class ResumeMailCanaryWatching
{
    public function __construct(private MailCanaryAddress $address) {}

    /**
     * @template TReturn
     *
     * @param  \Closure(): TReturn  $write
     * @return TReturn
     */
    public function __invoke(\Closure $write): mixed
    {
        return DB::transaction(function () use ($write): mixed {
            $before = $this->ready();
            $result = $write();
            if (! $before && $this->ready()) {
                app(MailCanaryInbox::class)->restartWatching(CarbonImmutable::now());
            }

            return $result;
        });
    }

    private function ready(): bool
    {
        return InstanceFeature::MailDelivery->enabled() && $this->address->relayConfigured();
    }
}
