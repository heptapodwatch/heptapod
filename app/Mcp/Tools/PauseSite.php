<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\Mcp\ApiChange;
use Heptapod\Mcp\SiteAnswer;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Pauses a site: its checks and alerts stop and its open incidents end. It resumes at resume_at, or without one only when someone resumes it.')]
#[IsDestructive]
#[IsIdempotent]
#[Name('pause_site')]
final class PauseSite extends ApiChange
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['site_id' => self::id($schema)->required(), 'resume_at' => self::time($schema, withOffset: true)];
    }

    protected function route(array $arguments = []): string
    {
        return 'pauseMonitor';
    }

    #[\Override]
    protected function parameters(array $arguments): array
    {
        return ['monitor' => $arguments['site_id']];
    }

    #[\Override]
    protected function body(array $arguments): array
    {
        return self::only($arguments, ['resume_at']);
    }

    #[\Override]
    protected function present(array $body, array $arguments): array
    {
        return SiteAnswer::changed($body);
    }
}
