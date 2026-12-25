<?php

declare(strict_types=1);

namespace Heptapod\Http\Controllers\Api;

use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\Group;
use Heptapod\Actions\AuthorizeSiteWrite;
use Heptapod\Actions\PauseSite;
use Heptapod\Concerns\RejectsUnsupportedFields;
use Heptapod\Http\Controllers\Controller;
use Heptapod\Http\Resources\OhDear\MonitorResource;
use Heptapod\Models\Site;
use Heptapod\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

/** The web app's "Pause site"; its choices (until resumed, 1 hour, tomorrow) are one absolute end here, so a retry sets the same one. */
#[Group('Monitors')]
final class PauseMonitorController extends Controller
{
    use RejectsUnsupportedFields;

    public function __invoke(#[CurrentUser] User $user, Request $request, Site $monitor, PauseSite $pause, AuthorizeSiteWrite $authorize): MonitorResource
    {
        // Early and unlocked, so a hidden monitor answers 404 like a missing one even while the access lock is busy.
        Gate::authorize('update', $monitor);
        $this->rejectUnsupportedFields($request->all(), ['resume_at']);
        /** @var array{resume_at?: string|null} $data */
        $data = Validator::make($request->all(), ['resume_at' => [$request->input('resume_at') === null ? 'nullable' : 'filled', 'string', 'date', 'regex:/(Z|[+-]\d{2}:\d{2})$/D',
            'after:now', 'before_or_equal:'.CarbonImmutable::now('UTC')->addDays(365)->toIso8601String()]], ['resume_at' => __('api.invalid_resume_at')])->validate();
        $resumeAt = isset($data['resume_at']) ? CarbonImmutable::parse($data['resume_at'])->utc() : null;
        $authorize($user, 'update', static fn () => $pause($monitor, $resumeAt), $monitor);

        return MonitorResource::of($monitor->refresh());
    }
}
