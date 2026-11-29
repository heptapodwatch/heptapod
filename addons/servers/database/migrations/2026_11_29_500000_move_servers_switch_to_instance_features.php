<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

// The Owner's switch joins the other instance feature toggles (InstanceFeature); rename keeps its value. The rename
// commits before Laravel records the migration, so a rerun after a crash in between finds it already done.
return new class extends SettingsMigration
{
    public function up(): void
    {
        if (! $this->migrator->exists('features.servers')) {
            $this->migrator->rename('servers.enabled', 'features.servers');
        }
    }

    public function down(): void
    {
        if (! $this->migrator->exists('servers.enabled')) {
            $this->migrator->rename('features.servers', 'servers.enabled');
        }
    }
};
