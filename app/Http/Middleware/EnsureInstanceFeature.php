<?php

declare(strict_types=1);

namespace Heptapod\Http\Middleware;

use Closure;
use Heptapod\Contracts\InstanceFeature;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A switched-off feature answers exactly like a route that does not exist (the router's own 404, message included), so an
 * instance with it off cannot be told apart from one without it; the data stays. As route middleware (`feature:mail_delivery`,
 * sorted before authentication) it gates the feature's pages. As the last global middleware, right before routing and
 * inside CORS and the API entry throttle like the router, it gates every method on the features' apiPaths(), so OPTIONS
 * and wrong methods never reach the router's method handling.
 */
final readonly class EnsureInstanceFeature
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next, ?string $feature = null): Response
    {
        $gated = $feature === null
            ? array_filter(InstanceFeature::cases(), static fn (InstanceFeature $case): bool => $request->is(...$case->apiPaths()))
            : [InstanceFeature::from($feature)];
        foreach ($gated as $case) {
            if (! $case->enabled()) {
                throw new NotFoundHttpException(sprintf('The route %s could not be found.', $request->path()));
            }
        }

        return $next($request);
    }
}
