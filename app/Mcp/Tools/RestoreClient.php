<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\Mcp\ApiChange;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Description('Restores an archived client. The sites its archiving paused resume or stay paused.')]
#[IsIdempotent]
#[IsOpenWorld]
#[Name('restore_client')]
final class RestoreClient extends ApiChange
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['client_id' => self::id($schema)->required(), 'sites' => $schema->string()->enum(['resume', 'keep_paused'])->required()];
    }

    protected function route(array $arguments = []): string
    {
        return 'restoreClient';
    }

    #[\Override]
    protected function parameters(array $arguments): array
    {
        return ['client' => $arguments['client_id']];
    }

    #[\Override]
    protected function body(array $arguments): array
    {
        return self::only($arguments, ['sites']);
    }

    #[\Override]
    protected function present(array $body, array $arguments): array
    {
        return self::only($body, ['id', 'name', 'short_name', 'locale', 'timezone', 'archived', 'replayed']);
    }
}
