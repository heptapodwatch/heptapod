<?php

declare(strict_types=1);

namespace Heptapod\Contracts;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;

/** What core needs from the servers addon to deliver and show server issues. */
interface ServerIssues
{
    /**
     * The alert for one server issue event, localized, from the facts the event keeps (the server may be gone).
     *
     * @param  array<string, mixed>  $facts  the event payload ServerIssueAlerts recorded
     */
    public function message(array $facts, string $serverName, bool $recovered, string $locale, string $timezone): ServerIssueMessage;

    /**
     * The open issues, newest first, worded like their alert in the viewer's locale and timezone. Bounded: a server has
     * at most one open issue per kind and mount or service.
     *
     * @return list<ServerIssueRowData>
     */
    public function open(string $locale, string $timezone): array;

    /**
     * The servers with an open issue, one row each (`server_id`, `failed`). `failed` is false while "No report" is the
     * server's only open issue, which Status shows as a Check error, else true. A query core embeds in a read of its own.
     */
    public function openIssueServers(): Builder;

    /**
     * Every server issue, open or resolved, as the Incidents list unions it: exactly the columns `id`, `opened_at` and
     * `resolved_at`. A query core embeds in a read of its own, so core never names a table of the servers addon.
     */
    public function history(?int $serverId = null): Builder;

    /**
     * These issues, open or resolved, worded like their opening alert in the viewer's locale and timezone. A removed
     * server keeps the name its opening alert recorded. Unknown ids are skipped.
     *
     * @param  list<int>  $ids
     * @return list<ServerIssueRowData>
     */
    public function rows(array $ids, string $locale, string $timezone): array;

    /** The server's name; null once it is removed. */
    public function serverName(int $serverId): ?string;

    /** How many servers there are. */
    public function serverCount(): int;

    /** How many servers have not reported yet ("Awaiting first report"); they have no issue until their first report. */
    public function awaitingCount(): int;

    /** Until when the server's alerts are snoozed; null when they are not, or the server is gone. Read live, never cached. */
    public function snoozedUntil(int $serverId): ?CarbonImmutable;
}
