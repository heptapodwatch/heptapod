<?php

declare(strict_types=1);

namespace Heptapod\Actions;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\InstanceFeature;
use Heptapod\Events\LiveSignal;
use Heptapod\Events\Notifications\NotificationLocks;
use Heptapod\Events\OutboxRecorded;
use Heptapod\Models\Deploy;
use Heptapod\Models\Event;
use Heptapod\Models\MaintenancePeriod;
use Heptapod\Models\Site;
use Heptapod\Queries\DeployReader;
use Illuminate\Support\Facades\DB;

/**
 * The alerts of a site's failed deploys (InstanceFeature::Deploys), routed in the Deploys category: a failed finish
 * records `deploy.failed`; once a later deploy clears that failure (DeployReader::attentionSql) one `deploy.recovered`
 * follows. Not an incident. A newer failure replaces an older open one without a recovery. A muting maintenance window
 * suppresses the event as it does a check's; snoozes are per check and do not apply.
 */
final readonly class RecordDeployAlerts
{
    /** The most sites one sweep settles. */
    private const int SweepLimit = 500;

    public function __construct(private DeployReader $deploys) {}

    /** After a finish wrote, inside its transaction: a failed deploy alerts; any other may clear the site's open failure. */
    public function __invoke(int $siteId, ?int $failedDeployId): void
    {
        if (! InstanceFeature::Deploys->enabled()) {
            return;
        }
        $at = CarbonImmutable::now('UTC');
        $site = $this->lockSite($siteId);
        if ($failedDeployId === null) {
            $this->settle($site, $at);
        } else {
            $failed = Deploy::query()->findOrFail($failedDeployId);
            $open = Deploy::query()->where('site_id', $siteId)->whereKeyNot($failedDeployId);
            $open->getQuery()->where('status', 'failed')->whereNull('failure_cleared_at')->update(['failure_cleared_at' => $at->format('Y-m-d H:i:s.uP')]);
            $this->record($site, Deploy::FailedAlert, $at, ['deploy_id' => $failed->id, 'ref' => $failed->ref, 'message' => $failed->message,
                'started_at' => $failed->started_at->utc()->toIso8601String()]);
        }
        LiveSignal::forSite($site);
    }

    /**
     * Each decide run (DispatchNotifications): the sites whose open failure a deploy without a finish cleared since, by an end the
     * uptime checks found (the engine records it) or a grace that passed. Reads the open-failures index only.
     *
     * @return int the sites that recovered
     */
    public function sweep(): int
    {
        if (! InstanceFeature::Deploys->enabled()) {
            return 0;
        }
        $siteIds = DB::table('deploys')->where('status', 'failed')->whereNull('failure_cleared_at')
            ->distinct()->orderBy('site_id')->limit(self::SweepLimit)->pluck('site_id');
        $recovered = 0;
        foreach ($siteIds as $siteId) {
            /** @var int $siteId */
            $recovered += DB::transaction(function () use ($siteId): int {
                $site = $this->lockSite($siteId);
                $settled = $this->settle($site, CarbonImmutable::now('UTC'));
                if ($settled) {
                    LiveSignal::forSite($site);
                }

                return $settled ? 1 : 0;
            });
        }

        return $recovered;
    }

    /** NotificationLocks: deploy alerts have no check, so the site comes first. */
    private function lockSite(int $siteId): Site
    {
        NotificationLocks::sites([$siteId]);

        return Site::query()->findOrFail($siteId);
    }

    /** Clears the site's open failures with one recovery when its deciding deploy no longer needs attention. */
    private function settle(Site $site, CarbonImmutable $at): bool
    {
        $deciding = $this->deploys->deciding([$site->id], $at)[$site->id] ?? null;
        if (! $deciding instanceof Deploy || DeployReader::needsAttention($deciding, $at)) {
            return false;
        }
        $open = Deploy::query()->where('site_id', $site->id);
        $open->getQuery()->where('status', 'failed')->whereNull('failure_cleared_at');
        if ($open->update(['failure_cleared_at' => $at->format('Y-m-d H:i:s.uP')]) === 0) {
            return false;
        }
        $this->record($site, Deploy::RecoveredAlert, $at, ['deploy_id' => $deciding->id, 'ref' => $deciding->ref]);

        return true;
    }

    /** @param array<string, mixed> $payload */
    private function record(Site $site, string $type, CarbonImmutable $at, array $payload): void
    {
        $instant = $at->format('Y-m-d H:i:s.uP');
        $muted = MaintenancePeriod::forSite($site->id, $at)->getQuery()->where('mute_alerts', true)
            ->where('starts_at', '<=', $instant)->where('ends_at', '>', $instant)->exists();
        $event = new Event(['site_id' => $site->id, 'occurred_at' => $at, 'type' => $type, 'payload_version' => 1, 'payload' => $payload,
            'suppressed' => $muted, 'suppression_reason' => $muted ? 'maintenance' : null, 'suppression_evaluated_at' => $at]);
        $event->setRelation('site', $site);
        $event->redactPayload($site);
        $event->save();
        DB::afterCommit(static fn () => event(new OutboxRecorded($event->id)));
    }
}
