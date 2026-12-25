<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\Mcp\ApiChange;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Adds a scheduled task (cron job) that the site must report. Its secret ping address is not in the answer: the user copies it from the cron check of the site in Heptapod.')]
#[IsIdempotent]
#[Name('create_scheduled_task')]
final class CreateScheduledTask extends ApiChange
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['site_id' => self::id($schema)->required(), 'name' => $schema->string()->min(1)->max(255)->required(),
            'type' => $schema->string()->enum(['simple', 'cron'])->required()->description('simple: every frequency_in_minutes. cron: by cron_expression in server_timezone.'),
            'frequency_in_minutes' => $schema->integer()->min(1)->max(2_147_483_647), 'cron_expression' => $schema->string()->min(1)->max(255), 'server_timezone' => $schema->string()->min(1)->max(64),
            'grace_time_in_minutes' => $schema->integer()->min(0)->max(2_147_483_647)->description('How late a run may be.'), 'description' => $schema->string()->max(10000),
            'idempotency_key' => self::idempotencyKey($schema)];
    }

    protected function route(array $arguments = []): string
    {
        return 'createCronCheck';
    }

    #[\Override]
    protected function parameters(array $arguments): array
    {
        return ['monitor' => $arguments['site_id']];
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
