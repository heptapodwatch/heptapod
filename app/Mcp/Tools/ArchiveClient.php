<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\Mcp\ApiChange;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Archives a client. Its sites are paused, or moved to another client first; ask the user which.')]
#[IsDestructive]
#[IsIdempotent]
#[Name('archive_client')]
final class ArchiveClient extends ApiChange
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['client_id' => self::id($schema)->required(), 'sites' => $schema->string()->enum(['pause', 'move'])->required(), 'move_to_client_id' => self::id($schema)->description('Only with sites: move.')];
    }

    protected function route(array $arguments = []): string
    {
        return 'archiveClient';
    }

    #[\Override]
    protected function parameters(array $arguments): array
    {
        return ['client' => $arguments['client_id']];
    }

    #[\Override]
    protected function body(array $arguments): array
    {
        return self::only($arguments, ['sites', 'move_to_client_id']);
    }

    #[\Override]
    protected function present(array $body, array $arguments): array
    {
        return self::only($body, ['id', 'name', 'short_name', 'locale', 'timezone', 'archived', 'replayed']);
    }
}
