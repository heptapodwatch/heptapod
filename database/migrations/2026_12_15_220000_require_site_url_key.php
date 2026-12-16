<?php

declare(strict_types=1);

use Heptapod\Actions\NormaliseSiteUrl;
use Heptapod\Support\ConsoleText;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Every site gets its address key, so duplicate detection reads one unique index. Sites the 2026-11-07 backfill or a
 * rollback-era write left without a key get it from their canonical address. A site whose address duplicates another
 * or is no longer accepted stops the upgrade: the operator changes or deletes it with the running release first.
 */
return new class extends Migration
{
    // Each fill and each constraint step commits on its own, so no step holds a lock on sites for long.
    public $withinTransaction = false;

    public function up(): void
    {
        $normalise = new NormaliseSiteUrl;
        $refused = [];
        DB::table('sites')->whereNull('url_key')->select('id', 'url', 'friendly_name')->orderBy('id')
            ->chunkById(500, function ($sites) use ($normalise, &$refused): void {
                foreach ($sites as $site) {
                    /** @var stdClass&object{id: int, url: string, friendly_name: string|null} $site */
                    $name = sprintf('site %d (%s)', $site->id, ConsoleText::sanitize($site->friendly_name ?? ''));
                    try {
                        $key = $normalise->key($site->url);
                    } catch (ValidationException) {
                        // The address may carry credentials, so it is not printed.
                        $refused[] = "{$name}: its address is not accepted any more";

                        continue;
                    }
                    $holder = DB::table('sites')->where('url_key', $key)->value('id');
                    if (is_int($holder)) {
                        $refused[] = sprintf('%s: %s is already monitored by site %d', $name, ConsoleText::sanitize($site->url), $holder);

                        continue;
                    }
                    DB::table('sites')->where('id', $site->id)->update(['url_key' => $key]);
                }
            });
        if ($refused !== []) {
            throw new LogicException("Change the address of these sites or delete them with the current release, then upgrade again:\n".implode("\n", $refused));
        }
        // A validated check constraint lets SET NOT NULL skip its full-table scan under the exclusive lock.
        DB::statement('ALTER TABLE sites DROP CONSTRAINT IF EXISTS sites_url_key_present');
        DB::statement('ALTER TABLE sites ADD CONSTRAINT sites_url_key_present CHECK (url_key IS NOT NULL) NOT VALID');
        DB::statement('ALTER TABLE sites VALIDATE CONSTRAINT sites_url_key_present');
        DB::statement('ALTER TABLE sites ALTER COLUMN url_key SET NOT NULL');
        DB::statement('ALTER TABLE sites DROP CONSTRAINT sites_url_key_present');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE sites ALTER COLUMN url_key DROP NOT NULL');
    }
};
