<?php

declare(strict_types=1);

namespace Heptapod\Models;

use Heptapod\Concerns\BelongsToOAuthConnection;
use Laravel\Passport\AuthCode;

final class OAuthAuthCode extends AuthCode
{
    use BelongsToOAuthConnection;
}
