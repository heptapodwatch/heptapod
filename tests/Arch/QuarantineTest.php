<?php

use Tests\Quarantine;

// The CI selection excludes exactly the documented quarantine, and a removed or renamed file must leave the list.
test('the Feature suite excludes exactly the documented, existing quarantine', function (): void {
    $document = new DOMDocument;
    expect($document->load(dirname(__DIR__, 2).'/phpunit.xml'))->toBeTrue();
    $nodes = new DOMXPath($document)->query("/phpunit/testsuites/testsuite[@name='Feature']/exclude");
    expect($nodes)->not->toBeFalse();
    $excluded = array_map(static fn (DOMNode $node): string => trim($node->textContent), iterator_to_array($nodes));
    $listed = array_keys(Quarantine::Files);
    sort($excluded);
    sort($listed);

    expect($excluded)->toBe($listed);
    foreach (Quarantine::Files as $file => $entry) {
        expect(is_file(dirname(__DIR__, 2).'/'.$file))->toBeTrue("Stale quarantine entry {$file}: remove it from tests/Quarantine.php and phpunit.xml.")
            ->and($entry['cause'])->toBeIn(['product', 'test'])
            ->and($entry['owner'])->not->toBe('')
            ->and($entry['note'])->not->toBe('');
    }
});
