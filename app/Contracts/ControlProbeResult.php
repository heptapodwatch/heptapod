<?php

declare(strict_types=1);

namespace Heptapod\Contracts;

/** The verdict of the monitor's own outside control probes (DNS resolution and direct-IP TCP connects), as the engine caches it. */
final readonly class ControlProbeResult
{
    public function __construct(
        public int $dnsPassed,
        public int $dnsTotal,
        public int $ipPassed,
        public int $ipTotal,
    ) {
        if ($dnsTotal < 0 || $dnsPassed < 0 || $dnsPassed > $dnsTotal
            || $ipTotal < 0 || $ipPassed < 0 || $ipPassed > $ipTotal) {
            throw new \InvalidArgumentException('Control probe counts must be non-negative and passed must not exceed total.');
        }
    }

    /**
     * 'network' when all direct-IP probes failed, 'dns' when all DNS probes failed, or null when healthy or off.
     *
     * @return 'dns'|'network'|null
     */
    public function mode(): ?string
    {
        return match (true) {
            $this->ipTotal > 0 && $this->ipPassed === 0 => 'network',
            $this->dnsTotal > 0 && $this->dnsPassed === 0 => 'dns',
            default => null,
        };
    }
}
