<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\Mcp\ApiCalls;
use Heptapod\Contracts\Mcp\ApiChange;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Ends all maintenance that is running for a site now, whoever started it. In a window shared with other sites only this site leaves. Planned windows stay. ended lists the windows; it is empty when none was running.')]
#[IsDestructive]
#[IsIdempotent]
#[Name('end_maintenance')]
final class EndMaintenance extends ApiChange
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['site_id' => self::id($schema)->required()];
    }

    protected function route(array $arguments = []): string
    {
        return 'stopMaintenance';
    }

    #[\Override]
    protected function parameters(array $arguments): array
    {
        return ['monitor' => $arguments['site_id']];
    }

    /** The API ends the windows without naming them, so what is running is read first, by a token that may. */
    #[\Override]
    protected function answer(ApiCalls $api, array $arguments): array
    {
        $running = null;
        if ($api->allows('listMaintenancePeriods')) {
            $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');
            /** @var list<array{id: int, name: string|null, starts_at: string, ends_at: string, shared: bool}> $windows */
            $windows = $api->call('listMaintenancePeriods', $this->parameters($arguments))['data'];
            $running = array_values(array_filter($windows, static fn (array $window): bool => $window['starts_at'] <= $now && $window['ends_at'] > $now));
        }
        parent::answer($api, $arguments);

        return ['site_id' => $arguments['site_id'], ...($running === null ? [] : ['ended' => array_map(static fn (array $window): array => self::only($window, ['id', 'name', 'starts_at', 'shared']), $running)])];
    }
}
