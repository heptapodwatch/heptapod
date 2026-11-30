<?php

declare(strict_types=1);

namespace Heptapod\Queries;

use Heptapod\Contracts\ServersAccess;
use Heptapod\Contracts\ServerSearch;
use Heptapod\Contracts\TextSearch;
use Heptapod\Data\Ui\ClientData;
use Heptapod\Data\Ui\SearchResultsData;
use Heptapod\Data\Ui\SearchSiteData;
use Heptapod\Enums\SiteStatus;
use Heptapod\Models\Client;
use Heptapod\Models\User;
use Heptapod\Policies\SitePolicy;

final readonly class SearchReader
{
    public function __construct(private SitesReader $sites, private IncidentsReader $incidents, private SitePolicy $policy, private ServersAccess $servers,
        private ServerSearch $serverSearch) {}

    public function read(User $user, string $search): SearchResultsData
    {
        $clients = Client::forBrowsing($this->policy->visibleClients($user));
        $text = TextSearch::of($search, similar: true);
        if ($text->isEmpty()) {
            return new SearchResultsData([], [], [], []);
        }
        $sites = $this->sites->projectedForSearch($user);
        SiteSearch::where($sites->getQuery(), $text);
        SiteSearch::orderByRank($sites->getQuery(), $text);
        $this->sites->orderByStatus($sites);
        $sites->getQuery()->orderBy('id')->limit(10);
        $siteRows = $sites->get();
        $clientQuery = Client::query();
        $clientQuery->getQuery()->whereIn('id', $siteRows->pluck('client_id')->unique()->all());
        /** @var array<int, string> $clientNames */
        $clientNames = $clientQuery->get(['id', 'name', 'is_internal'])->mapWithKeys(static fn (Client $client): array => [$client->id => $client->displayName()])->all();
        $rows = [];
        foreach ($siteRows as $site) {
            $name = $site->getAttribute('name');
            $state = $site->getAttribute('state');
            if (! is_string($name) || ! is_string($state)) {
                throw new \LogicException('Site projection must contain its name and state.');
            }
            $rows[] = new SearchSiteData($site->id, $name, $site->url, $site->client_id, SiteStatus::from($state), $site->iconUrl(), $site->icon_backing, $clientNames[$site->client_id] ?? null);
        }
        SiteSearch::whereClient($clients->getQuery(), $text);
        SiteSearch::orderClientsByRank($clients->getQuery(), $text);
        $clients->getQuery()->orderBy('name')->orderBy('id')->limit(10);
        $clientRows = $clients->with(Client::AvatarRelations)->get()->map(static fn (Client $client): ClientData => ClientData::fromClient($client))->all();
        $incidentId = null;
        if (preg_match('/^INC-([1-9][0-9]*)$/iD', $search, $matches) === 1) {
            $parsedId = filter_var($matches[1], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $incidentId = is_int($parsedId) ? $parsedId : null;
        }
        $incidents = $this->incidents->scopedForSearch($user, $text, $incidentId);
        $incidents->getQuery()->limit(10);

        return new SearchResultsData($rows, array_values($clientRows), $this->incidents->presentedRows($incidents->get()),
            $this->servers->allows($user) ? $this->serverSearch->matching($text, 10) : []);
    }
}
