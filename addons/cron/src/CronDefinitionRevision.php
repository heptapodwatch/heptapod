<?php

declare(strict_types=1);

namespace Heptapod\Addons\Cron;

use Illuminate\Support\Facades\DB;

final class CronDefinitionRevision
{
    /** Writers call inside their transaction, before taking any task locks. */
    public function lock(int $checkId): void
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Cron definition revisions require a write transaction.');
        }
        DB::table('checks')->where('id', $checkId)->lockForUpdate()->firstOrFail();
        DB::table('cron_definition_revisions')->insertOrIgnore(['check_id' => $checkId, 'revision' => 0]);
    }

    public function advance(int $checkId): void
    {
        $this->lock($checkId);
        DB::table('cron_definition_revisions')->where('check_id', $checkId)->increment('revision');
    }
}
