<?php

declare(strict_types=1);

namespace Heptapod\Support;

use Illuminate\Http\Request;
use Illuminate\Routing\Pipeline;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs one known route with its middleware, without asking the router which route a path belongs to. The router's current
 * route stays what it is. A request the route does not match runs nothing.
 */
final readonly class RunRoute
{
    public function __construct(private Router $router) {}

    /** @return Response|null null when the request is not one of this route's */
    public function __invoke(Route $route, Request $request): ?Response
    {
        // The registered route is shared by every request of a worker; its bound parameters are not.
        $route = (clone $route)->setContainer(app());
        if (! $route->matches($request)) {
            return null;
        }
        $route->bind($request);
        $request->setRouteResolver(static fn (): Route => $route);

        // The pipeline renders an exception of the route inside its middleware, as the router does.
        return $this->router->prepareResponse($request, new Pipeline(app())->send($request)->through($this->router->gatherRouteMiddleware($route))
            ->then(fn (Request $request): Response => $this->router->prepareResponse($request, $route->run())));
    }
}
