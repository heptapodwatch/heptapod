<?php

declare(strict_types=1);

namespace Heptapod\Addons\Servers;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\ServerIssueMessage;
use Heptapod\Contracts\ServerIssueRowData;
use Heptapod\Contracts\ServerIssues;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/** Server issues as core delivers and shows them. Scoped to one request: it reads once which servers still exist. */
final class DatabaseServerIssues implements ServerIssues
{
    /** @var array<int, true>|null the ids of the servers that exist, read once */
    private ?array $servers = null;

    public function message(array $facts, string $serverName, bool $recovered, string $locale, string $timezone): ServerIssueMessage
    {
        $kind = ServerIssueKind::from($this->text($facts, 'kind'));
        $scope = $this->text($facts, 'scope');
        $resolution = $recovered ? $this->text($facts, 'resolution') : null;
        $back = $resolution === 'recovered';
        $params = $this->params($kind, $facts, $back, $locale, $timezone);
        $name = $this->name($kind, $scope, $locale);
        $cause = $this->cause($kind, $facts);
        $lead = match ($resolution) {
            null => __('servers.alert.'.$kind->value.$cause.'.lead', $params, $locale),
            'recovered' => __('servers.alert.'.$kind->value.'.recovered', $params, $locale),
            default => __('servers.alert.ended.'.$resolution, $this->scopeParams($kind, $scope), $locale),
        };
        $summary = match ($resolution) {
            null => __('servers.alert.'.$kind->value.$cause.'.summary', $params, $locale),
            'recovered' => __('servers.alert.resolved', ['name' => $name], $locale),
            default => __('servers.alert.ended', ['name' => $name, 'reason' => $lead], $locale),
        };
        $rows = [['label' => __('servers.alert.fact.server', locale: $locale), 'value' => $serverName]];
        if ($scope !== '') {
            $rows[] = ['label' => __($kind === ServerIssueKind::ServiceFailing ? 'servers.alert.fact.service' : 'servers.alert.fact.mount', locale: $locale), 'value' => $scope];
        }
        $rows[] = match ($kind) {
            ServerIssueKind::NoReport => ['label' => __('servers.alert.fact.last_report', locale: $locale), 'value' => $params['time']],
            ServerIssueKind::LoadHigh => ['label' => __('servers.alert.fact.alert_at', locale: $locale),
                'value' => __('servers.alert.load_limit', $params, $locale)],
            ServerIssueKind::ServiceFailing => ['label' => __('servers.alert.fact.result', locale: $locale), 'value' => $this->text($facts, 'result')],
            default => ['label' => __('servers.alert.fact.alert_at', locale: $locale), 'value' => __('servers.alert.limit', $params, $locale)],
        };
        $rows[] = ['label' => __('servers.alert.fact.since', locale: $locale), 'value' => $this->time($facts, 'opened_at', $timezone)];
        if ($recovered) {
            $rows[] = ['label' => __('servers.alert.fact.resolved', locale: $locale), 'value' => $this->time($facts, 'resolved_at', $timezone)];
        }
        $serverId = $facts['server_id'] ?? null;
        if (! is_int($serverId)) {
            throw new \LogicException('A server issue event needs its server id.');
        }

        return new ServerIssueMessage(__('servers.alert.'.$kind->value.'.title', [...$params, 'server' => $serverName], $locale), $summary, $lead, $rows,
            $this->exists($serverId) ? route('servers.show', $serverId) : null);
    }

    public function open(string $locale, string $timezone): array
    {
        return $this->rowsOf($this->issues()->whereNull('server_issues.resolved_at')->orderByDesc('server_issues.opened_at')->orderByDesc('server_issues.id'), $locale, $timezone);
    }

    public function openIssueServers(): Builder
    {
        // Without a join on servers: an open issue always has its server (a removed server's issues end with it).
        return DB::table('server_issues')->whereNull('resolved_at')->whereNotNull('server_id')->whereRaw(Server::customerSql('server_issues.server_id'))->groupBy('server_id')
            ->select('server_id')->selectRaw('bool_or(kind <> ?) AS failed', [ServerIssueKind::NoReport->value]);
    }

    public function history(?int $serverId = null): Builder
    {
        // The own host's issues are system issues (HostServer).
        $query = Server::customers(DB::table('server_issues'), 'server_issues.server_id')->select(['id', 'opened_at', 'resolved_at']);

        return $serverId === null ? $query : $query->where('server_id', $serverId);
    }

