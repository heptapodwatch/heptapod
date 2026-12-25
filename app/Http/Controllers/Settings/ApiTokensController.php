<?php

declare(strict_types=1);

namespace Heptapod\Http\Controllers\Settings;

use Carbon\CarbonImmutable;
use Heptapod\Actions\CreateApiToken;
use Heptapod\Actions\ResolveClientAvatar;
use Heptapod\Actions\RevokeApiToken;
use Heptapod\Data\Ui\ApiTokenSettingsData;
use Heptapod\Data\Ui\ApiTokensPageData;
use Heptapod\Enums\Capability;
use Heptapod\Http\Controllers\Controller;
use Heptapod\Models\Client;
use Heptapod\Models\User;
use Heptapod\Policies\SitePolicy;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Sanctum\PersonalAccessToken;

final class ApiTokensController extends Controller
{
    public function edit(#[CurrentUser] User $user, CreateApiToken $create, SitePolicy $policy): Response
    {
        return Inertia::render('settings/api-tokens', new ApiTokensPageData(
            tokensPage: $this->data($user, $create, $policy),
        ));
    }

    public function index(#[CurrentUser] User $user, CreateApiToken $create, SitePolicy $policy): JsonResponse
    {
        return response()->json($this->data($user, $create, $policy));
    }

    /**
     * The tokens a person issued. One that an AI app's connection owns is not theirs to see or revoke here: a connection
     * ends in Settings → AI apps (EndAiConnection).
     *
     * @return Builder<PersonalAccessToken>
     */
    private function tokens(User $user): Builder
    {
        $tokens = $user->tokens()->getQuery();
        $tokens->getQuery()->whereNotExists(static fn (QueryBuilder $connection): QueryBuilder => $connection->selectRaw('1')->from('oauth_connections')
            ->whereColumn('oauth_connections.personal_access_token_id', 'personal_access_tokens.id'));

        return $tokens;
    }

    private function data(User $user, CreateApiToken $create, SitePolicy $policy): ApiTokenSettingsData
    {
        // Do not apply the topbar preference: token reach is constrained separately, including empty clients.
        // ClientPolicy denies client reads without a team role; self-token management has no such role gate.
        $tokenRows = $this->tokens($user)->get();
        $teamRole = Capability::ViewInstance->allows($user);
        // Only the clients the tokens are limited to are read, for their rows; the form's picker searches the others.
        $tokenClients = $teamRole ? $policy->visibleClients($user, includeArchived: true)->with(Client::AvatarRelations) : null;
        $tokenClients?->getQuery()->whereIntegerInRaw('clients.id', $tokenRows->pluck('client_id')->filter()->unique()->values()->all());
        /** @var Collection<int, Client> $clients */
        $clients = $tokenClients?->get()->sortBy('name')->values() ?? new Collection;
        $hasClients = $teamRole && $policy->visibleClients($user, includeArchived: true)->getQuery()->exists();
        /** @var array<int, string> $names */
        $names = $clients->mapWithKeys(static fn (Client $client): array => [$client->id => $client->displayName()])->all();
        $tokens = $tokenRows->sortBy('id')->map(static function (PersonalAccessToken $token) use ($names): array {
            /** @var int|null $clientId */
            $clientId = $token->getAttribute('client_id');
            /** @var list<string> $abilities */
            $abilities = $token->abilities;

            return ['id' => $token->id, 'name' => $token->name, 'abilities' => $abilities,
                'client_id' => $clientId, 'client_name' => $clientId === null ? null : ($names[$clientId] ?? null),
                'created_at' => $token->created_at?->toIso8601String(),
                'last_used_at' => $token->last_used_at?->toIso8601String(), 'expires_at' => $token->expires_at?->toIso8601String()];
        })->all();

        return new ApiTokenSettingsData(array_values($tokens), $create->allowedAbilities($user), $create->allowedAbilities($user, limitedToClient: true), $create->presets($user), $create->startingPoints($user),
            array_values($clients->map(static fn (Client $client): array => ['id' => $client->id, 'name' => $client->displayName(), 'short_name' => $client->short_name, 'accent_color' => $client->accent_color, 'avatar' => app(ResolveClientAvatar::class)($client), 'is_internal' => $client->is_internal])->all()), $hasClients, $user->resolvedTimezone());
    }

    public function store(#[CurrentUser] User $user, Request $request, CreateApiToken $create): JsonResponse
    {
        $presets = $create->presets($user);
        /** @var array{name: string, abilities?: list<string>, preset?: string, client_id?: int|null, expires_at?: string|null, expires_in_days?: int|null} $data */
        $data = Validator::make($request->all(), ['name' => ['required', 'string', 'max:255'],
            'abilities' => ['required_without:preset', 'prohibits:preset', 'array', 'min:1'], 'abilities.*' => ['required', 'string'],
            'preset' => ['required_without:abilities', Rule::in(array_keys($presets))],
            'client_id' => ['nullable', 'integer', 'exists:clients,id'], 'expires_at' => ['nullable', 'date', 'after:now'],
            // The form's 30-day choice: counted from server time, never from the browser clock.
            'expires_in_days' => ['nullable', 'integer', Rule::in([30]), 'prohibits:expires_at']])->validate();
        $abilities = $data['abilities'] ?? $presets[$data['preset'] ?? ''] ?? throw new \LogicException('Token abilities are required.');
        $plainTextToken = $create($user, $data['name'], $abilities, $data['client_id'] ?? null,
            isset($data['expires_at']) ? CarbonImmutable::parse($data['expires_at']) : null, $data['expires_in_days'] ?? null);
        $expiresAt = PersonalAccessToken::findToken($plainTextToken)?->expires_at;

        return response()->json(['token' => $plainTextToken, 'expires_at' => $expiresAt?->toIso8601String()], 201)->header('Cache-Control', 'no-store');
    }

    public function destroy(#[CurrentUser] User $user, int $token, RevokeApiToken $revoke): JsonResponse
    {
        $this->tokens($user)->findOrFail($token);
        $revoke($user, $token);

        return response()->json(null, 204);
    }
}
