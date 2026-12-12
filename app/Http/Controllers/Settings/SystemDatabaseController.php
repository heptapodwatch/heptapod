<?php

declare(strict_types=1);

namespace Heptapod\Http\Controllers\Settings;

use Heptapod\Data\Ui\SystemDatabasePageData;
use Heptapod\Http\Controllers\Controller;
use Heptapod\SystemHealth\DatabaseGrowth;
use Heptapod\SystemHealth\DatabaseGrowthData;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\LaravelData\Lazy;

/** System → Database: how large the database is and where it is heading, for those who may see System health. */
final class SystemDatabaseController extends Controller
{
    public function __invoke(DatabaseGrowth $growth): Response
    {
        return Inertia::render('system/database', new SystemDatabasePageData(
            growth: Lazy::closure(static fn (): ?DatabaseGrowthData => $growth->read()),
        ));
    }
}
