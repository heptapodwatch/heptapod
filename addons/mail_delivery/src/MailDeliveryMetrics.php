<?php

declare(strict_types=1);

namespace Heptapod\Addons\MailDelivery;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
final class MailDeliveryMetrics extends Data
{
    /** Null before the first mail arrived. */
    public function __construct(public readonly ?int $seconds_since_last_mail) {}
}
