<?php

declare(strict_types=1);

use Heptapod\Contracts\PublicSuffixList;
use Illuminate\Filesystem\Filesystem;

it('reads the core Public Suffix List once per process', function (): void {
    $resources = sys_get_temp_dir().'/heptapod-psl-'.bin2hex(random_bytes(8)).'/resources';
    mkdir($resources, 0777, true);
    file_put_contents($resources.'/public_suffix_list.dat', "// ===BEGIN ICANN DOMAINS===\nco.psltest\n// ===END ICANN DOMAINS===\n// ===BEGIN PRIVATE DOMAINS===\nblog.co.psltest\n// ===END PRIVATE DOMAINS===\n");
    app()->setBasePath(dirname($resources));
    try {
        $rules = app(PublicSuffixList::class)->rules();
        unlink($resources.'/public_suffix_list.dat');

        expect(app(PublicSuffixList::class)->rules())->toBe($rules)
            ->and($rules->getICANNDomain('www.example.co.psltest')->registrableDomain()->toString())->toBe('example.co.psltest');
    } finally {
        app(Filesystem::class)->deleteDirectory(dirname($resources));
    }
});
