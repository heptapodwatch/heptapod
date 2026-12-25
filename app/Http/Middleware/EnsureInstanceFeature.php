<?php

declare(strict_types=1);

namespace Heptapod\Http\Middleware;

use Closure;
use Heptapod\Contracts\InstanceFeature;
use Heptapod\Mcp\AiConnections;
use Heptapod\Support\RunRoute;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A switched-off feature answers exactly like a route that does not exist, so an instance with it off cannot be told apart
 * from one without it; the data stays. As route middleware (`feature:<value>`, sorted before authentication) it gates the
 * feature's pages. As the last global middleware, right before routing and inside CORS and the API entry throttle like the
 * router, it gates every method on the features' apiPaths() and the paths of AI connections (AiConnections), so OPTIONS and wrong methods never reach the router's
 * method handling: an API path gets the router's own 404, message included, any other path the fallback route's page.
 */
final readonly class EnsureInstanceFeature
{
    public function __construct(private Router $router, private RunRoute $run) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next, ?string $feature = null): Response
    {
        if ($feature === null ? InstanceFeature::serves($request->decodedPath()) && AiConnections::serves($request->decodedPath()) : InstanceFeature::from($feature)->enabled()) {
            return $next($request);
        }
        if ($feature === null && ! $request->is('api/*')) {
            return $this->unknownPage($request, $next);
        }

        throw new NotFoundHttpException(sprintf('The route %s could not be found.', $request->path()));
    }

    /**
     * Runs the fallback route (routes/web.php) with its session and locale, as the router does for a path nobody registered.
     *
     * @param  Closure(Request): Response  $next
     */
    private function unknownPage(Request $request, Closure $next): Response
    {
        $fallback = array_find($this->router->getRoutes()->getRoutes(), static fn (Route $route): bool => $route->isFallback)
            ?? throw new \LogicException('The fallback route is missing.');
        // No page route takes any other method (PROPFIND, TRACE), so the router refuses it alike on every page path.
        if (! in_array($request->getMethod(), $fallback->methods(), true)) {
            return $next($request);
        }
        // As the kernel does right before routing: this gives the request its user.
        app()->instance('request', $request);

        return ($this->run)($fallback, $request) ?? throw new \LogicException('The fallback route must match every page path.');
    }
}
