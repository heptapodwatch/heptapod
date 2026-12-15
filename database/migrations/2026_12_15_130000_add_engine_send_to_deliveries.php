<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The engine sends what PHP approved: send_payload is the rendered content of one claim (APP_KEY-encrypted JSON) until the
 * engine takes it, send_outcome the engine's transport result until PHP completes the delivery.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deliveries', static function (Blueprint $table): void {
            $table->text('send_payload')->nullable();
            $table->jsonb('send_outcome')->nullable();
        });
        // Approved content lives only on a live claim: every path that ends, suppresses or releases a delivery drops it.
        // NOT VALID skips a scan of the whole table: the column was added empty just above.
        DB::statement("ALTER TABLE deliveries ADD CONSTRAINT deliveries_send_payload_claimed
            CHECK (send_payload IS NULL OR (state = 'sending' AND NOT suppressed AND claim_token IS NOT NULL)) NOT VALID");
        // Both sets are empty between passes; the partial indexes keep the engine's pickup and PHP's completion scan bounded.
        DB::statement('CREATE INDEX deliveries_send_payload_pickup ON deliveries (id) WHERE send_payload IS NOT NULL');
        DB::statement('CREATE INDEX deliveries_send_outcome_pending ON deliveries (id) WHERE send_outcome IS NOT NULL');
    }

    public function down(): void
    {
        Schema::table('deliveries', static function (Blueprint $table): void {
            $table->dropColumn(['send_payload', 'send_outcome']);
        });
    }
};
