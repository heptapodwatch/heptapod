<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\Mcp\ApiChange;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Deletes a scheduled task with its history. This cannot be undone.')]
#[IsDestructive]
#[IsIdempotent]
#[Name('delete_scheduled_task')]
final class DeleteScheduledTask extends ApiChange
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['task_id' => self::id($schema)->required()->description('From list_scheduled_tasks.')];
    }

    protected function route(array $arguments = []): string
    {
        return 'deleteCronCheck';
    }

    #[\Override]
    protected function parameters(array $arguments): array
    {
        return ['cronTask' => $arguments['task_id']];
    }

    #[\Override]
    protected function present(array $body, array $arguments): array
    {
        return ['task_id' => $arguments['task_id'], 'deleted' => true];
    }
}
