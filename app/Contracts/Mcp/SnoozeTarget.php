<?php

declare(strict_types=1);

namespace Heptapod\Contracts\Mcp;

use Carbon\CarbonImmutable;

/**
 * A kind of thing the MCP tools snooze and unsnooze can silence, with the API routes that do it. An addon binds its own and
 * tags it: `$this->app->tag([...], SnoozeTarget::class)`.
 */
final readonly class SnoozeTarget
{
    /**
     * @param  string  $name  what an assistant calls it
     * @param  string  $parameter  the routes' path parameter for its ID
     * @param  bool  $takesTime  whether the snooze route takes the end itself (snooze_until), not only minutes from now
     */
    public function __construct(public string $name, public string $parameter, public string $snooze, public string $unsnooze, private bool $takesTime) {}

    /** @return array<string, int|string> the body of a snooze until a time ahead; in minutes it is never too short */
    public function until(CarbonImmutable $until): array
    {
        return $this->takesTime ? ['snooze_until' => $until->toIso8601String()] : ['minutes' => (int) ceil(CarbonImmutable::now('UTC')->diffInSeconds($until) / 60)];
    }
}
