<?php

declare(strict_types=1);

namespace Heptapod\Mcp\OAuth;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Bridge\RefreshTokenRepository;

/**
 * A used refresh token keeps working for a minute. Apps run several processes on one login: when two renew at the same
 * moment, or an answer is lost on the way, the second attempt gets its own tokens instead of ending the login.
 */
final class RefreshTokens extends RefreshTokenRepository
{
    public const int GraceSeconds = 60;

    #[\Override]
    public function revokeRefreshToken(string $tokenId): void
    {
        $end = CarbonImmutable::now('UTC')->addSeconds(self::GraceSeconds);
        // Never later than the end it already has: using it again does not extend it.
        DB::table('oauth_refresh_tokens')->where('id', $tokenId)->where('expires_at', '>', $end)->update(['expires_at' => $end]);
    }

    #[\Override]
    public function isRefreshTokenRevoked(string $tokenId): bool
    {
        ConnectionLock::ofRefreshToken($tokenId);

        return parent::isRefreshTokenRevoked($tokenId)
            || DB::table('oauth_refresh_tokens')->where('id', $tokenId)->where('expires_at', '>', CarbonImmutable::now('UTC'))->doesntExist();
    }
}
