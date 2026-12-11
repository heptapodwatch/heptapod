<?php

declare(strict_types=1);

namespace Heptapod\Settings;

use Heptapod\Contracts\StoredValue;
use Spatie\LaravelSettings\SettingsCasts\SettingsCast;

/**
 * An enum setting a newer release may have saved with a case unknown here: it reads as the fallback (StoredValue)
 * instead of failing the whole settings group. InstanceSettings::save() writes only changed settings, so the fallback is
 * never written over the stored value.
 */
final readonly class StoredEnumCast implements SettingsCast
{
    public function __construct(private string $field, private \BackedEnum $fallback) {}

    public function get(mixed $payload): \BackedEnum
    {
        if (! is_string($payload) && ! is_int($payload)) {
            throw new \UnexpectedValueException('Stored enum settings are strings or integers.');
        }

        return StoredValue::enum($this->field, $payload, $this->fallback);
    }

    public function set(mixed $payload): int|string
    {
        if (! $payload instanceof $this->fallback) {
            throw new \InvalidArgumentException('Expected a '.$this->fallback::class.' case.');
        }

        return $payload->value;
    }
}
