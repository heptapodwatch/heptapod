<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Actions\CreateApiToken;
use Heptapod\Contracts\Mcp\ApiTool;
use Heptapod\Models\User;
use Illuminate\Support\Arr;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Description('Shows the Heptapod account behind this connection, the instance, whether it may only read, and the one client it is limited to, if any.')]
#[Name('whoami')]
final class WhoAmI extends ApiTool
{
    protected function route(array $arguments = []): string
    {
        return 'getMe';
    }

    #[\Override]
    protected function present(array $body, array $arguments): array
    {
        $user = request()->user();
        if (! $user instanceof User) {
            throw new \LogicException('A tool runs for a signed-in account.');
        }
        /** @var list<string> $abilities */
        $abilities = $user->currentAccessToken()->abilities;

        return ['account' => Arr::only($body, ['name', 'email']), 'instance' => Arr::only((array) Arr::get($body, 'teams.0', []), ['name', 'timezone']),
            'access' => CreateApiToken::readAbilities($abilities) === $abilities ? 'read_only' : 'read_and_write', 'limited_to_client_id' => $user->tokenClientConstraint()];
    }
}
