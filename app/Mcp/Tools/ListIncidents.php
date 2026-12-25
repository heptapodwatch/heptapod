<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\Mcp\ApiTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Description('Lists incidents, newest first: every open one and those of the last 30 days, unless since or state says otherwise.')]
#[Name('list_incidents')]
final class ListIncidents extends ApiTool
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['state' => $schema->string()->enum(['open', 'resolved']), 'site_id' => $schema->integer()->min(1), 'client_id' => $schema->integer()->min(1), 'check_id' => $schema->integer()->min(1),
            'since' => $schema->string()->description('ISO 8601 time with an offset, such as 2026-01-31T00:00:00Z.'), ...$this->cursorSchema($schema, 25)];
    }

    protected function route(array $arguments = []): string
    {
        return 'listIncidents';
    }

    #[\Override]
    protected function present(array $body, array $arguments): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $body['data'];

        return ['data' => array_map(self::withoutDisplayText(...), $rows), ...self::only($body, ['has_more', 'next_cursor'])];
    }
}
