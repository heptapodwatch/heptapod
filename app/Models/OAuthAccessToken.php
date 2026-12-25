<?php

declare(strict_types=1);

namespace Heptapod\Models;

use Heptapod\Concerns\BelongsToOAuthConnection;
use Laravel\Passport\Token;

final class OAuthAccessToken extends Token
{
    use BelongsToOAuthConnection;
}
