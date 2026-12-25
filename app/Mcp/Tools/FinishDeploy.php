<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\Mcp\ApiChange;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Reports that a deploy ended. The first report counts.')]
#[IsIdempotent]
#[Name('finish_deploy')]
final class FinishDeploy extends ApiChange
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['deploy_id' => self::id($schema)->required(), 'status' => $schema->string()->enum(['succeeded', 'failed'])->required()];
    }

    protected function route(array $arguments = []): string
    {
        return 'finishDeploy';
    }

    #[\Override]
    protected function parameters(array $arguments): array
    {
        return ['deploy' => $arguments['deploy_id']];
    }

    #[\Override]
    protected function body(array $arguments): array
    {
        return self::only($arguments, ['status']);
    }
}
