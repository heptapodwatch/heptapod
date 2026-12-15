<?php

declare(strict_types=1);

namespace Heptapod\Models;

use Carbon\CarbonImmutable;
use Database\Factories\DispatcherHeartbeatFactory;
use Illuminate\Database\Eloquent\Attributes\DateFormat;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\WithoutIncrementing;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** @property CarbonImmutable $last_seen_at */
#[DateFormat('Y-m-d H:i:s.uP')]
#[Unguarded]
#[WithoutIncrementing]
#[WithoutTimestamps]
final class DispatcherHeartbeat extends Model
{
    /** @use HasFactory<DispatcherHeartbeatFactory> */
    use HasFactory;

    use MassPrunable;

    #[\Override]
    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['last_seen_at' => 'immutable_datetime'];
    }

    /** The check engine's last dispatcher tick: it beats every few seconds while it runs. */
    public static function newestSeenAt(): ?CarbonImmutable
    {
        $query = self::query();
        $query->getQuery()->orderByDesc('last_seen_at');

        return $query->first()?->last_seen_at;
    }

    /**
     * Each engine start adds one row per check type (rust-engine:type:host:pid), refreshed every few seconds, so a row
     * older than an hour belongs to a stopped one. The newest row stays even when old: System health measures the
     * engine's downtime from it. The hourly prune keeps the table at about one engine start per type and hour.
     *
     * @return Builder<self>
     */
    public function prunable(): Builder
    {
        $query = self::query();
        $query->getQuery()->where('last_seen_at', '<', now()->subHour())
            ->whereNotIn('id', DB::table('dispatcher_heartbeats')->select('id')->orderByDesc('last_seen_at')->limit(1));

        return $query;
    }
}
