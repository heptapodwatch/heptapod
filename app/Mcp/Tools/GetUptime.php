<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\Mcp\ApiTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Description('Shows the uptime percentage of a site per hour, day or month. Without from and until: the last 24 hours.')]
#[Name('get_uptime')]
final class GetUptime extends ApiTool
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['site_id' => self::id($schema)->required(), 'split' => $schema->string()->enum(['hour', 'day', 'month'])->default('hour'),
            'from' => self::time($schema), 'until' => self::time($schema), ...$this->pageSchema($schema, 100, 500)];
    }

    protected function route(array $arguments = []): string
    {
        return 'getUptime';
    }

    #[\Override]
    protected function parameters(array $arguments): array
    {
        return ['monitor' => $arguments['site_id'], 'split' => $arguments['split'],
            'filter' => ['started_at' => self::apiTime($arguments, 'from'), 'ended_at' => self::apiTime($arguments, 'until')]];
    }

    #[\Override]
    protected function present(array $body, array $arguments): array
    {
        return $this->slice($body, $arguments);
    }
}
