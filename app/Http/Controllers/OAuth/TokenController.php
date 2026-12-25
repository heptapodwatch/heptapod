<?php

declare(strict_types=1);

namespace Heptapod\Http\Controllers\OAuth;

use Heptapod\Actions\IssueOAuthTokens;
use Heptapod\Http\Controllers\Controller;
use Heptapod\Mcp\OAuth\OAuthKeys;
use Laravel\Passport\Bridge\ClientRepository;
use Laravel\Passport\Exceptions\OAuthServerException;
use Laravel\Passport\Http\Controllers\AccessTokenController;
use League\OAuth2\Server\Exception\OAuthServerException as LeagueException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\HttpFoundation\Response;

final class TokenController extends Controller
{
    public function __invoke(ServerRequestInterface $psrRequest, ResponseInterface $psrResponse, OAuthKeys $keys, IssueOAuthTokens $issue): Response
    {
        // Building Passport's server makes the keys, which a stranger's request must not do.
        if (! $keys->exist()) {
            throw new OAuthServerException($this->refusal($psrRequest));
        }

        return $issue(static fn (): Response => app(AccessTokenController::class)->issueToken($psrRequest, $psrResponse));
    }

    /** What Passport answers when no code or refresh token can be valid. */
    private function refusal(ServerRequestInterface $psrRequest): LeagueException
    {
        $parameters = (array) $psrRequest->getParsedBody();
        $clientId = $parameters['client_id'] ?? null;

        return match (true) {
            ! in_array($parameters['grant_type'] ?? null, ['authorization_code', 'refresh_token'], true) => LeagueException::unsupportedGrantType(),
            ! is_string($clientId) || app(ClientRepository::class)->getClientEntity($clientId) === null => LeagueException::invalidClient($psrRequest),
            default => LeagueException::invalidGrant(),
        };
    }
}
