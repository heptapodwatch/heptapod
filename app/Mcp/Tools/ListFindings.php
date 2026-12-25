<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\Findings\FindingStatus;
use Heptapod\Contracts\Mcp\ApiTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Description('Lists the single findings behind a check: broken links, mixed content, sitemap entries. Name an incident, or a check with the run_ref that get_run or get_incident returned.')]
#[Name('list_findings')]
final class ListFindings extends ApiTool
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['incident_id' => $schema->integer()->min(1), 'snapshot' => $schema->string()->enum(['opening', 'current'])->description('With incident_id: as it opened (default) or as of the latest run.'),
            'check_id' => $schema->integer()->min(1)->description('Needs run_ref.'), 'run_ref' => $schema->object(static fn (JsonSchema $run): array => ['id' => $run->integer()->required(), 'endedAt' => $run->string()->required()]),
            'status' => $schema->string()->enum(FindingStatus::class), ...$this->cursorSchema($schema, 30, 200)];
    }

    protected function route(array $arguments = []): string
    {
        return 'findings';
    }

    #[\Override]
    protected function present(array $body, array $arguments): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $body['rows'];

        // Without the storage references and the fields a row does not use, a full page stays small.
        return ['source' => $body['source'], 'baseline' => self::only(Arr::array($body, 'baseline'), ['status', 'definition']),
            'rows' => array_map(static fn (array $row): array => array_filter(self::without($row, ['row_ref', 'finding_identity']),
                static fn (mixed $value): bool => $value !== null && $value !== []), $rows), ...self::only($body, ['has_more', 'next_cursor'])];
    }
}
