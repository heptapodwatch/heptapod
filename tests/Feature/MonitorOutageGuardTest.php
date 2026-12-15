<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Models\DispatcherHeartbeat;
use Heptapod\Models\SystemIssue;
use Heptapod\SystemHealth\EvaluateSystemIssues;
use Heptapod\SystemHealth\MonitorOutageDetector;
use Heptapod\SystemHealth\SystemIssueKind;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

require_once __DIR__.'/../Support/SystemIssueRecipients.php';

/*
 * The engine's uptime checks run the control probes and write the guard's state (RedisMonitorOutageGuard): the cached
 * verdict and the burst windows of failing checks. System evaluation opens and resolves monitor_outage from that state.
 */

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-20T23:20:00Z'));
    $prefix = 'monitor-outage-guard-test:'.Str::uuid().':';
    config([
        'mail.default' => 'smtp',
        'database.redis.options.prefix' => $prefix,
        'cache.prefix' => $prefix,
        'heptapod.control_probe.dns_hosts' => ['one.one.one.one', 'dns.google'],
        'heptapod.control_probe.ip_targets' => ['1.1.1.1:443', '8.8.8.8:443'],
    ]);
    Redis::purge('default');
    Redis::purge('cache');
    Cache::purge('redis');
    monitorOutageServicesSeen();
});

afterEach(function (): void {
    app(MonitorOutageDetector::class)->clear();
    foreach ([EvaluateSystemIssues::EvaluationKey, config('heptapod.health.scheduler_cache_key')] as $key) {
        Cache::store('redis')->forget($key);
    }
});

function monitorOutageServicesSeen(): void
{
    Cache::store('redis')->forever(config('heptapod.health.scheduler_cache_key'), now()->toIso8601String());
    DispatcherHeartbeat::query()->updateOrCreate(['id' => '00000000-0000-0000-0000-000000000097'], ['last_seen_at' => now()]);
}

/** The verdict as the engine caches it after a complete control probe batch. */
function monitorOutageVerdict(int $dnsPassed, int $ipPassed): void
{
    Cache::store('redis')->put(MonitorOutageDetector::VerdictKey, [
        'dns_passed' => $dnsPassed, 'dns_total' => 2, 'ip_passed' => $ipPassed, 'ip_total' => 2, 'probed_at' => now()->toIso8601String(),
    ], MonitorOutageDetector::VerdictHardTtlSeconds);
}

/** Network-level uptime failures the engine counted in the burst window; DNS failures also count in the DNS window. */
function monitorOutageBurst(int $failures, int $dnsFailures = 0): void
{
    for ($check = 1; $check <= $failures; $check++) {
        Redis::connection('cache')->command('zadd', [MonitorOutageDetector::BurstKey, now()->getTimestamp(), (string) $check]);
    }
    for ($check = 1; $check <= $dnsFailures; $check++) {
        Redis::connection('cache')->command('zadd', [MonitorOutageDetector::DnsBurstKey, now()->getTimestamp(), (string) $check]);
    }
}

it('opens one monitor_outage system issue from the engine\'s failing DNS verdict and resolves it when the probes pass', function (): void {
    Mail::mailer()->setSymfonyTransport($transport = new ArrayTransport);
    $owner = systemIssueRecipient('Owner');
    monitorOutageVerdict(dnsPassed: 0, ipPassed: 2);
    monitorOutageBurst(4, dnsFailures: 4);

    $this->artisan('heptapod:evaluate-system-issues')->assertSuccessful();

    $issue = SystemIssue::open()->where('kind', SystemIssueKind::MonitorOutage->value)->sole();
    expect($issue->details)->toMatchArray(['mode' => 'dns', 'affected_sites' => 4, 'dns_probes' => '0 / 2', 'ip_probes' => '2 / 2'])
        ->and(collect($transport->messages())->map(fn ($sent): string => $sent->getOriginalMessage()->getSubject())->all())
        ->toBe(['[System] Heptapod cannot look up domain names'])
        ->and($transport->messages()[0]->getEnvelope()->getRecipients()[0]->getAddress())->toBe($owner->email);

    $this->travelTo(CarbonImmutable::parse('2026-11-20T23:25:00Z'));
    monitorOutageVerdict(dnsPassed: 2, ipPassed: 2);
    monitorOutageServicesSeen();
    $this->artisan('heptapod:evaluate-system-issues')->assertSuccessful();

    expect($issue->refresh()->resolved_at)->not->toBeNull()
        ->and(collect($transport->messages())->map(fn ($sent): string => $sent->getOriginalMessage()->getSubject())->all())
        ->toBe(['[System] Heptapod cannot look up domain names', '[System recovered] Heptapod cannot look up domain names']);
});

