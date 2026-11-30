<?php

declare(strict_types=1);

namespace Heptapod\Contracts;

/**
 * The part of the command palette and the Activity search from the servers addon. Fails closed: empty while servers are off
 * (InstanceFeature::Servers); callers still decide who may see servers (ServersAccess::allows).
 */
interface ServerSearch
{
    /**
     * At most $limit servers whose name, host name or an IP address matches $search, best match first, then what needs
     * attention.
     *
     * @return list<ServerSearchData>
     */
    public function matching(TextSearch $search, int $limit): array;

    /**
     * The issues of every server whose name, host name or an IP address matches $search, for finding server events.
     *
     * @return list<int>
     */
    public function issueIds(TextSearch $search): array;
}
