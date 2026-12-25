<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\Mcp\ApiTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Description('Lists the scheduled tasks (cron jobs) a site reports, with the latest result of each. Their secret ping addresses are never shown.')]
#[Name('list_scheduled_tasks')]
final class ListScheduledTasks extends ApiTool
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['site_id' => $schema->integer()->min(1)->required(), ...$this->pageSchema($schema, 25)];
    }

    protected function route(array $arguments = []): string
    {
        return 'listCronChecks';
    }

    #[\Override]
    protected function parameters(array $arguments): array
    {
        return ['monitor' => $arguments['site_id']];
    }

    #[\Override]
    protected function present(array $body, array $arguments): array
    {
        return $this->slice(Arr::array($body, 'data'), $arguments, static fn (array $task): array => self::without($task, ['uuid', 'ping_url', 'human_readable_latest_ping_at']));
    }
}
