<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

// Servers are always on: the Owner's switch (InstanceFeature) is gone. The way back restores it switched off, like an
// install that never had it.
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->deleteIfExists('features.servers');
    }

    public function down(): void
    {
        if (! $this->migrator->exists('features.servers')) {
            $this->migrator->add('features.servers', false);
        }
    }
};
