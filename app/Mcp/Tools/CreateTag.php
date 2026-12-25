<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\Mcp\ApiChange;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Adds a tag to sites and creates it if it is new. Their other tags stay.')]
#[IsIdempotent]
#[Name('create_tag')]
final class CreateTag extends ApiChange
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['name' => $schema->string()->min(1)->max(255)->required(), 'site_ids' => $schema->array()->items(self::id($schema))->max(200)->unique()];
    }

    protected function route(array $arguments = []): string
    {
        return 'createTag';
    }

    #[\Override]
    protected function body(array $arguments): array
    {
        return ['team_id' => 1, 'name' => $arguments['name'], 'sites' => $arguments['site_ids'] ?? []];
    }

    #[\Override]
    protected function present(array $body, array $arguments): array
    {
        return ['id' => $body['id'], 'name' => $body['name'], 'site_ids' => $body['sites']];
    }
}
