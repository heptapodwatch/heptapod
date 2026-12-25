<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\Mcp\ApiTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Description('Shows one incident: what failed first, what the check sees now, and the timeline with the alerts sent. The internal note is left out unless asked for; note.present says whether there is one.')]
#[Name('get_incident')]
final class GetIncident extends ApiTool
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['incident_id' => $schema->integer()->min(1)->required(),
            'include_note' => $schema->boolean()->default(false)->description('Adds the internal note people wrote. Only when the user asks for it.'),
            'timeline_limit' => $schema->integer()->min(1)->max(200)->default(40), 'timeline_cursor' => $schema->string()->description('timeline_next_cursor of the previous answer.')];
    }

    protected function route(array $arguments = []): string
    {
        return 'getIncident';
    }

    #[\Override]
    protected function parameters(array $arguments): array
    {
        return ['incident' => $arguments['incident_id'], ...self::without($arguments, ['incident_id'])];
    }

    #[\Override]
    protected function present(array $body, array $arguments): array
    {
        /** @var array<string, mixed> $incident */
        $incident = $body['data'];
        foreach (['opening_evidence', 'current_evidence'] as $name) {
            /** @var array<string, mixed>|null $evidence */
            $evidence = $incident[$name];
            $incident[$name] = $evidence === null ? null : self::withoutDisplayText($evidence);
        }

        return self::withoutDisplayText($incident);
    }
}
