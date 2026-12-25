<?php

declare(strict_types=1);

namespace Heptapod\Actions;

use Heptapod\Enums\Capability;
use Heptapod\Events\Notifications\NotificationLocks;
use Heptapod\Models\OAuthConnection;
use Heptapod\Models\User;
use Illuminate\Support\Facades\DB;

/** An Owner ends anyone's connection to an AI app; only connections, never a plain API token. */
final readonly class EndAiConnection
{
    public function __construct(private RevokeApiToken $revoke) {}

    public function __invoke(User $actor, int $connectionId): void
    {
        DB::transaction(function () use ($actor, $connectionId): void {
            // NotificationLocks level 0, before the reads: the actor's role and the connection stay as read until the commit.
            NotificationLocks::accessExclusive();
            abort_unless(Capability::ManageInstance->allows(User::query()->findOrFail($actor->id)), 403);
            $connection = OAuthConnection::query()->with(['user', 'token'])->findOrFail($connectionId);
            ($this->revoke)($connection->user, $connection->personal_access_token_id);
            activity('audit')->causedBy($actor)->performedOn($connection->user)->event('ai_connection.ended')
                ->withProperties(['connection_id' => $connection->id, 'app' => $connection->token->name, 'client_id' => $connection->token->getAttribute('client_id')])
                ->log('ai_connection.ended');
        });
    }
}
