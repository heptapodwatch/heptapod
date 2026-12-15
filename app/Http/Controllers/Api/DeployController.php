<?php

declare(strict_types=1);

namespace Heptapod\Http\Controllers\Api;

use Dedoc\Scramble\Attributes\Group;
use Heptapod\Actions\AuthorizeSiteWrite;
use Heptapod\Actions\StartDeploy;
use Heptapod\Contracts\Http\PaginatedCollection;
use Heptapod\Contracts\Http\PaginationRequest;
use Heptapod\Http\Controllers\Controller;
use Heptapod\Http\DeployApi;
use Heptapod\Models\Deploy;
use Heptapod\Models\User;
use Heptapod\Support\Api\Idempotency;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Deploys of a site (InstanceFeature::Deploys, gated before routing): list and start. */
#[Group('Deploys')]
final class DeployController extends Controller
{
    public function index(#[CurrentUser] User $user, PaginationRequest $request, DeployApi $api): JsonResponse
    {
        /** @var array{site: string} $query */
        $query = Validator::make($request->query(), ['site' => ['required', 'string', 'max:255']])->validate();
        $deploys = Deploy::query()->where('site_id', $api->site($user, $query['site'])->id);
        $deploys->getQuery()->orderByDesc('started_at')->orderByDesc('id');
        $page = $request->paginate($deploys);
        $page->setCollection(collect(array_map(DeployApi::body(...), $page->items())));

        return PaginatedCollection::ofBodies($page);
    }

    public function store(#[CurrentUser] User $user, Request $request, DeployApi $api, StartDeploy $start, Idempotency $idempotency, AuthorizeSiteWrite $authorize): JsonResponse
    {
        /** @var array{site: int|string, ref?: string|null, version?: string|null, message?: string|null, grace_minutes?: int|null, expects_finish?: bool} $data */
        $data = Validator::make($request->all(), [
            'site' => ['required', 'max:255', static function (string $attribute, mixed $value, \Closure $fail): void {
                if (! is_string($value) && ! is_int($value)) {
                    $fail(__('validation.string', ['attribute' => $attribute]));
                }
            }],
            'ref' => ['sometimes', 'nullable', 'string', 'max:255'], 'version' => ['sometimes', 'nullable', 'string', 'max:255'],
            'message' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'grace_minutes' => ['sometimes', 'nullable', 'integer', 'between:0,'.StartDeploy::MaxGraceMinutes],
            'expects_finish' => ['sometimes', 'boolean:strict'],
        ])->validate();
        $site = $api->site($user, (string) $data['site']);
        Gate::authorize('update', $site);
        $ref = $data['ref'] ?? null;
        $version = $data['version'] ?? null;
        if ($ref !== null && $version !== null && $ref !== $version) {
            throw ValidationException::withMessages(['version' => __('api.conflicting_aliases')]);
        }
        $effective = ['ref' => $ref ?? $version, 'message' => $data['message'] ?? null, 'grace_minutes' => $data['grace_minutes'] ?? null,
            'expects_finish' => $data['expects_finish'] ?? false];
        $tokenId = $user->currentAccessToken()->id;

        return $authorize($user, 'update', static fn (): JsonResponse => $idempotency->run($request, 'deploys.start', 'site:'.$site->id, $effective,
            static fn (): JsonResponse => response()->json(DeployApi::body($start($site, $effective['ref'], $effective['message'], $effective['grace_minutes'], $tokenId, $effective['expects_finish'])), 201)), $site);
    }
}
