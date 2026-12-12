<?php

declare(strict_types=1);

namespace Heptapod\Http\Controllers;

use Heptapod\Contracts\InstanceFeature;
use Heptapod\Contracts\PaginationData;
use Heptapod\Contracts\ServerIssues;
use Heptapod\Contracts\ServersAccess;
use Heptapod\Data\Ui\DashboardTilesData;
use Heptapod\Data\Ui\StatusPageData;
use Heptapod\Data\Ui\StatusServersData;
use Heptapod\Enums\Capability;
use Heptapod\Models\Site;
use Heptapod\Models\User;
use Heptapod\Queries\DashboardSummaryReader;
use Heptapod\Queries\SitesReader;
use Heptapod\SystemHealth\SystemIssueData;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\LaravelData\Lazy;

/**
 * Status: does anything need me? One summary per watched kind (sites, servers, the instance), then what needs attention
 * in each. The sites are rows of the Sites list (SitesReader), so both pages agree on every row.
 */
final class StatusController extends Controller
{
    public function __invoke(#[CurrentUser] User $user, Request $request, SitesReader $reader, DashboardSummaryReader $summaries, ServersAccess $servers): Response
    {
        abort_unless(Capability::ViewInstance->allows($user), 403);
        $sort = $request->query('sort', 'status');
        abort_unless(is_string($sort) && in_array(ltrim($sort, '-'), SitesReader::Sorts, true), 400);
        $index = null;
        $readIndex = static function () use ($reader, $user, &$index): array {
            return $index ??= $reader->index($user);
        };
        $page = null;
        /** @return LengthAwarePaginator<int, Site> */
        $read = static function () use ($reader, $user, $sort, &$page): LengthAwarePaginator {
            return $page ??= $reader->attentionPage($user, $sort);
        };
        $showsServers = InstanceFeature::Servers->enabled() && $servers->allows($user);

        return Inertia::render('status', new StatusPageData(
            sites: Lazy::closure(static fn (): array => $reader->listRows($read()->getCollection())),
            sites_history: Lazy::closure(static fn (): array => $reader->history($read()->getCollection())),
            sites_pagination: Lazy::closure(static fn (): PaginationData => PaginationData::fromPaginator($read())),
            sort: $sort,
            clients: Lazy::closure(static fn (): array => $reader->clients($user)),
            tiles: Lazy::closure(static fn (): DashboardTilesData => $summaries->read($user, siteStates: $readIndex()['states'])[0]),
            attention_total: Lazy::closure(static fn (): int => $readIndex()['summary']->attention),
            servers: Lazy::closure(static function () use ($showsServers, $user): ?StatusServersData {
                if (! $showsServers) {
                    return null;
                }
                $issues = app(ServerIssues::class);

                return new StatusServersData($issues->serverCount(), $issues->awaitingCount(), $issues->open(app()->getLocale(), User::viewerTimezone($user)));
            }),
            system: Lazy::closure(static fn (): ?array => Capability::Manage->allows($user)
                ? array_values(array_filter(SystemIssueData::open(), static fn (SystemIssueData $issue): bool => ! $issue->kind->quiet())) : null),
            can_create: Lazy::closure(static fn (): bool => Capability::Manage->allows($user)),
        ));
    }
}
