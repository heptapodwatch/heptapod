<?php

use Heptapod\Contracts\CheckType;
use Heptapod\Jobs\RunCheck;
use Heptapod\Providers\LocalFixtureServiceProvider;
use Illuminate\Contracts\Queue\ShouldBeUnique;

// In the serial Arch suite: Pest's arch plugin keeps every parsed AST of a run in a process-wide cache (ObjectsRepository),
// which in a parallel Feature worker stayed for the rest of that worker's tests.
$loader = require dirname(__DIR__, 2).'/vendor/autoload.php';
$addonPrefixes = array_values(array_filter(array_keys($loader->getPrefixesPsr4()), fn (string $prefix): bool => str_starts_with($prefix, 'Heptapod\\Addons\\')));

// One target per dataset row: Pest's not->toUse over an array of targets fails only when every target uses the dependency.
arch('production code does not import boundary fakes', function (string $namespace): void {
    expect($namespace)->not->toUse('Heptapod\\Testing')
        ->ignoring(LocalFixtureServiceProvider::class); // Binds the recorded Oh Dear import client only in the local environment.
})->with(['Heptapod\\Checks', 'Heptapod\\Models', 'Heptapod\\Providers', ...$addonPrefixes]);
arch('check types live in addons')->expect('Heptapod')->classes()->not->toImplement(CheckType::class)->ignoring($addonPrefixes);

arch('check jobs are unique')->expect(RunCheck::class)->toImplement(ShouldBeUnique::class);

arch('check jobs declare execution timeout', function (): void {
    $timeout = new ReflectionClass(RunCheck::class)->getProperty('timeout');
    expect($timeout->isPublic())->toBeTrue()
        ->and((string) $timeout->getType())->toBe('int');
});

test('architecture expectations run only in the Arch suite', function (): void {
    $root = dirname(__DIR__, 2);
    $files = [...glob($root.'/tests/Feature/{,*/,*/*/}*Test.php', GLOB_BRACE) ?: [], ...glob($root.'/addons/*/tests/Feature/{,*/}*Test.php', GLOB_BRACE) ?: []];
    $inFeature = array_values(array_map(static fn (string $file): string => substr($file, strlen($root) + 1),
        array_filter($files, static fn (string $file): bool => preg_match('/^\s*arch\(/m', (string) file_get_contents($file)) === 1)));

    expect($files)->not->toBeEmpty()->and($inFeature)->toBe([]);
});
