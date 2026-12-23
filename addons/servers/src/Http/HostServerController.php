<?php

declare(strict_types=1);

namespace Heptapod\Addons\Servers\Http;

use Carbon\CarbonImmutable;
use Heptapod\Addons\Servers\Actions\UpdateServerSettings;
use Heptapod\Addons\Servers\Data\HostServerPageData;
use Heptapod\Addons\Servers\Data\ServerMetricsData;
use Heptapod\Addons\Servers\Data\ServerRowData;
use Heptapod\Addons\Servers\Data\ServerThresholdsData;
use Heptapod\Addons\Servers\Server;
use Heptapod\Addons\Servers\ServerMetrics;
use Heptapod\Addons\Servers\ServerReader;
use Heptapod\Contracts\HostServer;
use Heptapod\Contracts\ServersAccess;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\LaravelData\Lazy;

/** System → Server: the host Heptapod runs on, in the server page's views, for the users who may see System health. */
final class HostServerController
{
    public function show(#[CurrentUser] Authenticatable $user, Request $request, ServersAccess $access, HostServer $host, ServerReader $reader, ServerMetrics $metrics): Response
    {
        $server = $this->host($user, $access, $host);
        /** @var array{range?: string} $query */
        $query = Validator::make($request->query(), ['range' => ['sometimes', Rule::in(array_keys(ServerMetrics::Ranges))]])->validate();
        $range = $query['range'] ?? '24h';
        $now = CarbonImmutable::now();
        $read = null;
        $withMetrics = static function () use ($reader, $now, &$read): array {
            return $read ??= $reader->hostWithMetrics($now) ?? abort(404);
        };
        $getRow = static fn (): ServerRowData => $withMetrics()[0];

        return Inertia::render('system/server', new HostServerPageData(
            Lazy::closure($getRow), ServerThresholdsData::defaults(),
            Lazy::closure(static fn (): array => $metrics->history($getRow(), $range, $now)),
            Lazy::closure(static fn (): ?ServerMetricsData => $withMetrics()[1]),
            Lazy::closure(static fn (): array => $metrics->verdicts([$server->id => ['thresholds' => $getRow()->thresholds, 'ignored' => $getRow()->ignored_mounts]], $now)[$server->id]),
        ));
    }

    /** Settings…: the mounts to show and the alert thresholds; the own host keeps its name. */
    public function update(#[CurrentUser] Authenticatable $user, Request $request, ServersAccess $access, HostServer $host, UpdateServerSettings $update): RedirectResponse
    {
        $server = $this->host($user, $access, $host);
        /** @var array{name: string, mounts: list<array{mount: string, percent: int|numeric-string, minutes: int|numeric-string}>, ignored_mounts: list<string>, ignored_services: list<string>, memory_percent: int|numeric-string, memory_minutes: int|numeric-string, load_per_core: int|float|numeric-string, load_minutes: int|numeric-string, no_report_minutes: int|numeric-string, reboot_pending_days: int|numeric-string} $values */
        $values = Validator::make(['name' => $server->name, ...$request->except('name')], UpdateServerSettings::rules())->validate();
        $update($server, $values);

        return back();
    }

    private function host(Authenticatable $user, ServersAccess $access, HostServer $host): Server
    {
        abort_unless($access->allows($user), 403);
        abort_unless($host->monitored(), 404);

        return Server::query()->where('own_host', true)->first() ?? abort(404);
    }
}
