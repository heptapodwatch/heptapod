<?php

declare(strict_types=1);

namespace Heptapod\Events\Notifications;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Models\Event;
use Heptapod\Models\Incident;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The incidents a maintenance catch-up reports, read once at send time; every channel's rendered fields (count, checks, since,
 * the mail's open rows, the digest line) come from here. An installed check type that cannot run now
 * (CheckRegistry::unavailableKeys) is not monitored, so its incidents are left out; those of an uninstalled add-on stay (retained alerts).
 */
final readonly class CatchUpIncidents
{
    /**
     * @param  list<Incident>  $incidents  The monitored ones, oldest first.
     * @param  list<Incident>  $excluded  Those of checks that are not monitored.
     */
    private function __construct(public array $incidents, private array $excluded) {}

    public static function of(Event $event, CheckRegistry $registry): self
    {
        $unavailable = $registry->unavailableKeys();
        $linked = Incident::query()->with('check');
        $linked->getQuery()->whereIn('id', static fn (QueryBuilder $links): QueryBuilder => $links->from('maintenance_catch_up_incidents')
            ->select('incident_id')->where('event_id', $event->id))->orderBy('opened_at')->orderBy('id');
        $incidents = [];
        $excluded = [];
        foreach ($linked->get() as $incident) {
            $type = ($incident->check ?? throw new \LogicException('A catch-up incident needs its check.'))->type;
            if (in_array($type, $unavailable, true)) {
                $excluded[] = $incident;
            } else {
                $incidents[] = $incident;
            }
        }

        return new self($incidents, $excluded);
    }

    /** Nothing monitored is left to report: every incident is excluded, or every open one is. */
    public function stopsMonitoring(): bool
    {
        return $this->excluded !== [] && ($this->incidents === []
            || ($this->open() === [] && array_any($this->excluded, static fn (Incident $incident): bool => $incident->resolved_at === null)));
    }

    /** @return list<Incident> The monitored incidents still open, oldest first. */
    public function open(): array
    {
        return array_values(array_filter($this->incidents, static fn (Incident $incident): bool => $incident->resolved_at === null));
    }

    /** @return list<CheckKey> Each monitored check once, oldest incident first. */
    public function checkKeys(): array
    {
        $keys = [];
        foreach ($this->incidents as $incident) {
            $type = ($incident->check ?? throw new \LogicException('A catch-up incident needs its check.'))->type;
            $keys[$type->value] = $type;
        }

        return array_values($keys);
    }

    public function since(): CarbonImmutable
    {
        return ($this->incidents[0] ?? throw new \LogicException('A sent catch-up reports a monitored incident.'))->opened_at;
    }
}
