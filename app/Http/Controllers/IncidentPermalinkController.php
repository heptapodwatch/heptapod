<?php

declare(strict_types=1);

namespace Heptapod\Http\Controllers;

use Heptapod\Models\User;
use Heptapod\Queries\IncidentsReader;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;

/** GET /incidents/{id}, the permalink of mails, webhooks and search: the incident lives in its check page. */
final class IncidentPermalinkController extends Controller
{
    public function __invoke(#[CurrentUser] User $user, int $incident, IncidentsReader $reader): RedirectResponse
    {
        // The check page shows sites of archived clients, so their incidents' links keep working.
        $row = $reader->scoped($user, includeArchived: true)->without(['site', 'check'])->whereKey($incident)->firstOrFail();

        return redirect()->route('sites.checks.show', ['site' => $row->site_id, 'check' => $row->check_id, 'incident' => $row->id]);
    }
}
