<?php

declare(strict_types=1);

namespace Heptapod\Contracts;

/** A type whose availability a query can test per `checks` row, so a projection over checks need not read it up front. */
interface ReportsAvailabilitySql extends ReportsAvailability
{
    /** @return literal-string a boolean SQL condition, true while the type can run */
    public function availableSql(): string;
}
