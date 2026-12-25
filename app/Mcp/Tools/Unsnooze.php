<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Heptapod\Contracts\Mcp\ApiCalls;
use Heptapod\Contracts\Mcp\ApiChange;
use Heptapod\Mcp\SnoozeTarget;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Ends the snooze of a check, scheduled task, incident or server: its alerts are sent again.')]
#[IsIdempotent]
#[Name('unsnooze')]
final class Unsnooze extends ApiChange
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['target' => $schema->string()->enum(SnoozeTarget::offered(app(ApiCalls::class)))->required(), 'id' => self::id($schema)->required()];
    }

    #[\Override]
    protected function offered(ApiCalls $api): bool
    {
        return SnoozeTarget::offered($api) !== [];
    }

    protected function route(array $arguments = []): string
    {
        return SnoozeTarget::from(Arr::string($arguments, 'target'))->unsnooze();
    }

    #[\Override]
    protected function parameters(array $arguments): array
    {
        return [SnoozeTarget::from(Arr::string($arguments, 'target'))->parameter() => $arguments['id']];
    }

    #[\Override]
    protected function present(array $body, array $arguments): array
    {
        return [...self::only($arguments, ['target', 'id']), 'snoozed_until' => null];
    }
}
