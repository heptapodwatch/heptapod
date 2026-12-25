<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\Mcp\ApiChange;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Description('Turns one check of a site on. A type that get_site does not list has no check yet: add it with update_site and empty settings, such as {"lighthouse": {}}, then turn on the check_id it returns.')]
#[IsIdempotent]
#[IsOpenWorld]
#[Name('enable_check')]
final class EnableCheck extends ApiChange
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['check_id' => self::id($schema)->required()];
    }

    protected function route(array $arguments = []): string
    {
        return 'enableCheck';
    }

    #[\Override]
    protected function parameters(array $arguments): array
    {
        return ['check' => $arguments['check_id']];
    }
}
