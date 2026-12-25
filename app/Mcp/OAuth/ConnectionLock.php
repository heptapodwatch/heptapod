<?php

declare(strict_types=1);

namespace Heptapod\Mcp\OAuth;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Serializes what one connection is issued: two requests with the same code or refresh token run after each other, so the
 * second sees what the first did. A revocation locks the same row first, so neither waits on the other's token rows.
 */
final class ConnectionLock
{
    public static function ofCode(string $codeId): void
    {
        self::lock(DB::table('oauth_auth_codes')->select('oauth_connection_id')->where('id', $codeId));
    }

    public static function ofRefreshToken(string $refreshTokenId): void
    {
        self::lock(DB::table('oauth_refresh_tokens as refresh')->join('oauth_access_tokens as access', 'access.id', '=', 'refresh.access_token_id')
            ->select('access.oauth_connection_id')->where('refresh.id', $refreshTokenId));
    }

    /**
     * Locks those of the connections that nothing holds right now, so none is being issued tokens.
     *
     * @param  array<array-key, mixed>  $ids
     * @return list<int>
     */
    public static function ofUnused(array $ids): array
    {
        /** @var list<int> */
        return DB::table('oauth_connections')->whereIn('id', $ids)->orderBy('id')->lock('FOR UPDATE SKIP LOCKED')->pluck('id')->all();
    }

    private static function lock(Builder $connectionId): void
    {
        DB::table('oauth_connections')->whereIn('id', $connectionId)->lockForUpdate()->first(['id']);
    }
}
