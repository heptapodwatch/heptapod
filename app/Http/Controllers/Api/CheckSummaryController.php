<?php

declare(strict_types=1);

namespace Heptapod\Http\Controllers\Api;

use Dedoc\Scramble\Attributes\Group;
use Heptapod\Contracts\CheckResult;
use Heptapod\Contracts\EngineMessage;
use Heptapod\Contracts\OhDear\CheckSummaryData;
use Heptapod\Http\Controllers\Controller;
use Heptapod\Models\Site;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

#[Group('Checks')]
final class CheckSummaryController extends Controller
{
    public function __invoke(Site $monitor, string $checkType): JsonResponse
    {
        Gate::authorize('view', $monitor);
        $query = $monitor->checks()->getQuery();
        $query->getQuery()->where('type', $checkType);
        $check = $query->firstOrFail();
        $summary = __('checks.pending');
        if ($check->summary !== null) {
            ['key' => $key, 'params' => $params] = EngineMessage::normalize($check->summary, $check->summary_params ?? []);
            $summary = __($key, $params);
        }

        return response()->json(new CheckSummaryData($check->latest_run_result === CheckResult::Pending ? null : $check->latest_run_result, $summary));
    }
}
