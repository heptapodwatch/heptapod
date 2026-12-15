<?php

declare(strict_types=1);

namespace Tests;

/**
 * Feature tests excluded from the CI php-tests selection (test-hygiene T1, 2026-10-29), mirrored by the
 * <exclude> entries of the Feature test suite in phpunit.xml. Each names its cause class and owner area:
 * product = suspected product drift (the test asserts documented behavior), test = stale test expectation or fixture.
 * QuarantineTest keeps both lists equal and fails when a listed file no longer exists, so the list can only shrink.
 */
final class Quarantine
{
    /** @var array<string, array{cause: 'product'|'test', owner: string, note: string}> */
    public const array Files = [
    ];
}
