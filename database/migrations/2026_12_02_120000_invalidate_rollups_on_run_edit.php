<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A stored run whose rollup inputs change (link reclassification rewrites result and metrics days later) marks its hourly
 * and daily buckets unfinal in the same transaction: computed_at at the bucket start fails the finality proof, so
 * heptapod:maintain-check-data rolls the day up again before it drops the raw partition.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION invalidate_rollups_of_edited_run() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                UPDATE check_run_rollups_hourly SET computed_at = bucket_start
                WHERE (check_id, bucket_start) IN ((OLD.check_id, date_trunc('hour', OLD.ended_at, 'UTC')), (NEW.check_id, date_trunc('hour', NEW.ended_at, 'UTC')));
                UPDATE check_run_rollups_daily SET computed_at = bucket_start
                WHERE (check_id, bucket_start) IN ((OLD.check_id, date_trunc('day', OLD.ended_at, 'UTC')), (NEW.check_id, date_trunc('day', NEW.ended_at, 'UTC')));
                RETURN NULL;
            END $$;
            CREATE TRIGGER check_runs_invalidate_rollups AFTER UPDATE OF check_id, result, ended_at, metrics ON check_runs
                FOR EACH ROW WHEN (OLD.check_id IS DISTINCT FROM NEW.check_id OR OLD.result IS DISTINCT FROM NEW.result
                    OR OLD.ended_at IS DISTINCT FROM NEW.ended_at OR OLD.metrics IS DISTINCT FROM NEW.metrics)
                EXECUTE FUNCTION invalidate_rollups_of_edited_run();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER check_runs_invalidate_rollups ON check_runs; DROP FUNCTION invalidate_rollups_of_edited_run();');
    }
};
