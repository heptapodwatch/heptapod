<?php

declare(strict_types=1);

namespace Heptapod\Mcp;

use Heptapod\Contracts\Mcp\ApiCalls;

/** What the snooze tools can silence, with the API routes that do it. */
enum SnoozeTarget: string
{
    case Check = 'check';
    case ScheduledTask = 'scheduled_task';
    case Incident = 'incident';
    case Server = 'server';

    /** @return list<string> the targets the caller's token may snooze; servers exist only with their addon */
    public static function offered(ApiCalls $api): array
    {
        return array_values(array_map(static fn (self $target): string => $target->value, array_filter(self::cases(), static fn (self $target): bool => $api->allows($target->snooze()))));
    }

    public function snooze(): string
    {
        return match ($this) {
            self::Check => 'snoozeCheck', self::ScheduledTask => 'snoozeCronCheck', self::Incident => 'internal.snoozeIncident', self::Server => 'snoozeServer',
        };
    }

    public function unsnooze(): string
    {
        return match ($this) {
            self::Check => 'unsnoozeCheck', self::ScheduledTask => 'unsnoozeCronCheck', self::Incident => 'internal.unsnoozeIncident', self::Server => 'unsnoozeServer',
        };
    }

    public function parameter(): string
    {
        return match ($this) {
            self::Check => 'check', self::ScheduledTask => 'cronTask', self::Incident => 'incident', self::Server => 'server',
        };
    }
}
