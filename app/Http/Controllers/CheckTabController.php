<?php

declare(strict_types=1);

namespace Heptapod\Http\Controllers;

use Heptapod\Contracts\Findings\FindingsView;
use Heptapod\Enums\DailyMetricRange;
use Heptapod\Enums\ResponseTimeRange;
use Heptapod\Models\Incident;
use Heptapod\Models\User;
use Heptapod\Queries\SiteDetailReader;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;

final class CheckTabController extends Controller
{
    public function __invoke(#[CurrentUser] User $user, Request $request, int $site, int $check, SiteDetailReader $reader): Response|RedirectResponse
    {
        $requested = $request->query('response_range', ResponseTimeRange::Hours24->value);
        $range = is_string($requested) ? ResponseTimeRange::tryFrom($requested) : null;
        // An edited or outdated link: open the same check on its default range and say so.
        if ($range === null) {
            Inertia::flash('toast', ['type' => 'warning', 'message' => __('history.unknown_range')]);

            return to_route('sites.checks.show', ['site' => $site, 'check' => $check]);
        }

        $requestedMetrics = $request->query('metric_range', DailyMetricRange::Days30->value);
        $metricRange = is_string($requestedMetrics) ? DailyMetricRange::tryFrom($requestedMetrics) : null;
        if ($metricRange === null) {
            Inertia::flash('toast', ['type' => 'warning', 'message' => __('history.unknown_daily_range')]);

            return to_route('sites.checks.show', ['site' => $site, 'check' => $check]);
        }

        $incident = null;
        if ($request->query->has('incident')) {
            $requestedIncident = filter_var($request->query('incident'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $incident = $requestedIncident === false ? null
                : Incident::query()->where('site_id', $site)->where('check_id', $check)->whereKey($requestedIncident)->first();
            // An edited link or an incident of another check: open the check itself and say so.
            if ($incident === null) {
                Inertia::flash('toast', ['type' => 'warning', 'message' => __('history.unknown_incident')]);

                return to_route('sites.checks.show', ['site' => $site, 'check' => $check]);
            }
        }

        Validator::make($request->query(), [
            'notification_group' => ['nullable', 'string', 'regex:/^(delivery|event):[1-9][0-9]*$/D', 'required_with:notification_before'],
            'notification_before' => ['nullable', 'date', 'required_with:notification_before_id'],
            'notification_before_id' => ['nullable', 'integer', 'min:1', 'required_with:notification_before'],
        ])->validate();
        $notifications = $request->filled('notification_group') ? [
            'group' => $request->string('notification_group')->toString(),
            'cursor' => $request->filled('notification_before') ? $request->string('notification_before')->toString().'|'.$request->integer('notification_before_id') : null,
            'required' => $request->header('X-Inertia-Partial-Component') === 'sites/show'
                && in_array('incident_block.expanded_notifications', explode(',', $request->header('X-Inertia-Partial-Data', '')), true),
        ] : null;

        $view = $request->query('findings_view') === 'ignored' ? FindingsView::Ignored : FindingsView::Current;

        return Inertia::render('sites/show', $reader->checkPage($user, $site, $check, $range, $metricRange, $view, $incident, $notifications));
    }
}
