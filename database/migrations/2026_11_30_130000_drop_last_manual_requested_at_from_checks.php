<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Manual runs no longer have a per-check cooldown; duplicates, the heavy-queue admission limit and the API run budget remain. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('checks', static function (Blueprint $table): void {
            $table->dropColumn('last_manual_requested_at');
        });
    }

    public function down(): void
    {
        Schema::table('checks', static function (Blueprint $table): void {
            $table->timestampTz('last_manual_requested_at', 6)->nullable();
        });
    }
};
