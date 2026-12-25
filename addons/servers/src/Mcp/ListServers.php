<?php

declare(strict_types=1);

namespace Heptapod\Addons\Servers\Mcp;

use Heptapod\Addons\Servers\ServerReader;
use Heptapod\Addons\Servers\ServerState;
use Heptapod\Contracts\Mcp\ApiTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;

final class ListServers extends ApiTool
{
    protected string $name = 'list_servers';

    protected string $description = 'Lists the monitored servers with their state and latest values.';

    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['state' => $schema->string()->enum([ServerReader::NeedsAttention, ...array_column(ServerState::cases(), 'value')]), ...$this->pageSchema($schema, 20)];
    }

    protected function route(array $arguments = []): string
    {
        return 'listServers';
    }

    #[\Override]
    protected function parameters(array $arguments): array
    {
        return ['page' => $arguments['page'], 'per_page' => $arguments['per_page'], 'filter' => isset($arguments['state']) ? ['state' => $arguments['state']] : null];
    }

    #[\Override]
    protected function present(array $body, array $arguments): array
    {
        return $this->page($body);
    }
}
