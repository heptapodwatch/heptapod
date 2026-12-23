<?php

declare(strict_types=1);

namespace Heptapod\Addons\Servers\Actions;

use Carbon\CarbonImmutable;
use Heptapod\Addons\Servers\Data\ServerThresholdsData;
use Heptapod\Addons\Servers\Server;
use Heptapod\Addons\Servers\ServerIssue;
use Heptapod\Addons\Servers\ServerIssueKind;
use Heptapod\Contracts\HostServer;
use Heptapod\Contracts\InstanceAvailability;
use Heptapod\Contracts\ServerIssueAlerts;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Opens and resolves server issues; every caller holds the server row FOR UPDATE, so one server is evaluated by one
 * transaction at a time. Disk (per watched mount), RAM and load open once every sample across their duration is at or
 * above the threshold, and only a fresh sample below it resolves them: an issue stays open while reports stop. A gap
 * longer than GapSeconds between two samples (a missed report) breaks a streak. Services: see services(). Only the server's newest sample (by
 * observed_at) is evaluated, so a late sample is stored but never closes or opens an issue. "No report" is about receipt:
 * it opens on the scheduled pass once the last receipt is older than the server's "No report after" and resolves at the
 * receipt of the next sample; it skips downtime of the instance that core's /up heartbeat sees (InstanceAvailability).
 * An issue never resolves before it opened (server_issues_resolved_after_opening). The own host's issues send no server
 * alert: core mirrors them as system issues (HostServer).
 *
 * @phpstan-type Metrics array{cpu: array{cores: int}, load: array{5: int|float}, memory: array{total_bytes: int, available_bytes: int}, filesystems: list<array{mount: string, total_bytes: int, free_bytes: int}>, host: array{uptime_seconds: int, reboot_required: bool|null}, services?: list<Service>|null}
 * @phpstan-type Service array{unit: string, state: 'failed'|'restarting', result: string, failed_at: string|null, restarts: int, timer: bool}
 */
