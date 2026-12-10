<?php

declare(strict_types=1);
use Heptapod\Checks\Execution\WorkerMemoryBudget;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\Http\TargetHost;
use Heptapod\Jobs\RunControlProbe;

$browserEnabled = filter_var(env('HEPTAPOD_BROWSER_ENABLED', true), FILTER_VALIDATE_BOOLEAN);
$updateChecksEnabled = filter_var(env('HEPTAPOD_UPDATE_CHECK_ENABLED', true), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
if ($updateChecksEnabled === null) {
    throw new InvalidArgumentException('HEPTAPOD_UPDATE_CHECK_ENABLED must be true or false.');
}
$featureEnabled = static function (string $name, bool $default): bool {
    $enabled = filter_var(env($name, $default), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

    return $enabled ?? throw new InvalidArgumentException($name.' must be true or false.');
};

$metadataJson = file_get_contents(__DIR__.'/outbound-metadata.json');
if ($metadataJson === false) {
    throw new RuntimeException('Outbound metadata policy is missing.');
}
$metadataTargets = json_decode($metadataJson, true, flags: JSON_THROW_ON_ERROR);
if (! is_array($metadataTargets) || count($metadataTargets) !== 2 || ! isset($metadataTargets['hosts'], $metadataTargets['addresses'])) {
    throw new RuntimeException('Invalid outbound metadata policy.');
}
foreach (['hosts', 'addresses'] as $kind) {
    $targets = $metadataTargets[$kind];
    if (! is_array($targets) || ! array_is_list($targets) || $targets === []) {
        throw new RuntimeException('Outbound metadata policy requires nonempty target lists.');
    }
    foreach ($targets as $target) {
        if (! is_string($target) || $target === '' || ($kind === 'addresses' && filter_var($target, FILTER_VALIDATE_IP) === false)
            || ($kind === 'hosts' && TargetHost::normalize($target) !== $target)) {
            throw new RuntimeException('Invalid outbound metadata policy target.');
        }
    }
}

$deliveryPrivateHosts = [];
$deliveryPrivateHostsValue = env('HEPTAPOD_DELIVERY_PRIVATE_HOSTS', '');
if (! is_string($deliveryPrivateHostsValue)) {
    throw new InvalidArgumentException('HEPTAPOD_DELIVERY_PRIVATE_HOSTS must be a comma-separated list of exact hosts.');
}
if (trim($deliveryPrivateHostsValue) !== '') {
    foreach (explode(',', $deliveryPrivateHostsValue) as $entry) {
        $host = TargetHost::normalize(trim($entry));
        if (filter_var($host, FILTER_VALIDATE_IP) === false
            && (strlen($host) > 253 || preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/D', $host) !== 1)) {
            throw new InvalidArgumentException('HEPTAPOD_DELIVERY_PRIVATE_HOSTS accepts exact host names or IPs, not URLs, wildcards or networks.');
        }
        $deliveryPrivateHosts[] = $host;
    }
    $deliveryPrivateHosts = array_values(array_unique($deliveryPrivateHosts));
}

$crawlPhpLimitMiB = filter_var(env('HEPTAPOD_CRAWL_MEMORY_LIMIT_MB', WorkerMemoryBudget::DefaultCrawlPhpLimitMiB), FILTER_VALIDATE_INT, ['options' => ['min_range' => 256, 'max_range' => 4096]]);
if ($crawlPhpLimitMiB === false) {
    throw new InvalidArgumentException('HEPTAPOD_CRAWL_MEMORY_LIMIT_MB must be an integer number of MiB from 256 to 4096.');
}

$controlProbeDnsHosts = [];
$controlProbeDnsValue = env('HEPTAPOD_CONTROL_PROBE_DNS_HOSTS', 'one.one.one.one,dns.google');
if (! is_string($controlProbeDnsValue)) {
    throw new InvalidArgumentException('HEPTAPOD_CONTROL_PROBE_DNS_HOSTS must be a comma-separated list of host names or empty.');
}
if (trim($controlProbeDnsValue) !== '') {
    foreach (explode(',', $controlProbeDnsValue) as $entry) {
        $host = TargetHost::normalize(trim($entry));
        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP) !== false || strlen($host) > 253
            || preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/D', $host) !== 1) {
            throw new InvalidArgumentException('HEPTAPOD_CONTROL_PROBE_DNS_HOSTS accepts valid domain names only, not URLs or IPs.');
        }
        $controlProbeDnsHosts[] = $host;
    }
    $controlProbeDnsHosts = array_values(array_unique($controlProbeDnsHosts));
    if (count($controlProbeDnsHosts) < 2 || count($controlProbeDnsHosts) > RunControlProbe::MaxTargetsPerKind) {
        throw new InvalidArgumentException('HEPTAPOD_CONTROL_PROBE_DNS_HOSTS must list 2 to '.RunControlProbe::MaxTargetsPerKind.' distinct hosts, or be empty to turn off.');
    }
}

$controlProbeIpTargets = [];
$controlProbeIpValue = env('HEPTAPOD_CONTROL_PROBE_IP_TARGETS', '1.1.1.1:443,8.8.8.8:443');
if (! is_string($controlProbeIpValue)) {
    throw new InvalidArgumentException('HEPTAPOD_CONTROL_PROBE_IP_TARGETS must be a comma-separated list of ip:port targets or empty.');
}
if (trim($controlProbeIpValue) !== '') {
    foreach (explode(',', $controlProbeIpValue) as $entry) {
        $target = trim($entry);
        $valid = false;
        if (preg_match('/^\[([^\]]+)\]:([0-9]{1,5})$/D', $target, $matches) === 1) {
            $port = (int) $matches[2];
            $valid = filter_var($matches[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false && $port >= 1 && $port <= 65535;
        } elseif (preg_match('/^([^:]+):([0-9]{1,5})$/D', $target, $matches) === 1) {
            $port = (int) $matches[2];
            $valid = filter_var($matches[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && $port >= 1 && $port <= 65535;
        }
        if (! $valid) {
            throw new InvalidArgumentException('HEPTAPOD_CONTROL_PROBE_IP_TARGETS accepts ip:port or [ipv6]:port targets only.');
        }
        $controlProbeIpTargets[] = $target;
    }
    $controlProbeIpTargets = array_values(array_unique($controlProbeIpTargets));
    if (count($controlProbeIpTargets) < 2 || count($controlProbeIpTargets) > RunControlProbe::MaxTargetsPerKind) {
        throw new InvalidArgumentException('HEPTAPOD_CONTROL_PROBE_IP_TARGETS must list 2 to '.RunControlProbe::MaxTargetsPerKind.' distinct targets, or be empty to turn off.');
    }
}

$controlProbeTimeoutSeconds = filter_var(env('HEPTAPOD_CONTROL_PROBE_TIMEOUT_SECONDS', 5), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5]]);
if ($controlProbeTimeoutSeconds === false) {
    throw new InvalidArgumentException('HEPTAPOD_CONTROL_PROBE_TIMEOUT_SECONDS must be an integer from 1 to 5.');
}
$controlProbeMaxSeconds = RunControlProbe::TimeoutSeconds - RunControlProbe::PublicationMarginSeconds;
$controlProbeWorstCaseSeconds = (count($controlProbeDnsHosts) + count($controlProbeIpTargets)) * $controlProbeTimeoutSeconds;
if ($controlProbeWorstCaseSeconds > $controlProbeMaxSeconds) {
    throw new InvalidArgumentException("Control probe worst-case runtime ({$controlProbeWorstCaseSeconds}s) exceeds the {$controlProbeMaxSeconds}s budget inside the ".RunControlProbe::TimeoutSeconds.'s probe job timeout.');
}

$rustEngineCheckTypes = [];
$rustEngineCheckTypesValue = env('HEPTAPOD_RUST_ENGINE_CHECK_TYPES', '');
if (is_string($rustEngineCheckTypesValue) && trim($rustEngineCheckTypesValue) !== '') {
    $rustEngineCheckTypes = array_values(array_unique(array_filter(
        array_map(trim(...), explode(',', $rustEngineCheckTypesValue)),
        static fn (string $type): bool => $type !== '',
    )));
    // The engine refuses the same list at its start; failing here too stops an upgrade before maintenance.
    // Lighthouse runs on PHP only: the engine does not record an audit over its budget as monitor-side (no incident).
    if (in_array(CheckKey::Lighthouse->value, $rustEngineCheckTypes, true)) {
        throw new InvalidArgumentException('HEPTAPOD_RUST_ENGINE_CHECK_TYPES lists lighthouse, which runs on PHP only; remove it.');
    }
    $rustEngineTypes = array_map(static fn (CheckKey $key): string => $key->value, array_filter(CheckKey::cases(), static fn (CheckKey $key): bool => ! in_array($key, [CheckKey::MailDelivery, CheckKey::Lighthouse], true)));
    $unknownRustEngineTypes = array_diff($rustEngineCheckTypes, $rustEngineTypes);
    if ($unknownRustEngineTypes !== []) {
        throw new InvalidArgumentException('HEPTAPOD_RUST_ENGINE_CHECK_TYPES lists unknown check types: '.implode(', ', $unknownRustEngineTypes).'. Use a comma list of: '.implode(', ', $rustEngineTypes).'.');
    }
}

return [
    'rust_engine_check_types' => $rustEngineCheckTypes,
    'freshness' => [
        'interval_multiplier' => (int) env('HEPTAPOD_FRESHNESS_INTERVAL_MULTIPLIER', 3),
        'queues' => [
            'checks-fast' => ['min_seconds' => (int) env('HEPTAPOD_FRESHNESS_FAST_MIN_SECONDS', 900), 'max_seconds' => (int) env('HEPTAPOD_FRESHNESS_FAST_MAX_SECONDS', 21600)],
            'checks-crawl' => ['min_seconds' => (int) env('HEPTAPOD_FRESHNESS_CRAWL_MIN_SECONDS', 7200), 'max_seconds' => (int) env('HEPTAPOD_FRESHNESS_CRAWL_MAX_SECONDS', 21600)],
            'checks-browser' => ['min_seconds' => (int) env('HEPTAPOD_FRESHNESS_BROWSER_MIN_SECONDS', 7200), 'max_seconds' => (int) env('HEPTAPOD_FRESHNESS_BROWSER_MAX_SECONDS', 21600)],
        ],
    ],
    'version' => env('HEPTAPOD_VERSION', 'unknown'),
    'upgrade_backup_keep' => filter_var(env('HEPTAPOD_UPGRADE_BACKUP_KEEP', 3), FILTER_VALIDATE_INT),
    'updates' => [
        'enabled_by_server' => $updateChecksEnabled,
        'release_url' => env('HEPTAPOD_UPDATE_CHECK_URL', 'https://api.github.com/repos/heptapodwatch/heptapod/releases/latest'),
        'release_page_url' => 'https://github.com/heptapodwatch/heptapod/releases',
        'source_url' => 'https://github.com/heptapodwatch/heptapod',
    ],
    // Experimental features (InstanceFeature), one line per case: a hard off that an Owner's toggle cannot override.
    'features' => [
        'servers' => $featureEnabled('HEPTAPOD_SERVERS_ENABLED', false),
        'mail_delivery' => $featureEnabled('HEPTAPOD_MAIL_DELIVERY_ENABLED', false),
    ],
    'browser' => ['enabled' => $browserEnabled],
    // Crawl worker PHP memory_limit; the worker container budget (WORKER_MEMORY_LIMIT) is derived from it.
    'worker_memory' => ['crawl_php_limit_mib' => $crawlPhpLimitMiB],
    'maintenance' => ['horizon_days' => 30],
    'uptime' => [
        'max_response_bytes' => filter_var(env('UPTIME_MAX_RESPONSE_BYTES', 10485760), FILTER_VALIDATE_INT),
    ],
    'control_probe' => [
        'dns_hosts' => $controlProbeDnsHosts,
        'ip_targets' => $controlProbeIpTargets,
        'timeout_seconds' => $controlProbeTimeoutSeconds,
    ],
    'system_issues' => [
        // Optional mount visible to the app. An explicitly configured but unreadable path is an alert.
        'postgres_data_path' => env('HEPTAPOD_POSTGRES_DATA_PATH'),
        // Non-production failure seam: throws between a transition and its delivery rows for this kind; null in production.
        'dev_fail_after_transition' => env('APP_ENV') === 'production' ? null : env('HEPTAPOD_DEV_FAIL_AFTER_TRANSITION'),
        // mail_transport_dead opens after 3 failures and this long without a successful send.
        // Non-production clock seam: dev stacks may shorten it with HEPTAPOD_DEV_MAIL_DEAD_AFTER_SECONDS to prove the rule; production always uses 1 h.
        'mail_dead_after_seconds' => env('APP_ENV') === 'production' ? 3600 : filter_var(env('HEPTAPOD_DEV_MAIL_DEAD_AFTER_SECONDS', 3600), FILTER_VALIDATE_INT),
    ],
    'health' => [
        'dispatcher_ok_seconds' => 60, 'dispatcher_warn_seconds' => 120,
        'scheduler_ok_seconds' => 90, 'scheduler_warn_seconds' => 180,
        'queue_warn_depth' => 100, 'queue_down_depth' => 1000,
        'worker_cgroup_path' => '/sys/fs/cgroup',
        'scheduler_cache_key' => 'heptapod:scheduler:last-tick',
        'external_ping_cache_key' => 'heptapod:heartbeat:last-ping',
        'browser_urls' => [
            'lighthouse' => $browserEnabled ? rtrim((string) env('LIGHTHOUSE_URL', 'http://lighthouse:3000'), '/').'/health' : null,
        ],
    ],
    'outbound' => [
        'metadata_targets' => $metadataTargets,
        'delivery_private_hosts' => $deliveryPrivateHosts,
    ],
];
