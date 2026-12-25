<?php

declare(strict_types=1);

namespace Heptapod\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Guarded;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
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
 * @property-read User $user
 * @property-read PersonalAccessToken $token
 */
#[Guarded(['id'])]
#[Table('oauth_connections')]
final class OAuthConnection extends Model
{
    public const null UPDATED_AT = null;

    /** A login lives this long after its last renewal, so an app that stops using it loses it. */
    public const int UnusedDays = 60;

    /**
     * The connections that still give access: the account is active and the API token has not reached its own end or the
     * operator's maximum age (SANCTUM_EXPIRATION). Nothing is served, exchanged or renewed for any other, so an app whose
     * access ended asks for consent again instead of renewing a login that no longer opens anything.
     *
     * @return Builder<self>
     */
    public static function alive(): Builder
    {
        $configured = config('sanctum.expiration');
        $maximumAge = is_numeric($configured) ? (int) $configured : 0;
        $connections = self::query();
        $connections->getQuery()->whereExists(static fn (QueryBuilder $token): QueryBuilder => $token->selectRaw('1')->from('personal_access_tokens')
            ->whereColumn('personal_access_tokens.id', 'oauth_connections.personal_access_token_id')
            ->where(static fn (QueryBuilder $end): QueryBuilder => $end->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->when($maximumAge > 0, static fn (QueryBuilder $young): QueryBuilder => $young->where('created_at', '>', now()->subMinutes($maximumAge))))
            ->whereExists(static fn (QueryBuilder $user): QueryBuilder => $user->selectRaw('1')->from('users')->whereColumn('users.id', 'oauth_connections.user_id')->whereNull('disabled_at'));

        return $connections;
    }

    /** @return BelongsTo<PersonalAccessToken, $this> */
    public function token(): BelongsTo
    {
        return $this->belongsTo(PersonalAccessToken::class, 'personal_access_token_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }
}
