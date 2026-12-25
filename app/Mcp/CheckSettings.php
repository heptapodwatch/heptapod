<?php

declare(strict_types=1);

namespace Heptapod\Mcp;

use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\Schema\Field;
use Heptapod\Contracts\Schema\FieldType;
use Illuminate\Validation\ValidationException;

/**
 * The check settings a tool may write: all but the secrets, which people enter in Heptapod. A setting that holds a secret
 * is never sent, so the stored one stays; an assistant that sends back what get_site showed it changes nothing there.
 */
final readonly class CheckSettings
{
    private const string Mask = '********';

    public function __construct(private CheckRegistry $registry) {}

    /**
     * The settings by check type as the API takes them.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     *
     * @throws ValidationException when one of them is a new secret
     */
    public function body(array $settings): array
    {
        $body = [];
        foreach ($settings as $type => $values) {
            $body[$type.'_check_settings'] = is_array($values) ? array_diff_key($values, $this->withheld($type, $values)) : $values;
        }

        return $body;
    }

    /**
     * The given settings that stay as they are, such as application_health.headers.
     *
     * @param  array<string, mixed>  $settings
     * @return list<string>
     */
    public function notChanged(array $settings): array
    {
        $names = [];
        foreach ($settings as $type => $values) {
            foreach (is_array($values) ? array_keys($this->withheld($type, $values)) : [] as $name) {
                $names[] = $type.'.'.$name;
            }
        }

        return $names;
    }

    /** @return list<string> the settings of a check type that hold a secret */
    public function secrets(CheckKey $type): array
    {
        return in_array($type, $this->registry->keys(), true) ? array_keys(array_filter($this->registry->get($type)->definition()->configSchema->fields, self::holdsSecret(...))) : [];
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private function withheld(string $type, array $values): array
    {
        $key = CheckKey::tryFrom($type);
        $fields = $key instanceof CheckKey && in_array($key, $this->registry->keys(), true) ? $this->registry->get($key)->definition()->configSchema->fields : [];
        $withheld = [];
        foreach ($values as $name => $value) {
            $field = $fields[$name] ?? null;
            if ($field instanceof Field && self::holdsSecret($field)) {
                if (self::entersSecret($field, $value)) {
                    throw ValidationException::withMessages(['settings' => "{$type}.{$name} holds a secret. Only a person can enter it, in Heptapod in the settings of the check. Leave it out."]);
                }
                $withheld[$name] = $value;
            } elseif (is_string($value) && str_contains($value, self::Mask)) {
                $withheld[$name] = $value;
            }
        }

        return $withheld;
    }

    private static function holdsSecret(Field $field): bool
    {
        return $field->type === FieldType::Secret || array_any($field->properties, self::holdsSecret(...)) || ($field->items instanceof Field && self::holdsSecret($field->items));
    }

    /** Whether a value holds a secret that is not the mask of the stored one. */
    private static function entersSecret(Field $field, mixed $value): bool
    {
        if (! is_array($value)) {
            return $value !== null && $value !== self::Mask;
        }

        return array_any($value, static function (mixed $child, int|string $key) use ($field): bool {
            $inner = $field->type === FieldType::List ? $field->items : ($field->properties[$key] ?? null);

            return $inner instanceof Field && self::holdsSecret($inner) && self::entersSecret($inner, $child);
        });
    }
}
