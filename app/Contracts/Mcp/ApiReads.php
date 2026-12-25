<?php

declare(strict_types=1);

namespace Heptapod\Contracts\Mcp;

/** Reads the REST API for an MCP tool, in process and as the caller of the MCP request. */
interface ApiReads
{
    /** Whether the caller's token holds the abilities the route asks for; false when no addon registered the route. */
    public function allows(string $route): bool;

    /**
     * @param  array<string, mixed>  $parameters  path and query parameters by name; null leaves one out
     * @return array<array-key, mixed> the decoded JSON body
     *
     * @throws ApiRefusal when the API answers with an error
     */
    public function get(string $route, array $parameters = []): array;
}
