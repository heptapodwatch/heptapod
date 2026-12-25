<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        // An Owner may have saved a choice before this ran (InstanceSettings has a default).
        if (! $this->migrator->exists('instance.ai_connections')) {
            $this->migrator->add('instance.ai_connections', true);
        }
    }
};
