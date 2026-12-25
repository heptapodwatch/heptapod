<?php

declare(strict_types=1);

namespace Heptapod\Providers;

use Carbon\CarbonInterval;
use Heptapod\Contracts\Mcp\ApiCalls;
use Heptapod\Mcp\ApiRouteCalls;
use Heptapod\Mcp\OAuth\AuthCodes;
use Heptapod\Mcp\OAuth\OAuthKeys;
use Heptapod\Mcp\OAuth\RefreshTokens;
use Heptapod\Models\OAuthAccessToken;
use Heptapod\Models\OAuthAuthCode;
use Heptapod\Models\OAuthClient;
use Heptapod\Models\OAuthConnection;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Passport\Bridge\AuthCodeRepository;
use Laravel\Passport\Bridge\RefreshTokenRepository;
use Laravel\Passport\Passport;
use Laravel\Passport\PassportServiceProvider;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\CryptKey;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * OAuth for AI apps (AiConnections, routes/ai.php). Replaces Passport's own provider, which composer.json excludes
 * from discovery: only the authorization code and refresh token grants exist, there is no Passport guard, command or
 * cookie, and the keys come from the database (OAuthKeys), read only when a request needs the OAuth server.
 */
final class McpServiceProvider extends PassportServiceProvider
{
    #[\Override]
    public function register(): void
    {
        Passport::ignoreRoutes();
        parent::register();
        $this->app->bind(ApiCalls::class, ApiRouteCalls::class);
        $this->app->scoped(OAuthKeys::class);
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
        Passport::refreshTokensExpireIn(CarbonInterval::days(OAuthConnection::UnusedDays));
        Passport::encryptTokensUsing(static fn (): string => app(OAuthKeys::class)->encryptionKey());
        // Every app login registers a new client; the apps' servers may share one address. Anyone can register, so the
        // hourly limit bounds what the table can grow to before PruneOAuth clears it.
        RateLimiter::for('oauth-register', static fn (Request $request): array => [Limit::perMinute(10)->by(self::network($request)), Limit::perHour(1000)->by('instance')]);
        RateLimiter::for('oauth-metadata', static fn (Request $request): Limit => Limit::perMinute(120)->by(self::network($request)));
        RateLimiter::for('oauth-token', static fn (Request $request): Limit => Limit::perMinute(60)->by('ip:'.($request->ip() ?? 'unknown')));
    }

    /** The caller's address, or its /64 when the address is a long one: such a host can usually pick any address in its /64. */
    private static function network(Request $request): string
    {
        $ip = $request->ip();

        return 'ip:'.($ip === null ? 'unknown' : IpUtils::anonymize($ip, v4Bytes: 0, v6Bytes: 8));
    }

    #[\Override]
    protected function registerAuthorizationServer(): void
    {
        $this->app->singleton(function (): AuthorizationServer {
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
