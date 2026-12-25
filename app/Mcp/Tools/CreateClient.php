<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\Mcp\ApiCalls;
use Heptapod\Contracts\Mcp\ApiChange;
use Heptapod\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Adds a client that groups sites. Look with list_clients first: names may repeat.')]
#[IsIdempotent]
#[Name('create_client')]
final class CreateClient extends ApiChange
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['name' => $schema->string()->min(1)->max(255)->required(), 'short_name' => $schema->string()->max(8), 'locale' => $schema->string()->enum(array_values(config()->array('app.supported_locales')))->description('Language of the messages to the client.'),
            'timezone' => $schema->string()->max(64)->description('IANA time zone, such as Europe/Berlin.'), 'idempotency_key' => self::idempotencyKey($schema)];
    }

    /** A connection limited to one client cannot add another. */
    #[\Override]
    protected function offered(ApiCalls $api): bool
    {
        $user = request()->user();

        return parent::offered($api) && $user instanceof User && $user->tokenClientConstraint() === null;
    }

    protected function route(array $arguments = []): string
    {
        return 'createClient';
    }

    #[\Override]
    protected function body(array $arguments): array
    {
        return self::only($arguments, ['name', 'short_name', 'locale', 'timezone']);
    }

    #[\Override]
    protected function present(array $body, array $arguments): array
    {
        return self::only($body, ['id', 'name', 'short_name', 'locale', 'timezone', 'archived', 'replayed']);
    }
}
