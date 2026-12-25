<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\Mcp\ApiTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Description('Lists the runs of one check of a site, newest first: when it ran and what came out. To see what a broken_links, mixed_content or sitemap run found, pass its run_ref to list_findings.')]
#[Name('list_check_runs')]
final class ListCheckRuns extends ApiTool
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['site_id' => self::id($schema)->required(), 'check_type' => $schema->string()->enum(CheckKey::class)->required(),
            'result' => $schema->string()->enum(['succeeded', 'warning', 'failed'])->description('failed also covers check errors.'),
            'from' => self::time($schema), 'until' => self::time($schema), ...$this->pageSchema($schema, 50)];
    }

    protected function route(array $arguments = []): string
    {
        return 'listCheckRuns';
    }

    #[\Override]
    protected function parameters(array $arguments): array
    {
        return ['monitor' => $arguments['site_id'], 'checkType' => $arguments['check_type'], 'page' => $arguments['page'], 'per_page' => $arguments['per_page'],
            'filter' => ['started_after' => self::apiTime($arguments, 'from'), 'started_before' => self::apiTime($arguments, 'until'), 'result' => $arguments['result'] ?? null]];
    }

    #[\Override]
    protected function present(array $body, array $arguments): array
    {
        return $this->page($body, static fn (array $run): array => self::only($run, ['check_id', 'result', 'started_at', 'run_ref']));
    }
}
