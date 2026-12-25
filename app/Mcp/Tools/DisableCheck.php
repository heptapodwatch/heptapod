<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\Mcp\ApiChange;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Turns one check of a site off. Its open incident ends.')]
#[IsDestructive]
#[IsIdempotent]
#[Name('disable_check')]
final class DisableCheck extends ApiChange
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['check_id' => self::id($schema)->required()];
    }

    protected function route(array $arguments = []): string
    {
        return 'disableCheck';
    }

    #[\Override]
    protected function parameters(array $arguments): array
    {
        return ['check' => $arguments['check_id']];
    }
}
