<?php

declare(strict_types=1);

namespace Heptapod\Http\Controllers\Notifications;

use Heptapod\Http\Controllers\Controller;
use Heptapod\Models\User;
use Heptapod\Queries\NotificationSettingsReader;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;

/** RecipientSettings for the signed-in user as JSON (design §7.1); the page is Settings › Alerts. */
final class OwnNotificationSettingsController extends Controller
{
    public function show(#[CurrentUser] User $user, NotificationSettingsReader $reader): JsonResponse
    {
        return response()->json($reader->user($user));
    }
}
