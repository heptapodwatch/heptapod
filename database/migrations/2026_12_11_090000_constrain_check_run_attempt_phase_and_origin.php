<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A new attempt phase or origin must ship with a migration: rollback.sh then refuses the image-only path, so the
 * previous release never reads a value its RunPhase or RunOrigin cast cannot decode.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE check_run_attempts ADD CONSTRAINT check_run_attempts_phase_check CHECK (phase IN ('scheduled', 'queued', 'running', 'done', 'failed', 'late', 'skipped', 'cancelled'))");
        DB::statement("ALTER TABLE check_run_attempts ADD CONSTRAINT check_run_attempts_origin_check CHECK (origin IN ('scheduled', 'manual', 'system'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE check_run_attempts DROP CONSTRAINT check_run_attempts_origin_check');
        DB::statement('ALTER TABLE check_run_attempts DROP CONSTRAINT check_run_attempts_phase_check');
    }
};
