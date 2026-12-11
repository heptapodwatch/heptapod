<?php

declare(strict_types=1);

namespace Heptapod\Data\Ui;

use Heptapod\Contracts\ServerIssueRowData;
use Heptapod\SystemHealth\SystemIssueRowData;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One row of the Incidents list: a site incident, a server issue or a system issue. Exactly one payload is set; each
 * owner words its own row. The times mean the same for every type.
 */
#[TypeScript]
final class IncidentListRowData extends Data
{
    public function __construct(
        /** Unique across types, e.g. `site:12`: the ids of the three tables overlap. */
        public readonly string $key,
        public readonly string $started_at,
        public readonly ?string $resolved_at,
        public readonly int $duration_seconds,
        public readonly ?IncidentData $incident = null,
        /** The site's client, for site rows of the Incidents page. */
        public readonly ?string $client_name = null,
        public readonly ?ServerIssueRowData $server_issue = null,
        public readonly ?SystemIssueRowData $system_issue = null,
    ) {
        if (count(array_filter([$incident, $server_issue, $system_issue])) !== 1) {
            throw new \LogicException('An incident list row needs exactly one payload.');
        }
    }

    public static function forSite(IncidentData $incident, ?string $clientName = null): self
    {
        return new self('site:'.$incident->id, $incident->started_at, $incident->resolved_at, $incident->duration_seconds, $incident, $clientName);
    }
}
