<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\Mcp\ApiChange;
use Heptapod\Mcp\CheckSettings;
use Heptapod\Mcp\SiteAnswer;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Description('Changes a site or the settings of its checks. What is not given stays. Secrets cannot be set here and stay as they are: settings listed in not_changed were left alone.')]
#[IsDestructive]
#[IsIdempotent]
#[IsOpenWorld]
#[Name('update_site')]
final class UpdateSite extends ApiChange
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['site_id' => self::id($schema)->required(), 'url' => self::url($schema)->description('A new address, only one the user gave you.'), 'name' => $schema->string()->pattern('\S')->max(255),
            'client_id' => self::id($schema)->description('Moves the site to this client.'),
            'tags' => $schema->array()->items($schema->string()->min(1)->max(255))->max(50)->description('Replaces all its tags. To add one, use create_tag.'),
            'settings' => $schema->object()->description('Only the settings to change, by check type, as in get_check_settings: {"uptime": {"frequency_value": 5, "frequency_unit": "minute"}}.')];
    }

    protected function route(array $arguments = []): string
    {
        return 'updateMonitor';
    }

    #[\Override]
    protected function parameters(array $arguments): array
    {
        return ['monitor' => $arguments['site_id']];
    }

    #[\Override]
    protected function body(array $arguments): array
    {
        return [...self::only($arguments, ['url', 'client_id', 'tags']), ...(isset($arguments['name']) ? ['friendly_name' => $arguments['name']] : []), ...app(CheckSettings::class)->body($this->settings($arguments))];
    }

    #[\Override]
    protected function present(array $body, array $arguments): array
    {
        $given = $this->settings($arguments);
        /** @var list<array<string, mixed>> $checks */
        $checks = $body['checks'];
        $settings = [];
        foreach ($checks as $check) {
            $type = Arr::string($check, 'type');
            if (array_key_exists($type, $given)) {
                $settings[$type] = SiteAnswer::settings($check);
            }
        }
        $notChanged = app(CheckSettings::class)->notChanged($given);

        return [...SiteAnswer::changed($body), ...($settings === [] ? [] : ['settings' => $settings]), ...($notChanged === [] ? [] : ['not_changed' => $notChanged])];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function settings(array $arguments): array
    {
        /** @var array<string, mixed> $settings */
        $settings = $arguments['settings'] ?? [];

        return $settings;
    }
}
