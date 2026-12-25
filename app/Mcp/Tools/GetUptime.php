<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\Mcp\ApiTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;

final class GetUptime extends ApiTool
{
    protected string $name = 'get_uptime';

    protected string $description = 'Shows the uptime percentage of a site per hour, day or month. Without from and until: the last 24 hours.';

    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['site_id' => $schema->integer()->min(1)->required(), 'split' => $schema->string()->enum(['hour', 'day', 'month'])->default('hour'),
            'from' => $schema->string()->description('ISO 8601 time.'), 'until' => $schema->string()->description('ISO 8601 time.'), ...$this->pageSchema($schema, 100, 500)];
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
