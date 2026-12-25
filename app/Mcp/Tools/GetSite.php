<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\Mcp\ApiTool;
use Heptapod\Mcp\SiteAnswer;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Description('Shows one site with every check: its ID, result, last run and snooze. Give site_id or the exact monitored URL. Settings and notes are left out unless asked for.')]
#[Name('get_site')]
final class GetSite extends ApiTool
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['site_id' => self::id($schema)->description('Give this or url.'), 'url' => self::url($schema)->description('The monitored URL exactly as list_sites shows it.'),
            'include_settings' => $schema->boolean()->default(false)->description('Adds the settings of every check.'),
            'include_notes' => $schema->boolean()->default(false)->description('Adds the description and notes people wrote about the site. Only when the user asks for them.')];
    }

    protected function route(array $arguments = []): string
    {
        return isset($arguments['site_id']) ? 'getMonitor' : 'getMonitorByUrl';
    }

    #[\Override]
    protected function parameters(array $arguments): array
    {
        if (isset($arguments['site_id']) === isset($arguments['url'])) {
            throw ValidationException::withMessages(['site_id' => 'Give either site_id or url.']);
        }

        return isset($arguments['site_id']) ? ['monitor' => $arguments['site_id']] : ['url' => $arguments['url']];
    }

    #[\Override]
    protected function present(array $body, array $arguments): array
    {
        /** @var list<array<string, mixed>> $checks */
        $checks = $body['checks'];
        $site = self::only($body, ['id', 'url', 'label', 'group_name', 'client_ref', 'client_name', 'tags', 'summarized_check_result', 'latest_run_date',
            'paused_at', 'resume_at', 'alert_sensitivity', 'repositories', 'server', 'last_deploy', 'deploys_30d', 'created_at', ...($arguments['include_notes'] === true ? ['description', 'notes'] : [])]);

        return [...$site, 'checks' => array_map(static fn (array $check): array => ['id' => $check['id'], 'type' => $check['type'], 'enabled' => $check['enabled'],
            'result' => $check['display_result'], 'last_run_at' => $check['latest_run_ended_at'], 'summary_untrusted' => $check['summary'],
            'snoozed_until' => Arr::get($check, 'active_snooze.ends_at'),
            ...($arguments['include_settings'] === true ? ['settings' => SiteAnswer::settings($check)] : [])], $checks)];
    }
}
