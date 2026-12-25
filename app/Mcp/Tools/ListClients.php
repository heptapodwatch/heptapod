<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\Mcp\ApiTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Description('Lists the clients whose sites this account can see.')]
#[Name('list_clients')]
final class ListClients extends ApiTool
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return [...$this->pageSchema($schema, 50), 'include_archived' => $schema->boolean()->default(false)];
    }

    protected function route(array $arguments = []): string
    {
        return 'listClients';
    }

    #[\Override]
    protected function parameters(array $arguments): array
    {
        return ['page' => $arguments['page'], 'per_page' => $arguments['per_page'], 'filter' => ['include_archived' => $arguments['include_archived'] === true ? 'true' : 'false']];
    }

    #[\Override]
    protected function present(array $body, array $arguments): array
    {
        return $this->page($body, static fn (array $client): array => self::only($client, ['id', 'name', 'short_name', 'locale', 'timezone', 'is_internal', 'archived']));
    }
}
