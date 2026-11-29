<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Adds the mail delivery check type to the type constraints of checks and check runs. The run constraint is added NOT
 * VALID so this transaction does not scan every run partition under its lock; the next migration validates it.
 */
return new class extends Migration
{
    private const string Before = "'uptime','performance','certificate_health','broken_links','mixed_content','dns','domain','lighthouse','cron','application_health','sitemap'";

    public function up(): void
    {
        $this->constrain(self::Before.",'mail_delivery'");
    }

    public function down(): void
    {
        $this->constrain(self::Before);
    }

    private function constrain(string $types): void
    {
        DB::statement('ALTER TABLE checks DROP CONSTRAINT checks_type_check');
        DB::statement("ALTER TABLE checks ADD CONSTRAINT checks_type_check CHECK (type IN ({$types}))");
        DB::statement('ALTER TABLE check_runs DROP CONSTRAINT check_runs_check_type_check');
        DB::statement("ALTER TABLE check_runs ADD CONSTRAINT check_runs_check_type_check CHECK (check_type IN ({$types})) NOT VALID");
    }
};
