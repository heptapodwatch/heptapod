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

    private const int Batch = 1000;

    public function __invoke(): int
    {
        $now = CarbonImmutable::now('UTC');
        $unconnected = static fn (): Builder => DB::table('oauth_clients')
            ->whereNotExists(static fn (Builder $connection): Builder => $connection->selectRaw('1')->from('oauth_connections')->whereColumn('oauth_client_id', 'oauth_clients.id'));

        return $this->delete(DB::table('oauth_auth_codes')->where('expires_at', '<=', $now)->orderBy('expires_at'))
            + $this->delete(DB::table('oauth_refresh_tokens')->where('expires_at', '<=', $now)->orderBy('expires_at'))
            // An expired access token stays while its refresh token can still renew it: deleting it would end the login.
            + $this->delete(DB::table('oauth_access_tokens')->where('expires_at', '<=', $now)->orderBy('expires_at')
                ->whereNotExists(static fn (Builder $refresh): Builder => $refresh->selectRaw('1')->from('oauth_refresh_tokens')->whereColumn('access_token_id', 'oauth_access_tokens.id')))
            + $this->delete($unconnected()->whereNull('connected_at')->where('created_at', '<=', $now->subHours(self::NeverConnectedHours))->orderBy('created_at'))
            + $this->delete($unconnected()->where('connected_at', '<=', $now->subDays(self::DisconnectedDays))->orderBy('connected_at'));
    }

    /**
     * Deletes in short index-backed batches. The delete repeats the conditions of its batch, so PostgreSQL checks them again
     * when it had to wait for a row: an app whose consent just finished stays.
     */
    private function delete(Builder $dead): int
    {
        $deleted = 0;
        do {
            $batch = $dead->clone()->reorder()->whereIn('id', $dead->clone()->limit(self::Batch)->pluck('id'))->delete();
            $deleted += $batch;
        } while ($batch === self::Batch);

        return $deleted;
    }
}
