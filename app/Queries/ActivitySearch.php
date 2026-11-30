<?php

declare(strict_types=1);

namespace Heptapod\Queries;

use Heptapod\Contracts\TextSearch;

/** An Activity search resolved on the small tables (EventsReader::activitySearch()): the events then match by these ids. */
final readonly class ActivitySearch
{
    /**
     * @param  TextSearch  $snapshot  strict: how a deleted site's event matches the names it kept
     * @param  list<int>  $siteIds  the visible sites the search matches
     * @param  list<int>  $serverIssueIds  the issues of the servers it matches, when server issues are shown
     * @param  bool  $similar  whether the sites and servers match by similar words, because none matched strictly
     */
    public function __construct(public TextSearch $snapshot, public array $siteIds, public array $serverIssueIds, public bool $similar) {}
}
