<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Deploys reported through the API (InstanceFeature::Deploys) and each site's fallback grace. Additive only: an older
 * release never reads the table and writes sites with the column's default.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deploys', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_id')->constrained('sites')->cascadeOnDelete();
            $table->timestampTz('started_at', 6);
            $table->timestampTz('finished_at', 6)->nullable();
            // The end of the alert hold: the grace maximum from the start, pulled in to finish + 1 minute by a finish.
            $table->timestampTz('grace_until', 6);
            $table->string('ref')->nullable();
            $table->text('message')->nullable();
            $table->foreignId('created_by_token_id')->nullable()->constrained('personal_access_tokens')->nullOnDelete();
            $table->index(['site_id', 'started_at']);
            // The send-time hold reads only the deploys whose grace has not ended (DeployGrace::activeUntil).
            $table->index(['site_id', 'grace_until']);
        });
        Schema::table('sites', static function (Blueprint $table): void {
            $table->unsignedSmallInteger('deploy_grace_minutes')->default(5);
        });
    }

    public function down(): void
    {
        Schema::table('sites', static function (Blueprint $table): void {
            $table->dropColumn('deploy_grace_minutes');
        });
        Schema::dropIfExists('deploys');
    }
};
