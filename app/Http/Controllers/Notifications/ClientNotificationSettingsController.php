<?php

declare(strict_types=1);

namespace Heptapod\Http\Controllers\Notifications;

use Heptapod\Data\Ui\ClientData;
use Heptapod\Data\Ui\ClientNotificationsPageData;
use Heptapod\Data\Ui\NotificationSettingsPageData;
use Heptapod\Http\Controllers\Controller;
use Heptapod\Models\Client;
use Heptapod\Models\User;
use Heptapod\Policies\NotificationDestinationPolicy;
use Heptapod\Queries\NotificationSettingsReader;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Inertia\Inertia;
use Inertia\Response;

/** RecipientSettings for one client (design §7.1): ClientPolicy::update. */
final class ClientNotificationSettingsController extends Controller
{
    public function edit(#[CurrentUser] User $user, Client $client, NotificationSettingsReader $reader, NotificationDestinationPolicy $policy): Response
    {
        return Inertia::render('clients/notifications', new ClientNotificationsPageData(
            settings: $this->data($user, $client, $reader, $policy),
            client: ClientData::fromClient($client),
        ));
    }

    public function show(#[CurrentUser] User $user, Client $client, NotificationSettingsReader $reader, NotificationDestinationPolicy $policy): JsonResponse
    {
        return response()->json($this->data($user, $client, $reader, $policy));
    }

    private function data(User $user, Client $client, NotificationSettingsReader $reader, NotificationDestinationPolicy $policy): NotificationSettingsPageData
    {
        $policy->manageClient($user, $client->id)->authorize();
        // "No client" has no customer to notify; its sites alert through the team's and members' channels.
        abort_if($client->is_internal, 404);

        return $reader->client($user, $client);
    }
}
