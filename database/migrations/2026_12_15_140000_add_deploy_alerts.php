<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Alerts for failed deploys (deploys v2): the Deploys routing category, on for every team and personal channel and off for
 * client channels, and the moment a failed deploy's attention cleared. Additive: an older release reads only the
 * categories it knows.
 */
return new class extends Migration
{
    private const array Categories = ['outage', 'failure', 'check_error', 'warning', 'expiring', 'recovery', 'changes', 'system', 'report', 'servers'];

    public function up(): void
    {
        Schema::table('deploys', static function (Blueprint $table): void {
            // Set once a later deploy cleared this failure (its recovery alert) or a newer failure replaced it.
            $table->timestampTz('failure_cleared_at', 6)->nullable();
        });
        // RecordDeployAlerts::sweep() reads only the failures still open.
        DB::statement("CREATE INDEX deploys_open_failures ON deploys (site_id) WHERE status = 'failed' AND failure_cleared_at IS NULL");
        $this->categories([...self::Categories, 'deploys']);
        DB::statement("INSERT INTO notification_preferences (destination_id, category, mode)
            SELECT id, 'deploys', CASE WHEN recipient_kind = 'client' THEN 'off' ELSE 'immediate' END FROM notification_destinations
            ON CONFLICT (destination_id, category) DO NOTHING");
        DB::statement("UPDATE notification_destinations SET default_preferences = default_preferences
            || jsonb_build_object('deploys', CASE WHEN recipient_kind = 'client' THEN 'off' ELSE 'immediate' END)
            WHERE default_preferences IS NOT NULL");
    }

    public function down(): void
    {
        DB::table('deliveries')->where('category', 'deploys')->update(['category' => null]);
        DB::table('notification_preferences')->where('category', 'deploys')->delete();
        DB::statement("UPDATE notification_destinations SET default_preferences = default_preferences - 'deploys' WHERE default_preferences IS NOT NULL");
        $this->categories(self::Categories);
        Schema::table('deploys', static function (Blueprint $table): void {
            $table->dropIndex('deploys_open_failures');
            $table->dropColumn('failure_cleared_at');
        });
    }

    /** @param list<string> $categories */
    private function categories(array $categories): void
    {
        $list = "'".implode("', '", $categories)."'";
        // Every stored row already passes the wider check, so it skips re-reading the tables (deliveries can be large).
        DB::statement('ALTER TABLE notification_preferences DROP CONSTRAINT notification_preferences_category');
        DB::statement("ALTER TABLE notification_preferences ADD CONSTRAINT notification_preferences_category CHECK (category IN ({$list})) NOT VALID");
        DB::statement('ALTER TABLE deliveries DROP CONSTRAINT deliveries_category');
        DB::statement("ALTER TABLE deliveries ADD CONSTRAINT deliveries_category CHECK (category IS NULL OR category IN ({$list})) NOT VALID");
    }
};