it('counts only DNS failures as affected sites during a DNS-only monitor outage', function (): void {
    monitorOutageVerdict(dnsPassed: 0, ipPassed: 2);
    monitorOutageBurst(3, dnsFailures: 1);

    $this->artisan('heptapod:evaluate-system-issues')->assertSuccessful();

    expect(SystemIssue::open()->where('kind', SystemIssueKind::MonitorOutage->value)->sole()->details['affected_sites'])->toBe(1);
});

it('names a network outage when every direct-IP probe failed', function (): void {
    monitorOutageVerdict(dnsPassed: 0, ipPassed: 0);
    monitorOutageBurst(3);

    $this->artisan('heptapod:evaluate-system-issues')->assertSuccessful();

    expect(SystemIssue::open()->where('kind', SystemIssueKind::MonitorOutage->value)->sole()->details)
        ->toMatchArray(['mode' => 'network', 'affected_sites' => 3, 'dns_probes' => '0 / 2', 'ip_probes' => '0 / 2']);
});

it('opens nothing while the probes pass or without a failing site', function (array $probes, int $failures): void {
    monitorOutageVerdict(...$probes);
    monitorOutageBurst($failures, dnsFailures: $failures);

    $this->artisan('heptapod:evaluate-system-issues')->assertSuccessful();

    expect(SystemIssue::open()->where('kind', SystemIssueKind::MonitorOutage->value)->exists())->toBeFalse();
})->with([
    'probes pass' => [['dnsPassed' => 2, 'ipPassed' => 2], 4],
    'no failing site' => [['dnsPassed' => 0, 'ipPassed' => 0], 0],
]);

it('stays out when control probes are disabled by empty config', function (): void {
    config(['heptapod.control_probe.dns_hosts' => [], 'heptapod.control_probe.ip_targets' => []]);
    monitorOutageVerdict(dnsPassed: 0, ipPassed: 0);
    monitorOutageBurst(3, dnsFailures: 3);

    $this->artisan('heptapod:evaluate-system-issues')->assertSuccessful();

    expect(SystemIssue::open()->where('kind', SystemIssueKind::MonitorOutage->value)->exists())->toBeFalse();
});

it('resolves an open monitor_outage once Redis has expired the verdict, even while sites still fail', function (): void {
    monitorOutageVerdict(dnsPassed: 0, ipPassed: 0);
    monitorOutageBurst(3);
    $this->artisan('heptapod:evaluate-system-issues')->assertSuccessful();
    $issue = SystemIssue::open()->where('kind', SystemIssueKind::MonitorOutage->value)->sole();

    $this->travelTo(CarbonImmutable::parse('2026-11-20T23:23:05Z'));
    Cache::store('redis')->forget(MonitorOutageDetector::VerdictKey);
    monitorOutageBurst(3);
    monitorOutageServicesSeen();
    $this->artisan('heptapod:evaluate-system-issues')->assertSuccessful();

    expect($issue->refresh()->resolved_at)->not->toBeNull();
});

it('validates control probe target caps and job-budget headroom at boot', function (): void {
    $detector = app(MonitorOutageDetector::class);

    // 6 targets at 4 s = 24 s <= 25 s budget: accepted.
    config([
        'heptapod.control_probe.dns_hosts' => ['one.one.one.one', 'dns.google', 'dns.quad9.net'],
        'heptapod.control_probe.ip_targets' => ['1.1.1.1:443', '8.8.8.8:443', '9.9.9.9:443'],
        'heptapod.control_probe.timeout_seconds' => 4,
    ]);
    $detector->validateConfiguration();

    // 6 targets at 5 s = 30 s > 25 s budget (leaves 0 s for publication): refused.
    config(['heptapod.control_probe.timeout_seconds' => 5]);
    expect(fn () => $detector->validateConfiguration())->toThrow(InvalidArgumentException::class, '25s budget');

    // More than 3 targets per kind: refused.
    config([
        'heptapod.control_probe.dns_hosts' => ['a.example', 'b.example', 'c.example', 'd.example'],
        'heptapod.control_probe.ip_targets' => [],
        'heptapod.control_probe.timeout_seconds' => 2,
    ]);
    expect(fn () => $detector->validateConfiguration())->toThrow(InvalidArgumentException::class, 'at most 3');
});
