<?php

declare(strict_types=1);

namespace Heptapod\Http\Middleware;

use Closure;
use Heptapod\Contracts\InstanceFeature;
use Illuminate\Http\Request;
use Illuminate\Routing\Pipeline;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A switched-off feature answers exactly like a route that does not exist, so an instance with it off cannot be told apart
 * from one without it; the data stays. As route middleware (`feature:<value>`, sorted before authentication) it gates the
 * feature's pages. As the last global middleware, right before routing and inside CORS and the API entry throttle like the
 * router, it gates every method on the features' gatedPaths(), so OPTIONS and wrong methods never reach the router's
 * method handling: an API path gets the router's own 404, message included, any other path the fallback route's page.
 */
final readonly class EnsureInstanceFeature
{
    public function __construct(private Router $router) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next, ?string $feature = null): Response
    {
        if ($feature === null ? InstanceFeature::serves($request->decodedPath()) : InstanceFeature::from($feature)->enabled()) {
            return $next($request);
        }
        if ($feature === null && ! $request->is('api/*')) {
            return $this->unknownPage($request);
        }

        throw new NotFoundHttpException(sprintf('The route %s could not be found.', $request->path()));
    }

    /** Runs the fallback route (routes/web.php) with its session and locale, as the router does for a path nobody registered. */
    private function unknownPage(Request $request): Response
    {
        $fallback = array_find($this->router->getRoutes()->getRoutes(), static fn (Route $route): bool => $route->isFallback)
            ?? throw new \LogicException('The fallback route is missing.');
        // As the kernel does right before routing: this gives the request its user.
        app()->instance('request', $request);
        $request->setRouteResolver(static fn (): Route => $fallback);
        $fallback->bind($request);

        // The pipeline renders the fallback's 404 inside the session, like every exception of a route.
        return $this->router->prepareResponse($request, new Pipeline(app())->send($request)->through($this->router->gatherRouteMiddleware($fallback))
            ->then(fn (Request $request): Response => $this->router->prepareResponse($request, $fallback->run())));
    }
}
