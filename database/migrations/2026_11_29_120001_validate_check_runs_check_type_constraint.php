<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Validates the run type constraint the previous migration added NOT VALID. Outside a transaction and after the replacing
 * one has committed: validation scans every run partition but holds only a SHARE UPDATE EXCLUSIVE lock, so runs keep
 * being written meanwhile.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement('ALTER TABLE check_runs VALIDATE CONSTRAINT check_runs_check_type_check');
    }

    public function down(): void
    {
        // A validated constraint stays valid; the previous migration's down replaces it.
    }
};
