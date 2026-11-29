<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('instance.canary_mail_address');
        $this->migrator->addEncrypted('canary_mail_relay.secret');
    }
};
