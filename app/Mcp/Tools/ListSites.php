<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\CheckResult;
use Heptapod\Contracts\Mcp\ApiTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Description('Lists the monitored sites with their overall result and, under not_fine, each check that needs a look with its check_id. For the broken links of a site go straight to list_findings with the check_id of its broken_links check. Use get_site for one site in full.')]
#[Name('list_sites')]
final class ListSites extends ApiTool
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return [...$this->pageSchema($schema, 50),
            'repository_url' => self::url($schema)->description('Only the sites linked to this Git repository.')];
    }

    protected function route(array $arguments = []): string
    {
        return 'listMonitors';
    }

    #[\Override]
    protected function parameters(array $arguments): array
    {
        return ['page' => $arguments['page'], 'per_page' => $arguments['per_page'],
            'filter' => isset($arguments['repository_url']) ? ['repository_url' => $arguments['repository_url']] : null];
    }

    #[\Override]
    protected function present(array $body, array $arguments): array
    {
        return $this->page($body, static function (array $site): array {
            /** @var list<array{id: int, type: string, enabled: bool, display_result: string}> $checks */
            $checks = $site['checks'];
            $enabled = array_filter($checks, static fn (array $check): bool => $check['enabled']);

            return ['id' => $site['id'], 'url' => $site['url'], 'name' => $site['label'], 'client' => $site['client_ref'], 'client_name' => $site['client_name'], 'tags' => $site['tags'],
                'result' => $site['summarized_check_result'], 'paused' => $site['paused_at'] !== null, 'enabled_checks' => count($enabled),
                'not_fine' => array_values(array_map(static fn (array $check): array => ['check_id' => $check['id'], 'type' => $check['type'], 'result' => $check['display_result']],
                    array_filter($enabled, static fn (array $check): bool => $check['display_result'] !== CheckResult::Succeeded->value)))];
        });
    }
}
