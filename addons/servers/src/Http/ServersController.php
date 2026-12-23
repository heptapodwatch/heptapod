<?php

declare(strict_types=1);

namespace Heptapod\Addons\Servers\Http;

use Carbon\CarbonImmutable;
use Heptapod\Addons\Servers\Actions\RemoveServer;
use Heptapod\Addons\Servers\Actions\SnoozeServer;
use Heptapod\Addons\Servers\Actions\UpdateServerSettings;
use Heptapod\Addons\Servers\Data\ServerMetricsData;
use Heptapod\Addons\Servers\Data\ServerPageData;
use Heptapod\Addons\Servers\Data\ServerRowData;
use Heptapod\Addons\Servers\Data\ServersPageData;
use Heptapod\Addons\Servers\Data\ServerThresholdsData;
use Heptapod\Addons\Servers\Server;
use Heptapod\Addons\Servers\ServerMetrics;
use Heptapod\Addons\Servers\ServerReader;
use Heptapod\Addons\Servers\ServerState;
use Heptapod\Contracts\FilterKind;
use Heptapod\Contracts\InstanceFeature;
use Heptapod\Contracts\ListFilters;
use Heptapod\Contracts\PaginationData;
use Heptapod\Contracts\ServersAccess;
use Heptapod\Contracts\SiteDeploys;
use Heptapod\Contracts\SiteDirectory;
use Heptapod\Contracts\SnoozeEnd;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\LaravelData\Lazy;

final class ServersController
{
    public function index(Request $request, ServerReader $reader): Response
    {
        Gate::authorize('viewAny', Server::class);
        $sorts = array_keys(ServerReader::SortKeys);
        $filters = ListFilters::read($request, [
            'search' => ['kind' => FilterKind::Search, 'label' => 'servers.list.search', 'rules' => ['nullable', 'string', 'max:255'], 'matches' => $reader->search(...)],
            'state' => ['kind' => FilterKind::Select, 'label' => 'Status', 'empty_label' => 'servers.list.all_states', 'rules' => ['nullable'],
                'options' => [ServerReader::NeedsAttention => 'Needs attention', ServerState::NoReport->value => 'servers.state.no_report', ServerReader::Warning => 'Warning', ServerState::Awaiting->value => 'servers.state.awaiting', ServerState::Reporting->value => 'servers.state.reporting'], 'predicate' => ListFilters::literalPredicate($reader->filterState(...))],
            'verdict' => ['kind' => FilterKind::Select, 'label' => 'servers.list.verdict', 'empty_label' => 'servers.list.all_verdicts', 'rules' => ['nullable'],
                'options' => ServerReader::VerdictFilters, 'predicate' => ListFilters::literalPredicate($reader->filterVerdict(...))],
        ], ['sort' => ['sometimes', 'string', Rule::in([...$sorts, ...array_map(static fn (string $key): string => '-'.$key, $sorts)])]], nested: 'filter', queryOnly: true);
        $requestedSort = $filters->parameter('sort');
        $sort = is_string($requestedSort) ? $requestedSort : 'status';
        $page = null;
        $read = static function () use ($reader, $filters, $sort, &$page): array {
            return $page ??= $reader->page(CarbonImmutable::now(), $filters, $sort);
        };

        return Inertia::render('servers/index', new ServersPageData(
            Lazy::closure(static fn (): array => $read()['servers']), Lazy::closure(static fn (): PaginationData => $read()['pagination']),
            ServerThresholdsData::defaults(),
            Lazy::closure(static fn (): array => $read()['filters']->data()), $sort,
            Lazy::closure(static fn (): array => $read()['metrics']),
            config()->float('servers.verdicts.waiting_percent'),
        ));
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', Server::class);
        /** @var array{name: string} $data */
        $data = Validator::make($request->all(), ['name' => ['required', 'string', 'max:120']])->validate();
        $server = Server::named($data['name']);
        Inertia::flash('server_token', $server->issueToken()->plainText());

        return to_route('servers.show', $server);
    }

