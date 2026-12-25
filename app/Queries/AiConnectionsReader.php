<?php

declare(strict_types=1);

namespace Heptapod\Queries;

use Heptapod\Actions\ResolveClientAvatar;
use Heptapod\Contracts\ListPaging;
use Heptapod\Data\Ui\AiConnectionData;
use Heptapod\Enums\Capability;
use Heptapod\Models\Client;
use Heptapod\Models\OAuthConnection;
use Heptapod\Models\User;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\LengthAwarePaginator;

/** AI connections, most recently used first and never used ones last. */
final readonly class AiConnectionsReader
{
    public function __construct(private ListPaging $paging, private ResolveClientAvatar $avatar) {}

    /**
     * @param  User|null  $user  whose; null is everyone's, for Owners only
     * @return LengthAwarePaginator<int, AiConnectionData>
     */
    public function read(?User $user): LengthAwarePaginator
    {
        $query = OAuthConnection::query()->with(['token', 'user.roles', 'user.clients:id']);
        $query->getQuery()->select('oauth_connections.*')->join('personal_access_tokens', 'personal_access_tokens.id', '=', 'oauth_connections.personal_access_token_id')
            ->when($user instanceof User, static fn (QueryBuilder $own): QueryBuilder => $own->where('oauth_connections.user_id', $user?->id))
            ->orderByRaw('personal_access_tokens.last_used_at DESC NULLS LAST')->orderByDesc('oauth_connections.id');
        /** @var LengthAwarePaginator<int, OAuthConnection> $page */
        $page = $this->paging->paginate($query, 'ai_connections', 'page');
        $reach = [];
        foreach ($page->items() as $connection) {
            $reach[$connection->id] = $this->reach($connection);
        }
        $clientQuery = Client::query()->with(Client::AvatarRelations);
        $clientQuery->getQuery()->whereIntegerInRaw('id', array_values(array_unique(array_merge(...array_map(static fn (?array $ids): array => $ids ?? [], array_values($reach))))))->orderBy('name');
        $clients = $clientQuery->get();

        return $page->through(fn (OAuthConnection $connection): AiConnectionData => new AiConnectionData(
            $connection->id, $connection->user->name, $connection->user->email, $connection->token->name,
            $this->abilities($connection),
            $reach[$connection->id] === null ? null : array_values($clients->whereIn('id', $reach[$connection->id])->map(fn (Client $client): array => [
                'id' => $client->id, 'name' => $client->displayName(), 'archived' => $client->archived_at !== null, 'short_name' => $client->short_name,
                'accent_color' => $client->accent_color, 'avatar' => ($this->avatar)($client), 'is_internal' => $client->is_internal])->all()),
            $connection->created_at->toIso8601String(), $connection->token->last_used_at?->toIso8601String(),
        ));
    }

    /** @return list<string> */
    private function abilities(OAuthConnection $connection): array
    {
        /** @var list<string> $abilities */
        $abilities = $connection->token->abilities;

        return $abilities;
    }

    /**
     * The clients whose data the app can read: the connection's own limit within what its user may see now.
     *
     * @return list<int>|null null: all clients
     */
    private function reach(OAuthConnection $connection): ?array
    {
        if (! Capability::ViewInstance->allows($connection->user)) {
            return [];
        }
        /** @var int|null $limit */
        $limit = $connection->token->getAttribute('client_id');
        if (! $connection->user->isRestrictedMember()) {
            return $limit === null ? null : [$limit];
        }
        $assigned = array_values($connection->user->clients->map(static fn (Client $client): int => $client->id)->all());

        return $limit === null ? $assigned : array_values(array_intersect($assigned, [$limit]));
    }
}
