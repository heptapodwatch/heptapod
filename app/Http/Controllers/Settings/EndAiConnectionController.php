<?php

declare(strict_types=1);

namespace Heptapod\Http\Controllers\Settings;

use Heptapod\Actions\EndAiConnection;
use Heptapod\Http\Controllers\Controller;
use Heptapod\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;

final class EndAiConnectionController extends Controller
{
    public function __invoke(#[CurrentUser] User $actor, int $connection, EndAiConnection $end): JsonResponse
    {
        $end($actor, $connection);

        return response()->json(null, 204);
    }
}
