<?php

namespace Heptapod\Contracts\Schema;

use Heptapod\Contracts\StoredValue;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Validator;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Optional;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
final class Schema extends Data
{
    /** @param array<string, Field> $fields */
    public function __construct(public readonly array $fields) {}

    /** @return array<string, mixed> Explicit runtime/import defaults, not partial-request resets. */
    public function defaults(): array
    {
        $defaults = [];
        foreach ($this->fields as $name => $field) {
            if (! $field->default instanceof Optional) {
                $defaults[$name] = $field->default;
            }
        }

        return $defaults;
    }

    /** @return array<string, list<string|\Closure|ValidationRule>> */
    public function validationRules(): array
    {
        $rules = [];
        foreach ($this->fields as $name => $field) {
            $rules += $field->validationRules($name);
        }

        return $rules;
    }

    /**
     * Stored values read at send or run time: what only a newer release writes is dropped (and logged), so validateConfig
     * judges only what this release knows and a dropped field falls back to its default. That is a root key this schema
     * lacks, an option an `in:` rule does not list, and such list items (a list left empty is dropped whole). Never for
     * input from a request or an import, and a save keeps what is dropped here (keepingStored).
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function knownValues(#[\SensitiveParameter] array $values): array
    {
        $known = [];
        foreach ($values as $key => $value) {
            $field = $this->fields[$key] ?? null;
            if ($field === null) {
                StoredValue::unknown('config key', $key);

                continue;
            }
            $options = $field->options();
            if ($options !== null && is_string($value) && ! in_array($value, $options, true)) {
                StoredValue::unknown('config.'.$key, $value);

                continue;
            }
            $items = $field->items;
            $itemOptions = $items?->options();
            if ($items instanceof Field && $itemOptions !== null && is_array($value) && array_is_list($value)) {
                $listed = array_values(array_filter($value, static fn (mixed $item): bool => ! is_string($item) || in_array($items->normalize($item), $itemOptions, true)));
                if (count($listed) !== count($value)) {
                    StoredValue::unknown('config.'.$key, json_encode($value, JSON_THROW_ON_ERROR));
                    if ($listed === []) {
                        continue;
                    }
                    $value = $listed;
                }
            }
            $known[$key] = $value;
        }

        return $known;
    }

    /**
     * The config a save writes: the validated fields, plus every stored root value that knownValues() would drop and the
     * request did not set, unchanged and in its stored public or encrypted place. A save on this release never deletes
     * or rewrites what a newer release stored and the user did not edit here.
     *
     * @param  ValidatedConfig  $stored  the persisted config: public part and decrypted secrets
     * @param  array<array-key, mixed>  $incoming  the request's config fields
     */
    public function keepingStored(ValidatedConfig $validated, ValidatedConfig $stored, array $incoming): ValidatedConfig
    {
        $storedPublic = $stored->public;
        $storedSecrets = $stored->secrets();
        /** @var array<string, mixed> $public */
        $public = json_decode(json_encode((object) $storedPublic, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        /** @var array<string, mixed> $values */
        $values = array_replace_recursive($public, $storedSecrets);
        $known = $this->knownValues($values);
        $kept = [];
        foreach ($values as $key => $value) {
            if (! array_key_exists($key, $incoming) && (! array_key_exists($key, $known) || $known[$key] !== $value)) {
                $kept[$key] = true;
            }
        }

        return new ValidatedConfig([...$validated->public, ...array_intersect_key($storedPublic, $kept)],
            [...$validated->secrets(), ...array_intersect_key($storedSecrets, $kept)]);
    }

    /**
     * Unknown root fields are rejected, not silently dropped. No implicit defaults or omission resets.
     *
     * @param  array<string, mixed>  $values
     */
    public function validateConfig(#[\SensitiveParameter] array $values): ValidatedConfig
    {
        $root = new Field(FieldType::Object, properties: $this->fields);
        /** @var array<string, mixed> $values */
        $values = $root->withoutEmptySecrets($values);
        $validated = $this->validateValues($values);
        /** @var array{\stdClass, array<string, mixed>, bool} $split */
        $split = $root->split($validated);

        /** @var array<string, mixed> $public */
        $public = (array) $split[0];

        return new ValidatedConfig($public, $split[1]);
    }

    /**
     * Recorder validates the metrics DTO with metricSchema; a mismatch becomes an errored run.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function validateValues(#[\SensitiveParameter] array $values): array
    {
        $root = new Field(FieldType::Object, properties: $this->fields);
        foreach ($this->fields as $name => $field) {
            if (array_key_exists($name, $values)) {
                $values[$name] = $field->normalize($values[$name]);
            }
        }
        /** @var array<string, mixed> $validated */
        $validated = Validator::make(['values' => $values], $root->validationRules('values'), messages: $root->validationMessages('values'), attributes: $root->attributeNames('values'))->validate()['values'];

        return $validated;
    }
}
