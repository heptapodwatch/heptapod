<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

// Mail delivery is always on: the Owner's switch (InstanceFeature) is gone. The way back restores it switched off, like an
// install that never had it.
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->deleteIfExists('features.mail_delivery');
    }

    public function down(): void
    {
        if (! $this->migrator->exists('features.mail_delivery')) {
            $this->migrator->add('features.mail_delivery', false);
        }
    }
};
