<?php

declare(strict_types=1);

namespace Heptapod\Data\Ui;

use Heptapod\Contracts\ServerIssueRowData;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** Servers on the Status page: how many there are, how many need attention, and their open issues. */
#[TypeScript]
final class StatusServersData extends Data
{
    /** @param list<ServerIssueRowData> $issues */
    public function __construct(public readonly int $total, public readonly int $with_issues, public readonly array $issues) {}
}
