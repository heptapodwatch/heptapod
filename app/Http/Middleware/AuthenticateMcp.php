<?php

declare(strict_types=1);

namespace Heptapod\Http\Middleware;

use Closure;
use Heptapod\Models\OAuthConnection;
use Heptapod\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\ResourceServer;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs in an MCP request with an API token or an app's OAuth access token. The OAuth token acts as the API token its
 * connection owns, so roles, client limits, cursors and budgets apply as on the API.
 */
final readonly class AuthenticateMcp
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $bearer = $request->bearerToken() ?? throw new AuthenticationException;
        // A JWT has two dots; an API token is "id|secret" or, without an ID, a plain string.
        if (substr_count($bearer, '.') === 2) {
            Auth::guard('sanctum')->setUser($this->connectionUser($request));
        } elseif (! Auth::guard('sanctum')->check()) {
            throw new AuthenticationException;
        }
        Auth::shouldUse('sanctum');

        return $next($request);
    }

    private function connectionUser(Request $request): User
    {
        try {
            $accessTokenId = app(ResourceServer::class)->validateAuthenticatedRequest(new PsrHttpFactory()->createRequest($request))->getAttribute('oauth_access_token_id');
        } catch (OAuthServerException) {
            // An expired or ended login is the app's cue to renew or to ask for consent again.
            throw new AuthenticationException;
        }
        $connections = OAuthConnection::query()->with('token');
        $connections->getQuery()->join('oauth_access_tokens', 'oauth_access_tokens.oauth_connection_id', '=', 'oauth_connections.id')
            ->where('oauth_access_tokens.id', $accessTokenId)->where('oauth_access_tokens.expires_at', '>', now())->select('oauth_connections.*');
        $connection = $connections->first();
        $token = $connection?->token;
        $user = $connection === null ? null : User::query()->find($connection->user_id);
        if (! $token instanceof PersonalAccessToken || ! $user instanceof User || $this->tooOld($token)) {
            throw new AuthenticationException;
        }
        $token->forceFill(['last_used_at' => now()])->save();

        return $user->withAccessToken($token);
    }

    /** The operator's maximum API token age (SANCTUM_EXPIRATION) holds for a connection's token too. */
    private function tooOld(PersonalAccessToken $token): bool
    {
        $minutes = config('sanctum.expiration');

        return is_numeric($minutes) && (int) $minutes > 0 && ($token->created_at?->addMinutes((int) $minutes)->isPast() ?? true);
    }
}
