<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\Mcp\ApiTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Description('Lists what is due next: certificates and domains that expire, planned maintenance, and expected scheduled tasks.')]
#[Name('list_upcoming')]
final class ListUpcoming extends ApiTool
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['days' => $schema->integer()->min(1)->max(90)->default(30), 'client_id' => $schema->integer()->min(1),
            'type' => $schema->string()->enum(['maintenance', 'certificate', 'domain', 'task']), ...$this->cursorSchema($schema, 40)];
    }

    protected function route(array $arguments = []): string
    {
        return 'listUpcoming';
    }

    #[\Override]
    protected function present(array $body, array $arguments): array
    {
        return self::only($body, ['data', 'has_more', 'next_cursor']);
    }
}
