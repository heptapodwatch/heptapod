<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\Mcp\ApiChange;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Description('Runs one check now. The answer only says that the run is queued; get_run with the number of its attempt_ref shows the result. While a run of the check is queued or running, that run answers.')]
#[IsIdempotent]
#[IsOpenWorld]
#[Name('run_check')]
final class RunCheck extends ApiChange
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['check_id' => self::id($schema)->required(), 'idempotency_key' => self::idempotencyKey($schema)];
    }

    protected function route(array $arguments = []): string
    {
        return 'createCheckRun';
    }

    #[\Override]
    protected function parameters(array $arguments): array
    {
        return ['check' => $arguments['check_id']];
    }

    #[\Override]
    protected function present(array $body, array $arguments): array
    {
        return self::only($body, ['attempt_ref', 'check_ref', 'phase', 'requested_at', 'replayed']);
    }
}
