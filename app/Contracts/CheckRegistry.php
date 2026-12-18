<?php

namespace Heptapod\Contracts;

use Illuminate\Contracts\Container\Container;

final class CheckRegistry
{
    /** @var array<string, class-string<CheckType>> */
    private array $types = [];

    /** @var array<string, CheckDefinition> */
    private array $definitions = [];

    /** @var array<string, OhDearImportMapping> */
    private array $importMappings = [];

    public function __construct(private readonly Container $container) {}

    public function importMapping(CheckKey $key): ?OhDearImportMapping
    {
        return $this->importMappings[$key->value] ?? null;
    }

    /** @param class-string<CheckType> $type */
    public function register(string $type, ?OhDearImportMapping $importMapping = null): void
    {
        /** @var CheckType $instance */
        $instance = $this->container->make($type);
        $definition = $instance->definition();
        $key = $definition->key->value;
        if (isset($this->types[$key])) {
            throw new \LogicException("Check type already registered: {$key}");
        }
        $this->types[$key] = $type;
        $this->definitions[$key] = $definition;
        if ($importMapping instanceof OhDearImportMapping) {
            $this->importMappings[$key] = $importMapping;
        }
    }

    public function get(CheckKey $key): CheckType
    {
        $type = $this->types[$key->value] ?? throw new \LogicException("Check addon is not installed: {$key->value}");

        /** @var CheckType $instance */
        $instance = $this->container->make($type);

        return $instance;
    }

    /** A check type's static metadata, read once at registration: list pages ask for it per check. */
    public function definition(CheckKey $key): CheckDefinition
    {
        return $this->definitions[$key->value] ?? throw new \LogicException("Check addon is not installed: {$key->value}");
    }

    /**
     * The check type when it is installed and its class implements the contract. List pages ask per check, and
     * building every type through the container only to learn it does not implement the contract dominated them.
     *
     * @template T of object
     *
     * @param  class-string<T>  $contract
     * @return T|null
     */
    public function implementation(CheckKey $key, string $contract): ?object
    {
        if (! is_a($this->types[$key->value] ?? '', $contract, true)) {
            return null;
        }
        $type = $this->get($key);

        return $type instanceof $contract ? $type : null;
    }

    public function availability(CheckKey $key): CheckAvailability
    {
        return $this->implementation($key, ReportsAvailability::class)?->availability() ?? new CheckAvailability;
    }

    /** Installed and able to run now: no addon missing, no feature switched off, no deployment capability lacking. */
    public function isAvailable(CheckKey $key): bool
    {
        return in_array($key, $this->keys(), true) && $this->availability($key)->reason === null;
    }

    /**
     * A condition on `checks` rows, true for a check whose type can run now. A type with its own SQL test
     * (ReportsAvailabilitySql) is tested per row, so its availability is read only where such a check exists.
     *
     * @return array{0: literal-string, 1: list<string>} the condition and its bindings
     */
    public function availableSql(): array
    {
        $conditions = [];
        $bindings = [];
        $unavailable = [];
        foreach ($this->keys() as $key) {
            $sql = $this->implementation($key, ReportsAvailabilitySql::class)?->availableSql();
            if ($sql !== null) {
                $conditions[] = '(type <> ? OR '.$sql.')';
                $bindings[] = $key->value;
            } elseif ($this->availability($key)->reason !== null) {
                $unavailable[] = $key->value;
            }
        }
        if ($unavailable !== []) {
            $conditions[] = 'type NOT IN ('.implode(',', array_fill(0, count($unavailable), '?')).')';
        }

        return [$conditions === [] ? 'TRUE' : implode(' AND ', $conditions), [...$bindings, ...$unavailable]];
    }

    /** @return list<CheckKey> */
    public function unavailableKeys(): array
    {
        return array_values(array_filter($this->keys(), fn (CheckKey $key): bool => $this->availability($key)->reason !== null));
    }

    /** @return list<CheckKey> */
    public function keys(): array
    {
        return array_map(CheckKey::from(...), array_keys($this->types));
    }
}
