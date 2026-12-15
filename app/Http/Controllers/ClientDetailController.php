<?php

declare(strict_types=1);

namespace Heptapod\Http\Controllers;

use Heptapod\Contracts\PaginationData;
use Heptapod\Data\Ui\ClientData;
use Heptapod\Data\Ui\ClientDetailPageData;
use Heptapod\Data\Ui\DashboardTilesData;
use Heptapod\Enums\Capability;
use Heptapod\Models\User;
use Heptapod\Queries\ClientsReader;
use Heptapod\Queries\SitesReader;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\LaravelData\Lazy;

final class ClientDetailController extends Controller
{
    public function __invoke(#[CurrentUser] User $user, Request $request, int $client, ClientsReader $reader): Response|RedirectResponse
    {
        // Every Sites list order is known here; sitePage() lists by status where this table has no such column.
        $sorts = [...SitesReader::Sorts, 'uptime', 'deploys'];
        /** @var array{sort?: string} $validated */
        $validated = Validator::make($request->all(), ['page' => ['sometimes', 'integer', 'min:1'],
            'sort' => ['sometimes', 'string', Rule::in([...$sorts, ...array_map(static fn (string $key): string => '-'.$key, $sorts)])]])->validate();
        $sort = $validated['sort'] ?? 'status';

        // Eager, so a missing or hidden client 404s first; the closure keeps nested partials (client.name) resolving the whole client.
        $clientData = $reader->client($user, $client);
        // The tabs of before the one client page (?tab=incidents, ?tab=messages) are sections of it now; "No client" has no Messages.
        $tab = $request->query('tab');
        if (is_string($tab) && in_array($tab, ['incidents', 'messages'], true)) {
            $query = $request->except('tab');

            return redirect()->to(route('clients.show', ['client' => $client, ...$query])
                .($tab === 'messages' && $clientData->is_internal ? '' : '#'.$tab), 301);
        }
        $sitePage = null;
        $getSites = static function () use ($reader, $user, $client, $sort, &$sitePage): array {
            return $sitePage ??= $reader->sitePage($user, $client, $sort);
        };

        return Inertia::render('clients/show', new ClientDetailPageData(
            client: Lazy::closure(static fn (): ClientData => $clientData),
            summary: Lazy::closure(static fn (): DashboardTilesData => $reader->summary($user, $client)),
            sites: Lazy::closure(static fn (): array => $getSites()['sites']),
            sites_pagination: Lazy::closure(static fn (): PaginationData => $getSites()['pagination']),
            // The order the sites were read with: one without a column here falls back to status.
            sort: Lazy::closure(static fn (): string => $getSites()['sort']),
            incidents: Lazy::closure(static fn (): array => $reader->incidents($user, $client)),
            can_manage: Lazy::closure(static fn (): bool => Capability::Manage->allows($user)),
        ));
    }
}
