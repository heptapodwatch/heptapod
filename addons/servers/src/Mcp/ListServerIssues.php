<?php

declare(strict_types=1);

namespace Heptapod\Addons\Servers\Mcp;

use Heptapod\Contracts\Mcp\ApiTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;

final class ListServerIssues extends ApiTool
{
    protected string $name = 'list_server_issues';

    protected string $description = 'Lists the issues of one server, open and resolved.';

    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['server_id' => $schema->integer()->min(1)->required(), ...$this->pageSchema($schema, 30)];
    }

    protected function route(array $arguments = []): string
    {
        return 'listServerIssues';
    }

    #[\Override]
    protected function parameters(array $arguments): array
    {
        return ['server' => $arguments['server_id'], 'page' => $arguments['page'], 'per_page' => $arguments['per_page']];
    }

    #[\Override]
    protected function present(array $body, array $arguments): array
    {
        return $this->page($body);
    }
}
