<?php

declare(strict_types=1);

namespace Heptapod\Http\Controllers\Settings;

use Heptapod\Actions\RotateCanaryMailSecret;
use Heptapod\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/** Settings → General → Mail canary: a new relay secret, in this response only, never in the session. */
final class CanaryMailSecretController extends Controller
{
    public function __invoke(RotateCanaryMailSecret $rotate): JsonResponse
    {
        return response()->json(['secret' => $rotate()], 201)->header('Cache-Control', 'no-store');
    }
}
