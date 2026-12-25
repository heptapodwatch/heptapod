<?php

declare(strict_types=1);

namespace Heptapod\Concerns;

use Heptapod\Models\OAuthConnection;
use Illuminate\Database\Eloquent\Model;
use League\OAuth2\Server\Exception\OAuthServerException;

/**
 * Ties a code or access token Passport issues to the connection it is for. Without one that is alive (it was revoked
 * while the app was exchanging or renewing) nothing is issued and the app is told to ask for consent again.
 *
 * @mixin Model
 *
 * @property int $oauth_connection_id
 * @property int|string $user_id
 * @property string $client_id
 */
trait BelongsToOAuthConnection
{
    public static function bootBelongsToOAuthConnection(): void
    {
        static::creating(static function (self $issued): void {
            $connection = OAuthConnection::alive();
            $connection->getQuery()->where('user_id', $issued->user_id)->where('oauth_client_id', $issued->client_id);
            $issued->oauth_connection_id = $connection->first()->id ?? throw OAuthServerException::invalidGrant('The connection was revoked.');
        });
    }
}
