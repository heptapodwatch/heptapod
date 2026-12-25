<?php

declare(strict_types=1);

namespace Heptapod\Mcp\OAuth;

use Laravel\Passport\Bridge\AuthCodeRepository;

final class AuthCodes extends AuthCodeRepository
{
    #[\Override]
    public function isAuthCodeRevoked(string $codeId): bool
    {
        ConnectionLock::ofCode($codeId);

        return parent::isAuthCodeRevoked($codeId);
    }
}
