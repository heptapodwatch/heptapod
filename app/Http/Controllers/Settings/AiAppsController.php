<?php

declare(strict_types=1);

namespace Heptapod\Http\Controllers\Settings;

use Heptapod\Actions\EndAiConnection;
use Heptapod\Actions\SetAiConnectionsAllowed;
use Heptapod\Contracts\PaginationData;
use Heptapod\Data\Ui\AiAppsPageData;
use Heptapod\Enums\Capability;
use Heptapod\Http\Controllers\Controller;
use Heptapod\Mcp\AiConnections;
use Heptapod\Models\User;
use Heptapod\Queries\AiConnectionsReader;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;

/** Settings → AI apps: how to connect one, whose are connected and, for Owners, whether any may. */
final class AiAppsController extends Controller
{
    public function edit(#[CurrentUser] User $user, Request $request, AiConnectionsReader $reader): Response
    {
        $everyone = $request->query('show') === 'everyone' && Capability::ManageInstance->allows($user);
        $connections = $reader->read($everyone ? null : $user);
        $enabled = AiConnections::enabled();

        return Inertia::render('settings/ai-apps', new AiAppsPageData(
            enabled: $enabled,
            mcp_url: $enabled ? url('/api/mcp') : null,
            everyone: $everyone,
            connections: array_values($connections->items()),
            connections_pagination: PaginationData::fromPaginator($connections),
        ));
    }

    public function update(Request $request, SetAiConnectionsAllowed $allow): RedirectResponse
    {
        /** @var array{ai_connections: bool} $data */
        $data = Validator::make($request->all(), ['ai_connections' => ['required', 'boolean:strict']])->validate();
        $allow($data['ai_connections']);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('ai_apps.saved')]);

        return to_route('settings.ai-apps.edit', $request->query('show') === 'everyone' ? ['show' => 'everyone'] : []);
    }

    public function destroy(#[CurrentUser] User $user, int $connection, EndAiConnection $end): JsonResponse
    {
        $end($user, $connection);

        return response()->json(null, 204);
    }
}
