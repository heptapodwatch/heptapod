<?php

declare(strict_types=1);

namespace Heptapod\Settings;

use Heptapod\Contracts\Mail\MailDesign;
use Heptapod\Enums\AlertReminders;
use Spatie\LaravelSettings\Events\SavingSettings;
use Spatie\LaravelSettings\Events\SettingsSaved;
use Spatie\LaravelSettings\Settings;
use Spatie\LaravelSettings\SettingsMapper;

final class InstanceSettings extends Settings
{
    public string $name;

    public string $timezone;

    public string $installed_at;

    public bool $updates_enabled;

    // Whether AI apps may connect (AiConnections). The default covers a database whose migration has not run yet.
    public bool $ai_connections = true;

    public int $alert_after_minutes;

    public int $alert_recovery_checks;

    public bool $alert_confirms_other_checks;

    public AlertReminders $alert_reminders;

    /** When this instance started classifying reclassified_check_error outcomes as Check errors. */
    public string $check_error_reclassified_at;

    // The layout of alert, system and client mail; account mail is always Branded, client messages choose per send.
    // A docblock here would replace the typed-property cast discovery of spatie/laravel-settings.
    public MailDesign $mail_design;

    // Mail branding (Settings → Email); null keeps the Heptapod default. Logos are files on the local disk (PNG or JPEG by
    // extension) with the size they are rendered at; a dark-mode logo exists only with a logo.
    public ?string $mail_sender_name = null;

    public ?string $mail_accent = null;

    public ?string $mail_footer = null;

    public ?string $mail_logo_path = null;

    public ?int $mail_logo_width = null;

    public ?int $mail_logo_height = null;

    public ?string $mail_logo_dark_path = null;

    public ?int $mail_logo_dark_width = null;

    public ?int $mail_logo_dark_height = null;

    // Scheduled tasks pinged by email receive mail at <local>+<task uuid>@<domain> of this address; null hides the feature.
    public ?string $canary_mail_address = null;

    public static function group(): string
    {
        return 'instance';
    }

    /** @return array<string, StoredEnumCast> a case only a newer release knows must not break every page and mail of this one */
    public static function casts(): array
    {
        return ['alert_reminders' => new StoredEnumCast('instance.alert_reminders', AlertReminders::Standard),
            'mail_design' => new StoredEnumCast('instance.mail_design', MailDesign::Branded)];
    }

    /**
     * Writes only the settings that changed since they were loaded and are not locked, where spatie writes the whole group:
     * a setting read with a fallback (StoredEnumCast) keeps the value a newer release stored unless this save changes it.
     */
    public function save(): self
    {
        $properties = $this->toCollection();
        $original = $this->originalValues ?? throw new \LogicException('Settings are loaded before they are saved.');
        $config = $this->settingsConfig();
        event(new SavingSettings($properties, $original, $this));
        $changed = $properties->filter(static fn (mixed $value, string $name): bool => ! $original->has($name) || $original->get($name) !== $value)
            ->reject(static fn (mixed $value, string $name): bool => $config->isLocked($name))
            ->map(static fn (mixed $value, string $name): mixed => $config->getCast($name)?->set($value) ?? $value);
        if ($changed->isNotEmpty()) {
            $this->getRepository()->updatePropertiesPayload(self::group(), $changed->all());
        }
        // Every row not written (locked or unchanged) is read back, so the event and a settings cache carry what is stored.
        $this->fill(app(SettingsMapper::class)->fetchProperties(self::class, $properties->keys()->diff($changed->keys())));
        $this->originalValues = $this->toCollection();
        event(new SettingsSaved($this));

        return $this;
    }
}
