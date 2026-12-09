<?php

declare(strict_types=1);

namespace Heptapod\Checks\Execution;

use Heptapod\Contracts\CheckRegistry;
use InvalidArgumentException;

/** One queue worker pool of config/workers.php: `processes` identical `php artisan queue:work` processes. */
final readonly class WorkerPool
{
    /**
     * @param  non-empty-list<string>  $queues  in priority order
     * @param  list<int>  $backoff
     */
    public function __construct(
        public string $name,
        public string $connection,
        public array $queues,
        public int $processes,
        public int $memory,
        public int $tries,
        public int $timeout,
        public int $sleep = 3,
        public array $backoff = [],
        public int $nice = 0,
    ) {}

    /** @return array<string, self> by pool name */
    public static function all(): array
    {
        $pools = [];
        foreach (config()->array('workers.pools') as $name => $options) {
            if (! is_string($name) || ! self::isLiteral($name) || ! is_array($options)) {
                throw new InvalidArgumentException('workers.pools must map literal pool names to options.');
            }
            $queues = $options['queue'] ?? null;
            $backoff = $options['backoff'] ?? [];
            if (! is_array($queues) || $queues === [] || ! array_is_list($queues) || ! array_all($queues, self::isLiteral(...))
                || ! is_string($options['connection'] ?? null) || ! self::isLiteral($options['connection'])
                || ! is_array($backoff) || ! array_is_list($backoff) || ! array_all($backoff, static fn (mixed $seconds): bool => is_int($seconds) && $seconds >= 0)) {
                throw new InvalidArgumentException("Worker pool {$name} needs a literal connection, a non-empty queue list and integer backoff seconds.");
            }
            $integer = static function (string $key, int $minimum, ?int $default = null) use ($name, $options): int {
                $value = $options[$key] ?? $default;
                if (! is_int($value) || $value < $minimum) {
                    throw new InvalidArgumentException("Worker pool {$name} option {$key} must be an integer of at least {$minimum}.");
                }

                return $value;
            };
            /** @var non-empty-list<string> $queues */
            /** @var list<int> $backoff */
            $pools[$name] = new self($name, $options['connection'], $queues, $integer('processes', 0), $integer('memory', 1), $integer('tries', 1), $integer('timeout', 1), $integer('sleep', 0, 3), $backoff, $integer('nice', 0, 0));
        }

        return $pools;
    }

    /**
     * Check types whose queue no PHP worker reads, because every pool serving it runs 0 processes.
     *
     * @return list<string>
     */
    public static function checkTypesWithoutWorkers(CheckRegistry $registry): array
    {
        $servedQueues = [];
        foreach (self::all() as $pool) {
            if ($pool->processes > 0) {
                $servedQueues = [...$servedQueues, ...$pool->queues];
            }
        }
        $types = [];
        foreach ($registry->keys() as $key) {
            if (! in_array($registry->definition($key)->queue, $servedQueues, true)) {
                $types[] = $key->value;
            }
        }

        return $types;
    }

    /**
     * The `artisan queue:work` arguments of one process of this pool.
     *
     * @return list<string>
     */
    public function workArguments(): array
    {
        return [
            'queue:work', $this->connection, '--name='.$this->name, '--queue='.implode(',', $this->queues),
            '--memory='.$this->memory, '--timeout='.$this->timeout, '--tries='.$this->tries, '--sleep='.$this->sleep,
            ...($this->backoff === [] ? [] : ['--backoff='.implode(',', $this->backoff)]),
            // One JSON line per job event is written at once, so lines of parallel workers never interleave in the log.
            '--json',
        ];
    }

    private static function isLiteral(mixed $name): bool
    {
        return is_string($name) && preg_match('/^[a-z0-9][a-z0-9-]*$/D', $name) === 1;
    }
}
