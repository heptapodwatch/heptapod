<?php

declare(strict_types=1);

namespace Heptapod\Events\Notifications;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\Notifications\AlertSeverity;
use Heptapod\Enums\NotificationCategory;
use Heptapod\Models\Event;
use Heptapod\Models\Site;

/** What routing needs to know about one event: built from a real event, or from an explanation exemplar. */
final readonly class RoutingContext
{
    public function __construct(
        public Site $site,
        public NotificationCategory $category,
        public AlertSeverity $severity,
        public bool $critical,
        public ?CarbonImmutable $notBefore,
        public ?CheckKey $filterCheckType = null,
    ) {}

    /** Null when the event is not routed. */
    public static function fromEvent(Event $event): ?self
    {
        $site = $event->site;
        $category = NotificationCategory::of($event);
        if ($site === null || ! $category instanceof NotificationCategory) {
            return null;
        }
        $types = app(NotificationEventTypes::class);

        // Recoveries follow the opening delivery, even after the channel's selection changes.
        $filterCheckType = match ($category) {
            NotificationCategory::System, NotificationCategory::Report, NotificationCategory::Recovery => null,
            default => $event->check_type ?? $event->check?->type,
        };

        $severity = $types->severity($event);
        $delay = UptimeAlertEpisode::notBefore($event) ?? AlertConfirmation::notBefore($event);
        $deploy = DeployGrace::notBefore($event, $severity);
        // The later of the two: the alert waits for both.
        $notBefore = $deploy instanceof CarbonImmutable && (! $delay instanceof CarbonImmutable || $deploy->greaterThan($delay)) ? $deploy : $delay;

        return new self($site, $category, $severity, $types->critical($event), $notBefore, $filterCheckType);
    }
}
