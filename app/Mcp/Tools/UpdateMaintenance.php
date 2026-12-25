<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\Mcp\ApiChange;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Changes the times of a maintenance window of one site that has not ended. A window shared by a client or a tag can only be changed in Heptapod itself.')]
#[IsDestructive]
#[IsIdempotent]
#[Name('update_maintenance')]
final class UpdateMaintenance extends ApiChange
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['window_id' => self::id($schema)->required()->description('From list_maintenance_windows.'), 'starts_at' => self::time($schema, withOffset: true)->required(), 'ends_at' => self::time($schema, withOffset: true)->required(),
            'name' => $schema->string()->max(255)];
    }

    protected function route(array $arguments = []): string
    {
        return 'updateMaintenancePeriod';
    }

    #[\Override]
    protected function parameters(array $arguments): array
    {
        return ['maintenancePeriod' => $arguments['window_id']];
    }

    #[\Override]
    protected function body(array $arguments): array
    {
        return ['starts_at' => self::instant($arguments, 'starts_at')?->format('Y-m-d H:i'), 'ends_at' => self::instant($arguments, 'ends_at')?->format('Y-m-d H:i'), ...self::only($arguments, ['name'])];
    }
}
