<?php

declare(strict_types=1);

namespace Tests\Support\Recording;

final readonly class RecordedRun
{
    public function __construct(public bool $accepted, public ?int $runId) {}
}
