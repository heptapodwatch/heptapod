<?php

declare(strict_types=1);

namespace Heptapod\Http\Controllers\Notifications;

use Heptapod\Http\Controllers\Controller;
use Heptapod\Models\User;
use Heptapod\Queries\NotificationSettingsReader;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;

/** RecipientSettings for the team as JSON (design §7.1): Owners and Admins; the page is Settings › Alerts. */
final class TeamNotificationSettingsController extends Controller
{
    public function show(#[CurrentUser] User $user, NotificationSettingsReader $reader): JsonResponse
    {
        return response()->json($reader->team($user));
    }
}
