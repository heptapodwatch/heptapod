<?php

declare(strict_types=1);

namespace Heptapod\Models;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\DeployEndSource;
use Heptapod\Contracts\DeployStatus;
use Illuminate\Database\Eloquent\Attributes\DateFormat;
use Illuminate\Database\Eloquent\Attributes\Guarded;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A deploy of a site, reported through the API (InstanceFeature::Deploys). An event, not a window: the site's alerts wait
 * until grace_until (DeployGrace), and charts and the incident timeline show it as context.
 *
 * @property int $id
 * @property int $site_id
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable|null $finished_at the finish, or for a start-only deploy the end its uptime checks showed (end_source)
 * @property CarbonImmutable $grace_until
 * @property string|null $ref
 * @property string|null $message
 * @property int|null $created_by_token_id
 * @property bool $expects_finish
 * @property DeployStatus|null $status Succeeded or Failed, set only by a finish
 * @property DeployEndSource|null $end_source
 * @property CarbonImmutable|null $failure_cleared_at a failed deploy: when a later deploy cleared it, or a newer failure replaced it (RecordDeployAlerts)
 */
#[DateFormat('Y-m-d H:i:s.uP')]
#[Guarded(['id'])]
#[WithoutTimestamps]
final class Deploy extends Model
{
    /** The event types of a site's failed deploy and of the later deploy that clears it (RecordDeployAlerts). */
    public const string FailedAlert = 'deploy.failed';

    public const string RecoveredAlert = 'deploy.recovered';

    public const array AlertTypes = [self::FailedAlert, self::RecoveredAlert];

    protected function casts(): array
    {
        return ['started_at' => 'immutable_datetime', 'finished_at' => 'immutable_datetime', 'grace_until' => 'immutable_datetime',
            'expects_finish' => 'boolean', 'status' => DeployStatus::class, 'end_source' => DeployEndSource::class, 'failure_cleared_at' => 'immutable_datetime'];
    }

    /** The finish's status; NotFinished once the grace of a deploy that expects a finish ended without one; null otherwise. */
    public function outcome(CarbonImmutable $now): ?DeployStatus
    {
        return $this->status ?? ($this->expects_finish && $this->finished_at === null && $this->grace_until <= $now ? DeployStatus::NotFinished : null);
    }

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }
}
