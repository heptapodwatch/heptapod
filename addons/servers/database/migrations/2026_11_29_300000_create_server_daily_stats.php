<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per server and UTC day, rolled up from the raw samples (ServerDailyStats): the 7- and 14-day charts, the
        // disk forecast and the 14-day verdicts read these instead of two weeks of samples.
        Schema::create('server_daily_stats', function (Blueprint $table): void {
            $table->foreignId('server_id')->constrained('servers')->cascadeOnDelete();
            $table->date('day');
            $table->integer('samples');
            // Samples with a pressure share (PSI); the short counts are those at or above the waiting line.
            $table->integer('pressure_samples');
            $table->integer('cpu_short');
            $table->integer('memory_short');
            $table->integer('io_short');
            // Samples at or above the server's load per vCPU and RAM thresholds of that day.
            $table->integer('load_over');
            $table->integer('memory_over');
            // The hourly peaks: list of {at, cpu, load (per vCPU), memory, cpu_some, memory_some, io_some, disks: {mount: used}}.
            $table->jsonb('hours');
            // The day's lowest disk use per mount: {mount: used}, and how many samples reported each mount: {mount: count}.
            $table->jsonb('disk_lows');
            $table->jsonb('disk_samples');
            $table->primary(['server_id', 'day']);
        });
    }
};
