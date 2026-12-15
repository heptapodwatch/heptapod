<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A deploy's outcome and how its end was found (deploys v2). Additive: an older release ignores the columns, and a finish
 * it records leaves status and end_source empty, which reads as a start-only deploy that ended.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deploys', static function (Blueprint $table): void {
            // Only a deploy started with expects_finish becomes "not finished" when its grace passes without a finish.
            $table->boolean('expects_finish')->default(false);
            // Set only by a finish: succeeded or failed. "Not finished" is derived, never stored.
            $table->string('status')->nullable();
            // How finished_at was found: a finish call, or the uptime checks of a start-only deploy.
            $table->string('end_source')->nullable();
        });
        DB::statement("ALTER TABLE deploys ADD CONSTRAINT deploys_status_check CHECK (status IN ('succeeded', 'failed'))");
        DB::statement("ALTER TABLE deploys ADD CONSTRAINT deploys_end_source_check CHECK (end_source IN ('finish', 'heuristic'))");
        // Every v1 finish was an explicit, successful one.
        DB::table('deploys')->whereNotNull('finished_at')->update(['status' => 'succeeded', 'end_source' => 'finish']);
    }

    public function down(): void
    {
        Schema::table('deploys', static function (Blueprint $table): void {
            $table->dropColumn(['expects_finish', 'status', 'end_source']);
        });
    }
};
