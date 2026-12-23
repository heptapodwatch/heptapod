<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Issues about a systemd service (ServerIssueKind::ServiceFailing), one per unit, and what they need beyond the samples: how
// often a timer's job failed in a row, which can span more days than samples are kept (EvaluateServerIssues::services).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->jsonb('service_failures')->nullable();
        });
        $this->checks("'disk_full', 'memory_low', 'load_high', 'no_report', 'service_failing'", "'disk_full', 'service_failing'");
    }

    public function down(): void
    {
        // Events refer to their issue ON DELETE RESTRICT; their deliveries go with them.
        DB::statement("DELETE FROM events WHERE server_issue_id IN (SELECT id FROM server_issues WHERE kind = 'service_failing')");
        DB::statement("DELETE FROM server_issues WHERE kind = 'service_failing'");
        $this->checks("'disk_full', 'memory_low', 'load_high', 'no_report'", "'disk_full'");
        Schema::table('servers', function (Blueprint $table): void {
            $table->dropColumn('service_failures');
        });
    }

    private function checks(string $kinds, string $scoped): void
    {
        DB::statement('ALTER TABLE server_issues DROP CONSTRAINT server_issues_kind, DROP CONSTRAINT server_issues_scope');
        DB::statement("ALTER TABLE server_issues ADD CONSTRAINT server_issues_kind CHECK (kind IN ({$kinds})),
            ADD CONSTRAINT server_issues_scope CHECK ((kind IN ({$scoped})) = (scope <> ''))");
    }
};
