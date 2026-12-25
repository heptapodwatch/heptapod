<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\Mcp\ApiTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Description('Lists when a site was down, newest first. Without from and until: the last 24 hours. ended_at is empty while it is still down.')]
#[Name('list_downtime')]
final class ListDowntime extends ApiTool
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['site_id' => $schema->integer()->min(1)->required(), 'from' => $schema->string()->description('ISO 8601 time.'), 'until' => $schema->string()->description('ISO 8601 time.'),
            ...$this->pageSchema($schema, 50)];
    }

    protected function route(array $arguments = []): string
    {
        return 'getDowntime';
    }

    #[\Override]
    protected function parameters(array $arguments): array
    {
        return ['monitor' => $arguments['site_id'],
            'filter' => ['started_at' => self::apiTime($arguments, 'from'), 'ended_at' => self::apiTime($arguments, 'until')]];
    }

    #[\Override]
    protected function present(array $body, array $arguments): array
    {
        return $this->slice(Arr::array($body, 'data'), $arguments, static fn (array $period): array => ['incident_id' => $period['id'], ...self::only($period, ['started_at', 'ended_at'])]);
    }
}
