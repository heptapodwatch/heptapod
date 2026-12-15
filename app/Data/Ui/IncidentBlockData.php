<?php

declare(strict_types=1);

namespace Heptapod\Data\Ui;

use Heptapod\Contracts\CheckRunPresentationData;
use Heptapod\Contracts\DeployAttributionData;
use Heptapod\Contracts\PaginationData;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Support\Lazy\ClosureLazy;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The incident block of a check page (`?incident=`, or the check's open incident): one episode, open or resolved.
 * Closures keep nested partial reloads (`incident_block.expanded_notifications`) lazy.
 */
#[TypeScript]
final class IncidentBlockData extends Data
{
    /**
     * @param  ClosureLazy|list<CheckRunData>  $runs  The check's results between first failure and close.
     * @param  ClosureLazy|list<IncidentDeliveryData>  $other_deliveries  Mail of incident events outside the timeline, e.g. missed scheduled tasks.
     * @param  ClosureLazy|list<IncidentTimelineEntryData>  $timeline
     */
    public function __construct(
        public readonly ClosureLazy|IncidentData $incident,
        public readonly ClosureLazy|array $runs,
        public readonly ClosureLazy|string|null $internal_note,
        public readonly ClosureLazy|string|null $note_author,
        public readonly ClosureLazy|string|null $note_updated_at,
        public readonly ClosureLazy|array $other_deliveries,
        public readonly ClosureLazy|PaginationData $other_deliveries_pagination,
        public readonly ClosureLazy|IncidentEvidenceData $evidence,
        public readonly ClosureLazy|bool $alert_preview_available,
        public readonly ClosureLazy|bool $opened_during_maintenance,
        public readonly ClosureLazy|CheckRunPresentationData|null $opening_presentation,
        public readonly ClosureLazy|array $timeline,
        public readonly ClosureLazy|IncidentNotificationPageData|null $expanded_notifications,
        public readonly ClosureLazy|bool $can_snooze,
        public readonly ClosureLazy|bool $can_unsnooze,
        /** The deploy the incident started during or shortly after (InstanceFeature::Deploys); null without one or while off. */
        public readonly ClosureLazy|DeployAttributionData|null $deploy_attribution = null,
    ) {}
}
