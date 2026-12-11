<?php

declare(strict_types=1);

namespace Heptapod\Http\Controllers;

use Heptapod\Models\User;
use Heptapod\Queries\IncidentsReader;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** GET /incidents/{id}, the permalink of mails, webhooks and search: the incident lives in its check page. */
final class IncidentPermalinkController extends Controller
{
    /** The state the old incident page kept in its URL (an expanded notification group, Other notifications paging); its check page reads the same keys. */
    private const array BookmarkedState = ['notification_group', 'notification_before', 'notification_before_id', 'incident_notifications_page', 'incident_notifications_per_page'];

    public function __invoke(#[CurrentUser] User $user, Request $request, int $incident, IncidentsReader $reader): RedirectResponse
    {
        // The check page shows sites of archived clients, so their incidents' links keep working.
        $row = $reader->scoped($user, includeArchived: true)->without(['site', 'check'])->whereKey($incident)->firstOrFail();
        // Plain values only; the check page validates them. The resolved incident wins over any `incident` in the query.
        $state = array_filter($request->query->all(), static fn (mixed $value, string|int $key): bool => is_string($value) && in_array($key, self::BookmarkedState, true), ARRAY_FILTER_USE_BOTH);

        return redirect()->route('sites.checks.show', ['site' => $row->site_id, 'check' => $row->check_id, ...$state, 'incident' => $row->id]);
    }
}
