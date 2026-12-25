<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\Mcp\ApiTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Description('Lists the maintenance windows of a site, latest start first.')]
#[Name('list_maintenance_windows')]
final class ListMaintenanceWindows extends ApiTool
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['site_id' => $schema->integer()->min(1)->required(), 'from' => $schema->string()->description('Windows that start at or after this ISO 8601 time.'), ...$this->pageSchema($schema, 50)];
    }

    protected function route(array $arguments = []): string
    {
        return 'listMaintenancePeriods';
    }

    #[\Override]
    protected function parameters(array $arguments): array
    {
        return ['monitor' => $arguments['site_id'], 'filter' => ['started_at' => self::apiTime($arguments, 'from')]];
    }

    #[\Override]
    protected function present(array $body, array $arguments): array
    {
        return $this->slice(Arr::array($body, 'data'), $arguments);
    }
}
