<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Since when the agent reports a required reboot (EvaluateServerIssues::trackReboot): samples are kept no longer than the
// warning can be set to wait, so they cannot answer it. It starts with the first report after the upgrade.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->timestampTz('reboot_required_since', 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->dropColumn('reboot_required_since');
        });
    }
};
