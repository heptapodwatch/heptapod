<?php

declare(strict_types=1);

namespace Heptapod\Addons\Servers\Http;

use Closure;
use Heptapod\Addons\Servers\Server;
use Heptapod\Addons\Servers\ServerToken;
use Heptapod\Contracts\HostServer;
use Heptapod\Contracts\InstanceFeature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Global middleware for /agent, a namespace reserved for agent traffic: switched off, every method answers 404 before
 * routing, except the reports of Heptapod's own host (HostServer), which is monitored whatever the switch; switched on, every refusal (from the controller, the throttle or the web fallback route for a wrong method)
 * gets one small JSON word as its body and no-store, never a page. The framework's other headers (Retry-After) stay;
 * a 503 without one (maintenance mode, `artisan down` without --retry) gets MaintenanceRetryAfterSeconds.
 */
final readonly class AgentResponses
{
    /** The agent reads only the status and Retry-After; the body never echoes input. */
    private const array Errors = [401 => 'unauthorized', 404 => 'not_found', 413 => 'too_large', 415 => 'unsupported_media_type',
        422 => 'invalid_report', 429 => 'too_many_reports'];

    /** The agent's first failure wait (FIRST_FAILURE_WAIT in agent/src/send.rs): soon back after maintenance ends. */
    public const int MaintenanceRetryAfterSeconds = 30;

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('agent', 'agent/*')) {
            return $next($request);
        }
        if (! InstanceFeature::Servers->enabled() && ! self::fromOwnHost($request)) {
            return self::error(404);
        }
        $response = $next($request);
        // Nothing an agent receives is cacheable, accepted reports included.
        $response->headers->set('Cache-Control', 'no-store, private');
        if ($response->getStatusCode() < 400) {
            return $response;
        }
        $response->setContent(self::body($response->getStatusCode()));
        $response->headers->remove('Content-Length');
        $response->headers->set('Content-Type', 'application/json');
        if ($response->getStatusCode() === 503 && ! $response->headers->has('Retry-After')) {
            $response->headers->set('Retry-After', (string) self::MaintenanceRetryAfterSeconds);
        }

        return $response;
    }

    /** The bearer names the own host; the controller still checks the token itself. */
    private static function fromOwnHost(Request $request): bool
    {
        $token = ServerToken::parse($request->bearerToken());

        return $token instanceof ServerToken && app(HostServer::class)->monitored()
            && Server::query()->where('own_host', true)->where('public_id', $token->publicId)->getQuery()->exists();
    }

    private static function body(int $status): string
    {
        return json_encode(['error' => self::Errors[$status] ?? ($status >= 500 ? 'server_error' : 'refused')], JSON_THROW_ON_ERROR);
    }

    /** @param array<string, string> $headers */
    public static function error(int $status, array $headers = []): JsonResponse
    {
        return new JsonResponse(self::body($status), $status, [...$headers, 'Cache-Control' => 'no-store, private'], json: true);
    }
}
