<?php

declare(strict_types=1);

namespace Heptapod\Http\Controllers\Api;

use Dedoc\Scramble\Attributes\Group;
use Heptapod\Actions\AuthorizeSiteWrite;
use Heptapod\Actions\FinishDeploy;
use Heptapod\Http\Controllers\Controller;
use Heptapod\Http\DeployApi;
use Heptapod\Models\Deploy;
use Heptapod\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

#[Group('Deploys')]
final class FinishDeployController extends Controller
{
    public function __invoke(#[CurrentUser] User $user, Deploy $deploy, FinishDeploy $finish, AuthorizeSiteWrite $authorize): JsonResponse
    {
        $site = $deploy->site ?? abort(404);
        Gate::authorize('update', $site);

        return $authorize($user, 'update', static fn (): JsonResponse => response()->json(DeployApi::body($finish($deploy))), $site);
    }
}
