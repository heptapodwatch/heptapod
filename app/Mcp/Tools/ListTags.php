<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\Mcp\ApiTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;

final class ListTags extends ApiTool
{
    protected string $name = 'list_tags';

    protected string $description = 'Lists the tags of the monitored sites and the sites that carry each.';

    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return $this->pageSchema($schema, 50);
    }

    protected function route(array $arguments = []): string
    {
        return 'listTags';
    }

    #[\Override]
    protected function parameters(array $arguments): array
    {
        return [];
    }

    #[\Override]
    protected function present(array $body, array $arguments): array
    {
        return $this->slice(Arr::array($body, 'data'), $arguments, static fn (array $tag): array => ['id' => $tag['id'], 'name' => $tag['name'], 'site_ids' => $tag['sites']]);
    }
}
