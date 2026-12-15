<?php

declare(strict_types=1);

namespace Heptapod\Contracts\Http;

interface OutboundHttp
{
    public function fetch(FetchRequest $request, OutboundContext $context): FetchResult;

    /**
     * Guzzle library integration. Keep the handler intact; it enforces policy even
     * when request options override client defaults. Transfer failures throw only
     * FetchException, never vendor exceptions containing request/response secrets.
     *
     * @return array<string, mixed>
     */
    public function clientConfig(FetchRequest $request, OutboundContext $context, ?float $selectTimeoutSeconds = null): array;
}
