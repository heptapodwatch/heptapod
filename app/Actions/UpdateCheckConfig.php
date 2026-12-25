<?php

declare(strict_types=1);

namespace Heptapod\Actions;

use Heptapod\Checks\CheckSchedule;
use Heptapod\Checks\DatabaseClock;
use Heptapod\Checks\Execution\ClaimService;
use Heptapod\Contracts\BrokenLinkSettings;
use Heptapod\Contracts\CheckKey;
use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\Schema\Field;
use Heptapod\Contracts\Schema\FieldType;
use Heptapod\Contracts\Schema\ValidatedConfig;
use Heptapod\Enums\AlertSensitivity;
use Heptapod\Events\Notifications\EffectiveAlertSensitivity;
use Heptapod\Events\Notifications\NotificationLocks;
use Heptapod\Exceptions\ExpectedRefusal;
use Heptapod\Models\Check;
use Heptapod\Settings\InstanceSettings;
use Heptapod\Support\SecretMerge;
use Heptapod\Support\SecretReentry;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final readonly class UpdateCheckConfig
{
    public function __construct(private CheckRegistry $registry, private ClaimService $claims, private DatabaseClock $clock) {}

    /** @param array<string, mixed> $settings
     * @param  array<string, mixed>|null  $expectedPreviousConfig
     * @param  array{url: string, ignore: bool}|null  $findingEdit
     */
    public function __invoke(Check $check, array $settings, #[\SensitiveParameter] ?array $expectedPreviousConfig = null, ?array $findingEdit = null): void
    {
        DB::transaction(function () use ($check, $settings, $expectedPreviousConfig, $findingEdit): void {
            if ($check->exists) {
                $query = Check::query()->whereKey($check->id);
                NotificationLocks::forUpdate($query->getQuery());
                $check = $query->firstOrFail();
            }
            if (! in_array($check->type, $this->registry->keys(), true)) {
                throw ValidationException::withMessages(['type' => __('api.unsupported')]);
            }
            $availability = $this->registry->availability($check->type);
            $reason = $availability->reason;
            if (! $check->exists && $reason !== null) {
                throw ValidationException::withMessages(['type' => __($reason)]);
            }
            $schedule = $this->validateSchedule($settings, $check->type === CheckKey::Uptime);
            $schema = $this->registry->get($check->type)->definition()->configSchema;
            $previous = $check->exists ? $check->executionConfig() : [];
            if ($expectedPreviousConfig !== null && $previous !== $expectedPreviousConfig) {
                throw new ExpectedRefusal(
                    status: 409,
                    messageKey: 'checks.settings_changed',
                    errorCode: 'check_settings_changed',
                );
            }
            $brokenLinks = $this->registry->implementation($check->type, BrokenLinkSettings::class);
            /** @var list<string> $previousEntries */
            $previousEntries = $previous['whitelisted_urls'] ?? [];
            if ($findingEdit !== null) {
                abort_unless($brokenLinks instanceof BrokenLinkSettings, 404);
                $settings = ['whitelisted_urls' => $brokenLinks->editIgnoredUrls($previousEntries, $findingEdit['url'], $findingEdit['ignore'])];
            }
            $incoming = Arr::except($settings, ['frequency_value', 'frequency_unit', 'failed_notification_threshold']);
            $supplied = $incoming;
            foreach ($schema->fields as $name => $field) {
                if (array_key_exists($name, $incoming)) {
                    $incoming[$name] = SecretMerge::preserve($field, $incoming[$name], $previous[$name] ?? null, $name, nullClearsNullable: true);
                }
            }
            /** @var array<string, mixed> $config */
            $config = array_replace($previous, $incoming);
            if (isset($config['location'])) {
                throw ValidationException::withMessages(['location' => __('api.unsupported_location')]);
            }
            /** @var array<string, mixed> $incoming */
            // An existing check validates only what this request sets; untouched stored fields pass through (keepingStored).
            // A target change below refuses kept stored secrets too: they are in config_secrets and cannot be entered again.
            $validated = $check->exists ? $schema->keepingStored($incoming, new ValidatedConfig($check->config, $check->config_secrets ?? []))
                : $schema->validateConfig($config);
            if ($brokenLinks instanceof BrokenLinkSettings) {
                $validated = $brokenLinks->foldExcludedUrls($validated);
            }
            $root = new Field(FieldType::Object, properties: $schema->fields);
            $previousTargets = $root->targetUrls($previous);
            foreach ($root->targetUrls($config) as $path => $url) {
                if (! isset($previousTargets[$path]) || SecretReentry::origin($previousTargets[$path]) !== SecretReentry::origin($url)) {
                    $errors = SecretReentry::errors($check->config_secrets ?? [], $supplied, $check->type->value.'_check_settings');
                    if ($errors !== []) {
                        throw ValidationException::withMessages($errors);
                    }
                }
            }
            $check->setAttribute('config', $validated);
            if (isset($schedule['frequency_value'], $schedule['frequency_unit'])) {
                $check->interval_seconds = $schedule['frequency_value'] * match ($schedule['frequency_unit']) {
                    'minute' => 60, 'hour' => 3600, 'day' => 86400,
                };
                $definition = $this->registry->definition($check->type);
                if ($definition->fixedInterval && $check->interval_seconds !== $definition->defaultInterval) {
                    throw ValidationException::withMessages(['frequency_value' => __('checks.fixed_interval')]);
                }
            }
            if (array_key_exists('failed_notification_threshold', $schedule)) {
                $minutes = $schedule['failed_notification_threshold'];
                if ($check->type === CheckKey::Uptime) {
                    $site = $check->site ?? throw new \LogicException('Uptime timing requires its site.');
                    // The API writes only the uptime delay; confirmation and reminders keep their effective values.
                    $current = EffectiveAlertSensitivity::for($site, app(InstanceSettings::class));
                    $site->update(['alert_after_minutes' => $minutes,
                        'alert_recovery_checks' => $minutes === null ? null : AlertSensitivity::recoveryChecksFor($minutes),
                        'alert_confirms_other_checks' => $minutes === null ? null : $current->confirmsOtherChecks,
                        'alert_reminders' => $minutes === null ? null : $current->reminders]);
                } else {
                    $check->failure_threshold = $minutes ?? throw new \LogicException('Only uptime timing may inherit.');
                }
            }
            if ($check->exists && $check->executionConfig() !== $previous) {
                $this->claims->revoke($check);
            } elseif ($check->exists && $check->isDirty('interval_seconds')) {
                $check->next_run_at = CheckSchedule::nextSlot($check->id, $check->interval_seconds, $this->clock->now());
            } elseif (! $check->exists) {
                $check->next_run_at = $this->clock->now();
            }
            $check->save();
        });
        $check->refresh();
    }

    /** @param array<string, mixed> $settings
     * @return array{frequency_value?: int, frequency_unit?: 'minute'|'hour'|'day', failed_notification_threshold?: int|null}
     */
    public function validateSchedule(array $settings, bool $uptime = false): array
    {
        if (is_string($settings['failed_notification_threshold'] ?? null) && trim($settings['failed_notification_threshold']) === '') {
            $settings['failed_notification_threshold'] = null;
        }

        /** @var array{frequency_value?: int|numeric-string, frequency_unit?: 'minute'|'hour'|'day', failed_notification_threshold?: int|numeric-string|null} $validated */
        $validated = Validator::make(Arr::only($settings, ['frequency_value', 'frequency_unit', 'failed_notification_threshold']), [
            'frequency_value' => ['bail', 'filled', 'required_with:frequency_unit', 'integer', 'min:1', 'max:60'], 'frequency_unit' => ['bail', 'filled', 'required_with:frequency_value', 'in:minute,hour,day'],
            'failed_notification_threshold' => ['sometimes', $uptime ? 'nullable' : 'filled', 'integer',
                'min:'.AlertSensitivity::MinStoredMinutes, 'max:'.AlertSensitivity::MaxStoredMinutes],
        ], array_fill_keys(['frequency_value.required_with', 'frequency_unit.required_with'], __('checks.interval_incomplete')))->validate();

        return [
            ...(isset($validated['frequency_value']) ? ['frequency_value' => (int) $validated['frequency_value']] : []),
            ...(isset($validated['frequency_unit']) ? ['frequency_unit' => $validated['frequency_unit']] : []),
            ...(array_key_exists('failed_notification_threshold', $validated)
                ? ['failed_notification_threshold' => $validated['failed_notification_threshold'] === null ? null : (int) $validated['failed_notification_threshold']]
                : []),
        ];
    }
}
