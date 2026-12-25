<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\Mcp\ApiChange;
use Heptapod\Mcp\SiteAnswer;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Description('Resumes a paused site: its checks and alerts start again.')]
#[IsIdempotent]
#[IsOpenWorld]
#[Name('resume_site')]
final class ResumeSite extends ApiChange
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['site_id' => self::id($schema)->required()];
    }

    protected function route(array $arguments = []): string
    {
        return 'resumeMonitor';
    }

    #[\Override]
    protected function parameters(array $arguments): array
    {
        return ['monitor' => $arguments['site_id']];
    }

    #[\Override]
    protected function present(array $body, array $arguments): array
    {
        return SiteAnswer::changed($body);
    }
}
