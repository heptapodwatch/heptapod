<?php

declare(strict_types=1);

namespace Heptapod\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Guarded;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * One account's connection to one AI app. It owns an API token, whose abilities and client limit are the connection's
 * access; the token's plain text is never kept, so only the app's OAuth tokens reach it. Deleting that API token deletes
 * the connection, and with it every code, access token and refresh token (foreign keys).
 *
 * @property int $id
 * @property int $user_id
 * @property string $oauth_client_id
 * @property int $personal_access_token_id
 * @property CarbonImmutable $created_at
 */
#[Guarded(['id'])]
#[Table('oauth_connections')]
final class OAuthConnection extends Model
{
    public const null UPDATED_AT = null;

    /** @return BelongsTo<OAuthClient, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(OAuthClient::class, 'oauth_client_id');
    }

    /** @return BelongsTo<PersonalAccessToken, $this> */
    public function token(): BelongsTo
    {
        return $this->belongsTo(PersonalAccessToken::class, 'personal_access_token_id');
    }

    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }
}
