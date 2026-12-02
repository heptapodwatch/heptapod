<?php

declare(strict_types=1);

namespace Heptapod\SystemHealth;

use Carbon\CarbonImmutable;
use Heptapod\Checks\Execution\ExecutionBudget;
use Heptapod\Checks\Execution\WorkerPool;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Support\Facades\Redis;

/**
 * Which pool workers are alive: a Redis sorted set with one member per worker slot (pool, host and supervisord process
 * name such as checks-fast-0), scored by the time it counts as live until. A waiting worker loops every few seconds; a
 * busy one is live until its job's timeout, so a 20-minute crawl is not reported dead. The replacement of a killed
 * worker takes over its slot, so it neither counts twice nor keeps the dead process's job deadline.
 */
final class WorkerHeartbeat
{
    public const string Key = 'heptapod:health:workers';

    /** Seconds a waiting worker stays live after its last loop. */
    public const int LoopSeconds = 90;

    /** Looping is dispatched with until(): this listener must return nothing, or a false return would pause the worker. */
    public function looping(Looping $event): void
    {
        $name = $event->workerOptions?->name;
        if (is_string($name) && isset(WorkerPool::all()[$name])) {
            $this->beat($name, self::LoopSeconds);
        }
    }

    public function processing(JobProcessing $event): void
    {
        $pool = $this->poolOf($event->connectionName, $event->job->getQueue());
        if ($pool instanceof WorkerPool) {
            $this->beat($pool->name, ($event->job->timeout() ?? $pool->timeout) + ExecutionBudget::Grace);
        }
    }

    public function stopping(WorkerStopping $event): void
    {
        $name = $event->workerOptions?->name;
        if (is_string($name) && isset(WorkerPool::all()[$name])) {
            Redis::connection('cache')->command('zrem', [self::Key, $this->member($name)]);
        }
    }

    /** @return array<string, int> live worker processes by pool name */
    public static function live(): array
    {
        $redis = Redis::connection('cache');
        $redis->command('zremrangebyscore', [self::Key, '-inf', '('.CarbonImmutable::now()->getTimestamp()]);
        /** @var list<string> $members */
        $members = $redis->command('zrange', [self::Key, 0, -1]);
        $live = [];
        foreach ($members as $member) {
            $pool = strstr($member, ':', true);
            if ($pool !== false) {
                $live[$pool] = ($live[$pool] ?? 0) + 1;
            }
        }

        return $live;
    }

    private function beat(string $pool, int $seconds): void
    {
        Redis::connection('cache')->command('zadd', [self::Key, CarbonImmutable::now()->addSeconds($seconds)->getTimestamp(), $this->member($pool)]);
    }

    private function member(string $pool): string
    {
        // Outside supervisord (tests, a queue:work started by hand) the process ID is the slot.
        $slot = getenv('SUPERVISOR_PROCESS_NAME');

        return $pool.':'.gethostname().':'.(is_string($slot) && $slot !== '' ? $slot : getmypid());
    }

    private function poolOf(string $connection, ?string $queue): ?WorkerPool
    {
        foreach (WorkerPool::all() as $pool) {
            if ($pool->connection === $connection && in_array($queue, $pool->queues, true)) {
                return $pool;
            }
        }

        return null;
    }
}
