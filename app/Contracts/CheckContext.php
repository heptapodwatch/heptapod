<?php

namespace Heptapod\Contracts;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\Http\PolicyRefusals;

final readonly class CheckContext implements \JsonSerializable
{
    /** @param array<string, mixed> $config Validated settings, including decrypted secret leaves. Never log.
     * @param  list<array{name: string, value: string}>  $crawlerHeaders  Decrypted ordered crawler headers. Execution only; never log.
     */
    public function __construct(
        public int $siteId,
        public int $checkId,
        public int $runId,
        public string $claimToken,
        public string $url,
        public CarbonImmutable $startedAt,
        public CarbonImmutable $deadline,
        #[\SensitiveParameter] public array $config,
        #[\SensitiveParameter] public array $crawlerHeaders,
        public PolicyRefusals $policyRefusals = new PolicyRefusals,
    ) {}

    /** @return array{siteId: int, checkId: int, runId: int} */
    public function jsonSerialize(): array
    {
        return ['siteId' => $this->siteId, 'checkId' => $this->checkId, 'runId' => $this->runId];
    }

    /** Logging a context must not expose configuration secrets. */
    public function __debugInfo(): array
    {
        return $this->jsonSerialize();
    }
}
