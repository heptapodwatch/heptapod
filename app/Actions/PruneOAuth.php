<?php

declare(strict_types=1);

namespace Heptapod\Actions;

use Carbon\CarbonImmutable;
use Heptapod\Events\Notifications\NotificationLocks;
use Heptapod\Mcp\OAuth\ConnectionLock;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Deletes what OAuth leaves behind: used and expired codes and tokens, connections whose login lapsed, and apps that
 * registered but are not connected.
 */
final class PruneOAuth
{
    /** An app registers before the user signs in; most registrations never become a connection. */
    private const int NeverConnectedHours = 24;

    /** An app keeps its registration for a while after its connection ended, so the user can connect it again. */
    private const int DisconnectedDays = 60;

    private const int Batch = 1000;

    /** Each batch holds the access-structure lock, which every write of a site waits for. */
    private const int ConnectionBatch = 100;

    public function __invoke(): int
    {
        $now = CarbonImmutable::now('UTC');
        $connected = static fn (Builder $connection): Builder => $connection->selectRaw('1')->from('oauth_connections')->whereColumn('oauth_client_id', 'oauth_clients.id');
        $unconnected = static fn (): Builder => DB::table('oauth_clients')->whereNotExists($connected);
        $this->inBatches(DB::table('oauth_clients')->where('connected_at', '<=', $now->subDay())->orderBy('connected_at')->whereExists($connected),
            static fn (Builder $batch): int => $batch->update(['connected_at' => $now]));

        return $this->lapsedConnections($now)
            + $this->delete(DB::table('oauth_auth_codes')->where('expires_at', '<=', $now)->orderBy('expires_at'))
            + $this->delete(DB::table('oauth_refresh_tokens')->where('expires_at', '<=', $now)->orderBy('expires_at'))
            // An expired access token stays while its refresh token can still renew it: deleting it would end the login.
            + $this->delete(DB::table('oauth_access_tokens')->where('expires_at', '<=', $now)->orderBy('expires_at')
                ->whereNotExists(static fn (Builder $refresh): Builder => $refresh->selectRaw('1')->from('oauth_refresh_tokens')->whereColumn('access_token_id', 'oauth_access_tokens.id')))
            + $this->delete($unconnected()->whereNull('connected_at')->where('created_at', '<=', $now->subHours(self::NeverConnectedHours))->orderBy('created_at'))
            + $this->delete($unconnected()->where('connected_at', '<=', $now->subDays(self::DisconnectedDays))->orderBy('connected_at'));
    }

    /**
     * Ends the connections nothing can use or renew any more: no code, access token or refresh token of theirs is still
     * valid. Their API tokens go, and with them everything else (foreign keys). A connection that is being renewed holds
     * its row (ConnectionLock), so it is left for the next run; any other is looked at again under that lock.
     */
    private function lapsedConnections(CarbonImmutable $now): int
    {
        $lapsed = static fn (): Builder => DB::table('oauth_connections')
            ->whereNotExists(static fn (Builder $code): Builder => $code->selectRaw('1')->from('oauth_auth_codes')
                ->whereColumn('oauth_auth_codes.oauth_connection_id', 'oauth_connections.id')->where('oauth_auth_codes.expires_at', '>', $now))
            ->whereNotExists(static fn (Builder $access): Builder => $access->selectRaw('1')->from('oauth_access_tokens')
                ->leftJoin('oauth_refresh_tokens', 'oauth_refresh_tokens.access_token_id', '=', 'oauth_access_tokens.id')
                ->whereColumn('oauth_access_tokens.oauth_connection_id', 'oauth_connections.id')
                ->where(static fn (Builder $valid): Builder => $valid->where('oauth_access_tokens.expires_at', '>', $now)->orWhere('oauth_refresh_tokens.expires_at', '>', $now)));
        $ended = 0;
        $after = 0;
        while (($ids = $lapsed()->where('id', '>', $after)->orderBy('id')->limit(self::ConnectionBatch)->pluck('id')->all()) !== []) {
            $after = max($ids);
            $ended += DB::transaction(static function () use ($ids, $lapsed): int {
                // NotificationLocks level 0, as every end of a token.
                NotificationLocks::accessExclusive();
                $free = ConnectionLock::ofUnused($ids);

                return $free === [] ? 0 : DB::table('personal_access_tokens')->whereIn('id', $lapsed()->whereIn('id', $free)->select('personal_access_token_id'))->delete();
            });
        }

        return $ended;
    }

    /**
     * Deletes in short index-backed batches. The delete repeats the conditions of its batch, so PostgreSQL checks them again
     * when it had to wait for a row: an app whose consent just finished stays.
     */
    private function delete(Builder $dead): int
    {
        return $this->inBatches($dead, static fn (Builder $batch): int => $batch->delete());
    }

    /** @param \Closure(Builder): int $change takes its rows out of $rows, or it would never end */
    private function inBatches(Builder $rows, \Closure $change): int
    {
        $changed = 0;
        do {
            $batch = $change($rows->clone()->reorder()->whereIn('id', $rows->clone()->limit(self::Batch)->pluck('id')));
            $changed += $batch;
        } while ($batch === self::Batch);

        return $changed;
    }
}
