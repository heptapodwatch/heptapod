<?php

declare(strict_types=1);

namespace Heptapod\Contracts\Findings;

/**
 * The orders of a check's findings table (`findings_sort`, ListPaging::sort); a leading minus reverses one. A check offers
 * those it has a column for; without one the table keeps its stored order.
 */
enum FindingsSort: string
{
    /** Failing since, newest first. */
    case Since = 'since';
    /** The HTTP status code, lowest first. */
    case Result = 'result';
    /** The page the finding was found on. */
    case FoundOn = 'found_on';

    /** @return list<string> every value and its reverse, for validation */
    public static function parameters(): array
    {
        $values = array_column(self::cases(), 'value');

        return [...$values, ...array_map(static fn (string $value): string => '-'.$value, $values)];
    }
}
