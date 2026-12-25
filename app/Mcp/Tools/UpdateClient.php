<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\Mcp\ApiChange;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Changes a client. What is not given stays.')]
#[IsDestructive]
#[IsIdempotent]
#[Name('update_client')]
final class UpdateClient extends ApiChange
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['client_id' => self::id($schema)->required(), 'name' => $schema->string()->min(1)->max(255), 'short_name' => $schema->string()->max(8), 'locale' => $schema->string()->enum(array_values(config()->array('app.supported_locales')))->description('Language of the messages to the client.'),
            'timezone' => $schema->string()->max(64)->description('IANA time zone, such as Europe/Berlin.')];
    }

    protected function route(array $arguments = []): string
    {
        return 'updateClient';
    }

    #[\Override]
    protected function parameters(array $arguments): array
    {
        return ['client' => $arguments['client_id']];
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
