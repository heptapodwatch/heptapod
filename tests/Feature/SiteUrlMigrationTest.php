<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Heptapod\Models\Site;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-05T12:00:00Z'));
});

/** Inserts a site as a release without the address key wrote it. */
function siteWithoutUrlKey(string $url, string $name): int
{
    $attributes = Site::factory()->raw(['url' => $url, 'url_key' => null, 'friendly_name' => $name]);
    unset($attributes['url_key']);

    return DB::table('sites')->insertGetId([...$attributes, 'created_at' => now(), 'updated_at' => now()]);
}

function urlKeyNullable(): bool
{
    return collect(Schema::getColumns('sites'))->firstWhere('name', 'url_key')['nullable'];
}

it('keys every site from its canonical address and then requires the key', function (): void {
    $required = require database_path('migrations/2026_12_15_220000_require_site_url_key.php');
    $required->down();
    $keyed = Site::factory()->create(['url' => 'https://keyed.example']);
    $rollbackEra = siteWithoutUrlKey('HTTP://Rollback.example/', 'Rollback era');
    $before = DB::table('sites')->select('id', 'url', 'updated_at')->orderBy('id')->get()->all();

    $required->up();

    expect(DB::table('sites')->where('id', $rollbackEra)->value('url_key'))->toBe(hash('sha256', 'rollback.example'))
        ->and(DB::table('sites')->where('id', $keyed->id)->value('url_key'))->toBe(hash('sha256', 'keyed.example'))
        ->and(DB::table('sites')->select('id', 'url', 'updated_at')->orderBy('id')->get()->all())->toEqual($before)
        ->and(urlKeyNullable())->toBeFalse()
        ->and(collect(Schema::getIndexes('sites'))->firstWhere('name', 'sites_url_key_unique')['unique'])->toBeTrue();
});

it('refuses the upgrade naming each site the 2026-11-07 backfill left without a key, and never prints credentials', function (): void {
    $required = require database_path('migrations/2026_12_15_220000_require_site_url_key.php');
    $keyAdded = require database_path('migrations/2026_11_07_195743_add_url_key_to_sites.php');
    $required->down();
    $keyAdded->down();
    $first = siteWithoutUrlKey('https://EXAMPLE.com/', 'First');
    $collision = siteWithoutUrlKey('http://example.com', 'Collision');
    $credentials = siteWithoutUrlKey('https://user:hunter2@private.example', 'With credentials');
    $keyAdded->up();

    expect(fn () => $required->up())->toThrow(function (LogicException $refusal) use ($first, $collision, $credentials): void {
        expect($refusal->getMessage())->toContain("site {$collision} (Collision): http://example.com is already monitored by site {$first}")
            ->toContain("site {$credentials} (With credentials): its address is not accepted any more")
            ->not->toContain('hunter2');
    });
    expect(urlKeyNullable())->toBeTrue();

    // With the collision gone and the address fixed, the same migration finishes.
    DB::table('sites')->where('id', $collision)->delete();
    DB::table('sites')->where('id', $credentials)->update(['url' => 'https://private.example']);
    $required->up();
    expect(urlKeyNullable())->toBeFalse();
});
