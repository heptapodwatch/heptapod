<?php

declare(strict_types=1);

namespace Heptapod\Actions;

use Heptapod\Settings\InstanceSettings;

/** Whether AI apps may connect to this instance (AiConnections). */
final readonly class SetAiConnectionsAllowed
{
    public function __construct(private InstanceSettings $settings) {}

    public function __invoke(bool $allowed): void
    {
        $this->settings->ai_connections = $allowed;
        $this->settings->save();
    }
}
