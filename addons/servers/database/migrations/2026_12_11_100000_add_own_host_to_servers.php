<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Heptapod's own host (System → Server), reported by the bundled agent: at most one row, never a customer server.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->boolean('own_host')->default(false);
        });
        DB::statement('CREATE UNIQUE INDEX servers_one_own_host ON servers (own_host) WHERE own_host');
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->dropColumn('own_host');
        });
    }
};
