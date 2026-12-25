<?php

declare(strict_types=1);

namespace Heptapod\Mcp;

use Heptapod\Contracts\InstanceFeature;
use Heptapod\Contracts\Mcp\ApiReads;
use Heptapod\Contracts\Mcp\ApiRefusal;
use Heptapod\Models\User;
use Heptapod\Support\RunRoute;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Arr;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

/**
 * Runs a tool's read on the API route it names, middleware included: token abilities, policies, client limits, the
 * per-token rate limit and validation all apply there, so a tool cannot see more than the same token sees on the API.
 */
final readonly class ApiRouteReads implements ApiReads
{
    public function __construct(private Router $router, private RunRoute $run) {}

    public function allows(string $route): bool
    {
        $user = request()->user();
        $target = $this->served($route);
        if (! $target instanceof Route || ! $user instanceof User) {
            return false;
        }
        foreach ($target->gatherMiddleware() as $middleware) {
            if (! is_string($middleware)) {
                continue;
            }
            [$class, $abilities] = [...explode(':', $middleware, 2), ''];
            $held = array_filter(explode(',', $abilities), $user->tokenCan(...));
            if (($class === CheckAbilities::class && count($held) < count(explode(',', $abilities))) || ($class === CheckForAnyAbility::class && $held === [])) {
                return false;
            }
        }

        return true;
    }

    public function get(string $route, array $parameters = []): array
    {
        $target = $this->served($route) ?? throw new \LogicException("The API does not serve the route {$route}.");
        $outer = request();
        $request = Request::create(route('api.'.$route, self::query($parameters)), 'GET', server: ['REMOTE_ADDR' => $outer->ip(), 'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => $outer->headers->get('Authorization', '')]);
        // Form requests, guards and resources read the container's request, so the API's own request stands in for it.
        app()->instance('request', $request);
        try {
            $response = ($this->run)($target, $request) ?? throw new ApiRefusal(404, ['error' => 'not_found']);
        } finally {
            app()->instance('request', $outer);
        }
        $body = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($body)) {
            throw new \LogicException("The API route {$route} did not answer with a JSON object or list.");
        }
        if ($response->getStatusCode() >= 400) {
            // Never the debug fields of a local environment.
            /** @var array<string, mixed> $error */
            $error = Arr::only($body, ['error', 'code', 'message', 'errors', 'details']);
            throw new ApiRefusal($response->getStatusCode(), $error);
        }

        return $body;
    }

    /**
     * @param  array<array-key, mixed>  $parameters
     * @return array<array-key, mixed>
     */
    private static function query(array $parameters): array
    {
        return array_map(static fn (mixed $value): mixed => match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_array($value) => self::query($value),
            default => $value,
        }, array_filter($parameters, static fn (mixed $value): bool => $value !== null));
    }

    /** The gate of a switched-off feature runs before routing, so a read in process has to ask it here. */
    private function served(string $route): ?Route
    {
        $target = $this->router->getRoutes()->getByName('api.'.$route);

        return $target instanceof Route && InstanceFeature::serves($target->uri()) ? $target : null;
    }
}
