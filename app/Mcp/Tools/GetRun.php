<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\Mcp\ApiTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;

final class GetRun extends ApiTool
{
    protected string $name = 'get_run';

    protected string $description = 'Shows the receipt of one requested check run: its phase and, once it ended, its result.';

    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['attempt_id' => $schema->integer()->min(1)->required()->description('The number in attempt_ref.')];
    }

    protected function route(array $arguments = []): string
    {
        return 'getRun';
    }

    #[\Override]
    protected function parameters(array $arguments): array
    {
        return ['attemptRef' => 'attempt:'.Arr::integer($arguments, 'attempt_id')];
    }

    #[\Override]
    protected function present(array $body, array $arguments): array
    {
        /** @var array<string, mixed>|null $result */
        $result = $body['result'];

        return [...$body, 'result' => $result === null ? null : self::withoutDisplayText($result)];
    }
}
