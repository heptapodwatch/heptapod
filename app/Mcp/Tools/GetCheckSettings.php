<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\Mcp\ApiCalls;
use Heptapod\Contracts\Mcp\ApiTool;
use Heptapod\Mcp\CheckSettings;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Description('Shows which settings one check type takes in create_site and update_site, as JSON Schema. The values a site has now are in get_site with include_settings.')]
#[Name('get_check_settings')]
final class GetCheckSettings extends ApiTool
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['check_type' => $schema->string()->enum(array_column(app(CheckRegistry::class)->keys(), 'value'))->required()];
    }

    /** The document is public, but only a caller who can write settings has a use for this. */
    #[\Override]
    protected function offered(ApiCalls $api): bool
    {
        return $api->allows('updateMonitor');
    }

    protected function route(array $arguments = []): string
    {
        return 'getOpenApiDocument';
    }

    #[\Override]
    protected function parameters(array $arguments): array
    {
        return [];
    }

    #[\Override]
    protected function present(array $body, array $arguments): array
    {
        $type = CheckKey::from(Arr::string($arguments, 'check_type'));
        /** @var array<string, array{put?: array<string, mixed>}> $paths */
        $paths = $body['paths'];
        /** @var array<string, array{properties: array<string, mixed>}> $settings */
        $settings = Arr::get($paths['/monitors/{monitor}'], 'put.requestBody.content.application/json.schema.properties');
        $secrets = app(CheckSettings::class)->secrets($type);

        return ['check_type' => $type->value, 'settings' => (object) self::without($settings[$type->value.'_check_settings']['properties'], $secrets), 'only_in_heptapod' => $secrets];
    }
}
