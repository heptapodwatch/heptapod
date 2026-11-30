<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The normalization every search compares on (Heptapod\Contracts\TextSearch): lower case, no accents, no leading URL
 * scheme or `www.`, no trailing slash. Both extensions are trusted, so the database owner may create them. unaccent()
 * is only STABLE (it reads its dictionary by search path); naming the dictionary makes the wrapper IMMUTABLE, so the
 * planner folds it over a searched word once per query.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');
        DB::statement('CREATE EXTENSION IF NOT EXISTS unaccent');
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION heptapod_search_text(value text) RETURNS text
                LANGUAGE sql IMMUTABLE STRICT PARALLEL SAFE
                RETURN rtrim(regexp_replace(lower(public.unaccent('public.unaccent'::regdictionary, value)), '^([a-z][a-z0-9+.-]*://)?(www\.)?', ''), '/')
            SQL);
    }

    public function down(): void
    {
        // The extensions stay: other objects of the database may have come to depend on them.
        DB::statement('DROP FUNCTION IF EXISTS heptapod_search_text(text)');
    }
};
