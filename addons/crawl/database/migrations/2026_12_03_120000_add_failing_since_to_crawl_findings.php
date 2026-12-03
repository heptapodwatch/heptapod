<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crawl_findings', function (Blueprint $table): void {
            // No defaults: ALTER must not rewrite retained findings. heptapod:reclassify-links backfills the latest snapshots.
            $table->timestampTz('failing_since', 6)->nullable();
            $table->unsignedSmallInteger('failing_days')->nullable();
            $table->timestampTz('current_failing_since', 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('crawl_findings', function (Blueprint $table): void {
            $table->dropColumn(['failing_since', 'failing_days', 'current_failing_since']);
        });
    }
};
