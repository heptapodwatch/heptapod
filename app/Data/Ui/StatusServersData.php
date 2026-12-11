<?php

declare(strict_types=1);

namespace Heptapod\Data\Ui;

use Heptapod\Contracts\ServerIssueRowData;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** Servers on the Status page: how many there are, how many await their first report, and their open issues; how many have one is the shell's mark (ShellMarkData). */
#[TypeScript]
final class StatusServersData extends Data
{
    /** @param list<ServerIssueRowData> $issues */
    public function __construct(public readonly int $total, public readonly int $awaiting, public readonly array $issues) {}
}
