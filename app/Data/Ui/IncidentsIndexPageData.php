<?php

declare(strict_types=1);

namespace Heptapod\Data\Ui;

use Heptapod\Contracts\ListFilterData;
use Heptapod\Contracts\PaginationData;
use Heptapod\Enums\IncidentType;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Support\Lazy\ClosureLazy;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
final class IncidentsIndexPageData extends Data
{
    /**
     * @param  ClosureLazy|list<IncidentListRowData>  $incidents
     * @param  list<IncidentType>  $types  the types the request lists (IncidentsReader::types)
     * @param  ClosureLazy|array<string, ListFilterData>  $filters
     */
    public function __construct(
        public readonly ClosureLazy|array $incidents,
        public readonly ClosureLazy|PaginationData $incidents_pagination,
        /** How many incidents Open lists with the other filters. */
        public readonly ClosureLazy|int $open_count,
        public readonly array $types,
        public readonly ClosureLazy|array $filters,
        /** The list's order (IncidentsReader::Sorts). */
        public readonly string $sort,
        public readonly ClosureLazy|IncidentSummaryData $summary,
    ) {}
}
