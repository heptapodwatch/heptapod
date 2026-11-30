<?php

declare(strict_types=1);

namespace Heptapod\Http\Outbound;

use Heptapod\Contracts\Http\FetchSizeLimit;

final class OutboundTransferState
{
    public ?int $status = null;

    public ?int $errno = null;

    public ?string $tlsTarget = null;

    public int $decoded = 0;

    public bool $overflow = false;

    /** The first limit that stopped the transfer. */
    public ?FetchSizeLimit $overflowLimit = null;

    public ?\Throwable $callbackError = null;
}
