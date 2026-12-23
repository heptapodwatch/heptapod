<?php

declare(strict_types=1);

namespace Heptapod\Addons\Servers;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\DateFormat;
use Illuminate\Database\Eloquent\Attributes\Guarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $public_id
 * @property string $name
 * @property string $token_hash
 * @property int|null $client_id
 * @property CarbonImmutable|null $last_report_at
 * @property string|null $agent_version
 * @property string|null $agent_os
 * @property string|null $agent_arch
 * @property string|null $agent_distro
 * @property string|null $agent_kernel
 * @property string|null $hostname
 * @property list<string>|null $ips
 * @property array{mounts?: list<array{mount: string, percent?: int, minutes?: int}>, memory_percent?: int, memory_minutes?: int, load_per_core?: int|float, load_minutes?: int, no_report_minutes?: int, ignored_mounts?: list<string>, ignored_services?: list<string>} $settings only what differs from the instance defaults
 * @property CarbonImmutable|null $snoozed_until alerts wait until then; past means not snoozed
 * @property bool $own_host Heptapod's own host (HostServer), never a customer server; at most one
 * @property CarbonImmutable|null $reboot_required_since since when the agent reports a required reboot (EvaluateServerIssues::trackReboot)
 * @property array<string, array{failed_at: string, count: int}>|null $service_failures the timer-triggered services whose last run failed, by unit: when, and how often in a row (EvaluateServerIssues::services)
 * @property CarbonImmutable $created_at
 */
#[DateFormat('Y-m-d H:i:s.uP')]
#[Guarded(['id'])]
final class Server extends Model
{
    /** An unsaved server; issueToken() stores it. */
    public static function named(string $name): self
    {
        return new self()->forceFill(['public_id' => Str::lower((string) Str::ulid()), 'name' => $name]);
    }

    /** Saves a new token hash: any previous token stops working at once, and the plain token exists only in the return value. */
    public function issueToken(): ServerToken
    {
        $token = ServerToken::issue($this->public_id);
        $this->forceFill(['token_hash' => $token->hash()])->save();

        return $token;
    }

    /**
     * The one filter of every customer-server read (the Servers pages and API, search, site linking, the server counts,
     * the mark, the verdicts, {server} routes): every row but the own host's (HostServer). $serverId is the column that
     * names the server; a removed server's issue (server_id null) stays. One probe of servers_one_own_host.
     *
     * @param  literal-string  $serverId
     * @return literal-string
     */
    public static function customerSql(string $serverId = 'servers.id'): string
    {
        return $serverId.' IS DISTINCT FROM (SELECT coalesce(max(own.id), 0) FROM servers own WHERE own.own_host)';
    }

    /**
     * customerSql() on a query.
     *
     * @param  literal-string  $serverId
     */
    public static function customers(QueryBuilder $query, string $serverId = 'servers.id'): QueryBuilder
    {
        return $query->whereRaw(self::customerSql($serverId));
    }

    /** The own host is System → Server only: every {server} route answers 404 for it. */
    public function resolveRouteBinding($value, $field = null): ?self
    {
        $query = self::query()->where($field ?? $this->getRouteKeyName(), $value);
        self::customers($query->getQuery());

        return $query->first();
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'last_report_at' => 'immutable_datetime',
            'snoozed_until' => 'immutable_datetime',
            'reboot_required_since' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'ips' => 'array',
            'settings' => 'array',
            'service_failures' => 'array',
            'own_host' => 'boolean',
        ];
    }
}
