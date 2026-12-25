<?php

declare(strict_types=1);

namespace Heptapod\Addons\Servers\Mcp;

use Heptapod\Contracts\Mcp\ApiTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Description('Shows one server: its latest values, thresholds, facts, linked sites and open issues.')]
#[Name('get_server')]
final class GetServer extends ApiTool
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['server_id' => $schema->integer()->min(1)->required()];
    }

    protected function route(array $arguments = []): string
    {
        return 'getServer';
    }

    #[\Override]
    protected function parameters(array $arguments): array
    {
        return ['server' => $arguments['server_id']];
    }
}
