<?php

declare(strict_types=1);

namespace Heptapod\Contracts;

interface CheckType
{
    public function definition(): CheckDefinition;

    /** Addon-owned datasets, e.g. DNS baselines or crawl findings; null for metric-only checks. */
    public function persistence(): ?RunPersistence;
}
