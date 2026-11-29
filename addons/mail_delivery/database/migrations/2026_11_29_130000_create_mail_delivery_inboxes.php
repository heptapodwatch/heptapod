<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One inbox per mail delivery check: its mail token (the capability in its canary address, 32 random hex characters from
 * the column default), the facts and arrival time of the newest canary mail the relay reported, and since when the check
 * has been watching without a gap. The mail itself is never stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mail_delivery_inboxes', function (Blueprint $table): void {
            $table->foreignId('check_id')->primary()->constrained('checks')->cascadeOnDelete();
            $table->char('token', 32)->unique()->default(DB::raw("replace(gen_random_uuid()::text, '-', '')"));
            $table->jsonb('last_mail')->nullable();
            $table->timestampTz('last_mail_at', 6)->nullable();
            $table->timestampTz('watching_since', 6)->nullable();
            $table->timestampTz('evaluated_at', 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_delivery_inboxes');
    }
};
