<?php

declare(strict_types=1);

namespace Heptapod\Contracts\Mcp;

/** The API refused a tool's call: its status and its own error body, which the tool hands to the caller. */
final class ApiRefusal extends \RuntimeException
{
    /** @param array<string, mixed> $error */
    public function __construct(public readonly int $status, public readonly array $error)
    {
        parent::__construct('The API answered '.$status.'.');
    }
}
