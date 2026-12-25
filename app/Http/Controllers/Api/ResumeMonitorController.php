<?php

declare(strict_types=1);

namespace Heptapod\Http\Controllers\Api;

use Dedoc\Scramble\Attributes\Group;
use Heptapod\Actions\AuthorizeSiteWrite;
use Heptapod\Actions\ResumeSite;
use Heptapod\Concerns\RejectsUnsupportedFields;
use Heptapod\Http\Controllers\Controller;
use Heptapod\Http\Resources\OhDear\MonitorResource;
use Heptapod\Models\Site;
use Heptapod\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

#[Group('Monitors')]
final class ResumeMonitorController extends Controller
{
    use RejectsUnsupportedFields;

    public function __invoke(#[CurrentUser] User $user, Request $request, Site $monitor, ResumeSite $resume, AuthorizeSiteWrite $authorize): MonitorResource
    {
        // Early and unlocked, so a hidden monitor answers 404 like a missing one even while the access lock is busy.
        Gate::authorize('update', $monitor);
        $this->rejectUnsupportedFields($request->all(), []);
        $authorize($user, 'update', static fn () => $resume($monitor), $monitor);

        return MonitorResource::of($monitor->refresh());
    }
}
