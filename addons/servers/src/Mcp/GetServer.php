<?php

declare(strict_types=1);

namespace Heptapod\Addons\Servers\Mcp;

use Heptapod\Contracts\Mcp\ApiTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;

final class GetServer extends ApiTool
{
    protected string $name = 'get_server';

    protected string $description = 'Shows one server: its latest values, thresholds, facts, linked sites and open issues.';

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
