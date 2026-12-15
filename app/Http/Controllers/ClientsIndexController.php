<?php

declare(strict_types=1);

namespace Heptapod\Http\Controllers;

use Heptapod\Contracts\FilterKind;
use Heptapod\Contracts\ListFilters;
use Heptapod\Contracts\PaginationData;
use Heptapod\Data\Ui\ClientsIndexPageData;
use Heptapod\Enums\Capability;
use Heptapod\Enums\SiteStatus;
use Heptapod\Models\User;
use Heptapod\Queries\ClientsReader;
use Heptapod\Queries\SiteSearch;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\LaravelData\Lazy;
use Spatie\QueryBuilder\AllowedFilter;

final class ClientsIndexController extends Controller
{
    public function __invoke(#[CurrentUser] User $user, Request $request, ClientsReader $reader): Response
    {
        abort_unless(Capability::ViewInstance->allows($user), 403);
        $filters = ListFilters::read($request, [
            'search' => ['kind' => FilterKind::Search, 'label' => 'Search clients', 'rules' => ['nullable', 'string', 'max:255'],
                'matches' => SiteSearch::whereClient(...)],
            'state' => ['kind' => FilterKind::Segmented, 'label' => 'Client state', 'default' => 'all',
                'options' => ['attention' => 'Needs attention', 'all' => 'All clients', 'archived' => null],
                'predicate' => static fn (string $key): AllowedFilter => AllowedFilter::callback($key, static function (Builder $query, mixed $value): void {
                    if ($value === 'archived') {
                        $query->getQuery()->whereNotNull('clients.archived_at');
                    } elseif ($value === 'attention') {
                        $query->getQuery()->where('attention.attention_rank', '<=', SiteStatus::quietRank() - 1);
                    } elseif ($value === 'all') {
                        $query->getQuery()->whereNull('clients.archived_at');
                    } else {
                        throw new \LogicException('Client state filter must be validated.');
                    }
                })],
        ], ['page' => ['sometimes', 'integer', 'min:1'], 'sort' => ['sometimes', 'string', Rule::in([...ClientsReader::Sorts, ...array_map(static fn (string $key): string => '-'.$key, ClientsReader::Sorts)])]], nested: 'filter');
        $requestedSort = $filters->parameter('sort');
        $sort = is_string($requestedSort) ? $requestedSort : 'status';

        $page = null;
        $read = static function () use ($reader, $user, $filters, $sort, &$page): array {
            return $page ??= $reader->index($user, $filters, $sort);
        };

        return Inertia::render('clients/index', new ClientsIndexPageData(
            clients: Lazy::closure(static fn (): array => $read()['clients']),
            clients_pagination: Lazy::closure(static fn (): PaginationData => $read()['pagination']),
            // The filters the list was read with: a search that matched nothing lists its similar matches.
            filters: Lazy::closure(static fn (): array => $read()['filters']->data()),
            sort: $sort,
            can_manage: Capability::Manage->allows($user),
        ));
    }
}
