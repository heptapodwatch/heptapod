<?php

declare(strict_types=1);

namespace Heptapod\Addons\MailDelivery;

use Heptapod\Contracts\CheckRegistry;
use Heptapod\Contracts\MailCanaryInbox;
use Illuminate\Support\ServiceProvider;

final class MailDeliveryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(MailCanaryInbox::class, DatabaseMailCanaryInbox::class);
    }

    public function boot(CheckRegistry $registry): void
    {
        $registry->register(MailDeliveryCheck::class);
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadJsonTranslationsFrom(__DIR__.'/../lang');
    }
}