    public function show(#[CurrentUser] Authenticatable $user, Request $request, Server $server, ServerReader $reader, ServerMetrics $metrics, ServersAccess $access, SiteDirectory $directory, SiteDeploys $deploys): Response
    {
        Gate::authorize('view', $server);
        /** @var array{range?: string} $query */
        $query = Validator::make($request->query(), ['range' => ['sometimes', Rule::in(array_keys(ServerMetrics::Ranges))]])->validate();
        $range = $query['range'] ?? '24h';
        $now = CarbonImmutable::now();
        $tag = $access->agentReleaseTag();
        // The server and its 24-hour figures from one statement.
        $read = null;
        $withMetrics = static function () use ($reader, $server, $now, &$read): array {
            return $read ??= $reader->serverWithMetrics($now, $server->id);
        };
        $getRow = static fn (): ServerRowData => $withMetrics()[0];
        $linkedIds = null;
        $getLinkedIds = static function () use ($reader, $server, &$linkedIds): array {
            return $linkedIds ??= $reader->linkedSiteIds($server->id);
        };
        $linked = null;
        $getLinked = static function () use ($user, $directory, $getLinkedIds, &$linked): array {
            return $linked ??= $directory->page($user, $getLinkedIds(), 'linked_sites');
        };

        return Inertia::render('servers/show', new ServerPageData(
            Lazy::closure($getRow), ServerThresholdsData::defaults(),
            Lazy::closure(static fn (): array => $metrics->history($getRow(), $range, $now)),
            // The agent's endpoint file holds the full report URL on APP_URL, which the servers must reach.
            ['endpoint' => rtrim(config()->string('app.url'), '/').'/agent/v1/report', 'installed_version' => config()->string('heptapod.version'),
                'version' => $tag, 'release_url' => $tag === null ? null : config()->string('servers.agent_release_url').'/'.$tag],
            Lazy::closure(static fn (): array => $getLinked()['sites']),
            Lazy::closure(static fn (): PaginationData => $getLinked()['pagination']),
            Lazy::closure(static fn (): ?ServerMetricsData => $withMetrics()[1]),
            Lazy::closure(static fn (): array => $metrics->verdicts([$server->id => ['thresholds' => $getRow()->thresholds, 'ignored' => $getRow()->ignored_mounts]], $now)[$server->id]),
            Lazy::closure(static fn (): array => $reader->services($getRow())),
            // The deploys of the sites that run here, as markers over the history's range; no query while deploys are off.
            Lazy::closure(static fn (): array => InstanceFeature::Deploys->enabled()
                ? $deploys->markers(array_column($directory->visible($user, $getLinkedIds()), 'id'), $now->subDays(['24h' => 1, '7d' => 7, '14d' => 14][$range]), $now)
                : []),
        ));
    }

    /** Settings…: the name, the thresholds and what to ignore. */
    public function update(Request $request, Server $server, UpdateServerSettings $update): RedirectResponse
    {
        Gate::authorize('update', $server);
        /** @var array{name: string, mounts: list<array{mount: string, percent: int|numeric-string, minutes: int|numeric-string}>, ignored_mounts: list<string>, ignored_services: list<string>, memory_percent: int|numeric-string, memory_minutes: int|numeric-string, load_per_core: int|float|numeric-string, load_minutes: int|numeric-string, no_report_minutes: int|numeric-string, reboot_pending_days: int|numeric-string} $values */
        $values = Validator::make($request->all(), UpdateServerSettings::rules())->validate();
        $update($server, $values);

        return back();
    }

    /** Rotate token: the new token is shown once, and the old one stops working at once. */
    public function rotateToken(Server $server): RedirectResponse
    {
        Gate::authorize('update', $server);
        Inertia::flash('server_token', $server->issueToken()->plainText());

        return to_route('servers.show', $server);
    }

    /** Snooze: the check snooze's choices, a number of minutes or an absolute end, at most a year ahead. */
    public function snooze(Request $request, Server $server, SnoozeServer $snooze): RedirectResponse
    {
        Gate::authorize('update', $server);
        $snooze($server, SnoozeEnd::from($request->all()));

        return back();
    }

    public function unsnooze(Server $server, SnoozeServer $snooze): RedirectResponse
    {
        Gate::authorize('update', $server);
        $snooze($server, null);

        return back();
    }

    public function destroy(Server $server, RemoveServer $remove): RedirectResponse
    {
        Gate::authorize('delete', $server);
        $remove($server);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('servers.removed', ['name' => $server->name])]);

        return to_route('servers.index');
    }
}
