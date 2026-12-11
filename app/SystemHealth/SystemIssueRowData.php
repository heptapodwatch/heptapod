<?php

declare(strict_types=1);

namespace Heptapod\SystemHealth;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** A system issue as the Incidents list words it: its title, open or resolved. */
#[TypeScript]
final class SystemIssueRowData extends Data
{
    /** @param array<string, int|string|null> $details the facts its title interpolates */
    public function __construct(
        public readonly string $title_key,
        public readonly array $details,
    ) {}

    /** A kind only a newer release knows keeps its row under a generic title: kinds are validated on write, tolerated on read. */
    public static function fromStored(string $kind, mixed $details): self
    {
        $known = SystemIssueKind::tryFrom($kind);
        /** @var array<string, int|string|null> $facts */
        $facts = is_array($details) ? $details : [];

        return $known === null ? new self('Unknown system issue', []) : new self($known->titleKey($facts), $facts);
    }
}
