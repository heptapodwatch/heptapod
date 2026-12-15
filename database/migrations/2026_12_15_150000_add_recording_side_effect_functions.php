<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The two recording side effects that are pure database rules, written once so the engine's recorder and the PHP test
 * recorder run the same SQL. Callers own when they run: ending deploys inside the recording transaction under its site
 * lock (only while the environment allows deploys); the recovery wake after an uptime recording commits.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A passing uptime run ends each open start-only deploy of the site whose uptime check failed since the deploy
        // started, within its grace maximum, while the Owner toggle is on. The grace then ends a minute later, never later
        // than it already does: LEAST against the row as it is now, so a finish committed meanwhile is never lengthened.
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION heptapod_end_start_only_deploys(p_site_id bigint, p_uptime_check_id bigint, p_passed_at timestamptz)
                RETURNS integer LANGUAGE sql VOLATILE AS $$
                WITH ended AS (
                    UPDATE deploys d
                    SET finished_at = p_passed_at, end_source = 'heuristic', grace_until = LEAST(d.grace_until, p_passed_at + interval '1 minute')
                    WHERE d.site_id = p_site_id
                      AND d.grace_until >= p_passed_at
                      AND d.started_at <= p_passed_at
                      AND d.expects_finish = false
                      AND d.finished_at IS NULL
                      AND EXISTS (SELECT 1 FROM settings WHERE "group" = 'features' AND name = 'deploys' AND payload::jsonb = 'true'::jsonb)
                      AND EXISTS (SELECT 1 FROM check_runs r WHERE r.check_id = p_uptime_check_id AND r.result = 'failed'
                          AND r.ended_at >= d.started_at AND r.ended_at < p_passed_at)
                    RETURNING 1
                )
                SELECT count(*)::integer FROM ended
            $$
            SQL);
        // After an uptime observation commits: the pending recoveries waiting on this check's uptime, at most 100, oldest
        // first. The caller wakes them one statement each, so the wake holds one delivery row lock at a time and cannot
        // cycle with the notification lock order (NotificationLocks).
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION heptapod_waiting_uptime_recoveries(p_check_id bigint)
                RETURNS SETOF bigint LANGUAGE sql STABLE AS $$
                SELECT d.id FROM deliveries d
                WHERE d.state = 'pending' AND d.suppressed = false AND d.last_reason = 'recovery_checks_pending'
                  AND d.event_id IN (SELECT e.id FROM events e WHERE e.check_id = p_check_id
                      AND e.type IN ('incident.resolved', 'incident.opened', 'incident.cause_changed', 'maintenance.catch_up', 'incident.still_down'))
                ORDER BY d.id
                LIMIT 100
            $$
            SQL);
        // Makes one waiting recovery ready if it still waits. An earlier due time stays, so a late opener still sees its
        // original deadline. Returns the delivery's event when it woke it; the caller announces it and wakes the
        // notification run.
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION heptapod_wake_uptime_recovery(p_delivery_id bigint, p_now timestamptz)
                RETURNS bigint LANGUAGE sql VOLATILE AS $$
                UPDATE deliveries SET last_reason = 'recovery_checks_ready', next_attempt_at = LEAST(next_attempt_at, p_now)
                WHERE id = p_delivery_id AND state = 'pending' AND suppressed = false AND last_reason = 'recovery_checks_pending'
                RETURNING event_id
            $$
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP FUNCTION IF EXISTS heptapod_wake_uptime_recovery(bigint, timestamptz)');
        DB::statement('DROP FUNCTION IF EXISTS heptapod_waiting_uptime_recoveries(bigint)');
        DB::statement('DROP FUNCTION IF EXISTS heptapod_end_start_only_deploys(bigint, bigint, timestamptz)');
    }
};
