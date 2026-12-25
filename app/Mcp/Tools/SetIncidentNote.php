<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\Mcp\ApiChange;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Writes the internal note of an incident. If it has one, the call fails with note_exists and that note: show it to the user, and set replace only when they want it replaced.')]
#[IsDestructive]
#[IsIdempotent]
#[Name('set_incident_note')]
final class SetIncidentNote extends ApiChange
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['incident_id' => self::id($schema)->required(), 'note' => $schema->string()->min(1)->max(10000)->required(), 'replace' => $schema->boolean()->default(false)];
    }

    protected function route(array $arguments = []): string
    {
        return 'internal.saveIncidentNote';
    }

    #[\Override]
    protected function parameters(array $arguments): array
    {
        return ['incident' => $arguments['incident_id']];
    }

    #[\Override]
    protected function body(array $arguments): array
    {
        return self::only($arguments, ['note', 'replace']);
    }

    #[\Override]
    protected function present(array $body, array $arguments): array
    {
        return ['incident_id' => $arguments['incident_id'], ...$body];
    }
}
