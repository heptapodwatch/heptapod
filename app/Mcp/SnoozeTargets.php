<?php

declare(strict_types=1);

namespace Heptapod\Mcp;

use Heptapod\Contracts\Mcp\ApiCalls;
use Heptapod\Contracts\Mcp\SnoozeTarget;

/** What the caller's token may snooze: checks, scheduled tasks and incidents of core, and what addons add. */
final readonly class SnoozeTargets
{
    public function __construct(private ApiCalls $api) {}

    /** @return array<string, SnoozeTarget> by name */
    public function offered(): array
    {
        $targets = [new SnoozeTarget('check', 'check', 'snoozeCheck', 'unsnoozeCheck', takesTime: true),
            new SnoozeTarget('scheduled_task', 'cronTask', 'snoozeCronCheck', 'unsnoozeCronCheck', takesTime: false),
            new SnoozeTarget('incident', 'incident', 'internal.snoozeIncident', 'internal.unsnoozeIncident', takesTime: false)];
        foreach (app()->tagged(SnoozeTarget::class) as $target) {
            $targets[] = $target instanceof SnoozeTarget ? $target : throw new \LogicException('Only a SnoozeTarget may carry its tag.');
        }

        return array_column(array_filter($targets, fn (SnoozeTarget $target): bool => $this->api->allows($target->snooze)), null, 'name');
    }

    /** @param array<string, mixed> $arguments checked against the names offered() gives the schema */
    public function named(array $arguments): SnoozeTarget
    {
        $name = $arguments['target'] ?? null;

        return $this->offered()[is_string($name) ? $name : ''] ?? throw new \LogicException('The schema of the tool names only offered targets.');
    }
}
