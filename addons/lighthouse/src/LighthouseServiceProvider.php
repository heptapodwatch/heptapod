<?php

declare(strict_types=1);

namespace Heptapod\Addons\Lighthouse;

use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\OhDearImportMapping;
use Illuminate\Support\ServiceProvider;

final class LighthouseServiceProvider extends ServiceProvider
{
    public function boot(CheckRegistry $registry): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadJsonTranslationsFrom(__DIR__.'/../lang');
        $registry->register(LighthouseCheck::class, new OhDearImportMapping([
            'continent', 'device_emulation', 'cpu_slowdown_modifier', 'notification_settings', 'http_client_headers',
        ]));
    }
}
