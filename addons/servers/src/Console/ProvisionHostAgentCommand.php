<?php

declare(strict_types=1);

namespace Heptapod\Addons\Servers\Console;

use Heptapod\Addons\Servers\Actions\ProvisionHostAgent;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Description('Write the bundled host agent\'s token and record Heptapod\'s own host (run after migrations)')]
#[Signature('heptapod:host-agent')]
final class ProvisionHostAgentCommand extends Command
{
    /** The optional host agent never waits long for the database: a held row lock or a slow statement ends the run. */
    private const string LockTimeout = '10s';

    private const string StatementTimeout = '20s';

    public function handle(ProvisionHostAgent $provision): int
    {
        DB::statement("SET lock_timeout = '".self::LockTimeout."'");
        DB::statement("SET statement_timeout = '".self::StatementTimeout."'");
        $provision();
        $this->line('Host agent token ready.');

        return self::SUCCESS;
    }
}
