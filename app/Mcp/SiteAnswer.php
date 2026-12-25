<?php

declare(strict_types=1);

namespace Heptapod\Mcp;

use Illuminate\Support\Arr;

/** A monitor of the API as the tools show it. */
final class SiteAnswer
{
    /**
     * What a change of the site can have changed, with every check it has now.
     *
     * @param  array<array-key, mixed>  $body
     * @return array<string, mixed>
     */
    public static function changed(array $body): array
    {
        /** @var list<array<string, mixed>> $checks */
        $checks = $body['checks'];

        return [...self::site($body), 'checks' => array_map(static fn (array $check): array => ['id' => $check['id'], 'type' => $check['type'], 'enabled' => $check['enabled']], $checks)];
    }

    /**
     * @param  array<array-key, mixed>  $body
     * @return array<string, mixed>
     */
    public static function site(array $body): array
    {
        /** @var array<string, mixed> */
        return Arr::only($body, ['id', 'url', 'label', 'client_ref', 'client_name', 'tags', 'paused_at', 'resume_at']);
    }

    /** @param array<string, mixed> $check */
    public static function settings(array $check): mixed
    {
        return Arr::get($check, 'settings.'.Arr::string($check, 'type').'_check_settings');
    }
}
