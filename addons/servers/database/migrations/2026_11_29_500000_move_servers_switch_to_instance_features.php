<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

// The Owner's switch joins the other instance feature toggles (InstanceFeature); rename keeps its value, and an install
// without the old key starts with servers off. The rename commits before Laravel records the migration, so a rerun after
// a crash in between finds it already done.
return new class extends SettingsMigration
{
    public function up(): void
    {
        if ($this->migrator->exists('features.servers')) {
            return;
        }
        if ($this->migrator->exists('servers.enabled')) {
            $this->migrator->rename('servers.enabled', 'features.servers');
        } else {
            $this->migrator->add('features.servers', false);
        }
    }

    public function down(): void
    {
        if (! $this->migrator->exists('servers.enabled') && $this->migrator->exists('features.servers')) {
            $this->migrator->rename('features.servers', 'servers.enabled');
        }
    }
};
