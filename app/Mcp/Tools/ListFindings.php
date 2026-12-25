<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\Findings\FindingStatus;
use Heptapod\Contracts\Mcp\ApiTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Description('Lists each broken URL and the page it is on, for a broken_links, mixed_content or sitemap check. Needs only the check_id, which list_sites shows under not_fine; use it even when that check shows a check error, since the newest run with findings answers. source.run names that run, newer_run a later one that could not check. Ignored URLs are left out, as on the site page; ignored_count says how many. A run_ref or the opening snapshot of an incident shows everything found then.')]
#[Name('list_findings')]
final class ListFindings extends ApiTool
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['incident_id' => self::id($schema), 'snapshot' => $schema->string()->enum(['opening', 'current'])->description('With incident_id: as it opened (default) or as of the latest run.'),
            'check_id' => self::id($schema)->description('Give this or incident_id.'),
            'run_ref' => $schema->object(static fn (JsonSchema $run): array => ['id' => self::id($run)->required(), 'endedAt' => $run->string()->min(1)->required()])->withoutAdditionalProperties()
                ->description('With check_id: one earlier run, exactly as list_check_runs or get_run returned it.'),
            'status' => $schema->string()->enum(FindingStatus::class), ...$this->cursorSchema($schema, 30, 200)];
    }

    protected function route(array $arguments = []): string
    {
        return 'findings';
    }

    #[\Override]
    protected function parameters(array $arguments): array
    {
        // The API hides ignored URLs for a check alone. What an incident's check finds now is the same question.
        return ($arguments['snapshot'] ?? null) === 'current' ? [...$arguments, 'view' => 'current'] : $arguments;
    }

    #[\Override]
    protected function present(array $body, array $arguments): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $body['rows'];

        // Without the storage references and the fields a row does not use, a full page stays small.
        return [...self::only($body, ['source', 'newer_run', 'ignored_count']), 'baseline' => self::only(Arr::array($body, 'baseline'), ['status', 'definition']),
            'rows' => array_map(static fn (array $row): array => array_filter(self::without($row, ['row_ref', 'finding_identity']),
                static fn (mixed $value): bool => $value !== null && $value !== []), $rows), ...self::only($body, ['has_more', 'next_cursor'])];
    }
}
