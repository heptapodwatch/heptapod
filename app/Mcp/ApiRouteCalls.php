<?php

declare(strict_types=1);

namespace Heptapod\Mcp;

use Heptapod\Actions\CreateApiToken;
use Heptapod\Contracts\InstanceFeature;
use Heptapod\Contracts\Mcp\ApiCalls;
use Heptapod\Contracts\Mcp\ApiRefusal;
use Heptapod\Models\User;
use Heptapod\Support\Api\Idempotency;
use Heptapod\Support\RunRoute;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Arr;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

/**
 * Runs a tool's call on the API route it names, middleware included: token abilities, policies, client limits, the
 * per-token rate limit and validation all apply there, so a tool cannot see or change more than the same token on the API.
 */
final readonly class ApiRouteCalls implements ApiCalls
{
    public function __construct(private Router $router, private RunRoute $run, private CreateApiToken $tokens) {}

    public function allows(string $route): bool
    {
        $user = request()->user();
        $target = $this->served($route);
        if (! $target instanceof Route || ! $user instanceof User) {
            return false;
        }
        // An older token can hold more than its user's role may use (`*` does), which every such route answers with a 403.
        $usable = $this->tokens->allowedAbilities($user, $user->tokenClientConstraint() !== null);
        foreach ($target->gatherMiddleware() as $middleware) {
            if (! is_string($middleware)) {
                continue;
            }
            [$class, $abilities] = [...explode(':', $middleware, 2), ''];
            $held = array_filter(explode(',', $abilities), static fn (string $ability): bool => in_array($ability, $usable, true) && $user->tokenCan($ability));
            if (($class === CheckAbilities::class && count($held) < count(explode(',', $abilities))) || ($class === CheckForAnyAbility::class && $held === [])) {
                return false;
            }
        }

        return true;
    }

    public function call(string $route, array $parameters = [], array $body = [], ?string $idempotencyKey = null): array
    {
        $target = $this->served($route) ?? throw new \LogicException("The API does not serve the route {$route}.");
        $outer = request();
        $method = $target->methods()[0];
        $request = Request::create(route('api.'.$route, self::query($parameters)), $method, server: ['REMOTE_ADDR' => $outer->ip(), 'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => $outer->headers->get('Authorization', ''), ...($method === 'GET' ? [] : ['CONTENT_TYPE' => 'application/json']),
            ...($idempotencyKey === null ? [] : ['HTTP_IDEMPOTENCY_KEY' => $idempotencyKey])], content: $method === 'GET' ? null : json_encode((object) $body, JSON_THROW_ON_ERROR));
        // Form requests, guards and resources read the container's request, so the API's own request stands in for it.
        app()->instance('request', $request);
        try {
            $response = ($this->run)($target, $request) ?? throw new ApiRefusal(404, ['error' => 'not_found']);
        } finally {
            app()->instance('request', $outer);
        }
        if ($response->getStatusCode() === 204) {
            return [];
        }
        $answer = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($answer)) {
            throw new \LogicException("The API route {$route} did not answer with a JSON object or list.");
        }
        if ($response->getStatusCode() >= 400) {
            // Never the debug fields of a local environment.
            /** @var array<string, mixed> $error */
            $error = Arr::only($answer, ['error', 'code', 'message', 'errors', 'details']);
            $wait = $response->headers->get('Retry-After');
            throw new ApiRefusal($response->getStatusCode(), [...$error, ...($wait === null ? [] : ['retry_after_seconds' => (int) $wait])]);
        }

        return $response->headers->has(Idempotency::ReplayedHeader) ? [...$answer, 'replayed' => true] : $answer;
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

    /** The gate of a switched-off feature runs before routing, so a call in process has to ask it here. */
    private function served(string $route): ?Route
    {
        $target = $this->router->getRoutes()->getByName('api.'.$route);

        return $target instanceof Route && InstanceFeature::serves($target->uri()) ? $target : null;
    }
}
