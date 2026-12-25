<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\Mcp\ApiChange;
use Heptapod\Mcp\CheckSettings;
use Heptapod\Mcp\SiteAnswer;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Description('Adds a site, and Heptapod starts to request its address. Only an address the user gave you. An address that is monitored already is refused.')]
#[IsIdempotent]
#[IsOpenWorld]
#[Name('create_site')]
final class CreateSite extends ApiChange
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        $registry = app(CheckRegistry::class);
        $types = array_values(array_filter($registry->keys(), $registry->isAvailable(...)));
        $recommended = array_filter($types, static fn (CheckKey $type): bool => $registry->get($type)->definition()->recommended);

        return ['url' => self::url($schema)->required(), 'name' => $schema->string()->pattern('\S')->max(255), 'client_id' => self::id($schema)->description('From list_clients. Left out: the site belongs to no client.'),
            'tags' => $schema->array()->items($schema->string()->min(1)->max(255))->max(50),
            'checks' => $schema->array()->items($schema->string()->enum(array_column($types, 'value')))->unique()
                ->description('Exactly the checks to turn on. Left out: '.implode(', ', array_column($recommended, 'value')).'.'),
            'settings' => $schema->object()->description('Check settings by check type, as in get_check_settings: {"uptime": {"frequency_value": 5, "frequency_unit": "minute"}}. Left out: the defaults.')];
    }

    protected function route(array $arguments = []): string
    {
        return 'createMonitor';
    }

    #[\Override]
    protected function body(array $arguments): array
    {
        /** @var array<string, mixed> $settings */
        $settings = $arguments['settings'] ?? [];

        return ['team_id' => 1, 'type' => 'http', ...self::only($arguments, ['url', 'client_id', 'tags', 'checks']), ...(isset($arguments['name']) ? ['friendly_name' => $arguments['name']] : []),
            ...app(CheckSettings::class)->body($settings)];
    }

    #[\Override]
    protected function present(array $body, array $arguments): array
    {
        return SiteAnswer::changed($body);
    }
}
