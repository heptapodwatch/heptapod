<?php

declare(strict_types=1);

namespace Heptapod\Casts;

use Heptapod\Contracts\StoredValue;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * An enum column without a CHECK constraint: an unknown stored value reads as the fallback case (StoredValue), while
 * writes still accept only known cases. Usage: `StoredEnum::class.':'.Enum::class.','.Enum::Fallback->value`.
 *
 * @implements CastsAttributes<\BackedEnum|null, \BackedEnum|string|null>
 */
final class StoredEnum implements CastsAttributes
{
    // Not cached, so saving a model never writes the fallback over a newer release's value it only read.
    public bool $withoutObjectCaching = true;

    /** @param class-string<\BackedEnum> $enum */
    public function __construct(private readonly string $enum, private readonly string $fallback) {}

    public function get(Model $model, string $key, mixed $value, array $attributes): ?\BackedEnum
    {
        if ($value === null) {
            return null;
        }
        if (! is_string($value)) {
            throw new \UnexpectedValueException('Stored enum values are strings.');
        }

        return StoredValue::enum($model->getTable().'.'.$key, $value, $this->enum::from($this->fallback));
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_string($value)) {
            $value = $this->enum::from($value);
        }
        if (! $value instanceof $this->enum) {
            throw new \InvalidArgumentException('Expected a '.$this->enum.' case.');
        }

        return (string) $value->value;
    }
}
