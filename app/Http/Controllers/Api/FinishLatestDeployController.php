<?php

declare(strict_types=1);

namespace Heptapod\Http\Controllers\Api;

use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Heptapod\Actions\AuthorizeSiteWrite;
use Heptapod\Actions\FinishDeploy;
use Heptapod\Http\Controllers\Controller;
use Heptapod\Http\DeployApi;
use Heptapod\Models\Deploy;
use Heptapod\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** For scripts that do not keep the deploy ID: finishes the site's newest deploy. */
#[Group('Deploys')]
final class FinishLatestDeployController extends Controller
{
    #[QueryParameter('site', required: true, type: 'string')]
    public function __invoke(#[CurrentUser] User $user, Request $request, DeployApi $api, FinishDeploy $finish, AuthorizeSiteWrite $authorize): JsonResponse
    {
        // Read by hand: a validated POST field would document `site` as a request body.
        $query = $request->query('site');
        if (! is_string($query) || $query === '' || mb_strlen($query) > 255) {
            throw ValidationException::withMessages(['site' => __('validation.required', ['attribute' => 'site'])]);
        }
        $site = $api->site($user, $query);
        Gate::authorize('update', $site);
        $status = DeployApi::finishStatus($request);
        $latest = Deploy::query()->where('site_id', $site->id);
        $latest->getQuery()->orderByDesc('started_at')->orderByDesc('id');
        $deploy = $latest->firstOrFail();

        return $authorize($user, 'update', static fn (): JsonResponse => response()->json(DeployApi::body($finish($deploy, $status))), $site);
    }
}
