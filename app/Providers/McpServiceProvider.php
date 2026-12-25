<?php

declare(strict_types=1);

namespace Heptapod\Providers;

use Carbon\CarbonInterval;
use Heptapod\Contracts\Mcp\ApiReads;
use Heptapod\Mcp\ApiRouteReads;
use Heptapod\Mcp\OAuth\AuthCodes;
use Heptapod\Mcp\OAuth\OAuthKeys;
use Heptapod\Mcp\OAuth\RefreshTokens;
use Heptapod\Models\OAuthAccessToken;
use Heptapod\Models\OAuthAuthCode;
use Heptapod\Models\OAuthClient;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Passport\Bridge\AuthCodeRepository;
use Laravel\Passport\Bridge\RefreshTokenRepository;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Laravel\Passport\PassportServiceProvider;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\CryptKey;

/**
 * OAuth for AI apps (InstanceFeature::Mcp, routes/ai.php). Replaces Passport's own provider (composer.json
 * dont-discover): only the authorization code and refresh token grants exist, there is no Passport guard, command or
 * cookie, and the keys come from the database (OAuthKeys), read only when a request needs the OAuth server.
 */
final class McpServiceProvider extends PassportServiceProvider
{
    #[\Override]
    public function register(): void
    {
        Passport::ignoreRoutes();
        parent::register();
        $this->app->bind(ApiReads::class, ApiRouteReads::class);
        $this->app->scoped(OAuthKeys::class);
        // Passport's singleton remembers every client it looked up, which an Octane worker would keep after a prune.
        $this->app->bind(ClientRepository::class);
        $this->app->bind(AuthCodeRepository::class, AuthCodes::class);
        $this->app->bind(RefreshTokenRepository::class, RefreshTokens::class);
    }

    #[\Override]
    public function boot(): void
    {
        Passport::useClientModel(OAuthClient::class);
        Passport::useAuthCodeModel(OAuthAuthCode::class);
        Passport::useTokenModel(OAuthAccessToken::class);
        Passport::tokensExpireIn(CarbonInterval::hour());
        Passport::refreshTokensExpireIn(CarbonInterval::days(60));
        Passport::encryptTokensUsing(static fn (): string => app(OAuthKeys::class)->encryptionKey());
        // Every app login registers a new client; the apps' servers may share one address.
        RateLimiter::for('oauth-register', static fn (Request $request): Limit => Limit::perMinute(10)->by('ip:'.($request->ip() ?? 'unknown')));
        RateLimiter::for('oauth-token', static fn (Request $request): Limit => Limit::perMinute(60)->by('ip:'.($request->ip() ?? 'unknown')));
    }

    #[\Override]
    protected function registerAuthorizationServer(): void
    {
        $this->app->singleton(AuthorizationServer::class, function (): AuthorizationServer {
            $server = $this->makeAuthorizationServer();
            $server->enableGrantType($this->makeAuthCodeGrant(), Passport::tokensExpireIn());
            $server->enableGrantType($this->makeRefreshTokenGrant(), Passport::tokensExpireIn());

            return $server;
        });
    }

    #[\Override]
    protected function makeCryptKey(string $type): CryptKey
    {
        // The current request's container: $this->app is the one every Octane request is cloned from.
        $keys = app(OAuthKeys::class);

        return new CryptKey($type === 'private' ? $keys->privateKey() : $keys->publicKey());
    }

    #[\Override]
    protected function registerGuard(): void {}
}
