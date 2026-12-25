<?php

declare(strict_types=1);

namespace Heptapod\Mcp;

use Heptapod\Settings\InstanceSettings;
use Illuminate\Support\Str;

/**
 * Whether AI apps may connect to this instance (Settings → General): their data goes to an outside provider, so an Owner
 * can forbid it. Off, their paths are not served and connections stop; everything stored stays for switching on again.
 */
final class AiConnections
{
    private const array Paths = ['api/mcp', 'api/mcp/*', 'oauth', 'oauth/*', '.well-known/oauth-protected-resource', '.well-known/oauth-protected-resource/*',
        '.well-known/oauth-authorization-server', '.well-known/oauth-authorization-server/*'];

    public static function enabled(): bool
    {
        return app(InstanceSettings::class)->ai_connections;
    }

    /** Whether a request path is served: false for a path of theirs while they are off. Reads the setting only for those. */
    public static function serves(string $path): bool
    {
        return ! Str::is(self::Paths, $path) || self::enabled();
    }
}
