<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The one normalization every search compares on, fields and typed words alike (Heptapod\Contracts\TextSearch): lower
 * case, no accents, single spaces, no leading URL scheme or `www.`, no trailing slash. It needs the pg_trgm and unaccent
 * extensions in the `public` schema (the database's search path): both ship with PostgreSQL's contrib modules and are
 * trusted, so the database owner creates them here; a server without them, or a role that may not create them, stops this migration. STABLE, not IMMUTABLE:
 * the unaccent rules are a file that can change, so no index or cached plan may keep their result.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');
        DB::statement('CREATE EXTENSION IF NOT EXISTS unaccent');
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION heptapod_search_text(value text) RETURNS text
                LANGUAGE sql STABLE STRICT PARALLEL SAFE
                RETURN btrim(rtrim(regexp_replace(btrim(regexp_replace(lower(public.unaccent('public.unaccent'::regdictionary, value)), '\s+', ' ', 'g')),
                    '^([a-z][a-z0-9+.-]*://)?(www\.)?', ''), '/'))
            SQL);
    }

    public function down(): void
    {
        // The extensions stay: other objects of the database may have come to depend on them.
        DB::statement('DROP FUNCTION IF EXISTS heptapod_search_text(text)');
    }
};
