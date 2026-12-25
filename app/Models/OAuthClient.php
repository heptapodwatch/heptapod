<?php

declare(strict_types=1);

namespace Heptapod\Models;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Laravel\Passport\Client as PassportClient;

/**
 * An AI app that registered itself (RFC 7591). Everything in it is what the app says about itself, so show its name
 * through displayName() only.
 *
 * @property string $id
 * @property string $name
 * @property CarbonImmutable|null $connected_at the last day it was known to be connected (PruneOAuth moves it on); null before the first consent
 */
final class OAuthClient extends PassportClient
{
    /** The name as one line of visible text: no line breaks, control or text-direction characters. */
    public function displayName(): string
    {
        $name = Str::squish((string) preg_replace('/\p{C}+/u', ' ', $this->name));

        return $name === '' ? 'MCP client' : $name;
    }

    protected function casts(): array
    {
        return ['connected_at' => 'immutable_datetime'];
    }
}
