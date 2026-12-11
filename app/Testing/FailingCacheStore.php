<?php

declare(strict_types=1);

namespace Heptapod\Testing;

use Illuminate\Contracts\Cache\Store;

/** A cache that is down: every operation throws, as an unreachable Redis does. */
final class FailingCacheStore implements Store
{
    public function get($key): never
    {
        throw new \RuntimeException('The cache is unavailable.');
    }

    /** @param array<array-key, mixed> $keys */
    public function many(array $keys): never
    {
        throw new \RuntimeException('The cache is unavailable.');
    }

    public function put($key, $value, $seconds): never
    {
        throw new \RuntimeException('The cache is unavailable.');
    }

    /** @param array<array-key, mixed> $values */
    public function putMany(array $values, $seconds): never
    {
        throw new \RuntimeException('The cache is unavailable.');
    }

    public function increment($key, $value = 1): never
    {
        throw new \RuntimeException('The cache is unavailable.');
    }

    public function decrement($key, $value = 1): never
    {
        throw new \RuntimeException('The cache is unavailable.');
    }

    public function forever($key, $value): never
    {
        throw new \RuntimeException('The cache is unavailable.');
    }

    public function touch($key, $seconds): never
    {
        throw new \RuntimeException('The cache is unavailable.');
    }

    public function forget($key): never
    {
        throw new \RuntimeException('The cache is unavailable.');
    }

    public function flush(): never
    {
        throw new \RuntimeException('The cache is unavailable.');
    }

    public function getPrefix(): string
    {
        return '';
    }
}
