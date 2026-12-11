<?php

declare(strict_types=1);

namespace Heptapod\Addons\Servers\Console;

use Heptapod\Addons\Servers\Actions\ProvisionHostAgent;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Description('Write the bundled host agent\'s endpoint and token and record Heptapod\'s own host (run after migrations)')]
#[Signature('heptapod:host-agent')]
final class ProvisionHostAgentCommand extends Command
{
    public function handle(ProvisionHostAgent $provision): int
    {
        $provision();
        $this->line('Host agent ready: '.config()->string('servers.host_agent.endpoint'));

        return self::SUCCESS;
    }
}
