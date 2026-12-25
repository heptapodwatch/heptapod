<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Actions\StartDeploy as StartDeployAction;
use Heptapod\Contracts\Mcp\ApiChange;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Reports that a deploy of the site starts now. New alerts of the site wait until grace_until.')]
#[IsDestructive]
#[IsIdempotent]
#[Name('start_deploy')]
final class StartDeploy extends ApiChange
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['site_id' => self::id($schema)->required(), 'ref' => $schema->string()->max(255)->description('Commit, tag or version.'), 'message' => $schema->string()->max(2000),
            'grace_minutes' => $schema->integer()->min(0)->max(StartDeployAction::MaxGraceMinutes)->description('The longest its alerts may wait.'),
            'expects_finish' => $schema->boolean()->default(false)->description('True when finish_deploy follows.'), 'idempotency_key' => self::idempotencyKey($schema)];
    }

    protected function route(array $arguments = []): string
    {
        return 'startDeploy';
    }

    #[\Override]
    protected function body(array $arguments): array
    {
        return ['site' => $arguments['site_id'], ...self::only($arguments, ['ref', 'message', 'grace_minutes', 'expects_finish'])];
    }
}
