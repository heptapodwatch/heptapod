<?php

declare(strict_types=1);

namespace Heptapod\Mcp\Tools;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\Mcp\ApiCalls;
use Heptapod\Contracts\Mcp\ApiChange;
use Heptapod\Mcp\SnoozeTargets;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Silences the alerts of a check, a scheduled task or a server until a time, at most a year ahead, and replaces an earlier snooze. For an incident it silences only the reminders. Checks keep running.')]
#[IsDestructive]
#[IsIdempotent]
#[Name('snooze')]
final class Snooze extends ApiChange
{
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return ['target' => $schema->string()->enum(array_keys(app(SnoozeTargets::class)->offered()))->required(), 'id' => self::id($schema)->required()->description('The ID of that check, task, incident or server.'),
            'until' => self::time($schema, withOffset: true)->required()];
    }

    #[\Override]
    protected function offered(ApiCalls $api): bool
    {
        return app(SnoozeTargets::class)->offered() !== [];
    }

    protected function route(array $arguments = []): string
    {
        return app(SnoozeTargets::class)->named($arguments)->snooze;
    }

    #[\Override]
    protected function parameters(array $arguments): array
    {
        return [app(SnoozeTargets::class)->named($arguments)->parameter => $arguments['id']];
    }

    #[\Override]
    protected function body(array $arguments): array
    {
        $until = self::instant($arguments, 'until');
        if (! $until instanceof CarbonImmutable || $until->lessThanOrEqualTo(CarbonImmutable::now('UTC'))) {
            throw ValidationException::withMessages(['until' => 'until must be in the future.']);
        }

        return app(SnoozeTargets::class)->named($arguments)->until($until);
    }

    #[\Override]
    protected function present(array $body, array $arguments): array
    {
        return [...self::only($arguments, ['target', 'id']), 'snoozed_until' => $body['snoozed_until'] ?? Arr::get($body, 'active_snooze.ends_at')];
    }
}
