<?php

declare(strict_types=1);

namespace Heptapod\Contracts;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Validate on write, tolerate on read: the previous release must read every value this one stores. A read path
 * maps an unknown stored value to a fallback instead of failing, and says so in the log.
 */
final class StoredValue
{
    /**
     * @template T of \BackedEnum
     *
     * @param  string  $field  a fixed name of the stored field (`sites.icon_backing`), never stored data
     * @param  T  $fallback
     * @return T
     */
    public static function enum(string $field, int|string $value, \BackedEnum $fallback): \BackedEnum
    {
        $case = $fallback::tryFrom($value);
        if ($case instanceof $fallback) {
            return $case;
        }
        self::unknown($field, (string) $value);

        return $fallback;
    }

    /**
     * One warning per field and day, whatever the number of distinct values; the value is logged only as a short hash,
     * because stored data may hold secrets or text a newer release wrote. Logging never fails the read it reports on.
     *
     * @param  string  $field  a fixed name of the stored field, never stored data
     */
    public static function unknown(string $field, string $value): void
    {
        try {
            if (Cache::add('stored-value-unknown:'.$field, true, 86400)) {
                Log::warning('A stored value is unknown to this release; a newer release probably wrote it.',
                    ['field' => $field, 'value_sha256' => substr(hash('sha256', $value), 0, 12)]);
            }
        } catch (\Throwable) {
            // The fallback is the read's answer; a cache or log outage only costs the warning.
        }
    }
}
