<?php

declare(strict_types=1);

namespace Heptapod\Actions;

use Carbon\CarbonImmutable;
use Closure;
use Heptapod\Events\Notifications\NotificationLocks;
use Heptapod\Models\OAuthClient;
use Heptapod\Models\OAuthConnection;
use Heptapod\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * The user's consent: gives the app its own API token and, in the same transaction, issues the code. A connection the
 * app already has is replaced, so its old access, codes and tokens end here.
 */
final readonly class ConnectOAuthApp
{
    public function __construct(private CreateApiToken $create, private RevokeApiToken $revoke) {}

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $issueCode
     * @return TResult
     */
    public function __invoke(User $user, OAuthClient $client, bool $write, ?int $clientId, Closure $issueCode): mixed
    {
        return DB::transaction(function () use ($user, $client, $write, $clientId, $issueCode): mixed {
            NotificationLocks::accessExclusive();
            $connections = OAuthConnection::query();
            $connections->getQuery()->where('user_id', $user->id)->where('oauth_client_id', $client->id);
            $previous = $connections->first();
            if ($previous instanceof OAuthConnection) {
                ($this->revoke)($user, $previous->personal_access_token_id);
            }
            // Named one by one, never more than the user may do: an ability a later release adds needs a new consent.
            $allowed = $this->create->allowedAbilities($user, $clientId !== null);
            $abilities = $write ? $allowed : CreateApiToken::readAbilities($allowed);
            // The plain text ends here: only the app's OAuth tokens may act as this API token.
            $token = PersonalAccessToken::findToken(($this->create)($user, $client->displayName(), $abilities, $clientId)) ?? throw new \LogicException('The created API token is missing.');
            OAuthConnection::query()->create(['user_id' => $user->id, 'oauth_client_id' => $client->id, 'personal_access_token_id' => $token->id]);
            $client->forceFill(['connected_at' => CarbonImmutable::now('UTC')])->save();

            return $issueCode();
        });
    }
}
