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

    /**
     * Each dispatcher start adds a row (hostname:pid), the Rust engine one per owned type (rust-engine:type:host:pid).
     * A running process refreshes its rows every few seconds, so a row older than an hour belongs to a stopped one. The
     * newest row of each engine stays even when old: each measures its own downtime from it, and System health shows the
     * PHP dispatcher's age. The hourly prune keeps the table at about one engine start per type and hour.
     *
     * @return Builder<self>
     */
    public function prunable(): Builder
    {
        $newest = static fn (string $operator) => DB::table('dispatcher_heartbeats')->select('id')
            ->where('id', $operator, 'rust-engine:%')->orderByDesc('last_seen_at')->limit(1);
        $query = self::query();
        $query->getQuery()->where('last_seen_at', '<', now()->subHour())
            ->whereNotIn('id', $newest('not like'))->whereNotIn('id', $newest('like'));

        return $query;
    }
}
