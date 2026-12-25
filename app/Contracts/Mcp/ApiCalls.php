<?php

declare(strict_types=1);

namespace Heptapod\Contracts\Mcp;

/** Calls the REST API for an MCP tool, in process and as the caller of the MCP request. */
interface ApiCalls
{
    /** Whether the caller's token holds the abilities the route asks for and their role may use them; false when no addon registered the route. */
    public function allows(string $route): bool;

    /**
     * @param  array<string, mixed>  $parameters  path and query parameters by name; null leaves one out
     * @param  array<string, mixed>  $body  the JSON body of a route that writes
     * @param  string|null  $idempotencyKey  for the routes that answer a repeated key with their first answer
     * @return array<array-key, mixed> the decoded JSON answer, empty when the API sends none; `replayed: true` in it when an earlier call with this key did the work
     *
     * @throws ApiRefusal when the API answers with an error
     */
    public function call(string $route, array $parameters = [], array $body = [], ?string $idempotencyKey = null): array;
}
