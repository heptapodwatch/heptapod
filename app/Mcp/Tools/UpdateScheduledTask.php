<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\Mcp\ApiChange;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Changes a scheduled task. What is not given stays.')]
#[IsDestructive]
#[IsIdempotent]
#[Name('update_scheduled_task')]
final class UpdateScheduledTask extends ApiChange
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['task_id' => self::id($schema)->required()->description('From list_scheduled_tasks.'), 'name' => $schema->string()->min(1)->max(255),
            'type' => $schema->string()->enum(['simple', 'cron'])->description('simple: every frequency_in_minutes. cron: by cron_expression in server_timezone.'),
            'frequency_in_minutes' => $schema->integer()->min(1)->max(2_147_483_647), 'cron_expression' => $schema->string()->min(1)->max(255), 'server_timezone' => $schema->string()->min(1)->max(64),
            'grace_time_in_minutes' => $schema->integer()->min(0)->max(2_147_483_647)->description('How late a run may be.'), 'description' => $schema->string()->max(10000)];
    }

    protected function route(array $arguments = []): string
    {
        return 'updateCronCheck';
    }

    #[\Override]
    protected function parameters(array $arguments): array
    {
        return ['cronTask' => $arguments['task_id']];
    }

    #[\Override]
    protected function body(array $arguments): array
    {
        return self::only($arguments, ['name', 'type', 'frequency_in_minutes', 'cron_expression', 'server_timezone', 'grace_time_in_minutes', 'description']);
    }

    #[\Override]
    protected function present(array $body, array $arguments): array
    {
        /** @var array<string, mixed> $body */
        return self::without($body, ['uuid', 'ping_url', 'human_readable_latest_ping_at']);
    }
}
