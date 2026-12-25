<?php

declare(strict_types=1);

namespace Heptapod\Console\Commands;

use Heptapod\Actions\PruneOAuth;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Description('Delete expired OAuth codes and tokens, and AI apps without a connection')]
#[Signature('heptapod:prune-oauth')]
final class PruneOAuthCommand extends Command
{
    public function handle(PruneOAuth $prune): int
    {
        $this->line('Deleted OAuth records: '.$prune());

        return self::SUCCESS;
    }
}
