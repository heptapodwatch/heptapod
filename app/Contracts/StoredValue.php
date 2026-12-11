<?php

declare(strict_types=1);

namespace Heptapod\Contracts;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Validate on write, tolerate on read: the previous release must read every value this one stores. A read path
 * maps an unknown stored value to a fallback instead of failing, and says so in the log once a day per value.
 */
final class StoredValue
{
    /**
     * @template T of \BackedEnum
     *
     * @param  T  $fallback
     * @return T
     */
    public static function enum(int|string $value, \BackedEnum $fallback): \BackedEnum
    {
        $case = $fallback::tryFrom($value);
        if ($case instanceof $fallback) {
            return $case;
        }
        self::unknown($fallback::class, (string) $value);

        return $fallback;
    }

    /** Logs a stored value (enum case, config key) this release does not know; every read repeats it, so once a day. */
    public static function unknown(string $kind, string $value): void
    {
        if (Cache::add('stored-value-unknown:'.hash('sha256', $kind."\0".$value), true, 86400)) {
            Log::warning('A stored value is unknown to this release; a newer release probably wrote it.', ['kind' => $kind, 'value' => $value]);
        }
    }
}
