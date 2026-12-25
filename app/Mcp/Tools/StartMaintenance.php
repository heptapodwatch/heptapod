<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\Mcp\ApiChange;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Starts maintenance of one site now, or plans it with starts_at: its alerts wait until the window ends.')]
#[IsDestructive]
#[IsIdempotent]
#[Name('start_maintenance')]
final class StartMaintenance extends ApiChange
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['site_id' => self::id($schema)->required(), 'minutes' => $schema->integer()->min(1)->max(525600)->default(60)->description('How long it lasts.'),
            'starts_at' => self::time($schema, withOffset: true)->description('Left out: now. ISO 8601 time with an offset.'), 'name' => $schema->string()->max(255), 'idempotency_key' => self::idempotencyKey($schema)];
    }

    protected function route(array $arguments = []): string
    {
        return isset($arguments['starts_at']) ? 'createMaintenancePeriod' : 'startMaintenance';
    }

    #[\Override]
    protected function parameters(array $arguments): array
    {
        return isset($arguments['starts_at']) ? [] : ['monitor' => $arguments['site_id']];
    }

    #[\Override]
    protected function body(array $arguments): array
    {
        $minutes = Arr::integer($arguments, 'minutes');
        $start = self::instant($arguments, 'starts_at');

        return [...self::only($arguments, ['name']), ...($start instanceof CarbonImmutable
            ? ['monitor_id' => $arguments['site_id'], 'starts_at' => $start->format('Y-m-d H:i'), 'ends_at' => $start->addMinutes($minutes)->format('Y-m-d H:i')]
            : ['stop_maintenance_after_seconds' => $minutes * 60])];
    }
}
