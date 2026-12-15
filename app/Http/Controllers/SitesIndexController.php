<?php

declare(strict_types=1);

namespace Heptapod\Http\Controllers;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\FilterKind;
use Heptapod\Contracts\FilterSlot;
use Heptapod\Contracts\ListFilters;
use Heptapod\Contracts\PaginationData;
use Heptapod\Data\Ui\DashboardTilesData;
use Heptapod\Data\Ui\SiteListSummaryData;
use Heptapod\Data\Ui\SitesIndexPageData;
use Heptapod\Enums\Capability;
use Heptapod\Enums\SiteStatus;
use Heptapod\Models\Site;
use Heptapod\Models\User;
use Heptapod\Queries\DashboardSummaryReader;
use Heptapod\Queries\DeployReader;
use Heptapod\Queries\SiteSearch;
use Heptapod\Queries\SitesReader;
use Heptapod\Queries\TagsReader;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\LaravelData\Lazy;
use Spatie\QueryBuilder\AllowedFilter;

final class SitesIndexController extends Controller
{
    public function __invoke(#[CurrentUser] User $user, Request $request, SitesReader $reader, DashboardSummaryReader $summaries, TagsReader $tags, DeployReader $deploys): Response
    {
        abort_unless(Capability::ViewInstance->allows($user), 403);
        $filters = ListFilters::read($request, [
            'search' => ['matches' => SiteSearch::where(...),
                'kind' => FilterKind::Search, 'label' => 'Search sites', 'rules' => ['nullable', 'string', 'max:255']],
            'client_id' => ['predicate' => AllowedFilter::exact(...),
                'kind' => FilterKind::Combobox, 'label' => 'Client', 'empty_label' => 'All clients', 'source' => 'clients', 'rules' => ['nullable', 'integer', 'min:1']],
            'state' => ['predicate' => AllowedFilter::exact(...),
                'kind' => FilterKind::Select, 'label' => 'Status', 'empty_label' => 'All statuses', 'rules' => ['nullable'], 'enum' => SiteStatus::class,
                'options' => ['ok' => 'OK', 'warning' => 'Warning', 'down' => 'Down', 'paused' => 'Paused', 'pending' => 'Pending', 'disabled' => 'Off', 'unavailable' => 'Unavailable', 'maintenance' => 'Maintenance', 'failed' => 'Failed', 'check-error' => 'Check error']],
            'check' => ['predicate' => static fn (string $key): AllowedFilter => AllowedFilter::callback($key, static function (Builder $query, mixed $value): void {
                if (! is_string($value)) {
                    throw new \LogicException('Check filter must be validated as a string.');
                }
                $query->whereHas('checks', static function (Builder $checks) use ($value): void {
                    $checks->where('type', $value)->where('enabled', true);
                });
            }),
                'kind' => FilterKind::Select, 'label' => 'Check', 'empty_label' => 'All checks', 'slot' => FilterSlot::Menu, 'rules' => ['nullable'], 'enum' => CheckKey::class, 'options' => ListFilters::checkOptions()],
            'tag' => ['predicate' => static fn (string $key): AllowedFilter => AllowedFilter::callback($key, static function (Builder $query, mixed $value): void {
                if (! is_string($value)) {
                    throw new \LogicException('Tag filter must be validated as a string.');
                }
                $query->whereHas('tags', static function (Builder $tags) use ($value): void {
                    $tags->getQuery()->where('name->en', $value);
                });
            }),
                'kind' => FilterKind::Combobox, 'label' => 'Tag', 'empty_label' => 'All tags', 'slot' => FilterSlot::Menu, 'source' => 'tags', 'prefix' => 'tag:', 'rules' => ['nullable', 'string', 'max:255']],
            'advisory' => ['predicate' => static fn (string $key): AllowedFilter => AllowedFilter::callback($key, static function (Builder $query, mixed $value) use ($reader): void {
                $reader->advisoryFilter($query, advisoryId: is_string($value) ? $value : throw new \LogicException('Advisory filter must be validated as a string.'));
            })->delimiter(''),
                'kind' => FilterKind::Combobox, 'label' => 'Security advisories', 'empty_label' => 'All advisories', 'slot' => FilterSlot::Menu, 'source' => 'advisories', 'group' => 'advisories', 'prefix' => 'advisory:', 'rules' => ['nullable', 'string', 'max:2048']],
            'package' => ['predicate' => static fn (string $key): AllowedFilter => AllowedFilter::callback($key, static function (Builder $query, mixed $value) use ($reader): void {
                $reader->advisoryFilter($query, package: is_string($value) ? $value : throw new \LogicException('Package filter must be validated as a string.'));
            })->delimiter(''),
                'kind' => FilterKind::Combobox, 'label' => 'Security advisories', 'slot' => FilterSlot::Menu, 'group' => 'advisories', 'prefix' => 'package:', 'rules' => ['nullable', 'string', 'max:255']],
            'advisories' => ['predicate' => static fn (string $key): AllowedFilter => AllowedFilter::callback($key, static function (Builder $query, mixed $value) use ($reader): void {
                if (filter_var($value, FILTER_VALIDATE_BOOLEAN)) {
                    $reader->advisoryFilter($query);
                }
            }),
                'kind' => FilterKind::Combobox, 'label' => 'Security advisories', 'slot' => FilterSlot::Menu, 'group' => 'advisories', 'prefix' => 'any:', 'rules' => ['boolean']],
            'attention' => ['predicate' => static fn (string $key): AllowedFilter => AllowedFilter::callback($key, static function (Builder $query, mixed $value): void {
                if (filter_var($value, FILTER_VALIDATE_BOOLEAN)) {
                    $query->getQuery()->whereIn('state', SiteStatus::attention());
                }
            }),
                'kind' => FilterKind::Chip, 'label' => 'Needs attention', 'rules' => ['boolean']],
        ], ['sort' => ['sometimes', 'string', 'max:100'], 'page' => ['sometimes', 'integer', 'min:1']], nested: 'filter');

        $partial = $request->header('X-Inertia-Partial-Component') === 'sites/index';
        $only = explode(',', (string) $request->header('X-Inertia-Partial-Data'));
        $asked = static fn (string $prop): bool => ! $partial || in_array($prop, $only, true);
        // Tiles reuse the summary's state counts only when both are asked (a full visit, a live reload); a prop asked alone
        // reads only what it needs. A request that names its props otherwise (except) still gets each prop, uncombined.
        $indexShared = $asked('tiles') && $asked('summary');
        $index = null;
        $readIndex = static function () use ($reader, $user, &$index): array {
            return $index ??= $reader->index($user);
        };
        $page = null;
        /** @return array{page: LengthAwarePaginator<int, Site>, filters: ListFilters} */
        $read = static function () use ($reader, $user, $filters, &$page): array {
            return $page ??= $reader->page($user, $filters);
        };
        $packages = null;
        $readPackages = static function () use ($reader, $user, &$packages): array {
            return $packages ??= $reader->advisoryPackages($user);
        };

        return Inertia::render('sites/index', new SitesIndexPageData(
            sites: Lazy::closure(static fn (): array => $reader->listRows($read()['page']->getCollection())),
            sites_history: Lazy::closure(static fn (): array => $reader->history($read()['page']->getCollection())),
            sites_pagination: Lazy::closure(static fn (): PaginationData => PaginationData::fromPaginator($read()['page'])),
            // The filters the list was read with: a search that matched nothing lists its similar matches.
            filters: Lazy::closure(static fn (): array => $read()['filters']->data()),
            // The order the list was read with: a Deploys 30d order without its column falls back to the default.
            sort: Lazy::closure(static function () use ($read): string {
                $sort = $read()['filters']->parameter('sort');

                return is_string($sort) ? $sort : 'status';
            }),
            clients: Lazy::closure(static fn (): array => $reader->clients($user)),
            tags: Lazy::closure(static fn (): array => $tags->read($user)),
            summary: Lazy::closure(static fn (): SiteListSummaryData => $readIndex()['summary']),
            can_create: Lazy::closure(static fn (): bool => Capability::Manage->allows($user)),
            tiles: Lazy::closure(static fn (): DashboardTilesData => $summaries->read($user, siteStates: $indexShared ? $readIndex()['states'] : null)[0]),
            advisory_packages: Lazy::closure(static fn (): array => $readPackages()['packages']),
            more_advisory_packages: Lazy::closure(static fn (): bool => $readPackages()['more']),
            site_deploys: Lazy::closure(static function () use ($read, $deploys): array {
                $counts = $deploys->recentCounts(array_values($read()['page']->getCollection()->modelKeys()), CarbonImmutable::now('UTC'));

                return array_map(static fn (int $siteId, int $count): array => ['site_id' => $siteId, 'count' => $count], array_keys($counts), $counts);
            }),
        ));
    }
}
