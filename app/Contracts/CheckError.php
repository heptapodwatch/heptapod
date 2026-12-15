<?php

declare(strict_types=1);

namespace Heptapod\Contracts;

use Illuminate\Validation\ValidationException;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** Engine exception/timeout diagnostics; redact credential content before constructing. */
#[TypeScript]
final class CheckError extends Data
{
    /** Rows before the engine's error codes (RunErrorCode) stored a PHP class name; these are the ones a reader branches on. */
    private const array LegacyClassCodes = [
        'Heptapod\Contracts\ReclassifiedCheckError' => 'reclassified_check_error',
        ValidationException::class => 'validation_failed',
    ];

    /** @param string $code the engine's RunErrorCode (engine/crates/core/src/types.rs) */
    public function __construct(public readonly string $code, public readonly string $message) {}

    /** The error code of a stored `check_runs.error`, read from a legacy class name for older rows. */
    public static function codeOf(?string $error): ?string
    {
        $decoded = $error === null ? null : json_decode($error, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            return null;
        }
        if (is_string($decoded['code'] ?? null)) {
            return $decoded['code'];
        }

        return is_string($decoded['class'] ?? null) ? self::LegacyClassCodes[$decoded['class']] ?? null : null;
    }
}
