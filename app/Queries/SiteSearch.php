<?php

declare(strict_types=1);

namespace Heptapod\Queries;

use Heptapod\Contracts\TextSearch;
use Heptapod\Models\Client;
use Heptapod\Models\Site;
use Illuminate\Database\Query\Builder;

/**
 * What a search matches of a site and of a client, wherever Heptapod searches them (the lists, the pickers, the
 * command palette, incidents and activity by their site). Each narrows or ranks a query over `sites` or `clients`; it
 * reads no other site or client, so it adds nothing beyond the caller's visibility.
 */
final class SiteSearch
{
    /** A site's name, its address (host and path) and its client's name ("No client" for the Internal client). */
    public static function where(Builder $sites, TextSearch $search): void
    {
        $search->where($sites, self::siteFields());
    }

    public static function orderByRank(Builder $sites, TextSearch $search): void
    {
        $search->orderByRank($sites, self::siteFields());
    }

    /** A client's display name. */
    public static function whereClient(Builder $clients, TextSearch $search): void
    {
        $search->where($clients, self::clientFields());
    }

    public static function orderClientsByRank(Builder $clients, TextSearch $search): void
    {
        $search->orderByRank($clients, self::clientFields());
    }

    /** @return array{0: literal-string, 1: list<mixed>} */
    private static function siteFields(): array
    {
        // Without a friendly name, the display name is the address the second field already holds.
        return ['ARRAY[sites.friendly_name, '.Site::addressSql().', (SELECT '.Client::displayNameSql().' FROM clients WHERE clients.id = sites.client_id)]', [__('No client')]];
    }

    /** @return array{0: literal-string, 1: list<mixed>} */
    private static function clientFields(): array
    {
        return ['ARRAY['.Client::displayNameSql().']', [__('No client')]];
    }
}
