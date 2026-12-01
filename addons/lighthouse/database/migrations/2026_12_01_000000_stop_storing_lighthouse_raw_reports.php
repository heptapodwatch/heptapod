<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Nothing reads the raw report, so new rows leave it empty. Catalog-only change; old reports age out with raw retention. */
    public function up(): void
    {
        DB::statement('ALTER TABLE lighthouse_reports ALTER COLUMN compressed_report DROP NOT NULL');
    }

    public function down(): void
    {
        // Rows written without a report get an empty one: the previous code writes but never reads the column.
        DB::table('lighthouse_reports')->whereNull('compressed_report')->update(['compressed_report' => '']);
        DB::statement('ALTER TABLE lighthouse_reports ALTER COLUMN compressed_report SET NOT NULL');
    }
};
