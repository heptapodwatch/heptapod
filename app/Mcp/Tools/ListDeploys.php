<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\Mcp\ApiTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Description('Lists the deploys reported for a site, newest first.')]
#[Name('list_deploys')]
final class ListDeploys extends ApiTool
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['site_id' => $schema->integer()->min(1)->required(), ...$this->pageSchema($schema, 25)];
    }

    protected function route(array $arguments = []): string
    {
        return 'listDeploys';
    }

    #[\Override]
    protected function parameters(array $arguments): array
    {
        return ['site' => (string) Arr::integer($arguments, 'site_id'), 'page' => $arguments['page'], 'per_page' => $arguments['per_page']];
    }

    #[\Override]
    protected function present(array $body, array $arguments): array
    {
        return $this->page($body);
    }
}