    public function rows(array $ids, string $locale, string $timezone): array
    {
        return $this->rowsOf($this->issues()->whereIntegerInRaw('server_issues.id', $ids), $locale, $timezone);
    }

    /** The issues with their server's name; a removed server's issue keeps the name its opening alert recorded (events_server_issue_phase). */
    private function issues(): Builder
    {
        return Server::customers(DB::table('server_issues'), 'server_issues.server_id')->leftJoin('servers', 'servers.id', '=', 'server_issues.server_id')
            ->leftJoin('events as opening', static function (JoinClause $join): void {
                $join->on('opening.server_issue_id', '=', 'server_issues.id')->where('opening.type', '=', 'server.issue_opened');
            })
            ->select(['server_issues.id', 'server_issues.server_id', 'server_issues.kind', 'server_issues.scope', 'server_issues.opened_at',
                'server_issues.resolved_at', 'server_issues.opened_values', 'server_issues.resolved_values'])->selectRaw('coalesce(servers.name, opening.server_name) AS name');
    }

    /** @return list<ServerIssueRowData> */
    private function rowsOf(Builder $issues, string $locale, string $timezone): array
    {
        $rows = [];
        foreach ($issues->get() as $issue) {
            /** @var array<string, mixed> $row */
            $row = (array) $issue;
            $rows[] = $this->row($row, $locale, $timezone);
        }

        return $rows;
    }

    /** @param array<string, mixed> $row */
    private function row(array $row, string $locale, string $timezone): ServerIssueRowData
    {
        $values = json_decode($this->text($row, 'opened_values'), true);
        // server_issues_kind (a CHECK constraint) holds the kinds; a row is still worded, never fails, if one is unknown here.
        $kind = ServerIssueKind::tryFrom($this->text($row, 'kind'));
        $scope = $this->text($row, 'scope');
        $serverId = $row['server_id'] ?? null;
        $opened = CarbonImmutable::parse($this->text($row, 'opened_at'))->toIso8601String();
        $resolved = $row['resolved_at'] ?? null;
        /** @var array<string, mixed> $facts */
        $facts = [...(is_array($values) ? $values : []), 'scope' => $scope];
        $name = $this->name($kind, $scope, $locale);
        $closing = is_string($row['resolved_values'] ?? null) ? json_decode($row['resolved_values'], true) : null;
        // A reason only a newer release writes still says the issue ended, without claiming a recovery.
        $closedReason = match ($reason = is_array($closing) ? ($closing['reason'] ?? null) : null) {
            null => null,
            'server_removed', 'mount_ignored', 'mount_not_reported', 'service_ignored', 'server_restarted' => (string) __('servers.alert.ended.'.$reason, $this->scopeParams($kind, $scope), $locale),
            default => (string) __('servers.issue.ended', locale: $locale),
        };

        return new ServerIssueRowData($this->id($row, 'id'), is_int($serverId) ? $serverId : null,
            is_string($row['name'] ?? null) ? $row['name'] : __('servers.issue.removed_server', locale: $locale), $kind->value ?? $this->text($row, 'kind'), $name,
            $kind === null ? $name : __('servers.alert.'.$kind->value.$this->cause($kind, $facts).'.summary', $this->params($kind, $facts, false, $locale, $timezone), $locale), $opened,
            $resolved === null ? null : CarbonImmutable::parse($this->text($row, 'resolved_at'))->toIso8601String(),
            $closedReason);
    }

    public function serverName(int $serverId): ?string
    {
        $name = DB::table('servers')->where('id', $serverId)->value('name');

        return is_string($name) ? $name : null;
    }

    public function serverCount(): int
    {
        return count($this->serverIds());
    }

    public function awaitingCount(): int
    {
        return Server::customers(DB::table('servers'))->whereNull('last_report_at')->count();
    }

    public function snoozedUntil(int $serverId): ?CarbonImmutable
    {
        $until = DB::table('servers')->where('id', $serverId)->value('snoozed_until');

        return is_string($until) && CarbonImmutable::parse($until)->isFuture() ? CarbonImmutable::parse($until) : null;
    }

    /** Bounded by the servers table, which holds one row per monitored server. */
    private function exists(int $serverId): bool
    {
        return isset($this->serverIds()[$serverId]);
    }

