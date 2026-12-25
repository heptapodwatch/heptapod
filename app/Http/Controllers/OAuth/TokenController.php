<?php

declare(strict_types=1);

namespace Heptapod\Http\Controllers\OAuth;

use Heptapod\Actions\IssueOAuthTokens;
use Heptapod\Http\Controllers\Controller;
use Laravel\Passport\Http\Controllers\AccessTokenController;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\HttpFoundation\Response;

final class TokenController extends Controller
{
    public function __invoke(ServerRequestInterface $psrRequest, ResponseInterface $psrResponse, AccessTokenController $passport, IssueOAuthTokens $issue): Response
    {
        return $issue(static fn (): Response => $passport->issueToken($psrRequest, $psrResponse));
    }
}
