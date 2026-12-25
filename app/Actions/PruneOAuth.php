<?php

declare(strict_types=1);

namespace Heptapod\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Deletes what OAuth leaves behind: used and expired codes and tokens, and apps that registered but are not connected. */
final class PruneOAuth
{
    /** An app registers before the user signs in; most registrations never become a connection. */
    private const int NeverConnectedHours = 24;

    /** An app keeps its registration for a while after its connection was revoked, so the user can connect it again. */
    private const int DisconnectedDays = 60;

    public function __invoke(): int
    {
        $now = CarbonImmutable::now('UTC');
        $deleted = DB::table('oauth_auth_codes')->where('expires_at', '<=', $now)->delete();
        $deleted += DB::table('oauth_refresh_tokens')->where('expires_at', '<=', $now)->delete();
        // An expired access token stays while its refresh token can still renew it: deleting it would end the login.
        $deleted += DB::table('oauth_access_tokens')->where('expires_at', '<=', $now)
            ->whereNotExists(static fn (Builder $refresh): Builder => $refresh->selectRaw('1')->from('oauth_refresh_tokens')->whereColumn('access_token_id', 'oauth_access_tokens.id'))->delete();

        return $deleted + DB::table('oauth_clients')
            ->whereNotExists(static fn (Builder $connection): Builder => $connection->selectRaw('1')->from('oauth_connections')->whereColumn('oauth_client_id', 'oauth_clients.id'))
            ->where(static fn (Builder $unused): Builder => $unused->where('connected_at', '<=', $now->subDays(self::DisconnectedDays))
                ->orWhere(static fn (Builder $never): Builder => $never->whereNull('connected_at')->where('created_at', '<=', $now->subHours(self::NeverConnectedHours))))->delete();
    }
}