final readonly class EvaluateServerIssues
{
    /** Samples further apart than this (one and a half report intervals) have a missed report between them. */
    public const int GapSeconds = 90;

    /**
     * After the instance was down, an agent whose last report predates that may still be in its failure backoff: its
     * longest failure wait (MAX_FAILURE_WAIT, 1 minute) plus its report interval (DEFAULT_INTERVAL, 1 minute) in
     * agent/src/send.rs, plus a minute of headroom. The headroom covers a first retry that only resends the sample stored
     * before the downtime (a duplicate does not count as a report) and request latency. Change it together with those.
     */
    public const int ResumeGraceMinutes = 1 + 1 + 1;

    /** A required reboot ends without a reboot only after this long of explicit `false` reports (trackReboot()). */
    public const int RebootClearMinutes = 60;

    /** A boot counts as after the reboot became required only this long after it: agent clock skew (trackReboot()). */
    public const int RebootSkewMinutes = 5;

    /** The agent reports at most this many services (MAX_LIST_ENTRIES in agent/src/collect.rs): a full list may leave some out. */
    public const int MaxServices = 16;

    /** A systemd service's unit name: the characters systemd allows. */
    public const string ServiceUnit = 'regex:/^[A-Za-z0-9:_.\\\\@-]+\.service$/D';

    /** A service no timer starts opens an issue once it has been failed for this long. */
    public const int ServiceFailedMinutes = 5;

    /** A timer's job opens an issue once this many runs in a row failed: one bad night stays quiet. */
    public const int ServiceFailuresInARow = 2;

    /** A restart loop: this many automatic restarts within RestartLoopMinutes; it ends after as long without one. */
    public const int RestartLoopRestarts = 5;

    public const int RestartLoopMinutes = 15;

    public function __construct(private ServerIssueAlerts $alerts, private InstanceAvailability $instance, private HostServer $host) {}

    /**
     * After a stored sample (RecordServerReport, same transaction).
     *
     * @param  Metrics  $metrics
     */
    public function afterSample(Server $server, array $metrics, CarbonImmutable $observedAt, CarbonImmutable $receivedAt): void
    {
        $open = $this->openIssues($server);
        $noReport = $open[ServerIssueKind::NoReport->value.':'] ?? null;
        if ($noReport instanceof ServerIssue) {
            $this->resolve($server, $noReport, $receivedAt, ['reported_at' => $receivedAt->utc()->toIso8601String()]);
            unset($open[ServerIssueKind::NoReport->value.':']);
        }
        // Through the (server_id, observed_at) index: the sample just stored counts once.
        if (DB::table('server_samples')->where('server_id', $server->id)->where('observed_at', '>=', $observedAt->utc()->format('Y-m-d H:i:s.uP'))->count() > 1) {
            return;
        }
        $this->trackReboot($server, $metrics['host'], $observedAt);
        // The own host's agent runs in a container and cannot read systemd; its issues are system issues, which have no service kind.
        if (isset($metrics['services']) && ! $server->own_host) {
            $this->services($server, $metrics['services'], $metrics['host']['uptime_seconds'], $observedAt, $open);
        }
        $thresholds = ServerThresholdsData::of($server->settings);
        $ignored = $server->settings['ignored_mounts'] ?? [];
        $watched = [];
        foreach ($this->measures($metrics, $thresholds, $ignored) as $measure) {
            $key = $measure['kind']->value.':'.$measure['scope'];
            $watched[$key] = true;
            $issue = $open[$key] ?? null;
            $above = $measure['value'] >= $measure['threshold'];
            if ($issue instanceof ServerIssue) {
                if (! $above) {
                    $this->resolve($server, $issue, $observedAt, ['value' => round($measure['value'], 1)]);
                }

                continue;
            }
            if ($above && $this->heldFor($server, $observedAt, $measure['minutes'], $measure['kind'], $measure['scope'], $measure['threshold'])) {
                $this->open($server, $measure['kind'], $measure['scope'], $observedAt, ['value' => round($measure['value'], 1), 'threshold' => $measure['threshold'],
                    'minutes' => $measure['minutes'], ...$measure['extra']]);
            }
        }
        // A disk issue of a mount the report no longer has, or that is ignored now, cannot be measured below its threshold.
        foreach ($open as $key => $issue) {
            if ($issue->kind === ServerIssueKind::DiskFull && ! isset($watched[$key])) {
                $this->resolve($server, $issue, $observedAt, ['reason' => in_array($issue->scope, $ignored, true) ? 'mount_ignored' : 'mount_not_reported']);
            }
        }
    }

    /**
     * Opens and resolves the issues about systemd services, one per unit whatever is wrong with it, from the newest
     * sample's list; without a list (an older agent, systemd unreadable) nothing changes. The agent lists only services
     * with a problem, and a failed one stays listed until its next run has ended, so a unit missing from the list is fine.
     *
     * @param  list<Service>  $services
     * @param  array<string, ServerIssue>  $open
     */
    private function services(Server $server, array $services, int $uptime, CarbonImmutable $observedAt, array $open): void
    {
        $tracked = $server->service_failures ?? [];
        $failures = [];
        foreach ($services as $service) {
            if ($service['timer'] && $service['failed_at'] !== null) {
                $before = $tracked[$service['unit']] ?? null;
                $failures[$service['unit']] = $before !== null && CarbonImmutable::parse($service['failed_at'])->lessThanOrEqualTo($before['failed_at'])
                    ? $before : ['failed_at' => $service['failed_at'], 'count' => ($before['count'] ?? 0) + 1];
            }
        }
        if ($failures !== [] || $tracked !== []) {
            $server->forceFill(['service_failures' => $failures === [] ? null : $failures])->save();
        }
        $open = array_filter($open, static fn (ServerIssue $issue): bool => $issue->kind === ServerIssueKind::ServiceFailing);
        if ($services === [] && $open === []) {
            return;
        }
        $history = self::restartHistory($server->id, $observedAt);
        $restarts = self::recentRestarts($history, $observedAt);
        foreach ($services as $service) {
            $unit = $service['unit'];
            if (isset($open[ServerIssueKind::ServiceFailing->value.':'.$unit]) || in_array($unit, $server->settings['ignored_services'] ?? [], true)) {
                continue;
            }
            $cause = match (true) {
                ($restarts[$unit]['count'] ?? 0) >= self::RestartLoopRestarts => ['cause' => 'restarting', 'restarts' => $restarts[$unit]['count'], 'minutes' => self::RestartLoopMinutes],
                $service['failed_at'] === null => null,
                $service['timer'] => $failures[$unit]['count'] < self::ServiceFailuresInARow ? null
                    : ['cause' => 'failed_in_a_row', 'failures' => $failures[$unit]['count'], 'failed_at' => $service['failed_at']],
                default => CarbonImmutable::parse($service['failed_at'])->greaterThan($observedAt->subMinutes(self::ServiceFailedMinutes)) ? null
                    : ['cause' => 'failed', 'failed_at' => $service['failed_at']],
            };
            if ($cause !== null) {
                $this->open($server, ServerIssueKind::ServiceFailing, $unit, $observedAt, [...$cause, 'result' => $service['result']]);
            }
        }
        if (count($services) >= self::MaxServices) {
            return;
        }
        $listed = array_column($services, 'unit');
        foreach ($open as $issue) {
            $unit = $issue->scope;
            if (in_array($unit, $listed, true) || ($issue->opened_values['cause'] === 'restarting' ? ! $this->calm($history, $unit, $observedAt) : isset($restarts[$unit]))) {
                continue;
            }
            // A reboot wipes systemd's record of a timer's job: whether its next run succeeds is still open, so this is no recovery.
            if (isset($tracked[$unit]) && $observedAt->subSeconds($uptime)->greaterThan($tracked[$unit]['failed_at'])) {
                $this->resolve($server, $issue, $observedAt, ['reason' => 'server_restarted'], 'server_restarted');
            } else {
                $this->resolve($server, $issue, $observedAt, ['reported_at' => $observedAt->utc()->toIso8601String()]);
            }
        }
    }

    /**
     * The automatic restarts per unit in each sample of the last RestartLoopMinutes (plus one missed report), newest first,
     * through the (server_id, observed_at) index; null in a sample without a service list.
     *
     * @return list<array{at: CarbonImmutable, restarts: array<string, int>|null}>
     */
    public static function restartHistory(int $serverId, CarbonImmutable $observedAt): array
    {
        /** @var list<object{observed_at: string, services: string|null}> $samples */
        $samples = DB::select("SELECT observed_at, metrics->'services' AS services FROM server_samples
            WHERE server_id = ? AND observed_at >= ? AND observed_at <= ? ORDER BY observed_at DESC", [$serverId,
            $observedAt->subMinutes(self::RestartLoopMinutes)->subSeconds(self::GapSeconds)->utc()->format('Y-m-d H:i:s.uP'),
            $observedAt->utc()->format('Y-m-d H:i:s.uP')]);

        return array_map(static function (object $sample): array {
            /** @var list<Service>|null $services */
            $services = $sample->services === null ? null : json_decode($sample->services, true, flags: JSON_THROW_ON_ERROR);

            return ['at' => CarbonImmutable::parse($sample->observed_at),
                'restarts' => $services === null ? null : array_filter(array_column($services, 'restarts', 'unit'), static fn (int $count): bool => $count > 0)];
        }, $samples);
    }

    /**
     * How often systemd restarted each unit within the last RestartLoopMinutes, and since when.
     *
     * @param  list<array{at: CarbonImmutable, restarts: array<string, int>|null}>  $history  restartHistory()
     * @return array<string, array{count: int, since: CarbonImmutable}>
     */
    public static function recentRestarts(array $history, CarbonImmutable $observedAt): array
    {
        $recent = [];
        foreach ($history as $sample) {
            if ($sample['at']->greaterThan($observedAt->subMinutes(self::RestartLoopMinutes))) {
                foreach ($sample['restarts'] ?? [] as $unit => $count) {
                    $recent[$unit] = ['count' => ($recent[$unit]['count'] ?? 0) + $count, 'since' => $sample['at']];
                }
            }
        }

        return $recent;
    }

    /**
     * Whether systemd restarted the unit in no sample of the last RestartLoopMinutes, without a missed or unknown one (heldLevel()).
     *
     * @param  list<array{at: CarbonImmutable, restarts: array<string, int>|null}>  $history
     */
    private function calm(array $history, string $unit, CarbonImmutable $observedAt): bool
    {
        return self::heldLevel(array_map(static fn (array $sample): array => ['at' => $sample['at'],
            'value' => $sample['restarts'] === null || isset($sample['restarts'][$unit]) ? null : 1.0], $history), $observedAt, self::RestartLoopMinutes) !== null;
    }

    /**
     * Keeps reboot_required_since, the start of the reboot the server needs now (ServerReader: Warning once it is older
     * than the server's reboot_pending_days). Runs on the newest sample only (afterSample()), so a late sample never
     * changes it. A reboot ends it first: the uptime fell below the previous sample's, and the boot (observed_at minus
     * uptime) is more than RebootSkewMinutes after the start; a forward clock step keeps the uptime growing, so it is no
     * reboot. A sample that requires a reboot then starts it if none is running. Without a reboot it ends only after an
     * unbroken run of explicit `false` reports spanning RebootClearMinutes: a null (unknown) report or a missed report
     * (a gap over GapSeconds) breaks the run.
     *
     * @param  array{uptime_seconds: int, reboot_required: bool|null}  $host
     */
    private function trackReboot(Server $server, array $host, CarbonImmutable $observedAt): void
    {
        $since = $server->reboot_required_since;
        if ($since !== null && $this->rebootedSince($server, $since, $host['uptime_seconds'], $observedAt)) {
            $since = null;
        }
        if ($since === null && $host['reboot_required'] === true) {
            $since = $observedAt;
        } elseif ($since !== null && $host['reboot_required'] === false && $this->falseFor($server, $observedAt)) {
            $since = null;
        }
        if ($since?->toIso8601String() !== $server->reboot_required_since?->toIso8601String()) {
            $server->forceFill(['reboot_required_since' => $since])->save();
        }
    }

    /** Whether the host booted after the reboot became required: its uptime reset since the previous sample, and the boot is after $since. */
    private function rebootedSince(Server $server, CarbonImmutable $since, int $uptime, CarbonImmutable $observedAt): bool
    {
        // The previous sample, through the (server_id, observed_at) index.
        $previous = DB::selectOne("SELECT server_sample_number(metrics->'host'->'uptime_seconds') AS uptime FROM server_samples
            WHERE server_id = ? AND observed_at < ? ORDER BY observed_at DESC LIMIT 1", [$server->id, $observedAt->utc()->format('Y-m-d H:i:s.uP')]);

        /** @var object{uptime: float|int|null}|null $previous */
        return $previous?->uptime !== null && $uptime < $previous->uptime
            && $observedAt->subSeconds($uptime)->greaterThan($since->addMinutes(self::RebootSkewMinutes));
    }

    /** Whether every sample of the last RebootClearMinutes up to $observedAt reports `false`, without a missed report (heldLevel()). */
    private function falseFor(Server $server, CarbonImmutable $observedAt): bool
    {
        /** @var list<object{observed_at: string, cleared: bool}> $samples */
        $samples = DB::select("SELECT observed_at, metrics->'host'->'reboot_required' = 'false'::jsonb AS cleared FROM server_samples
            WHERE server_id = ? AND observed_at >= ? AND observed_at <= ? ORDER BY observed_at DESC", [$server->id,
            $observedAt->subMinutes(self::RebootClearMinutes)->subSeconds(self::GapSeconds)->utc()->format('Y-m-d H:i:s.uP'),
            $observedAt->utc()->format('Y-m-d H:i:s.uP')]);

        return self::heldLevel(array_map(static fn (object $sample): array => ['at' => CarbonImmutable::parse($sample->observed_at),
            'value' => $sample->cleared === true ? 1.0 : null], $samples), $observedAt, self::RebootClearMinutes) !== null;
    }

    /**
     * The scheduled pass: "No report" for every server whose newest report is older than its "No report after", opened
     * at the moment it became due. Reads the servers through their row, so the servers table bounds it. Silence while
     * the instance does not serve (maintenance, no /up) is not the agent's: no pass then, and an agent silent since
     * before the instance came back gets at least ResumeGraceMinutes from then. Without a heartbeat it counts as always.
     */
    public function noReports(CarbonImmutable $now): void
    {
        $instance = $this->instance->current($now);
        if (! $instance->serving) {
            return;
        }
        $availableSince = $instance->since;
        $default = config()->integer('servers.thresholds.no_report_minutes');
        $grace = config()->integer('servers.host_agent.start_grace_minutes');
        // The own host counts from its provisioning plus a start-up grace before its first report (silentSince()); any
        // other server waits for its first report: null never compares.
        /** @var list<int> $due */
        $due = DB::table('servers')
            ->whereRaw("coalesce(last_report_at, CASE WHEN own_host THEN created_at + make_interval(mins => ?) END)
                < ?::timestamptz - make_interval(mins => coalesce((settings->>'no_report_minutes')::int, ?))", [$grace, $now->utc()->format('Y-m-d H:i:s.uP'), $default])
            ->whereNotExists(static fn (Builder $open): Builder => $open->from('server_issues')->whereColumn('server_id', 'servers.id')
                ->where('kind', ServerIssueKind::NoReport->value)->whereNull('resolved_at'))
            ->when(! $this->host->monitored(), static fn (Builder $servers): Builder => $servers->where('own_host', false))
            ->orderBy('id')->pluck('id')->all();
        foreach ($due as $serverId) {
            DB::transaction(function () use ($serverId, $now, $availableSince): void {
                $server = $this->lock($serverId);
                $last = $server instanceof Server ? $this->silentSince($server) : null;
                if (! $server instanceof Server || ! $last instanceof CarbonImmutable) {
                    return;
                }
                $minutes = ServerThresholdsData::of($server->settings)->no_report_minutes;
                $dueAt = $availableSince instanceof CarbonImmutable && $last->lessThan($availableSince)
                    ? $availableSince->addMinutes(max($minutes, self::ResumeGraceMinutes)) : $last->addMinutes($minutes);
                // A report that committed meanwhile wins.
                if ($dueAt->greaterThanOrEqualTo($now)
                    || isset($this->openIssues($server)[ServerIssueKind::NoReport->value.':'])) {
                    return;
                }
                $this->open($server, ServerIssueKind::NoReport, '', $dueAt, [...($server->last_report_at === null ? []
                    : ['last_report_at' => $server->last_report_at->utc()->toIso8601String()]), 'minutes' => $minutes]);
            });
        }
    }

    /**
     * Since when the server is silent: its last report, or for the own host (HostServer) before its first one, its
     * provisioning plus servers.host_agent.start_grace_minutes, so an agent that never starts shows as "No report".
     * Null for any other server before its first report.
     */
    private function silentSince(Server $server): ?CarbonImmutable
    {
        return $server->last_report_at ?? ($server->own_host
            ? $server->created_at->addMinutes(config()->integer('servers.host_agent.start_grace_minutes')) : null);
    }

    /**
     * Ends open issues without a recovery alert: a removed server, a mount or service that is ignored now. Called with the server
     * row locked.
     *
     * @param  ServerIssueKind|null  $kind  only issues of this kind
     * @param  list<string>|null  $scopes  only issues with these scopes
     */
    public function end(Server $server, string $reason, CarbonImmutable $at, ?ServerIssueKind $kind = null, ?array $scopes = null): void
    {
        foreach ($this->openIssues($server) as $issue) {
            if ((! $kind instanceof ServerIssueKind || $issue->kind === $kind) && ($scopes === null || in_array($issue->scope, $scopes, true))) {
                $this->resolve($server, $issue, $at, ['reason' => $reason], $reason);
            }
        }
    }

    /** Snooze set (an end) or ended (null): saved on the server, and its waiting openings follow. Called with the server row locked. */
    public function snooze(Server $server, ?CarbonImmutable $until): void
    {
        $server->forceFill(['snoozed_until' => $until])->save();
        $this->alerts->snoozeChanged(array_values(array_map(static fn (ServerIssue $issue): int => $issue->id, $this->openIssues($server))));
    }

    public function lock(int $serverId): ?Server
    {
        $query = Server::query()->whereKey($serverId);
        $query->getQuery()->lockForUpdate();

        return $query->first();
    }

    /** @return array<string, ServerIssue> keyed by kind:scope */
    private function openIssues(Server $server): array
    {
        $issues = [];
        $query = ServerIssue::query()->where('server_id', $server->id);
        $query->getQuery()->whereNull('resolved_at')->orderBy('id');
        foreach ($query->get() as $issue) {
            $issues[$issue->kind->value.':'.$issue->scope] = $issue;
        }

        return $issues;
    }

    /**
     * The newest sample's values against the server's thresholds: each watched mount, RAM and load.
     *
     * @param  Metrics  $metrics
     * @param  list<string>  $ignored
     * @return list<array{kind: ServerIssueKind, scope: string, value: float, threshold: float|int, minutes: int, extra: array<string, int|float>}>
     */
    private function measures(array $metrics, ServerThresholdsData $thresholds, array $ignored): array
    {
        $measures = [];
        foreach ($metrics['filesystems'] as $filesystem) {
            if (in_array($filesystem['mount'], $ignored, true) || $filesystem['total_bytes'] === 0) {
                continue;
            }
            $custom = array_find($thresholds->mounts, static fn (array $mount): bool => $mount['mount'] === $filesystem['mount']);
            $measures[] = ['kind' => ServerIssueKind::DiskFull, 'scope' => $filesystem['mount'], 'value' => $this->diskUsed($filesystem),
                'threshold' => $custom['percent'] ?? $thresholds->disk_percent, 'minutes' => $custom['minutes'] ?? $thresholds->disk_minutes, 'extra' => []];
        }
        if ($metrics['memory']['total_bytes'] > 0) {
            $measures[] = ['kind' => ServerIssueKind::MemoryLow, 'scope' => '', 'value' => $this->memoryUsed($metrics),
                'threshold' => $thresholds->memory_percent, 'minutes' => $thresholds->memory_minutes, 'extra' => []];
        }
        $cores = $metrics['cpu']['cores'];
        $measures[] = ['kind' => ServerIssueKind::LoadHigh, 'scope' => '', 'value' => (float) $metrics['load'][5],
            'threshold' => round($thresholds->load_per_core * $cores, 2), 'minutes' => $thresholds->load_minutes,
            'extra' => ['per_core' => $thresholds->load_per_core, 'cores' => $cores]];

        return $measures;
    }

    /**
     * Whether the value stayed at or above the threshold in every sample of the last $minutes, without a missed report:
     * the server's samples of that window, newest first, through its (server_id, observed_at) index.
     */
    private function heldFor(Server $server, CarbonImmutable $observedAt, int $minutes, ServerIssueKind $kind, string $scope, float|int $threshold): bool
    {
        $since = $observedAt->subMinutes($minutes)->subSeconds(self::GapSeconds);
        $value = match ($kind) {
            // The sample's generated columns, the same values the meters show (ServerReader::held).
            ServerIssueKind::DiskFull => '(disk_used->>?)::float8',
            ServerIssueKind::MemoryLow => 'memory_used_percent',
            // The raw 5-minute load: its threshold is scaled by the cores of the newest sample (measures()).
            ServerIssueKind::LoadHigh => "server_sample_number(metrics->'load'->'5')",
            ServerIssueKind::NoReport, ServerIssueKind::ServiceFailing => throw new \LogicException($kind->value.' has no measured streak.'),
        };
        /** @var list<object{observed_at: string, value: float|null}> $samples */
        $samples = DB::select("SELECT observed_at, {$value} AS value FROM server_samples WHERE server_id = ? AND observed_at >= ? AND observed_at <= ?
            ORDER BY observed_at DESC", [...($kind === ServerIssueKind::DiskFull ? [$scope] : []), $server->id,
            $since->utc()->format('Y-m-d H:i:s.uP'), $observedAt->utc()->format('Y-m-d H:i:s.uP')]);
        $level = self::heldLevel(array_map(static fn (object $sample): array => ['at' => CarbonImmutable::parse($sample->observed_at), 'value' => $sample->value],
            $samples), $observedAt, $minutes);

        return $level !== null && $level >= $threshold;
    }

    /**
     * The level a value held over the last $minutes up to $newest: the lowest of the samples back to the first one at
     * least $minutes old, or null when a missed report (a gap over GapSeconds), a sample without the value or too short
     * a history breaks the streak. An issue opens once this level is at or above its threshold; the meters show it.
     *
     * @param  list<array{at: CarbonImmutable, value: float|null}>  $samples  newest first, starting at $newest
     */
    public static function heldLevel(array $samples, CarbonImmutable $newest, int $minutes): ?float
    {
        $newer = $newest;
        $level = null;
        foreach ($samples as $sample) {
            if ($newer->diffInSeconds($sample['at'], true) > self::GapSeconds || $sample['value'] === null) {
                return null;
            }
            $level = min($level ?? $sample['value'], $sample['value']);
            if ($newest->diffInSeconds($sample['at'], true) >= $minutes * 60) {
                return $level;
            }
            $newer = $sample['at'];
        }

        return null;
    }

    /** @param array<string, string|int|float> $values */
    private function open(Server $server, ServerIssueKind $kind, string $scope, CarbonImmutable $at, array $values): void
    {
        $issue = ServerIssue::query()->create(['server_id' => $server->id, 'kind' => $kind, 'scope' => $scope, 'opened_at' => $at, 'opened_values' => $values]);
        if (! $server->own_host) {
            $this->alerts->opened($issue->id, $server->id, $server->name, $at, $this->facts($issue));
        }
    }

    /** @param array<string, string|int|float> $values */
    private function resolve(Server $server, ServerIssue $issue, CarbonImmutable $at, array $values, ?string $silencedBy = null): void
    {
        // An opening observed slightly ahead of this clock (agent clock skew) still resolves after it opened.
        $at = $at->max($issue->opened_at);
        $issue->update(['resolved_at' => $at, 'resolved_values' => $values]);
        // While snoozed an issue resolves without a recovery alert, as a snoozed check's events do.
        $snoozed = $server->snoozed_until !== null && $server->snoozed_until->isFuture();
        if ($server->own_host) {
            return;
        }
        $this->alerts->resolved($issue->id, $server->id, $server->name, $at, $this->facts($issue), $silencedBy ?? ($snoozed ? 'snooze' : null));
    }

    /** @return array<string, string|int|float|null> what the alert is rendered from (DatabaseServerIssues) */
    private function facts(ServerIssue $issue): array
    {
        $resolved = $issue->resolved_values ?? [];

        return ['kind' => $issue->kind->value, 'scope' => $issue->scope, 'opened_at' => $issue->opened_at->utc()->toIso8601String(), ...$issue->opened_values,
            ...($issue->resolved_at === null ? [] : ['resolved_at' => $issue->resolved_at->utc()->toIso8601String(),
                'resolved_value' => $resolved['value'] ?? null, 'resolution' => is_string($resolved['reason'] ?? null) ? $resolved['reason'] : 'recovered'])];
    }

    /** @param array{total_bytes: int, free_bytes: int} $filesystem */
    private function diskUsed(array $filesystem): float
    {
        return 100 - 100 * $filesystem['free_bytes'] / $filesystem['total_bytes'];
    }

    /** @param Metrics $metrics */
    private function memoryUsed(array $metrics): float
    {
        return 100 - 100 * $metrics['memory']['available_bytes'] / $metrics['memory']['total_bytes'];
    }
}
