<?php

declare(strict_types=1);

namespace Heptapod\SystemHealth;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\ControlProbeResult;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;

/**
 * Reads the monitor outage guard's state, which the engine's uptime checks write (RedisMonitorOutageGuard): one
 * short-lived cached control probe verdict and the Redis burst windows of network-level failures. EvaluateSystemIssues
 * opens and resolves monitor_outage from them; config/heptapod.php bounds the probe configuration with these constants.
 */
final readonly class MonitorOutageDetector
{
    /** The engine's control probe batch must finish inside this budget, less the publication margin. */
    public const int TimeoutSeconds = 30;

    public const int PublicationMarginSeconds = 5;

    public const int MaxTargetsPerKind = 3;

    public const string VerdictKey = 'heptapod:monitor-outage:verdict';

    public const string BurstKey = 'heptapod:monitor-outage:burst';

    public const string DnsBurstKey = 'heptapod:monitor-outage:burst:dns';

    /** Covers two standard 60-second uptime intervals so concurrent failures in one wave overlap. */
    public const int WindowSeconds = 120;

    /** Hard TTL after which an unrefreshed verdict expires and stops guarding or keeping an issue open. */
    public const int VerdictHardTtlSeconds = 180;

    /**
     * Current monitor outage details for EvaluateSystemIssues, or null when healthy or expired. Reads only the cached
     * verdict: the engine's uptime checks refresh it while a burst lasts (RedisMonitorOutageGuard); without a refresh it
     * expires after VerdictHardTtlSeconds.
     *
     * @param  array<string, int|string|null>|null  $openDetails
     * @return array<string, int|string|null>|null
     */
    public function evaluateSystemIssue(CarbonImmutable $now, ?array $openDetails = null): ?array
    {
        if (! $this->isConfigured()) {
            return null;
        }

        $result = $this->readVerdict();
        $mode = $result?->mode();
        if ($mode === null) {
            return null;
        }

        $affectedSites = $this->burstCount($mode === 'dns' ? self::DnsBurstKey : self::BurstKey, $now);
        if ($openDetails === null && $affectedSites === 0) {
            return null;
        }

        return [
            'mode' => $mode,
            'affected_sites' => $affectedSites,
            'dns_probes' => $result->dnsPassed.' / '.$result->dnsTotal,
            'ip_probes' => $result->ipPassed.' / '.$result->ipTotal,
        ];
    }

    public function validateConfiguration(): void
    {
        $dnsHosts = config()->array('heptapod.control_probe.dns_hosts', []);
        $ipTargets = config()->array('heptapod.control_probe.ip_targets', []);
        $timeout = config()->integer('heptapod.control_probe.timeout_seconds', 5);
        if (count($dnsHosts) > self::MaxTargetsPerKind) {
            throw new \InvalidArgumentException('HEPTAPOD_CONTROL_PROBE_DNS_HOSTS must list at most '.self::MaxTargetsPerKind.' distinct hosts.');
        }
        if (count($ipTargets) > self::MaxTargetsPerKind) {
            throw new \InvalidArgumentException('HEPTAPOD_CONTROL_PROBE_IP_TARGETS must list at most '.self::MaxTargetsPerKind.' distinct targets.');
        }
        $maxSeconds = self::TimeoutSeconds - self::PublicationMarginSeconds;
        $worstCase = (count($dnsHosts) + count($ipTargets)) * $timeout;
        if ($worstCase > $maxSeconds) {
            throw new \InvalidArgumentException("Control probe worst-case runtime ({$worstCase}s) exceeds the {$maxSeconds}s budget inside the ".self::TimeoutSeconds.'s probe job timeout.');
        }
    }

    public function clear(): void
    {
        Cache::store('redis')->forget(self::VerdictKey);
        Redis::connection('cache')->command('del', [self::BurstKey, self::DnsBurstKey]);
    }

    private function isConfigured(): bool
    {
        return config()->array('heptapod.control_probe.dns_hosts', []) !== []
            || config()->array('heptapod.control_probe.ip_targets', []) !== [];
    }

    private function burstCount(string $key, CarbonImmutable $now): int
    {
        $cutoff = $now->getTimestamp() - self::WindowSeconds;
        $count = Redis::connection('cache')->command('zcount', [$key, (string) $cutoff, '+inf']);

        return is_numeric($count) ? (int) $count : 0;
    }

    private function readVerdict(): ?ControlProbeResult
    {
        $value = Cache::store('redis')->get(self::VerdictKey);
        if (! is_array($value) || ! is_string($value['probed_at'] ?? null)) {
            return null;
        }
        if (! is_int($value['dns_passed'] ?? null) || ! is_int($value['dns_total'] ?? null)
            || ! is_int($value['ip_passed'] ?? null) || ! is_int($value['ip_total'] ?? null)) {
            return null;
        }

        // Redis owns the hard TTL expiry (VerdictHardTtlSeconds).
        return new ControlProbeResult($value['dns_passed'], $value['dns_total'], $value['ip_passed'], $value['ip_total']);
    }
}
