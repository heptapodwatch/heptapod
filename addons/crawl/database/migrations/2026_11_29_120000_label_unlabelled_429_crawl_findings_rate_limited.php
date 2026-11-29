<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Findings stored before the classification policy kept a 429 without a label, which counts as broken. Carry-forward
     * then kept them for good: every later crawl saw the link rate limited, and that never confirms a fix. Policy 1
     * labels every 429 rate limited (not verifiable); give the old rows the same label.
     */
    public function up(): void
    {
        DB::table('crawl_findings')->where('status_code', 429)
            ->where(static fn (Builder $query): Builder => $query->whereNull('error_message')->orWhere('error_message', 'request_failed'))
            ->update(['error_message' => 'rate_limited']);
    }

    public function down(): void
    {
        // The broken label was the defect; it is not restored.
    }
};
