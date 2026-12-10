<?php

declare(strict_types=1);

namespace Heptapod\Contracts;

use Carbon\CarbonImmutable;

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
     * at most one open issue per kind and mount.
     *
     * @return list<ServerIssueRowData>
     */
    public function open(string $locale, string $timezone): array;

    /**
     * How many servers there are, how many of them have an open issue, and how many issues are open.
     *
     * @return array{servers: int, with_issues: int, issues: int}
     */
    public function counts(): array;

    /** Until when the server's alerts are snoozed; null when they are not, or the server is gone. Read live, never cached. */
    public function snoozedUntil(int $serverId): ?CarbonImmutable;
}
