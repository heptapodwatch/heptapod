<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\Mcp\ApiTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Description('Lists what happened on the monitored sites, newest first, with repeated events grouped.')]
#[Name('list_activity')]
final class ListActivity extends ApiTool
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['days' => $schema->integer()->min(1)->max(90)->default(7), 'client_id' => $schema->integer()->min(1), ...$this->cursorSchema($schema, 25)];
    }

    protected function route(array $arguments = []): string
    {
        return 'listActivity';
    }

    #[\Override]
    protected function present(array $body, array $arguments): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $body['data'];

        return ['data' => array_map(self::withoutDisplayText(...), $rows), ...self::only($body, ['has_more', 'next_cursor'])];
    }
}
