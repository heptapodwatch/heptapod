<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\Mcp\ApiTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;

/** Offered while deploys are on (InstanceFeature::Deploys): only then can a token hold `deploys:read`. */
final class ListDeploys extends ApiTool
{
    protected string $name = 'list_deploys';

    protected string $description = 'Lists the deploys reported for a site, newest first.';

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