    /** @return array<int, true> */
    private function serverIds(): array
    {
        if ($this->servers === null) {
            /** @var list<int> $ids */
            $ids = Server::customers(DB::table('servers'))->pluck('id')->all();
            $this->servers = array_fill_keys($ids, true);
        }

        return $this->servers;
    }

    /** The issue's name with what it is about, e.g. "Disk almost full (/data)". */
    private function name(?ServerIssueKind $kind, string $scope, string $locale): string
    {
        return __('servers.issue.'.($kind->value ?? 'unknown'), locale: $locale).($scope === '' ? '' : ' ('.($kind?->scopeName($scope) ?? $scope).')');
    }

    /**
     * The part of an opening's text keys that names its cause: only a service issue has one text per cause.
     *
     * @param  array<string, mixed>  $facts
     */
    private function cause(ServerIssueKind $kind, array $facts): string
    {
        return $kind === ServerIssueKind::ServiceFailing ? '.'.$this->text($facts, 'cause') : '';
    }

    /** @return array<string, string> */
    private function scopeParams(?ServerIssueKind $kind, string $scope): array
    {
        return ['mount' => $scope, 'service' => $kind?->scopeName($scope) ?? $scope];
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array<string, string>
     */
    private function params(ServerIssueKind $kind, array $facts, bool $back, string $locale, string $timezone): array
    {
        $percent = static fn (string $key): string => self::number($facts, $key, $locale, \NumberFormatter::PERCENT);

        return match ($kind) {
            ServerIssueKind::DiskFull, ServerIssueKind::MemoryLow => ['mount' => $this->text($facts, 'scope'), 'value' => $percent('value'), 'threshold' => $percent('threshold'),
                'minutes' => self::number($facts, 'minutes', $locale), 'resolved_value' => $back ? $percent('resolved_value') : ''],
            ServerIssueKind::LoadHigh => ['value' => self::number($facts, 'value', $locale), 'threshold' => self::number($facts, 'threshold', $locale),
                'per_core' => self::number($facts, 'per_core', $locale), 'cores' => self::number($facts, 'cores', $locale),
                'minutes' => self::number($facts, 'minutes', $locale), 'resolved_value' => $back ? self::number($facts, 'resolved_value', $locale) : ''],
            ServerIssueKind::NoReport => ['time' => $this->time($facts, 'last_report_at', $timezone), 'minutes' => self::number($facts, 'minutes', $locale)],
            ServerIssueKind::ServiceFailing => ['service' => $kind->scopeName($this->text($facts, 'scope')), ...match ($this->text($facts, 'cause')) {
                'restarting' => ['restarts' => self::number($facts, 'restarts', $locale), 'minutes' => self::number($facts, 'minutes', $locale)],
                'failed_in_a_row' => ['failures' => self::number($facts, 'failures', $locale), 'time' => $this->time($facts, 'failed_at', $timezone)],
                default => ['time' => $this->time($facts, 'failed_at', $timezone)],
            }],
        };
    }

    /** @param array<string, mixed> $row */
    private function id(array $row, string $key): int
    {
        $value = $row[$key] ?? null;

        return is_int($value) ? $value : throw new \LogicException('A server issue row needs its '.$key.'.');
    }

    /** @param array<string, mixed> $facts */
    private function text(array $facts, string $key): string
    {
        $value = $facts[$key] ?? null;

        return is_string($value) ? $value : throw new \LogicException('A server issue fact must be text: '.$key);
    }

    /** @param array<string, mixed> $facts */
    private static function number(array $facts, string $key, string $locale, int $style = \NumberFormatter::DECIMAL): string
    {
        $value = $facts[$key] ?? null;
        if (! is_int($value) && ! is_float($value)) {
            throw new \LogicException('A server issue fact must be a number: '.$key);
        }
        $formatter = new \NumberFormatter($locale, $style);
        $formatter->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, $style === \NumberFormatter::PERCENT ? 0 : 2);
        $text = $formatter->format($style === \NumberFormatter::PERCENT ? $value / 100 : $value);

        return is_string($text) ? $text : throw new \RuntimeException('Cannot format a server issue number.');
    }

    /** @param array<string, mixed> $facts */
    private function time(array $facts, string $key, string $timezone): string
    {
        return CarbonImmutable::parse($this->text($facts, $key))->setTimezone($timezone)->format('Y-m-d H:i T');
    }
}
